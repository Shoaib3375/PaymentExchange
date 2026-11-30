<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06 migration: adds half_open_probe_allowed_at to liquidity_providers.
 *
 * The `degraded` boolean already exists (added by an earlier migration).
 * This migration adds the missing half-open probe window column only.
 *
 * Design: m06-design.md §4.2
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            // half_open_probe_allowed_at: set when a circuit moves to half-open;
            // the next probe attempt is allowed once this timestamp is reached.
            if (! Schema::hasColumn('liquidity_providers', 'half_open_probe_allowed_at')) {
                $table->timestamp('half_open_probe_allowed_at')
                    ->nullable()
                    ->after('circuit_open_until');
            }
        });
    }

    public function down(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            $table->dropColumn('half_open_probe_allowed_at');
        });
    }
};
