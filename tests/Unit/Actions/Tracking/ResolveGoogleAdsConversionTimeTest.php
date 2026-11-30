<?php

declare(strict_types=1);

use App\Actions\Tracking\ResolveGoogleAdsConversionTime;
use App\Data\TrackingEventData;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

function conversionTimeData(string $occurredAt, ?string $gclid = 'GCLID-ABC'): TrackingEventData
{
    return new TrackingEventData(
        shopDomain: 'shop.myshopify.com',
        event: 'view_item',
        value: 25.0,
        currency: 'CAD',
        transactionId: null,
        gclid: $gclid,
        fbp: null,
        fbc: null,
        ttclid: null,
        gaClientId: null,
        ip: '127.0.0.1',
        userAgent: 'test',
        idempotencyKey: 'k',
        occurredAt: new DateTimeImmutable($occurredAt),
    );
}

function seenGclid(User $shop, string $gclid, string $createdAtUtc): void
{
    TrackingEvent::factory()->forUser($shop)->create([
        'gclid' => $gclid,
        'gclid_hash' => hash('sha256', $gclid),
        'created_at' => Carbon::parse($createdAtUtc, 'UTC'),
    ]);
}

describe('ResolveGoogleAdsConversionTime', function (): void {
    beforeEach(function (): void {
        $this->shop = User::factory()->create();
    });

    it('raises a time from a slow browser clock to when the gclid was first received', function (): void {
        Log::spy();
        seenGclid($this->shop, 'GCLID-ABC', '2026-11-29 19:47:10');
        seenGclid($this->shop, 'GCLID-ABC', '2026-11-29 19:49:00');

        // Browser clock 2 minutes behind: the landing View Item claims 19:45:10 UTC.
        $result = ResolveGoogleAdsConversionTime::run(conversionTimeData('2026-11-29T19:45:10.400Z'), (int) $this->shop->getKey());

        expect($result->occurredAt->format('Y-m-d H:i:sP'))->toBe('2026-11-29 19:47:10+00:00')
            ->and($result->gclid)->toBe('GCLID-ABC')
            ->and($result->value)->toBe(25.0);

        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'google_ads.conversion_time_raised_to_first_seen'
            && $context['behind_seconds'] === 120
            && ! str_contains(json_encode($context), 'GCLID-ABC'));
    });

    it('compares instants across offsets', function (): void {
        seenGclid($this->shop, 'GCLID-ABC', '2026-11-29 19:47:10');

        // 13:47:00-06:00 is 19:47:00 UTC, 10 s before first receipt.
        $raised = ResolveGoogleAdsConversionTime::run(conversionTimeData('2026-11-29T13:47:00-06:00'), (int) $this->shop->getKey());
        // 13:47:30-06:00 is 19:47:30 UTC, after first receipt.
        $kept = ResolveGoogleAdsConversionTime::run(conversionTimeData('2026-11-29T13:47:30-06:00'), (int) $this->shop->getKey());

        expect($raised->occurredAt->getTimestamp())->toBe(Carbon::parse('2026-11-29 19:47:10', 'UTC')->getTimestamp())
            ->and($kept->occurredAt->format(DATE_ATOM))->toBe('2026-11-29T13:47:30-06:00');
    });

    it('leaves a time at or after the first receipt unchanged', function (): void {
        Log::spy();
        seenGclid($this->shop, 'GCLID-ABC', '2026-11-29 19:47:10');

        $data = conversionTimeData('2026-11-29T19:48:00Z');

        expect(ResolveGoogleAdsConversionTime::run($data, (int) $this->shop->getKey()))->toBe($data)
            ->and(ResolveGoogleAdsConversionTime::run($same = conversionTimeData('2026-11-29T19:47:10Z'), (int) $this->shop->getKey()))->toBe($same);

        Log::shouldNotHaveReceived('info');
    });

    it('returns the event unchanged when the gclid was never received or is missing', function (): void {
        seenGclid($this->shop, 'OTHER-GCLID', '2026-11-29 19:47:10');

        $unknown = conversionTimeData('2026-11-29T19:00:00Z');
        $none = conversionTimeData('2026-11-29T19:00:00Z', null);

        expect(ResolveGoogleAdsConversionTime::run($unknown, (int) $this->shop->getKey()))->toBe($unknown)
            ->and(ResolveGoogleAdsConversionTime::run($none, (int) $this->shop->getKey()))->toBe($none);
    });

    it('never uses another shop\'s events', function (): void {
        seenGclid(User::factory()->create(), 'GCLID-ABC', '2026-11-29 19:47:10');

        $data = conversionTimeData('2026-11-29T19:00:00Z');

        expect(ResolveGoogleAdsConversionTime::run($data, (int) $this->shop->getKey()))->toBe($data);
    });
});
