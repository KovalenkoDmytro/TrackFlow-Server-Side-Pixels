<?php

declare(strict_types=1);

use App\Actions\Tracking\ProcessTrackingEvent;
use App\Data\TrackingEventData;
use App\Enums\Platform;
use App\Models\ConversionActionMapping;
use App\Models\PlatformDelivery;
use App\Models\PlatformIntegration;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function floorIntegration(User $shop): PlatformIntegration
{
    $integration = PlatformIntegration::query()->create([
        'user_id' => $shop->getKey(),
        'platform' => Platform::GoogleAds,
        'active' => true,
        'credentials' => json_encode([
            'customer_id' => '123-456-7890',
            'developer_token' => 'dev',
            'oauth' => ['client_id' => 'c', 'client_secret' => 's', 'refresh_token' => 'r'],
        ]),
    ]);
    ConversionActionMapping::query()->create([
        'platform_integration_id' => $integration->getKey(),
        'event' => 'view_item',
        'external_action_id' => 'customers/1234567890/conversionActions/2',
        'active' => true,
    ]);

    return $integration;
}

function floorData(User $shop, string $occurredAt, string $key): TrackingEventData
{
    return new TrackingEventData(
        shopDomain: $shop->name, event: 'view_item', value: 25, currency: 'CAD', transactionId: null,
        gclid: 'GCLID-FLOOR', fbp: null, fbc: null, ttclid: null, gaClientId: null, ip: '127.0.0.1',
        userAgent: 'test', idempotencyKey: $key, occurredAt: new DateTimeImmutable($occurredAt),
    );
}

/** @return list<string> conversion_date_time of every upload, in order. */
function floorSentTimes(): array
{
    return Http::recorded(fn ($request) => str_contains($request->url(), 'uploadClickConversions'))
        ->map(fn (array $pair) => $pair[0]->data()['conversions'][0]['conversion_date_time'])
        ->values()->all();
}

describe('Google Ads conversion time floor (live path)', function (): void {
    beforeEach(function (): void {
        Cache::flush();
        $this->shop = User::factory()->create();
        floorIntegration($this->shop);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok']),
            '*googleAds:search' => Http::response(['results' => []]),
            '*uploadClickConversions' => Http::response([]),
        ]);
    });

    afterEach(fn () => Carbon::setTestNow());

    it('never sends a landing event earlier than the gclid first reached the server', function (): void {
        // Server receives the landing View Item at 19:47:10 UTC; the shopper's clock is 2 minutes slow.
        Carbon::setTestNow(Carbon::parse('2026-11-29 19:47:10', 'UTC'));
        app(ProcessTrackingEvent::class)->handle(floorData($this->shop, '2026-11-29T19:45:10.250Z', 'land'));

        // A later event from the same slow browser, received at 19:50:00 UTC, is still after first receipt.
        Carbon::setTestNow(Carbon::parse('2026-11-29 19:50:00', 'UTC'));
        app(ProcessTrackingEvent::class)->handle(floorData($this->shop, '2026-11-29T19:48:00Z', 'later'));

        expect(floorSentTimes())->toBe(['2026-11-29 19:47:10+00:00', '2026-11-29 19:48:00+00:00'])
            ->and(PlatformDelivery::query()->pluck('status')->unique()->all())->toBe(['delivered']);

        // Stored history keeps the browser-reported time.
        expect(TrackingEvent::query()->where('idempotency_key', 'land')->firstOrFail()->occurred_at->format('Y-m-d H:i:s'))
            ->toBe('2026-11-29 19:45:10');
    });

    it('sends a correct browser time unchanged', function (): void {
        Carbon::setTestNow(Carbon::parse('2026-11-29 19:47:10', 'UTC'));
        app(ProcessTrackingEvent::class)->handle(floorData($this->shop, '2026-11-29T19:47:10Z', 'ok'));

        expect(floorSentTimes())->toBe(['2026-11-29 19:47:10+00:00']);
    });
});
