<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records that a cache store failed over (see `cache.limiter`), so a database cache outage is visible.
 *
 * Volume: FailoverStore only dispatches this event when the store was not already failing on its
 * previous operation, so a sustained outage logs once per worker instead of once per cache call.
 * That bookkeeping is in-memory and does not depend on the failing cache.
 *
 * Only the store name, exception class and SQLSTATE/driver code are logged: never the SQL, bindings
 * or cache key. Logging must never break the request, so any failure here is swallowed.
 */
final class LogCacheFailover
{
    public function handle(CacheFailedOver $event): void
    {
        try {
            $context = [
                'store' => $event->storeName,
                'exception' => $event->exception::class,
            ];

            $errorInfo = $event->exception instanceof QueryException ? $event->exception->errorInfo : null;

            if (is_array($errorInfo)) {
                $context['sqlstate'] = $errorInfo[0] ?? null;
                $context['driver_code'] = $errorInfo[1] ?? null;
            }

            Log::warning('Cache store failed over', $context);
        } catch (Throwable) {
            // Never let observability take down the request.
        }
    }
}
