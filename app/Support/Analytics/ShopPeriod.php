<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Models\PlatformDelivery;
use App\Models\TrackingEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Base queries for a shop's tracking events (and their platform deliveries) that occurred in
 * a period, for the analytics pages.
 *
 * The main counts force the covering (user_id, occurred_at, event, ga_client_id) index. Without the hint
 * MySQL prefers a ref lookup on any index starting with user_id (e.g. the idempotency key) and
 * then reads every event the shop ever sent from the UUID clustered index, which made
 * /api/overview hit the 30 s limit. With it the range is read from the index alone, and the
 * join probes platform_deliveries (tracking_event_id, platform, status) without row reads.
 */
final class ShopPeriod
{
    /** Created by 2026_11_29_000001_add_overview_covering_indexes; keep the name in sync. */
    public const string EVENTS_INDEX = 'te_user_occurred_event_ga_index';

    /**
     * @return Builder<TrackingEvent>
     */
    public static function events(User $shop, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return TrackingEvent::query()
            ->forceIndex(self::EVENTS_INDEX)
            ->where('tracking_events.user_id', '=', $shop->getKey())
            ->whereBetween('tracking_events.occurred_at', [$start, $end]);
    }

    /**
     * Deliveries joined to their events (tracking_events is the driving table, so the index
     * hint applies to it). Select columns explicitly and qualify them.
     *
     * @return Builder<PlatformDelivery>
     */
    public static function deliveries(User $shop, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return PlatformDelivery::query()
            ->from('tracking_events')
            ->forceIndex(self::EVENTS_INDEX)
            ->join('platform_deliveries', 'platform_deliveries.tracking_event_id', '=', 'tracking_events.id')
            ->where('tracking_events.user_id', '=', $shop->getKey())
            ->whereBetween('tracking_events.occurred_at', [$start, $end]);
    }

    /**
     * Look up sparse failures/expirations by integration and status, then check
     * the event by primary key. Forcing the event period index here would turn
     * every error lookup into a scan of all deliveries in the period.
     *
     * @return Builder<PlatformDelivery>
     */
    public static function exceptions(User $shop, CarbonInterface $start, CarbonInterface $end, array $platforms): Builder
    {
        return PlatformDelivery::query()
            ->join('tracking_events', 'tracking_events.id', '=', 'platform_deliveries.tracking_event_id')
            ->whereIn('platform_deliveries.platform_integration_id', $shop->platformIntegrations()->select('id')->whereIn('platform', $platforms))
            ->whereIn('platform_deliveries.platform', $platforms)
            ->where('tracking_events.user_id', $shop->getKey())
            ->whereBetween('tracking_events.occurred_at', [$start, $end]);
    }
}
