<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exchange pairs discovery table.
 *
 * Populated by the SyncExchangePairs job which probes each currency combo
 * against active liquidity providers. Pairs confirmed as tradeable are stored
 * here and exposed via the public API for the landing page and pair browser.
 *
 * Design:
 *   - (sell_currency_id, buy_currency_id) is unique — one row per direction
 *   - providers_supporting: JSON array of provider identifiers e.g. ["changenow","simpleswap"]
 *   - popularity_score: computed from quote/order frequency — used to rank landing page pairs
 *   - is_featured: admin-pinned pairs always shown on landing page
 *   - last_checked_at: when the pair was last probed
 *   - last_available_at: when it was last confirmed available (null = never worked)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_pairs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('sell_currency_id')
                ->constrained('currencies')
                ->cascadeOnDelete();

            $table->foreignId('buy_currency_id')
                ->constrained('currencies')
                ->cascadeOnDelete();

            // Which providers confirmed this pair is tradeable
            $table->json('providers_supporting')->default('[]');

            // Estimated output for 100 units of sell asset (for rate display)
            $table->decimal('estimated_rate', 30, 8)->nullable();

            // Whether this pair is currently available for exchange
            $table->boolean('is_available')->default(false);

            // Admin can pin pairs to the featured / landing page section
            $table->boolean('is_featured')->default(false);

            // Usage-based popularity (incremented on quote request)
            $table->unsignedInteger('popularity_score')->default(0);

            // Probe timestamps
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_available_at')->nullable();

            $table->timestamps();

            // Unique pair — one row per direction
            $table->unique(['sell_currency_id', 'buy_currency_id']);

            // Fast lookups
            $table->index('is_available');
            $table->index('is_featured');
            $table->index(['is_available', 'popularity_score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_pairs');
    }
};
