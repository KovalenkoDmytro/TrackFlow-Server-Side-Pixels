<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Each snapshot covers [midnight, through] for one shop. Only counts are stored.
 * Missing days and the live tail are grouped directly from the indexed source data.
 *
 * @phpstan-type Day array{events: array<string, array{total: int, ga4: int}>, deliveries: array<string, array<string, array<string, int>>>}
 */
final class DailyTotals
{
    private const array EMPTY_DAY = ['events' => [], 'deliveries' => []];

    /**
     * @param  list<string>  $platforms  Empty to read just the event counts.
     * @return array<string, Day>
     */
    public static function read(User $shop, CarbonImmutable $start, CarbonImmutable $end, bool $events, array $platforms): array
    {
        $days = [];
        if (array_diff($platforms, HealthScore::SCORED_PLATFORMS) !== []) {
            // Only Google Ads and Meta deliveries are stored in the snapshots.
            self::addRaw($days, $shop, $start, $end, $events, $platforms);

            return $days;
        }

        $snapshots = DB::table('analytics_daily_totals')
            ->where('user_id', $shop->getKey())
            ->whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('through')
            ->where('through', '<=', $end)
            ->orderBy('day')
            ->get(['day', 'through', 'totals']);

        $requested = array_flip($platforms);
        $cursor = $start;
        foreach ($snapshots as $snapshot) {
            $day = CarbonImmutable::parse($snapshot->day, $start->timezone);
            if ($day->lt($cursor)) {
                // A partial first day cannot use a snapshot starting at midnight.
                continue;
            }
            if ($day->gt($cursor)) {
                self::addRaw($days, $shop, $cursor, $day->subSecond(), $events, $platforms);
            }
            $totals = json_decode($snapshot->totals, true, flags: JSON_THROW_ON_ERROR);
            $days[$snapshot->day] = [
                'events' => $events ? $totals['events'] : [],
                'deliveries' => array_intersect_key($totals['deliveries'], $requested),
            ];
            $cursor = CarbonImmutable::parse($snapshot->through, $start->timezone)->addSecond();
        }
        if ($cursor->lte($end)) {
            self::addRaw($days, $shop, $cursor, $end, $events, $platforms);
        }

        return $days;
    }

    /** @param array<string, Day> $days */
    private static function addRaw(array &$days, User $shop, CarbonImmutable $start, CarbonImmutable $end, bool $events, array $platforms): void
    {
        if ($events) {
            $rows = ShopPeriod::events($shop, $start, $end)
                ->selectRaw('DATE(occurred_at) as day, event, COUNT(*) as total, COUNT(ga_client_id) as ga4')
                ->groupByRaw('DATE(occurred_at), event')
                ->toBase()->get();

            foreach ($rows as $row) {
                $days[$row->day] ??= self::EMPTY_DAY;
                $counts = $days[$row->day]['events'][$row->event] ?? ['total' => 0, 'ga4' => 0];
                $counts['total'] += (int) $row->total;
                $counts['ga4'] += (int) $row->ga4;
                $days[$row->day]['events'][$row->event] = $counts;
            }
        }

        if ($platforms === []) {
            return;
        }

        $rows = ShopPeriod::deliveries($shop, $start, $end)
            ->whereIn('platform_deliveries.platform', $platforms)
            ->selectRaw('DATE(tracking_events.occurred_at) as day, tracking_events.event, platform_deliveries.platform, platform_deliveries.status, COUNT(*) as total')
            ->groupByRaw('DATE(tracking_events.occurred_at), tracking_events.event, platform_deliveries.platform, platform_deliveries.status')
            ->toBase()->get();

        foreach ($rows as $row) {
            $days[$row->day] ??= self::EMPTY_DAY;
            $days[$row->day]['deliveries'][$row->platform][$row->event][$row->status] ??= 0;
            $days[$row->day]['deliveries'][$row->platform][$row->event][$row->status] += (int) $row->total;
        }
    }

    /** @param list<string> $dates */
    public static function forgetDays(int $userId, array $dates): void
    {
        DB::table('analytics_daily_totals')->where('user_id', $userId)->whereIn('day', $dates)->delete();
    }

    /** Append only the newly completed hours. Never publish over a concurrent invalidation. */
    public static function refresh(User $shop, CarbonImmutable $through): void
    {
        $key = ['user_id' => $shop->getKey(), 'day' => $through->toDateString()];
        DB::table('analytics_daily_totals')->insertOrIgnore($key);
        $id = DB::table('analytics_daily_totals')->where($key)->value('id');
        if ($id === null) {
            return;
        }

        $days = self::read($shop, $through->startOfDay(), $through, true, HealthScore::SCORED_PLATFORMS);
        DB::table('analytics_daily_totals')
            ->where('id', $id)
            ->where(fn ($q) => $q->whereNull('through')->orWhere('through', '<', $through))
            ->update([
                'through' => $through,
                'totals' => json_encode($days[$key['day']] ?? self::EMPTY_DAY, JSON_THROW_ON_ERROR),
            ]);
    }
}
