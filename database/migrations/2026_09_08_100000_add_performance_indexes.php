<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance indexes identified by N+1 / slow-query audit.
 *
 * currencies.status
 *   - Used by Currency::scopeActive() → where('status', 'active')
 *   - Every public API call to /currencies, /exchange-pairs, and the pair
 *     sync job hits this scope. Without an index the DB does a full scan
 *     of all 1700+ currency rows on every request.
 *
 * exchange_pairs.buy_currency_id
 *   - The UNIQUE constraint on (sell_currency_id, buy_currency_id) creates
 *     an index on the left column (sell_currency_id) but NOT on buy_currency_id
 *     alone. This column is used by:
 *       - whereHas('buyCurrency', ...) in pair search filters (correlated subquery)
 *       - ON DELETE CASCADE resolution when a buy-side currency is deleted
 *       - ExchangePair::where('buy_currency_id', ...) in the sync job
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            // scopeActive() filter — most frequently called scope in the app
            $table->index('status', 'currencies_status_idx');
        });

        Schema::table('exchange_pairs', function (Blueprint $table) {
            // Standalone index for buy-side currency lookups and cascade deletes
            $table->index('buy_currency_id', 'exchange_pairs_buy_currency_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropIndex('currencies_status_idx');
        });

        Schema::table('exchange_pairs', function (Blueprint $table) {
            $table->dropIndex('exchange_pairs_buy_currency_id_idx');
        });
    }
};
