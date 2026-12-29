<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\TrackingEventType;
use App\Models\User;
use App\Support\Analytics\DailyTotals;
use App\Support\Analytics\ShopPeriod;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Count events from the same daily totals as the overview, zero-filled against
 * all canonical event types. Less common identifier filters still use raw rows.
 *
 * @phpstan-type EventCount array{event: string, label: string, count: int}
 */
final class GetEventCountsForPeriod
{
    use AsObject;

    /**
     * Return event counts for the shop between $start (inclusive) and $end (inclusive).
     *
     * $end should be the end of the last day (23:59:59) so the boundary day is included.
     *
     * When $platform is provided, only events that carry at least one tracking
     * identifier for that platform are counted:
     *   - google_ads → gclid is not null
     *   - meta       → fbp or fbc is not null
     *   - tiktok     → ttclid is not null
     *   - ga4        → ga_client_id is not null
     *
     * @return list<EventCount>
     */
    public function handle(User $shop, CarbonImmutable $start, CarbonImmutable $end, ?string $platform = null): array
    {
        $rawCounts = [];
        if (in_array($platform, ['google_ads', 'meta', 'tiktok'], true)) {
            $query = ShopPeriod::events($shop, $start, $end);
            match ($platform) {
                'google_ads' => $query->whereNotNull('gclid'),
                'meta' => $query->where(fn ($q) => $q->whereNotNull('fbp')->orWhereNotNull('fbc')),
                'tiktok' => $query->whereNotNull('ttclid'),
            };
            $rawCounts = $query->selectRaw('event, COUNT(*) as count')->groupBy('event')->pluck('count', 'event')->all();
        } else {
            $field = $platform === 'ga4' ? 'ga4' : 'total';
            foreach (DailyTotals::read($shop, $start, $end, true, []) as $day) {
                foreach ($day['events'] as $event => $counts) {
                    $rawCounts[$event] = ($rawCounts[$event] ?? 0) + $counts[$field];
                }
            }
        }

        $result = [];

        foreach (TrackingEventType::cases() as $type) {
            $result[] = [
                'event' => $type->value,
                'label' => $type->label(),
                'count' => (int) ($rawCounts[$type->value] ?? 0),
            ];
        }

        return $result;
    }
}
