<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\TrackingEventType;
use App\Models\PlatformDelivery;
use App\Models\User;
use App\Support\Analytics\ShopPeriod;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Queries platform_deliveries (joined to tracking_events) for Meta Conversions API
 * delivery status, grouped by event type, in a given period.
 *
 * A single GROUP BY query retrieves attempted/delivered/failed/pending counts and the
 * most recent failure message per event type. The result is zero-filled against all
 * canonical TrackingEventType cases so the consumer always receives exactly 9 rows,
 * with "pending" rows always shown even when zero.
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
        /** @var array<string, array<string, array{attempted: int, delivered: int, failed: int, pending: int, other_account: int, expired: int}>> $rawStats */
        $rawStats = [];

        $rows = ShopPeriod::deliveries($shop, $start, $end)
            ->whereIn('platform_deliveries.platform', $platforms)
            ->selectRaw('platform_deliveries.platform as platform')
            ->selectRaw('tracking_events.event as event')
            ->selectRaw('COUNT(*) as attempted')
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status = 'delivered' THEN 1 ELSE 0 END) as delivered")
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status IN ('failed', 'partial_failure') THEN 1 ELSE 0 END) as failed")
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status = 'queued' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status = 'other_account' THEN 1 ELSE 0 END) as other_account")
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status = 'expired' THEN 1 ELSE 0 END) as expired")
            ->groupBy('platform_deliveries.platform', 'tracking_events.event')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $rawStats[(string) $row->platform][(string) $row->event] = [
                'attempted' => (int) $row->attempted,
                'delivered' => (int) $row->delivered,
                'failed' => (int) $row->failed,
                'pending' => (int) $row->pending,
                'other_account' => (int) $row->other_account,
                'expired' => (int) $row->expired,
            ];
        }

        $lastErrors = $this->latestErrorsByEvent($shop, $start, $end, $platforms);

        $result = [];

        foreach ($platforms as $platform) {
            $result[$platform] = [];

            foreach (TrackingEventType::cases() as $type) {
                $stats = $rawStats[$platform][$type->value] ?? [
                    'attempted' => 0,
                    'delivered' => 0,
                    'failed' => 0,
                    'pending' => 0,
                    'other_account' => 0,
                    'expired' => 0,
                ];

                $result[$platform][] = [
                    'event' => $type->value,
                    'label' => $type->label(),
                    'attempted' => $stats['attempted'],
                    'delivered' => $stats['delivered'],
                    'failed' => $stats['failed'],
                    'pending' => $stats['pending'],
                    'other_account' => $stats['other_account'],
                    'expired' => $stats['expired'],
                    'last_error' => $lastErrors[$platform][$type->value]['body'] ?? null,
                    'last_error_status' => $lastErrors[$platform][$type->value]['status'] ?? null,
                ];
            }
        }

        return $result;
    }

    /**
     * Overall attempted vs other_account delivery counts for the period (all event types).
     *
     * @return array{attempted: int, other_account: int}
     */
    public function otherAccountShare(User $shop, CarbonImmutable $start, CarbonImmutable $end, string $platform): array
    {
        $row = ShopPeriod::deliveries($shop, $start, $end)
            ->where('platform_deliveries.platform', '=', $platform)
            ->selectRaw('COUNT(*) as attempted')
            ->selectRaw("SUM(CASE WHEN platform_deliveries.status = 'other_account' THEN 1 ELSE 0 END) as other_account")
            ->first();

        return [
            'attempted' => (int) $row?->getAttribute('attempted'),
            'other_account' => (int) $row?->getAttribute('other_account'),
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
        $latest = ShopPeriod::deliveries($shop, $start, $end)
            ->whereIn('platform_deliveries.platform', $platforms)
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
