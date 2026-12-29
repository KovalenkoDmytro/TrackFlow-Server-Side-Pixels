# TrackFlow

Server-side conversion tracking for Shopify stores. Delivers conversion events to Google Ads, Meta, TikTok, and GA4 via their respective server-side APIs, bypassing browser-level ad blockers and iOS/browser privacy restrictions.

## Architecture

Built on Laravel 13 with the Laravel Actions pattern -- no controllers, all business logic lives in `app/Actions/`.

```
app/
├── Actions/          # All business logic (Page Actions + Business Actions)
├── Data/             # Spatie Laravel Data DTOs (typed input/output)
├── Enums/            # Platform enum (google_ads, meta, tiktok, ga4)
├── Models/           # Eloquent models (no repositories)
└── Http/
    └── Requests/     # Form Requests (validation only)

database/
└── migrations/       # One file per schema change, always reversible
```

## Domain Model

| Model | Purpose |
|-------|---------|
| `Shop` | Shopify store with encrypted `access_token` and `pixel_secret` |
| `PlatformIntegration` | Per-platform credentials (encrypted) and settings per shop |
| `ConversionActionMapping` | Maps tracking event names to platform-specific action IDs |
| `TrackingEvent` | UUID-keyed incoming conversion event with all attribution signals |
| `PlatformDelivery` | Delivery attempt log per platform per event (queued/sent/failed/skipped) |

## Data Flow (planned)

```
Shopify Pixel / Webhook
        ↓
TrackingEvent (stored, deduplicated via idempotency_key)
        ↓
PlatformDelivery rows created (one per active integration)
        ↓
Queue jobs → Google Ads / Meta CAPI / TikTok Events API / GA4 MP
```

## Stack

- **Laravel 13** + PHP 8.4
- **PostgreSQL** -- primary database
- **spatie/laravel-data** -- typed DTOs
- **lorisleiva/laravel-actions** -- Actions as controllers and objects
- **kyon147/laravel-shopify** -- Shopify OAuth + webhook handling
- **Pest PHP** -- testing

## Setup

```bash
cp .env.example .env
# Configure DB_* and APP_KEY in .env
php artisan key:generate
php artisan migrate
```

## Analytics for high-volume shops

The overview, event counts, GA4 counts and delivery reports use daily totals by shop.
The Laravel scheduler runs `analytics:rollup` at five minutes past each hour. It appends
completed hours to the current day and fills missing days within the retention period.
Requests read the remaining time directly, including the current hour. Missing days
remain queryable during backfill, although long ranges can be slow until it finishes.

Run migrations before starting the new workers. On MySQL 8, allow time and disk space
for the new Google Ads index on `tracking_events`. Reload the application and queue
workers so late events and retries invalidate the affected day's totals.
`deploy.sh` runs `php artisan analytics:rollup` automatically for all shops.
For a manual backfill of a single shop's default overview, replace `123` with its user ID.

```bash
php artisan analytics:rollup --shop=123 --days=30
```

Running `php artisan analytics:rollup` without options processes all shops. Completed
days are skipped. Totals contain only counts. Raw delivery errors and distinct Google Ads
clicks are queried separately so resolutions and new click reports apply immediately.
Bulk changes that bypass Eloquent observers must invalidate affected dates with
`DailyTotals::forgetDays`, as the pruning and customer redaction paths do.

## Platforms (Phase 0 -- scaffold only)

- Google Ads Enhanced Conversions
- Meta Conversions API
- TikTok Events API
- Google Analytics 4 Measurement Protocol
