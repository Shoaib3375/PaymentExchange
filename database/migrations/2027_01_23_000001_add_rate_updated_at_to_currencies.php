<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1b D5: dedicated rate freshness timestamp on currencies.
 *
 * currencies.updated_at moves on any edit (name, limits, status), so it cannot
 * say when the rate last changed. rate_updated_at is set by the Currency model
 * only when conversion_rate or rate_to_base changes.
 *
 * Additive and nullable. Backfill uses only real evidence: the latest
 * exchange_rate_history.recorded_at per currency. Currencies without history stay
 * NULL, which AssetUsdRateResolver treats as stale. updated_at is never copied.
 * Only fills NULL values, so re-running is a no-op.
 *
 * down() drops only this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('currencies', 'rate_updated_at')) {
            Schema::table('currencies', function (Blueprint $table) {
                $table->timestamp('rate_updated_at')->nullable();
            });
        }

        if (Schema::hasTable('exchange_rate_history')) {
            DB::table('currencies')
                ->whereNull('rate_updated_at')
                ->whereExists(function ($q) {
                    $q->select(DB::raw(1))->from('exchange_rate_history')
                        ->whereColumn('exchange_rate_history.currency_id', 'currencies.id');
                })
                ->update([
                    'rate_updated_at' => DB::raw(
                        '(select max(h.recorded_at) from exchange_rate_history h where h.currency_id = currencies.id)'
                    ),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('currencies', 'rate_updated_at')) {
            Schema::table('currencies', function (Blueprint $table) {
                $table->dropColumn('rate_updated_at');
            });
        }
    }
};
