<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06: Create unmatched_deposits table.
 *
 * Stores deposits that cannot be matched to an order or that fail the
 * asset/network gate. Used for reorg handling, late deposits, and mismatch cases.
 *
 * Reason values:
 *   missing_amount   — payload had no amount field
 *   asset_mismatch   — deposited asset does not match the order's sell currency
 *   network_mismatch — network of the deposit does not match the order's sell network
 *   late_deposit     — order is in a terminal state (cancelled, completed, etc.)
 *   no_matching_order — no order found for the deposit address
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unmatched_deposits', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // Order that was looked up — may be null when no order was found at all
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->nullOnDelete();

            $table->string('deposit_address');
            $table->string('tx_hash')->nullable();
            $table->string('network_identifier')->nullable();

            // Decimal strings — no floats
            $table->string('received_amount', 78)->nullable();
            $table->string('declared_amount', 78)->nullable();

            // Why this deposit could not be matched
            $table->string('reason', 64);
            // e.g. 'missing_amount', 'asset_mismatch', 'network_mismatch', 'late_deposit', 'no_matching_order'

            $table->json('raw_payload')->nullable();

            $table->timestamps();

            $table->index('deposit_address');
            $table->index(['reason', 'created_at']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unmatched_deposits');
    }
};
