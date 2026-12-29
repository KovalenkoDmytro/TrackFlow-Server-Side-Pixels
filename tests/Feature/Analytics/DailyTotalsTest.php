<?php

declare(strict_types=1);

use App\Actions\Analytics\GetEventCountsForPeriod;
use App\Actions\Analytics\GetPlatformDeliveryStatsForPeriod;
use App\Actions\Gdpr\RedactCustomerData;
use App\Enums\Platform;
use App\Enums\TrackingEventType;
use App\Models\PlatformDelivery;
use App\Models\PlatformIntegration;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Support\Analytics\DailyTotals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo(now()->parse('2026-12-20 11:15:00'));
    $this->shop = User::factory()->create(['pixel_enabled' => true]);
    $this->meta = PlatformIntegration::create([
        'user_id' => $this->shop->id, 'platform' => Platform::Meta, 'active' => true, 'credentials' => '{}',
    ]);
    $this->event = fn (string $at, array $fields = []) => TrackingEvent::factory()
        ->forUser($this->shop)->forEvent(TrackingEventType::Purchase)->occurredAt($at)->create($fields);
    $this->deliver = fn (TrackingEvent $event, string $status) => $event->platformDeliveries()
        ->chaperone('trackingEvent')->create([
            'platform_integration_id' => $this->meta->id, 'platform' => 'meta',
            'status' => $status, 'response_body' => 'access token expired',
        ]);
    $this->overview = fn () => $this->withToken($this->shopifySessionToken($this->shop))
        ->getJson('/api/overview?days=7')->assertOk();
});

afterEach(fn () => $this->travelBack());

it('combines completed hours, missing days and the live tail without changing API results', function (): void {
    ($this->deliver)(($this->event)('2026-12-18 23:59:59'), 'failed');
    ($this->deliver)(($this->event)('2026-12-19 00:00:00'), 'delivered');
    ($this->deliver)(($this->event)('2026-12-20 10:59:59', ['ga_client_id' => 'a']), 'queued');
    ($this->deliver)(($this->event)('2026-12-20 11:00:00', ['ga_client_id' => 'b']), 'delivered');
    $other = User::factory()->create();
    TrackingEvent::factory()->forUser($other)->occurredAt('2026-12-20 10:00:00')->create();

    $responses = function (): array {
        $url = '/api/analytics?mode=range&start_date=2026-12-18&end_date=2026-12-20';

        return [
            ($this->overview)()->json(),
            $this->getJson($url)->assertOk()->json(),
            $this->getJson($url.'&platform=ga4')->assertOk()->json(),
            $this->getJson($url.'&platform=meta')->assertOk()->json(),
        ];
    };
    $expected = $responses();
    expect($expected[0]['series']['events'])->toBe([0, 0, 0, 0, 1, 1, 2])
        ->and($expected[2]['summary']['total'])->toBe(2)
        ->and($expected[3]['summary']['totals']['attempted'])->toBe(4);

    $this->artisan('analytics:rollup')->assertSuccessful();
    $this->assertDatabaseHas('analytics_daily_totals', ['user_id' => $this->shop->id, 'through' => '2026-12-20 10:59:59']);
    $this->assertDatabaseCount('analytics_daily_totals', 4);
    expect($responses())->toBe($expected);

    DailyTotals::forgetDays($this->shop->id, ['2026-12-19']);
    expect($responses())->toBe($expected);

    $this->travelTo(now()->addHour());
    $this->artisan('analytics:rollup')->assertSuccessful();
    $this->artisan('analytics:rollup')->expectsOutputToContain('Processed 0 shop days')->assertSuccessful();
    expect($responses())->toBe($expected);
});

it('avoids scanning the source tables for a fully aggregated day and handles partial ranges', function (): void {
    $day = CarbonImmutable::parse('2026-12-19');
    ($this->deliver)(($this->event)('2026-12-19 08:00:00'), 'delivered');
    ($this->deliver)(($this->event)('2026-12-19 12:00:00'), 'queued');
    $this->artisan('analytics:rollup')->assertSuccessful();

    DB::enableQueryLog();
    $events = app(GetEventCountsForPeriod::class)->handle($this->shop, $day, $day->endOfDay());
    $stats = app(GetPlatformDeliveryStatsForPeriod::class)->handle($this->shop, $day, $day->endOfDay(), 'meta');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect(array_sum(array_column($events, 'count')))->toBe(2)
        ->and(array_sum(array_column($stats, 'pending')))->toBe(1)
        ->and($queries)->toHaveCount(2);
    foreach ($queries as $query) {
        expect($query['query'])->toContain('analytics_daily_totals')->not->toContain('tracking_events', 'platform_deliveries');
    }

    $part = DailyTotals::read($this->shop, $day->addHours(10), $day->endOfDay(), true, ['meta']);
    expect($part['2026-12-19']['events']['purchase']['total'])->toBe(1)
        ->and($part['2026-12-19']['deliveries']['meta']['purchase'])->toBe(['queued' => 1]);
});

it('keeps live ingestion off the summary table and invalidates late arrivals and retries', function (): void {
    $event = ($this->event)('2026-12-20 09:00:00');
    $delivery = ($this->deliver)($event, 'failed');
    $this->artisan('analytics:rollup')->assertSuccessful();

    DB::enableQueryLog();
    ($this->deliver)(($this->event)('2026-12-20 11:14:00'), 'queued')->update(['status' => 'delivered']);
    $sql = implode(' ', array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();
    expect($sql)->not->toContain('analytics_daily_totals', 'select * from "tracking_events"');
    ($this->overview)()->assertJsonPath('totals.events', 2)->assertJsonPath('totals.failed', 1);

    PlatformDelivery::findOrFail($delivery->id)->update(['status' => 'delivered']);
    $this->assertDatabaseCount('analytics_daily_totals', 0);
    ($this->overview)()->assertJsonPath('totals.delivered', 2)->assertJsonPath('issues', []);

    $this->artisan('analytics:rollup')->assertSuccessful();
    ($this->event)('2026-12-20 07:30:00');
    ($this->overview)()->assertJsonPath('totals.events', 3);
    $this->artisan('analytics:rollup')->assertSuccessful();
    $event->update(['occurred_at' => '2026-12-19 19:00:00']);
    ($this->overview)()->assertJsonPath('series.events', [0, 0, 0, 0, 0, 1, 2]);

    $this->artisan('analytics:rollup')->assertSuccessful();
    $event->delete();
    ($this->overview)()->assertJsonPath('totals.events', 2)->assertJsonPath('totals.delivered', 1);
    $this->meta->delete();
    ($this->overview)()->assertJsonPath('totals.attempted', 0);
});

it('respects customer redactions and pruning by creation time after aggregation', function (): void {
    ($this->event)('2026-12-19 09:00:00', [
        'shopify_order_id' => 123, 'ga_client_id' => 'a', 'created_at' => now()->subDays(100),
    ]);
    $this->artisan('analytics:rollup')->assertSuccessful();
    ($this->overview)()->assertJsonPath('platforms.ga4.events', 1);

    app(RedactCustomerData::class)->handle($this->shop->id, [123]);
    ($this->overview)()->assertJsonPath('platforms.ga4.events', 0)->assertJsonPath('totals.events', 1);
    $this->artisan('analytics:rollup')->assertSuccessful();
    $this->artisan('tracking:prune')->assertSuccessful();
    ($this->overview)()->assertJsonPath('totals.events', 0);
});

it('discards a rollup if a late event arrives while totals are being calculated', function (): void {
    ($this->event)('2026-12-19 08:30:00');
    $late = false;
    DB::listen(function ($query) use (&$late): void {
        if (! $late && str_contains($query->sql, 'COUNT(ga_client_id)')) {
            // The event count query has completed, but its result is not published yet.
            $late = true;
            ($this->event)('2026-12-19 11:00:00');
        }
    });
    $this->artisan('analytics:rollup')->assertSuccessful();
    expect($late)->toBeTrue();
    $this->assertDatabaseCount('analytics_daily_totals', 0);
    ($this->overview)()->assertJsonPath('totals.events', 2);

    $this->artisan('analytics:rollup')->assertSuccessful();
    $this->assertDatabaseCount('analytics_daily_totals', 1);
    ($this->overview)()->assertJsonPath('totals.events', 2);
});

it('limits backfill to the requested shop and dates and drops expired summaries', function (): void {
    ($this->event)('2026-12-19 08:00:00');
    ($this->event)('2026-12-20 07:00:00');
    TrackingEvent::factory()->occurredAt('2026-12-19 10:00:00')->create();
    $this->artisan('analytics:rollup --shop='.$this->shop->id.' --days=1')->assertSuccessful();
    $this->assertDatabaseCount('analytics_daily_totals', 1);
    $this->assertDatabaseHas('analytics_daily_totals', ['user_id' => $this->shop->id, 'day' => '2026-12-20']);
    $this->artisan('analytics:rollup --days=0')->assertFailed();
    $this->travelTo(now()->addDays(91));
    $this->artisan('analytics:rollup')->assertSuccessful();
    $this->assertDatabaseCount('analytics_daily_totals', 0);
});
