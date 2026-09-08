<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds admin pair management columns to exchange_pairs.
 *
 * is_manual      – true when the pair was hand-created by an admin (not discovered by SyncExchangePairs)
 * admin_override – when true, the sync job will NOT overwrite is_available for this pair.
 *                  Lets admins enable a pair that the prober would mark unavailable,
 *                  or disable a pair the prober would mark available.
 * notes          – free-text admin note (reason for override, etc.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_pairs', function (Blueprint $table) {
            // Pair was created manually by an admin (not by the sync job)
            $table->boolean('is_manual')->default(false)->after('is_featured');

            // Admin-controlled override: sync job will skip is_available updates for this pair
            $table->boolean('admin_override')->default(false)->after('is_manual');

            // Optional free-text note visible only in the admin panel
            $table->text('notes')->nullable()->after('admin_override');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_pairs', function (Blueprint $table) {
            $table->dropColumn(['is_manual', 'admin_override', 'notes']);
        });
    }
};
