<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Analytics\DailyTotals;
use App\Support\Analytics\ShopPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RollupAnalytics extends Command
{
    protected $signature = 'analytics:rollup {--shop= : Only this shop id} {--days= : Limit the number of calendar days, including today}';

    protected $description = 'Aggregate completed hours of tracking data, newest days first';

    public function handle(): int
    {
        $retention = (int) config('tracking.retention_days', 90);
        $days = (int) ($this->option('days') ?? $retention);
        if ($days < 1 || $days > $retention) {
            $this->error("Days must be between 1 and {$retention}.");

            return self::FAILURE;
        }

        $now = CarbonImmutable::now();
        $start = $now->startOfDay()->subDays($days - 1);
        $end = $now->startOfHour()->subSecond();
        $shops = User::query()->select('id');
        if ($this->option('shop') !== null) {
            $shops->whereKey((int) $this->option('shop'));
        } else {
            DB::table('analytics_daily_totals')->where('day', '<', $now->subDays($retention)->toDateString())->delete();
        }

        $updated = 0;
        foreach ($shops->lazyById() as $shop) {
            $events = ShopPeriod::events($shop, $start, $end);
            $first = (clone $events)->orderBy('occurred_at')->value('occurred_at');
            if ($first === null) {
                continue;
            }
            $last = $events->orderByDesc('occurred_at')->value('occurred_at');
            if ($last === null) {
                continue;
            }

            $firstDay = $first->toImmutable()->startOfDay();
            $covered = DB::table('analytics_daily_totals')->where('user_id', $shop->getKey())->pluck('through', 'day');
            for ($day = $last->toImmutable()->startOfDay(); $day->gte($firstDay); $day = $day->subDay()) {
                $through = $day->endOfDay()->min($end);
                if (($covered[$day->toDateString()] ?? '') >= $through->toDateTimeString()) {
                    continue;
                }

                DailyTotals::refresh($shop, $through);
                $updated++;
            }
        }
        $this->info("Processed {$updated} shop days through {$end->toDateTimeString()}.");

        return self::SUCCESS;
    }
}
