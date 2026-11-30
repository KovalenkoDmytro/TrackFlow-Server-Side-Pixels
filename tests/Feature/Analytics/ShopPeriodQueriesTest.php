<?php

declare(strict_types=1);

use App\Actions\Analytics\GetPlatformDeliveryStatsForPeriod;
use App\Enums\Platform;
use App\Enums\TrackingEventType;
use App\Models\PlatformDelivery;
use App\Models\PlatformIntegration;
use App\Models\TrackingEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

function spIntegration(User $shop, Platform $platform): PlatformIntegration
{
    return PlatformIntegration::query()->firstOrCreate(
        ['user_id' => $shop->getKey(), 'platform' => $platform],
        ['active' => true, 'credentials' => json_encode(['customer_id' => '1234567890']), 'settings' => []],
    );
}

function spDelivery(User $shop, Platform $platform, TrackingEventType $type, string $status, string $occurredAt, ?string $body = null): void
{
    $integration = spIntegration($shop, $platform);
    $event = TrackingEvent::factory()->forUser($shop)->forEvent($type)->occurredAt($occurredAt)->create();

    PlatformDelivery::query()->forceCreate([
        'tracking_event_id' => $event->getKey(),
        'platform_integration_id' => $integration->getKey(),
        'platform' => $platform->value,
        'status' => $status,
        'attempts' => 1,
        'response_body' => $body,
        'created_at' => $occurredAt,
        'updated_at' => $occurredAt,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $stats
 * @return array<string, mixed>
 */
function spStat(array $stats, TrackingEventType $type): array
{
    return collect($stats)->firstWhere('event', $type->value);
}

describe('shop period analytics queries', function (): void {
    beforeEach(function (): void {
        $this->travelTo(Carbon::parse('2026-11-24 18:00:00'));
        $this->start = CarbonImmutable::parse('2026-11-18 00:00:00');
        $this->end = CarbonImmutable::parse('2026-11-24 23:59:59');
    });

    afterEach(function (): void {
        $this->travelBack();
    });

    it('returns the same stats per platform in one call as one call per platform', function (): void {
        $shop = User::factory()->create();
        $other = User::factory()->create();

        spDelivery($shop, Platform::GoogleAds, TrackingEventType::Purchase, 'delivered', '2026-11-24 10:00:00');
        spDelivery($shop, Platform::GoogleAds, TrackingEventType::Purchase, 'failed', '2026-11-23 10:00:00', 'ads failed old');
        spDelivery($shop, Platform::GoogleAds, TrackingEventType::Purchase, 'partial_failure', '2026-11-24 09:00:00', 'ads failed new');
        // A newer expired row never hides a real failure.
        spDelivery($shop, Platform::GoogleAds, TrackingEventType::Purchase, 'expired', '2026-11-24 11:00:00', 'ads expired');
        // Only expired: falls back to it.
        spDelivery($shop, Platform::GoogleAds, TrackingEventType::AddToCart, 'expired', '2026-11-22 10:00:00', 'cart expired');
        spDelivery($shop, Platform::GoogleAds, TrackingEventType::AddToCart, 'other_account', '2026-11-22 11:00:00', 'other');
        spDelivery($shop, Platform::Meta, TrackingEventType::Purchase, 'failed', '2026-11-20 10:00:00', 'meta failed');
        spDelivery($shop, Platform::Meta, TrackingEventType::Purchase, 'queued', '2026-11-24 12:00:00');
        // A failure without a response body is counted but never shown as last_error.
        spDelivery($shop, Platform::Meta, TrackingEventType::ViewItem, 'failed', '2026-11-21 10:00:00');
        // Outside the period or another shop: ignored.
        spDelivery($shop, Platform::Meta, TrackingEventType::Purchase, 'failed', '2026-11-10 10:00:00', 'too old');
        spDelivery($other, Platform::Meta, TrackingEventType::Purchase, 'failed', '2026-11-24 10:00:00', 'other shop');

        $action = app(GetPlatformDeliveryStatsForPeriod::class);
        $both = $action->forPlatforms($shop, $this->start, $this->end, ['google_ads', 'meta']);

        expect($both['google_ads'])->toBe($action->handle($shop, $this->start, $this->end, 'google_ads'))
            ->and($both['meta'])->toBe($action->handle($shop, $this->start, $this->end, 'meta'));

        expect(spStat($both['google_ads'], TrackingEventType::Purchase))->toMatchArray([
            'attempted' => 4, 'delivered' => 1, 'failed' => 2, 'expired' => 1,
            'last_error' => 'ads failed new', 'last_error_status' => 'failed',
        ])->and(spStat($both['google_ads'], TrackingEventType::AddToCart))->toMatchArray([
            'attempted' => 2, 'other_account' => 1, 'expired' => 1,
            'last_error' => 'cart expired', 'last_error_status' => 'expired',
        ])->and(spStat($both['meta'], TrackingEventType::Purchase))->toMatchArray([
            'attempted' => 2, 'failed' => 1, 'pending' => 1,
            'last_error' => 'meta failed', 'last_error_status' => 'failed',
        ])->and(spStat($both['meta'], TrackingEventType::ViewItem))->toMatchArray([
            'attempted' => 1, 'failed' => 1, 'last_error' => null, 'last_error_status' => null,
        ])->and(spStat($both['meta'], TrackingEventType::AddToCart)['attempted'])->toBe(0);
    });

    it('counts GA4 events on the overview from the daily query (in period, with a client id)', function (): void {
        $shop = User::factory()->create(['pixel_enabled' => true]);

        TrackingEvent::factory()->forUser($shop)->occurredAt('2026-11-24 10:00:00')->create(['ga_client_id' => '111.222']);
        TrackingEvent::factory()->forUser($shop)->occurredAt('2026-11-20 10:00:00')->create(['ga_client_id' => '333.444']);
        TrackingEvent::factory()->forUser($shop)->occurredAt('2026-11-24 11:00:00')->create(['ga_client_id' => null]);
        TrackingEvent::factory()->forUser($shop)->occurredAt('2026-11-01 10:00:00')->create(['ga_client_id' => '555.666']);
        TrackingEvent::factory()->forUser(User::factory()->create())->occurredAt('2026-11-24 10:00:00')->create(['ga_client_id' => '777.888']);

        $this->withToken($this->shopifySessionToken($shop))->getJson('/api/overview?days=7')
            ->assertOk()
            ->assertJsonPath('platforms.ga4.events', 2)
            ->assertJsonPath('totals.events', 3);
    });
});
