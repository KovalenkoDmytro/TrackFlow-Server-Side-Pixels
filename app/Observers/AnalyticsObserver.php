<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PlatformDelivery;
use App\Models\PlatformIntegration;
use App\Models\TrackingEvent;
use App\Support\Analytics\DailyTotals;
use Illuminate\Support\Facades\DB;

/**
 * A late event or a delivery retry can change an already aggregated day.
 * Current-hour writes never touch the summary table. The tracking worker attaches
 * the event to its deliveries so the normal ingestion path needs no extra query.
 */
final class AnalyticsObserver
{
    public function created(TrackingEvent|PlatformDelivery|PlatformIntegration $model): void
    {
        if ($model instanceof TrackingEvent) {
            $this->forgetEvent($model);
        } elseif ($model instanceof PlatformDelivery) {
            $this->forgetEvent($model->trackingEvent);
        }
    }

    public function updated(TrackingEvent|PlatformDelivery|PlatformIntegration $model): void
    {
        if ($model instanceof PlatformDelivery && $model->wasChanged(['status', 'platform', 'tracking_event_id'])) {
            if ($model->wasChanged('tracking_event_id')) {
                $this->forgetEvent(TrackingEvent::find($model->getRawOriginal('tracking_event_id')));
                $model->unsetRelation('trackingEvent');
            }
            $this->forgetEvent($model->trackingEvent);
        }

        if ($model instanceof TrackingEvent && $model->wasChanged(['occurred_at', 'event', 'ga_client_id', 'user_id'])) {
            if ($model->wasChanged(['occurred_at', 'user_id'])) {
                $this->forget($model->getRawOriginal('user_id'), $model->getRawOriginal('occurred_at'));
            }
            $this->forgetEvent($model);
        }
    }

    public function deleted(TrackingEvent|PlatformDelivery|PlatformIntegration $model): void
    {
        if ($model instanceof PlatformIntegration) {
            // Its deliveries are removed by FK cascade, without model events.
            DB::table('analytics_daily_totals')->where('user_id', $model->user_id)->delete();
        } else {
            $this->forgetEvent($model instanceof TrackingEvent ? $model : $model->trackingEvent);
        }
    }

    private function forgetEvent(?TrackingEvent $event): void
    {
        if ($event !== null) {
            $this->forget($event->user_id, $event->getAttributes()['occurred_at']);
        }
    }

    private function forget(int $userId, string $occurredAt): void
    {
        if ($occurredAt < now()->startOfHour()->toDateTimeString()) {
            DailyTotals::forgetDays($userId, [substr($occurredAt, 0, 10)]);
        }
    }
}
