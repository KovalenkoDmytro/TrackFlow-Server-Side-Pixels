<?php

declare(strict_types=1);

use App\Contracts\ShopifyOrderLookup;
use App\Data\ShopifyOrderResult;
use App\Http\Requests\TrackEventRequest;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Header values and form fields are raw bytes. A User-Agent with invalid UTF-8 made the database queue's
 * json_encode() of the job payload throw InvalidPayloadException (HTTP 500, event lost: the pixel never retries).
 */
beforeEach(function (): void {
    config(['queue.default' => 'database', 'tracking.purchase_verification.mode' => 'auto']);
    Http::fake();

    $this->app->instance(ShopifyOrderLookup::class, new class implements ShopifyOrderLookup
    {
        public function canReadOrders(User $shop): bool
        {
            return false;
        }

        public function find(User $shop, int $orderId): ShopifyOrderResult
        {
            return ShopifyOrderResult::notFound();
        }
    });

    $this->shop = User::factory()->create(['name' => 'utf8.myshopify.com', 'tracking_secret' => 'secret']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function utf8Payload(array $overrides = []): array
{
    return array_merge([
        'shop_domain' => 'utf8.myshopify.com',
        'tracking_secret' => 'secret',
        'event' => 'add_to_cart',
        'value' => 5,
        'currency' => 'CAD',
        'gclid' => 'Cj0KCQ-gclid-1',
        'fbc' => 'fb.1.1700000000000.AbCdEf',
        'idempotency_key' => 'idem-1',
    ], $overrides);
}

function runQueueWorker(): void
{
    Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);
}

it('accepts a User-Agent with invalid UTF-8 and stores a scrubbed copy', function (string $userAgent): void {
    $this->withHeader('User-Agent', $userAgent)
        ->postJson('/api/conversions', utf8Payload())
        ->assertOk();

    expect(DB::table('jobs')->count())->toBe(1);

    runQueueWorker();

    $event = TrackingEvent::query()->sole();
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(mb_check_encoding((string) $event->user_agent, 'UTF-8'))->toBeTrue()
        ->and($event->user_agent)->toStartWith('Mozilla')
        ->and($event->gclid)->toBe('Cj0KCQ-gclid-1')
        ->and($event->fbc)->toBe('fb.1.1700000000000.AbCdEf')
        ->and($event->idempotency_key)->toBe('idem-1');
})->with([
    'latin-1 byte' => "Mozilla T\xE9l",
    'cut mid-character' => fn (): string => substr('Mozilla '.str_repeat('日', 3), 0, -1),
]);

it('accepts a purchase with delayed verification and a malformed User-Agent', function (): void {
    $this->withHeader('User-Agent', "Mozilla T\xE9l")
        ->postJson('/api/conversions', utf8Payload(['event' => 'purchase', 'transaction_id' => 'checkout-token-1']))
        ->assertOk();

    expect(DB::table('jobs')->count())->toBe(1);

    $this->travel(2)->minutes();
    runQueueWorker();

    $event = TrackingEvent::query()->sole();
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(mb_check_encoding((string) $event->user_agent, 'UTF-8'))->toBeTrue()
        ->and($event->idempotency_key)->toBe('idem-1');
});

it('leaves a valid multibyte User-Agent byte-identical', function (): void {
    $userAgent = 'Mozilla/5.0 (日本語; é) Ünïcode';

    $this->withHeader('User-Agent', $userAgent)->postJson('/api/conversions', utf8Payload())->assertOk();
    runQueueWorker();

    expect(TrackingEvent::query()->sole()->user_agent)->toBe($userAgent);
});

it('keeps a missing User-Agent null', function (): void {
    $request = TrackEventRequest::create('/api/conversions', 'POST');
    $request->headers->remove('User-Agent');

    expect((new ReflectionMethod($request, 'scrubbedUserAgent'))->invoke($request))->toBeNull();
});

it('rejects invalid UTF-8 in identifier fields with 422 instead of scrubbing it', function (string $key): void {
    $body = http_build_query(utf8Payload([$key => "A\xE9B"]));
    parse_str($body, $fields);

    $response = $this->call('POST', '/api/conversions', $fields, [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_ACCEPT' => 'application/json',
    ], $body);

    $response->assertStatus(422)->assertJsonValidationErrors([$key]);
    expect($response->getContent())->not->toBeFalse()
        ->and(json_decode((string) $response->getContent(), true))->toBeArray()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(TrackingEvent::query()->count())->toBe(0);
})->with([
    'transaction_id',
    'gclid',
    'fbp',
    'fbc',
    'ttclid',
    'ga_client_id',
    'idempotency_key',
    'currency',
]);

it('rejects a form-encoded fbc of %E9 with 422 and no job', function (): void {
    $body = 'shop_domain=utf8.myshopify.com&tracking_secret=secret&event=add_to_cart&fbc=%E9';
    parse_str($body, $fields);

    $this->call('POST', '/api/conversions', $fields, [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_ACCEPT' => 'application/json',
    ], $body)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fbc']);

    expect(DB::table('jobs')->count())->toBe(0);
});
