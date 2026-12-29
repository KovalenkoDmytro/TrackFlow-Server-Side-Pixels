<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\Platform;
use App\Enums\TrackingEventType;
use App\Models\PlatformIntegration;
use App\Models\TrackingEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class GetGoogleAdsAttribution
{
    public function handle(User $shop, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $integration = PlatformIntegration::query()->where('user_id', $shop->id)
            ->where('platform', Platform::GoogleAds)->where('active', true)->first();
        $credentials = $integration ? json_decode($integration->credentials, true) : [];
        $customerId = str_replace('-', '', $credentials['customer_id'] ?? '');

        // A click may appear in more than one report. A scalar lookup keeps each
        // event once, with a null hash for unverified and pre-click events.
        $match = DB::table('google_ads_clicks')
            ->select('google_ads_clicks.gclid_hash')
            ->where('platform_integration_id', $integration?->id ?? 0)
            ->where('customer_id', $customerId)
            ->whereColumn('google_ads_clicks.gclid_hash', 'tracking_events.gclid_hash')
            ->whereColumn('google_ads_clicks.day_start_utc', '<=', 'tracking_events.occurred_at')
            ->limit(1);
        $events = TrackingEvent::query()
            ->forceIndex('te_google_ads_analytics')
            ->where('user_id', $shop->getKey())
            ->where('has_gclid', true)
            ->whereBetween('occurred_at', [$start, $end])
            ->select('event')
            ->selectSub($match, 'matched_hash');

        // The same click can span event types and days. Count it once in
        // the grand total instead of adding the per-event distinct counts.
        $query = DB::query()->fromSub($events, 'tagged')
            ->selectRaw('COUNT(*) as tagged_count, COUNT(matched_hash) as total, COUNT(DISTINCT matched_hash) as clicks');
        $rollup = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $matchedByEvent = (clone $query)->addSelect('event')
            ->groupByRaw($rollup ? 'event WITH ROLLUP' : 'event')->get()->keyBy('event');
        $uniqueClicksTotal = $rollup
            ? (int) ($matchedByEvent->get(null)->clicks ?? 0)
            : (int) $query->first()->clicks;
        $counts = [];
        foreach (TrackingEventType::cases() as $type) {
            $row = $matchedByEvent->get($type->value);
            $count = (int) ($row?->total ?? 0);
            $counts[] = ['event' => $type->value, 'label' => $type->label(), 'count' => $count,
                'unverified' => (int) ($row->tagged_count ?? 0) - $count,
                'unique_clicks' => (int) ($row?->clicks ?? 0)];
        }
        $sync = DB::table('google_ads_click_syncs')->where('platform_integration_id', $integration?->id ?? 0)
            ->where('customer_id', $customerId);

        $coverage = $sync->selectRaw('MAX(checked_at) as last_checked_at, COUNT(*) as checked_days')->first();

        return [
            'counts' => $counts,
            'total' => array_sum(array_column($counts, 'count')),
            'unverified_total' => array_sum(array_column($counts, 'unverified')),
            'unique_clicks_total' => $uniqueClicksTotal,
            'attribution' => [
                'connected' => $integration !== null,
                'customer_id' => $customerId ?: null,
                'last_checked_at' => $coverage->last_checked_at,
                'checked_days' => (int) $coverage->checked_days,
            ],
        ];
    }
}
