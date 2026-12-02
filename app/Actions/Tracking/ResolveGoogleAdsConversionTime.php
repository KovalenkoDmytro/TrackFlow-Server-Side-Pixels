<?php

declare(strict_types=1);

namespace App\Actions\Tracking;

use App\Data\TrackingEventData;
use App\Models\TrackingEvent;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the Google Ads conversion time from landing before the ad click (CONVERSION_PRECEDES_EVENT).
 *
 * occurred_at comes from the shopper's browser clock (Shopify event.timestamp). When that clock runs
 * behind Google's, the landing-page events (usually View Item) carry a time earlier than the click
 * Google recorded, and Google rejects them. The exact click time is not available: the gclid only
 * reaches us in the landing URL, and Google's click_view report has no time of day. But the click
 * always happened before our server first received an event carrying that gclid, so the earliest
 * server receipt time (created_at, server clock) of this shop's events with the same gclid is a safe
 * lower bound. The conversion time sent is max(occurred_at, first receipt). Events whose browser
 * clock is right are only moved by network latency (well under a second) or not at all. The copy
 * applies to the Google Ads payload only; the stored event is never rewritten.
 */
final class ResolveGoogleAdsConversionTime
{
    use AsObject;

    public function handle(TrackingEventData $data, int $shopId): TrackingEventData
    {
        if ($data->gclid === null) {
            return $data;
        }

        $firstSeen = TrackingEvent::query()
            ->where('user_id', $shopId)
            ->where('gclid_hash', hash('sha256', $data->gclid))
            ->min('created_at');

        if ($firstSeen === null) {
            return $data;
        }

        $notBefore = new DateTimeImmutable((string) $firstSeen, new \DateTimeZone('UTC'));

        if ($data->occurredAt->getTimestamp() >= $notBefore->getTimestamp()) {
            return $data;
        }

        // Browser clock behind ours. The gclid itself is never logged.
        Log::info('google_ads.conversion_time_raised_to_first_seen', [
            'shop' => $data->shopDomain,
            'event' => $data->event,
            'behind_seconds' => $notBefore->getTimestamp() - $data->occurredAt->getTimestamp(),
        ]);

        return $data->withOccurredAt($notBefore);
    }
}
