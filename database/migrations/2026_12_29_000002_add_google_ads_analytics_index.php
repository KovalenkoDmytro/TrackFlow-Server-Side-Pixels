<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep even historical, not-yet-hashed click IDs in the unverified count.
        // Separate ALTERs let MySQL add the virtual column and index in place.
        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->boolean('has_gclid')->virtualAs("gclid IS NOT NULL AND TRIM(gclid) <> ''");
        });
        Schema::table('tracking_events', function (Blueprint $table): void {
            $table->index(['user_id', 'has_gclid', 'occurred_at', 'event', 'gclid_hash'], 'te_google_ads_analytics');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_events', fn (Blueprint $table) => $table->dropIndex('te_google_ads_analytics'));
        Schema::table('tracking_events', fn (Blueprint $table) => $table->dropColumn('has_gclid'));
    }
};
