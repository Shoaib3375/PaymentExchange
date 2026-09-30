<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M11 — Blockchain payout monitoring table.
 *
 * Records every on-chain payout transaction that a provider sends to the
 * customer's destination address. This is the source of truth for payout
 * verification — we do not mark an order COMPLETED until a verified payout
 * record exists here.
 *
 * Design rules (M11 spec):
 *   - One row per on-chain payout transaction (keyed by tx_hash + network).
 *   - received_amount is what was actually sent on-chain — may differ from
 *     the promised buy_amount.
 *   - payout_address is the actual on-chain destination — must match
 *     order.destination_address.
 *   - status drives the payout verification lifecycle independently of Order.
 *   - Never float for amounts — always decimal(30,8).
 *
 * Status lifecycle:
 *   pending     — txid received from provider, not yet found on-chain
 *   detected    — transaction found on-chain, 0 or partial confirmations
 *   confirming  — meets 1+ confirmations but below required threshold
 *   verified    — all checks passed (network, address, amount, confirmations)
 *   mismatch    — address or currency mismatch
 *   amount_low  — amount sent is below expected (beyond tolerance)
 *   failed      — transaction failed/reverted on-chain
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blockchain_payouts', function (Blueprint $table) {
            $table->id();

            // Link to the order this payout belongs to
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            // Link to the specific provider execution that generated this payout
            $table->foreignId('provider_execution_id')
                ->nullable()
                ->constrained('provider_executions')
                ->nullOnDelete();

            // ── Provider-reported payout info ─────────────────────────────────
            // The txid as reported by the provider (may be null until provider
            // reports it; blockchain scanner can populate independently later)
            $table->string('tx_hash')->nullable();

            // ── Asset info ────────────────────────────────────────────────────
            $table->string('currency_code');          // e.g. 'USDT', 'ETH'
            $table->string('network_identifier');     // e.g. 'TRC20', 'ERC20', 'BTC'

            // ── Addresses ─────────────────────────────────────────────────────
            $table->string('payout_address');         // Where provider sent funds
            $table->string('expected_address');       // order.destination_address (immutable snapshot)
            $table->string('expected_memo')->nullable(); // order.destination_memo if applicable

            // ── Amounts ───────────────────────────────────────────────────────
            // Actual on-chain amount (may differ from expected)
            $table->decimal('received_amount', 30, 8)->nullable();
            // Expected amount from the order's buy_amount
            $table->decimal('expected_amount', 30, 8);
            // Difference: received - expected (positive = overpaid, negative = underpaid)
            $table->decimal('amount_difference', 30, 8)->default('0.00000000');

            // ── Confirmation tracking ─────────────────────────────────────────
            $table->unsignedInteger('confirmations')->default(0);
            $table->unsignedInteger('required_confirmations')->default(1);

            // ── Verification checks (each independently tracked) ──────────────
            $table->boolean('address_verified')->default(false);
            $table->boolean('network_verified')->default(false);
            $table->boolean('currency_verified')->default(false);
            $table->boolean('amount_verified')->default(false);
            $table->boolean('confirmations_verified')->default(false);

            // ── Status ────────────────────────────────────────────────────────
            $table->enum('status', [
                'pending',      // txid known but not found on-chain yet
                'detected',     // found on-chain, 0 confirmations
                'confirming',   // 1+ confirmations but below threshold
                'verified',     // all checks passed → order can complete
                'mismatch',     // address or currency mismatch
                'amount_low',   // amount below expected beyond tolerance
                'failed',       // tx failed/reverted on-chain
            ])->default('pending');

            // Reason for mismatch/failure (audit trail)
            $table->text('verification_notes')->nullable();

            // Raw blockchain/provider data for audit
            $table->json('raw_data')->nullable();

            $table->timestamp('detected_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            // Unique per tx_hash + network (idempotency guard)
            $table->unique(['tx_hash', 'network_identifier'], 'blockchain_payouts_tx_network_unique');

            $table->index('order_id');
            $table->index('provider_execution_id');
            $table->index('payout_address');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blockchain_payouts');
    }
};
