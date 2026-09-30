<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M5 — Quote Engine additive columns on the existing `quotes` table.
 *
 * Rather than creating a separate swap_quotes table (which would duplicate the
 * quotes table), these columns extend the canonical quotes entity to carry the
 * full M5 cost breakdown that QuoteEngine produces.
 *
 * New columns:
 *   platform_fee    — the platform's spread deducted from the provider output
 *   customer_output — the net amount the customer receives after ALL deductions
 *                     (provider_fee + network_cost + platform_fee)
 *   quote_source    — 'live' | 'classic' — records which pricing path was used
 *   providers_tried — JSON array of provider identifiers that were queried
 *   best_provider_raw_output — the winning provider's gross output before platform fee
 *
 * The existing `buy_amount` column continues to hold `customer_output` for
 * backward compatibility with all existing code that reads it.
 * `customer_output` stores the same value explicitly so the QuoteEngine's
 * full breakdown is auditable without having to infer it from buy_amount.
 *
 * Design rules (07_quote_engine.md / M5 spec):
 *   - All money columns are decimal(30,8), never float.
 *   - Nullable to avoid breaking existing rows created before this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            // Platform spread charged on top of the provider output (% of to_amount)
            $table->decimal('platform_fee', 30, 8)
                ->default('0.00000000')
                ->after('network_cost')
                ->comment('Platform spread in buy-asset units');

            // Net amount the customer receives after all deductions.
            // Mirrors buy_amount — stored separately for the full audit breakdown.
            $table->decimal('customer_output', 30, 8)
                ->nullable()
                ->after('platform_fee')
                ->comment('customer_output = provider_output − provider_fee − network_cost − platform_fee');

            // Records which pricing pipeline was used ('live' = QuoteEngine,
            // 'classic' = FeeCalculator, 'unavailable' = no quote available)
            $table->string('quote_source', 20)
                ->default('classic')
                ->after('pricing_version')
                ->comment('live | classic | unavailable');

            // All provider identifiers that were queried for this quote.
            // Useful for debugging why a provider was or wasn't selected.
            $table->json('providers_tried')
                ->nullable()
                ->after('provider_quotes_snapshot')
                ->comment('Array of provider identifiers queried during QuoteEngine routing');

            // The winning provider's raw output (before platform_fee deduction).
            // Lets admins reconstruct the full breakdown even if platform_fee changes.
            $table->decimal('best_provider_raw_output', 30, 8)
                ->nullable()
                ->after('providers_tried')
                ->comment('Gross to_amount from the winning provider before platform fee');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn([
                'platform_fee',
                'customer_output',
                'quote_source',
                'providers_tried',
                'best_provider_raw_output',
            ]);
        });
    }
};
