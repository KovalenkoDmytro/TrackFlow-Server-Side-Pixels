<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\TrackingEventType;
use App\Models\PlatformDelivery;
use App\Models\User;
use App\Support\Analytics\DailyTotals;
use App\Support\Analytics\ShopPeriod;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Delivery status by platform and event. Daily counts also feed the overview
 * series. Only the platform pages need to look up the latest error messages.
 *
 * Status mapping:
 *   - delivered                    → delivered
 *   - failed, partial_failure      → failed (merged into a single count)
 *   - queued                       → pending
 *   - expired                      → expired (click older than the conversion window, never
 *                                    uploaded or rejected by Google with EXPIRED_EVENT; not a failure)
 *   - other_account                → other_account (Google Ads click owned by an unconnected
 *                                    account; not a failure and never part of last_error)
 *
 * @phpstan-type PlatformDeliveryStat array{
 *     event: string,
 *     label: string,
 *     attempted: int,
 *     delivered: int,
 *     failed: int,
 *     pending: int,
 *     other_account: int,
 *     expired: int,
 *     last_error: string|null,
 *     last_error_status: 'failed'|'expired'|null,
 * }
 */
final class GetPlatformDeliveryStatsForPeriod
{
    use AsObject;

    public const array ZERO = ['attempted' => 0, 'delivered' => 0, 'failed' => 0, 'pending' => 0, 'other_account' => 0, 'expired' => 0];

    /**
     * Return per-event delivery stats for the shop between $start and $end (inclusive),
     * scoped to the given $platform.
     *
     * @return list<PlatformDeliveryStat>
     */
    public function handle(User $shop, CarbonImmutable $start, CarbonImmutable $end, string $platform): array
    {
        return $this->forPlatforms($shop, $start, $end, [$platform])[$platform];
    }

    /**
     * Same as handle() for several platforms, reading the period once instead of once per platform.
     *
     * @param  list<string>  $platforms
     * @return array<string, list<PlatformDeliveryStat>>
     */
    public function forPlatforms(User $shop, CarbonImmutable $start, CarbonImmutable $end, array $platforms): array
    {
        $days = DailyTotals::read($shop, $start, $end, false, $platforms);
        $summary = $this->summarize($days, $platforms);
        $stats = $summary['platforms'];
        if (array_sum(array_column($summary['days'], 'failed')) + array_sum(array_column($summary['days'], 'expired')) === 0) {
            return $stats;
        }

        $errors = $this->latestErrorsByEvent($shop, $start, $end, $platforms);
        foreach ($stats as $platform => $rows) {
            foreach ($rows as $i => $row) {
                $error = $errors[$platform][$row['event']] ?? null;
                $stats[$platform][$i]['last_error'] = $error['body'] ?? null;
                $stats[$platform][$i]['last_error_status'] = $error['status'] ?? null;
            }
        }

        return $stats;
    }

    /**
     * @param  list<string>  $platforms
     * @return array{days: array<string, array<string, int>>, platforms: array<string, list<PlatformDeliveryStat>>}
     */
    public function summarize(array $days, array $platforms): array
    {
        $daily = [];
        $byEvent = [];
        foreach ($days as $date => $day) {
            $daily[$date] = self::ZERO;
            foreach ($day['deliveries'] as $platform => $events) {
                foreach ($events as $event => $statuses) {
                    $byEvent[$platform][$event] ??= self::ZERO;
                    foreach ($statuses as $status => $count) {
                        $daily[$date]['attempted'] += $count;
                        $byEvent[$platform][$event]['attempted'] += $count;
                        $key = match ($status) {
                            'failed', 'partial_failure' => 'failed',
                            'queued' => 'pending',
                            'delivered', 'other_account', 'expired' => $status,
                            default => null,
                        };
                        if ($key !== null) {
                            $daily[$date][$key] += $count;
                            $byEvent[$platform][$event][$key] += $count;
                        }
                    }
                }
            }
        }

        $result = [];
        foreach ($platforms as $platform) {
            foreach (TrackingEventType::cases() as $type) {
                $result[$platform][] = [
                    'event' => $type->value,
                    'label' => $type->label(),
                    ...($byEvent[$platform][$type->value] ?? self::ZERO),
                    'last_error' => null,
                    'last_error_status' => null,
                ];
            }
        }

        return ['days' => $daily, 'platforms' => $result];
    }

    /** @return array{attempted: int, other_account: int} */
    public function otherAccountShare(User $shop, CarbonImmutable $start, CarbonImmutable $end, string $platform): array
    {
        $days = DailyTotals::read($shop, $start, $end, false, [$platform]);
        $daily = $this->summarize($days, [$platform])['days'];

        return [
            'attempted' => array_sum(array_column($daily, 'attempted')),
            'other_account' => array_sum(array_column($daily, 'other_account')),
        ];
    }

    /**
     * Most recent failure response_body per event type; an event with no failed or
     * partial_failure row falls back to its latest expired row (status 'expired'), so an
     * expired row never hides a real failure.
     *
     * @param  list<string>  $platforms
     * @return array<string, array<string, array{body: string, status: 'failed'|'expired'}>> per platform, then event
     */
    private function latestErrorsByEvent(User $shop, CarbonImmutable $start, CarbonImmutable $end, array $platforms): array
    {
        // One pass over the period for both kinds: the newest failed and the newest expired id per platform and event.
        $latest = ShopPeriod::exceptions($shop, $start, $end, $platforms)
            ->whereIn('platform_deliveries.status', ['failed', 'partial_failure', 'expired'])
            ->whereNotNull('platform_deliveries.response_body')
            ->selectRaw('platform_deliveries.platform as platform')
            ->selectRaw('tracking_events.event as event')
            ->selectRaw("MAX(CASE WHEN platform_deliveries.status IN ('failed', 'partial_failure') THEN platform_deliveries.id END) as failed_id")
            ->selectRaw("MAX(CASE WHEN platform_deliveries.status = 'expired' THEN platform_deliveries.id END) as expired_id")
            ->groupBy('platform_deliveries.platform', 'tracking_events.event')
            ->toBase()
            ->get();

        /** @var list<array{platform: string, event: string, id: int, status: 'failed'|'expired'}> $picked */
        $picked = [];
        foreach ($latest as $row) {
            if ($row->failed_id !== null) {
                $picked[] = ['platform' => (string) $row->platform, 'event' => (string) $row->event, 'id' => (int) $row->failed_id, 'status' => 'failed'];
            } elseif ($row->expired_id !== null) {
                $picked[] = ['platform' => (string) $row->platform, 'event' => (string) $row->event, 'id' => (int) $row->expired_id, 'status' => 'expired'];
            }
        }

        if ($picked === []) {
            return [];
        }

        $bodies = PlatformDelivery::query()
            ->whereIn('id', array_column($picked, 'id'))
            ->pluck('response_body', 'id');

        $result = [];
        foreach ($picked as $pick) {
            $result[$pick['platform']][$pick['event']] = ['body' => (string) $bodies[$pick['id']], 'status' => $pick['status']];
        }

        return $result;
    }
}
