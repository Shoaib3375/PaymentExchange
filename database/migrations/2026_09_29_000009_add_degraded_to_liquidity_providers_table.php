<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M15 — Add degraded flag to liquidity_providers.
 *
 * The degraded state is a half-open state between healthy and circuit_open:
 *   - degraded = true:  new quotes still route to this provider (with lower priority),
 *                       but existing transaction monitoring continues.
 *   - circuit_open = true: new quotes are blocked. Monitoring of existing
 *                          transactions continues (M15 spec).
 *
 * Degraded is triggered when consecutive_failures reaches floor(threshold/2).
 * Circuit opens when it reaches threshold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            $table->boolean('degraded')
                ->default(false)
                ->after('circuit_open_until')
                ->comment('Half-open: failures >= threshold/2. Providers still route but with lower priority.');
        });
    }

    public function down(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            $table->dropColumn('degraded');
        });
    }
};
