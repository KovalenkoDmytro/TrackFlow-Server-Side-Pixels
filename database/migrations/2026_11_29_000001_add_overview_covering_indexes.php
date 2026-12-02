<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Covering indexes for the home page overview (/api/overview), which timed out after 30 s.
 *
 * Its queries filter tracking_events by (user_id, occurred_at) and read event / ga_client_id,
 * then join platform_deliveries by tracking_event_id and read platform / status. The old
 * indexes held only the filter columns, so MySQL either fetched every row from the UUID
 * clustered index (random reads) or picked the (user_id, idempotency_key) index and read all
 * of the shop's events. With these indexes the counts are answered from the index alone
 * (InnoDB secondary indexes also carry the primary key, so the join needs no row reads).
 *
 * Each new index starts with the columns of the one it replaces, so the old index is dropped
 * and writes cost the same. Both are online operations on MySQL 8 (INPLACE, no table lock).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->index(['user_id', 'occurred_at', 'event', 'ga_client_id'], 'te_user_occurred_event_ga_index');
        });

        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->dropIndex('tracking_events_user_id_occurred_at_index');
        });

        Schema::table('platform_deliveries', function (Blueprint $table): void {
            $table->index(['tracking_event_id', 'platform', 'status'], 'pd_event_platform_status_index');
        });

        Schema::table('platform_deliveries', function (Blueprint $table): void {
            $table->dropIndex('platform_deliveries_tracking_event_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('platform_deliveries', function (Blueprint $table): void {
            $table->index(['tracking_event_id'], 'platform_deliveries_tracking_event_id_index');
        });

        Schema::table('platform_deliveries', function (Blueprint $table): void {
            $table->dropIndex('pd_event_platform_status_index');
        });

        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->index(['user_id', 'occurred_at'], 'tracking_events_user_id_occurred_at_index');
        });

        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->dropIndex('te_user_occurred_event_ga_index');
        });
    }
};
