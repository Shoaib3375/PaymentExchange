<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 2 — Quote engine
 *
 * The quotes table stores every time-limited, auditable quote issued to
 * a customer. A quote is a snapshot of the pricing calculation at a
 * specific moment. Once accepted it links to an order (exchange_request).
 *
 * Design rules (from 07_quote_engine.md and 12_database.md):
 *   - Never store money in floating point.
 *   - All cost components are stored so the quote is fully auditable.
 *   - quote_id in the API response is the public-facing UUID field (not the PK).
 *   - The status transitions are: pending → accepted | expired | cancelled.
 *   - provider_id and provider_quote_id are null for Phase 1 (no live provider
 *     yet; the sandbox adapter fills them in Step 4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            // Publicly exposed ID — UUID so it cannot be enumerated
            $table->uuid('uuid')->unique();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            // Sell asset (the asset the customer sends)
            $table->foreignId('sell_currency_id')
                ->constrained('currencies');

            // Buy asset (the asset the customer receives)
            $table->foreignId('buy_currency_id')
                ->constrained('currencies');

            // Network on which the customer will send funds
            $table->foreignId('sell_network_id')
                ->nullable()
                ->constrained('networks')
                ->nullOnDelete();

            // Network on which the customer will receive funds
            $table->foreignId('buy_network_id')
                ->nullable()
                ->constrained('networks')
                ->nullOnDelete();

            // ── Amounts (all decimal, never float) ───────────────────────────
            $table->decimal('sell_amount', 30, 8);     // what customer sends
            $table->decimal('buy_amount', 30, 8);      // what customer receives
            $table->decimal('fee_amount', 30, 8);      // platform fee in sell asset
            $table->decimal('fee_percent', 10, 4);     // effective fee rate (informational)
            $table->decimal('rate', 30, 8);             // sell → buy exchange rate applied
            // Individual cost components stored for audit (07_quote_engine.md)
            $table->decimal('provider_fee', 30, 8)->default('0.00000000');
            $table->decimal('network_cost', 30, 8)->default('0.00000000');

            // ── Provider reference (populated in Step 4) ─────────────────────
            $table->unsignedBigInteger('provider_id')->nullable()->index();
            $table->string('provider_quote_id')->nullable();   // external provider ref

            // ── Pricing meta ─────────────────────────────────────────────────
            // Version tag so we can identify which fee/pricing rule set was used
            $table->string('pricing_version', 20)->default('v1');

            // ── Status ───────────────────────────────────────────────────────
            $table->enum('status', ['pending', 'accepted', 'expired', 'cancelled'])
                ->default('pending');

            // Timestamps
            $table->timestamp('expires_at');           // hard TTL — cannot accept after this
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            // Indexes for common lookups
            $table->index(['user_id', 'status']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotes');
    }
};
