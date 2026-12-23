<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Lorisleiva\Actions\Decorators\JobDecorator;

beforeEach(function (): void {
    Queue::fake();
    $this->shop = User::factory()->create(['name' => 'hard.myshopify.com', 'tracking_secret' => 'secret']);
});

function hardPayload(array $overrides = []): array
{
    return ['shop_domain' => 'hard.myshopify.com', 'tracking_secret' => 'secret', 'event' => 'add_to_cart', ...$overrides];
}

it('only accepts known event types', function (string $event): void {
    $this->postJson('/api/conversions', hardPayload(['event' => $event]))->assertUnprocessable()->assertJsonValidationErrors(['event']);
})->with(['page_view', 'Purchase', 'purchase; DROP', str_repeat('a', 300)]);

it('accepts every TrackingEventType', function (): void {
    foreach (TrackingEventType::cases() as $type) {
        $payload = $type === TrackingEventType::Purchase ? ['value' => 1, 'currency' => 'CAD', 'transaction_id' => '1'] : [];
        $this->postJson('/api/conversions', hardPayload(['event' => $type->value, ...$payload]))->assertOk();
    }
});

it('rejects bodies larger than 16 KB with 413', function (): void {
    $this->postJson('/api/conversions', hardPayload(['fbp' => str_repeat('x', 17 * 1024)]))->assertStatus(413);

    expect(TrackingEvent::query()->count())->toBe(0);
});

it('bounds identifier lengths', function (): void {
    $this->postJson('/api/conversions', hardPayload(['gclid' => str_repeat('g', 600)]))->assertUnprocessable()->assertJsonValidationErrors(['gclid']);
});

it('throttles per IP', function (): void {
    config(['tracking.conversions_rate_limit.per_ip_per_minute' => 3]);

    foreach (range(1, 3) as $i) {
        $this->postJson('/api/conversions', hardPayload())->assertOk();
    }
    $this->postJson('/api/conversions', hardPayload())->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->postJson('/api/conversions', hardPayload())->assertOk();
});

it('throttles per shop across IPs, including bad requests', function (): void {
    config(['tracking.conversions_rate_limit.per_shop_per_minute' => 2]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/api/conversions', hardPayload(['tracking_secret' => 'wrong']))->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->postJson('/api/conversions', hardPayload())->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->postJson('/api/conversions', hardPayload())->assertStatus(429);
});

/**
 * Production keeps CACHE_STORE=database; the limiter store is separate so a MySQL deadlock (1213) in
 * the `cache` table fails over to the array store instead of turning into a 500 that the pixel never retries.
 */
describe('rate limiter cache failover', function (): void {
    /** Rebuild the RateLimiter so it picks up the changed cache config, and re-register the named limiter. */
    $rebuildLimiter = function (): void {
        Cache::forgetDriver(['array', 'database', 'failover']);
        app()->forgetInstance(CacheRateLimiter::class);
        Facade::clearResolvedInstance(CacheRateLimiter::class);
        Facade::clearResolvedInstance('Illuminate\Cache\RateLimiter');

        $provider = app()->getProvider(AppServiceProvider::class);
        (new ReflectionMethod($provider, 'configureRateLimiting'))->invoke($provider);
    };

    /** Throw a MySQL deadlock the first time a query on the cache table starting with $prefix runs. */
    $injectDeadlock = function (string $prefix, bool $persistent = false, string $keyNeedle = ''): void {
        $armed = true;

        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$armed, $prefix, $persistent, $keyNeedle): void {
            if (! $armed || ! str_contains($query, '"cache"') || ! str_starts_with($query, $prefix)) {
                return;
            }

            if ($keyNeedle !== '' && ! str_contains(implode('|', array_map('strval', $bindings)), $keyNeedle)) {
                return;
            }

            $armed = $persistent;
            $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException('mysql', $query, $bindings, $pdo);
        });
    };

    beforeEach(function () use ($rebuildLimiter): void {
        // The limiter store is deliberately NOT overridden: these tests run against the shipped config.
        config(['cache.default' => 'database']);
        $rebuildLimiter();
    });

    it('ships the limiter on the failover store without touching the default store', function (): void {
        expect(config('cache.limiter'))->toBe('failover')
            ->and(config('cache.stores.failover.stores'))->toBe(['database', 'database', 'array']);
    });

    it('returns 200 and dispatches the job when the first cache insert deadlocks', function () use ($injectDeadlock): void {
        $injectDeadlock('insert or ignore into "cache"');
        Log::spy();

        $this->postJson('/api/conversions', hardPayload())->assertOk();

        Queue::assertPushed(JobDecorator::class);
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $encoded = json_encode($context);

            return str_contains($message, 'failed over')
                && ($context['store'] ?? null) === 'database'
                && ($context['exception'] ?? null) === QueryException::class
                && ($context['driver_code'] ?? null) === 1213
                && ($context['sqlstate'] ?? null) === '40001'
                && ! str_contains($encoded, 'insert or ignore');
        })->once();
    });

    it('retries the database once so the hit and timer are persisted after an isolated deadlock', function () use ($injectDeadlock): void {
        $failovers = 0;
        Event::listen(CacheFailedOver::class, function () use (&$failovers): void {
            $failovers++;
        });
        $injectDeadlock('insert or ignore into "cache"');

        $this->postJson('/api/conversions', hardPayload())->assertOk();

        Queue::assertPushed(JobDecorator::class);
        $keys = DB::table('cache')->pluck('key')->all();
        expect($failovers)->toBe(1)
            ->and(collect($keys)->filter(fn (string $key): bool => str_ends_with($key, ':timer')))->toHaveCount(2)
            ->and($keys)->toHaveCount(4);
    });

    it('persists the view_item counters in the database after an isolated deadlock', function () use ($injectDeadlock): void {
        // Target the view_item limiter's own first insert, not the throttle middleware's.
        $injectDeadlock('insert or ignore into "cache"', keyNeedle: 'tracking:view-item');

        $this->postJson('/api/conversions', hardPayload(['event' => 'view_item']))->assertOk();

        $viewItem = collect(DB::table('cache')->pluck('key'))->filter(fn (string $key): bool => str_contains($key, 'tracking:view-item'));
        // Per-IP and per-shop: a counter and a timer row each.
        expect($viewItem)->toHaveCount(4)
            ->and($viewItem->filter(fn (string $key): bool => str_ends_with($key, ':timer')))->toHaveCount(2);
    });

    it('degrades to array with 200 and one warning per database attempt when the cache table keeps failing', function () use ($injectDeadlock): void {
        $failovers = 0;
        Event::listen(CacheFailedOver::class, function () use (&$failovers): void {
            $failovers++;
        });
        Log::spy();
        $injectDeadlock('', persistent: true);

        $this->postJson('/api/conversions', hardPayload())->assertOk();
        $this->postJson('/api/conversions', hardPayload())->assertOk();

        Queue::assertPushed(JobDecorator::class);
        // Two database attempts fail on the first cache call; FailoverStore then stays quiet while they keep failing.
        expect($failovers)->toBe(2);
        Log::shouldHaveReceived('warning')->with('Cache store failed over', Mockery::type('array'))->twice();
    });

    it('returns 200 and dispatches the job when the counter update deadlocks', function () use ($injectDeadlock): void {
        $injectDeadlock('update "cache"');

        $this->postJson('/api/conversions', hardPayload())->assertOk();

        Queue::assertPushed(JobDecorator::class);
    });

    it('never lets a failing log write break the request', function () use ($injectDeadlock): void {
        $injectDeadlock('insert or ignore into "cache"');
        Log::shouldReceive('warning')->andThrow(new RuntimeException('log sink down'));
        Log::shouldReceive('info', 'error', 'debug', 'notice')->zeroOrMoreTimes();

        $this->postJson('/api/conversions', hardPayload())->assertOk();

        Queue::assertPushed(JobDecorator::class);
    });

    it('still answers 429 over the limit while on failover', function () use ($injectDeadlock): void {
        config(['tracking.conversions_rate_limit.per_ip_per_minute' => 2]);
        $injectDeadlock('insert or ignore into "cache"');

        foreach (range(1, 2) as $i) {
            $this->postJson('/api/conversions', hardPayload())->assertOk();
        }
        $this->postJson('/api/conversions', hardPayload())->assertStatus(429);
    });
});
