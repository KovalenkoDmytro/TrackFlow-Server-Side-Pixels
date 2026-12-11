<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\ViewItemRateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;

it('retries a deadlock initializing the shop counter without recording the IP twice', function (): void {
    $shop = User::factory()->create();
    $ip = '203.0.113.10';
    $ipKey = 'tracking:view-item:ip:'.hash('sha256', $shop->getKey().'|'.$ip);
    $shopKey = 'tracking:view-item:shop:'.$shop->getKey();
    $cause = new PDOException('Deadlock found when trying to get lock');
    $cause->errorInfo = ['40001', 1213, $cause->getMessage()];
    $deadlock = new QueryException('mysql', 'insert ignore into `cache` (`key`, `value`, `expiration`) values (?, ?, ?)', [
        $shopKey, 'i:0;', 1796988183,
    ], $cause);

    RateLimiter::shouldReceive('tooManyAttempts')->twice()->andReturn(false);
    RateLimiter::shouldReceive('hit')->with($ipKey, config('tracking.view_item_rate_limit.per_ip_decay_seconds'))
        ->once()->andReturn(1);
    RateLimiter::shouldReceive('hit')->with($shopKey, config('tracking.view_item_rate_limit.per_shop_decay_seconds'))
        ->once()->andThrow($deadlock);
    RateLimiter::shouldReceive('hit')->with($shopKey, config('tracking.view_item_rate_limit.per_shop_decay_seconds'))
        ->once()->andReturn(1);

    expect((new ViewItemRateLimiter)->allow($shop, 'view_item', $ip))->toBeTrue();
});

it('limits repeated view item events by shop and IP', function (): void {
    config()->set('tracking.view_item_rate_limit', [
        'per_ip_attempts' => 2,
        'per_ip_decay_seconds' => 300,
        'per_shop_attempts' => 100,
        'per_shop_decay_seconds' => 60,
    ]);

    $shop = User::factory()->create();
    $limiter = new ViewItemRateLimiter;

    expect($limiter->allow($shop, 'view_item', '203.0.113.10'))->toBeTrue()
        ->and($limiter->allow($shop, 'view_item', '203.0.113.10'))->toBeTrue()
        ->and($limiter->allow($shop, 'view_item', '203.0.113.10'))->toBeFalse()
        ->and($limiter->allow($shop, 'view_item', '203.0.113.11'))->toBeTrue();
});

it('does not limit conversion funnel events', function (): void {
    config()->set('tracking.view_item_rate_limit.per_ip_attempts', 1);
    $shop = User::factory()->create();
    $limiter = new ViewItemRateLimiter;

    expect($limiter->allow($shop, 'purchase', '203.0.113.10'))->toBeTrue()
        ->and($limiter->allow($shop, 'purchase', '203.0.113.10'))->toBeTrue();
});

it('limits per-shop regardless of the requesting IP', function (): void {
    config()->set('tracking.view_item_rate_limit', [
        'per_ip_attempts' => 100,
        'per_ip_decay_seconds' => 300,
        'per_shop_attempts' => 2,
        'per_shop_decay_seconds' => 60,
    ]);

    $shop = User::factory()->create();
    $limiter = new ViewItemRateLimiter;

    expect($limiter->allow($shop, 'view_item', '203.0.113.10'))->toBeTrue()
        ->and($limiter->allow($shop, 'view_item', '203.0.113.11'))->toBeTrue()
        ->and($limiter->allow($shop, 'view_item', '203.0.113.12'))->toBeFalse();
});

it('buckets requests with a null IP under the shared "unknown" key', function (): void {
    config()->set('tracking.view_item_rate_limit', [
        'per_ip_attempts' => 1,
        'per_ip_decay_seconds' => 300,
        'per_shop_attempts' => 100,
        'per_shop_decay_seconds' => 60,
    ]);

    $shop = User::factory()->create();
    $limiter = new ViewItemRateLimiter;

    expect($limiter->allow($shop, 'view_item', null))->toBeTrue()
        ->and($limiter->allow($shop, 'view_item', null))->toBeFalse();
});
