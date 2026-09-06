<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist the routing decision on the Quote.
 *
 * selected_provider_id: which provider was selected for this quote.
 * Populated by LiquidityRouter::fetchBestProviderQuote() after concurrent
 * multi-provider quote fetching and best-rate selection.
 *
 * This field is immutable once the quote is accepted — enforced by
 * QuoteService::acceptQuote(). No silent provider switching after acceptance.
 *
 * Rule (instruction §25): if an order was routed to provider X and the
 * customer has already deposited, do not blindly switch to another provider.
 * ProvisionDepositAddress uses quote.selected_provider_id exclusively.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            // Which provider was selected for this quote (best rate winner)
            $table->unsignedBigInteger('selected_provider_id')
                ->nullable()
                ->after('provider_quote_id');

            // Human-readable provider identifier snapshot (for audit, even if
            // the liquidity_providers row is later changed/removed)
            $table->string('selected_provider_identifier', 32)
                ->nullable()
                ->after('selected_provider_id');

            // The provider's raw quote response for the winning bid
            $table->json('provider_quotes_snapshot')
                ->nullable()
                ->after('selected_provider_identifier')
                ->comment('All provider quotes received during routing, keyed by provider identifier');

            $table->index('selected_provider_id');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropIndex(['selected_provider_id']);
            $table->dropColumn([
                'selected_provider_id',
                'selected_provider_identifier',
                'provider_quotes_snapshot',
            ]);
        });
    }
};
