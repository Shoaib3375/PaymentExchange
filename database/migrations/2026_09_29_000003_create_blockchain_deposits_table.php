<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M9 — Blockchain deposit monitoring table.
 *
 * Records every on-chain transaction detected at a provider deposit address.
 * This table is the source of truth for deposit monitoring, separate from
 * the `orders` table columns (which are convenience denormalizations).
 *
 * Design rules (M9 spec):
 *   - One row per detected blockchain transaction (keyed by tx_hash + network).
 *   - amount is the ACTUAL on-chain amount — may differ from orders.sell_amount.
 *   - status drives the deposit lifecycle independently of the Order lifecycle.
 *   - Multiple deposits to the same address are recorded separately.
 *   - Never float for amounts — always decimal(30,8).
 *
 * Status lifecycle:
 *   detected → confirming → confirmed
 *                         → mismatch       (amount differs from expected)
 *                         → overpaid       (amount exceeds expected by > tolerance)
 *                         → underpaid      (amount below expected by > tolerance)
 *   confirmed can transition to mismatch retrospectively if the provider
 *   later reports a different amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blockchain_deposits', function (Blueprint $table) {
            $table->id();

            // The order this deposit belongs to
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            // Blockchain transaction hash (hex) — unique per network
            $table->string('tx_hash');

            // Which network/currency was deposited
            $table->string('network_identifier');   // e.g. 'BTC', 'TRC20', 'ERC20'
            $table->string('currency_code');         // e.g. 'BTC', 'USDT'

            // The address that received the funds (provider's deposit address)
            $table->string('deposit_address');

            // ── Amounts ──────────────────────────────────────────────────────
            // Actual on-chain amount received (may differ from expected)
            $table->decimal('received_amount', 30, 8);

            // Expected amount from the order (denormalized for quick comparison)
            $table->decimal('expected_amount', 30, 8);

            // Difference: received - expected (positive = overpaid, negative = underpaid)
            $table->decimal('amount_difference', 30, 8)->default('0.00000000');

            // ── Confirmation tracking ─────────────────────────────────────────
            $table->unsignedInteger('confirmations')->default(0);
            $table->unsignedInteger('required_confirmations')->default(1);

            // ── Status ────────────────────────────────────────────────────────
            // detected   — transaction seen in mempool or 0-conf
            // confirming — transaction has >= 1 confirmation but below threshold
            // confirmed  — threshold met, amount within tolerance
            // mismatch   — amount differs from expected beyond tolerance
            // overpaid   — received_amount > expected_amount beyond tolerance
            // underpaid  — received_amount < expected_amount beyond tolerance
            $table->enum('status', [
                'detected',
                'confirming',
                'confirmed',
                'mismatch',
                'overpaid',
                'underpaid',
            ])->default('detected');

            // Raw blockchain / provider data for audit
            $table->json('raw_data')->nullable();

            // When was this detected
            $table->timestamp('detected_at')->useCurrent();
            $table->timestamp('confirmed_at')->nullable();

            $table->timestamps();

            // Unique per tx_hash + network (same tx can't be a deposit twice
            // on the same network, but different networks can share a hash)
            $table->unique(['tx_hash', 'network_identifier'], 'blockchain_deposits_tx_network_unique');

            // Lookups by order and by address
            $table->index('order_id');
            $table->index('deposit_address');
            $table->index(['status', 'confirmations']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blockchain_deposits');
    }
};
