<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;

final class ViewItemRateLimiter
{
    /**
     * Return true when a view_item event may be accepted and record the attempt.
     * Non-view_item events are never limited by this service.
     */
    public function allow(User $shop, string $event, ?string $ip): bool
    {
        if ($event !== 'view_item') {
            return true;
        }

        $config = config('tracking.view_item_rate_limit');
        $ipKey = 'tracking:view-item:ip:'.hash('sha256', $shop->getKey().'|'.($ip ?? 'unknown'));
        $shopKey = 'tracking:view-item:shop:'.$shop->getKey();

        if (RateLimiter::tooManyAttempts($ipKey, $config['per_ip_attempts'])
            || RateLimiter::tooManyAttempts($shopKey, $config['per_shop_attempts'])) {
            return false;
        }

        $this->recordHit($ipKey, $config['per_ip_decay_seconds']);
        $this->recordHit($shopKey, $config['per_shop_decay_seconds']);

        return true;
    }

    private function recordHit(string $key, int $decaySeconds): void
    {
        // DatabaseStore initializes the timer and counter before incrementing.
        // Retry only those inserts, since a later write can fail after the hit was counted.
        // With the `failover` limiter store (the default) the store retries the database once and then
        // degrades to array itself, so this only fires when CACHE_LIMITER points straight at the database.
        retry(
            [10, 25],
            fn () => RateLimiter::hit($key, $decaySeconds),
            when: fn (\Throwable $exception): bool => $exception instanceof QueryException
                && ($exception->errorInfo[1] ?? null) === 1213
                && str_starts_with($exception->getSql(), 'insert ignore into '),
        );
    }
}
