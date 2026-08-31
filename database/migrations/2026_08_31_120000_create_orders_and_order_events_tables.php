<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 3 — Order state machine
 *
 * Creates:
 *   - orders        : the canonical order entity (quote-based conversion)
 *   - order_events  : immutable append-only log of every status transition
 *
 * The full status set mirrors 05_domain_model.md:
 *   QUOTE_PENDING → AWAITING_DEPOSIT → DEPOSIT_DETECTED → DEPOSIT_CONFIRMED
 *   → RISK_REVIEW → PROVIDER_EXECUTION_PENDING → PROVIDER_EXECUTED
 *   → SETTLEMENT_PENDING → COMPLETED
 *   → FAILED | CANCELLED | REFUND_PENDING | REFUNDED
 *
 * Design rules (from 12_database.md):
 *   - UUID / ULID for public IDs.
 *   - Decimal / fixed precision for all money columns; never float.
 *   - Unique constraint on idempotency_key per order scope.
 *   - Append-only order_events — no updates/deletes allowed.
 *   - provider_execution_id has a unique constraint (idempotency from provider side).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            // Public UUID — safe to expose in URLs / API responses
            $table->uuid('uuid')->unique();

            // ── Links ────────────────────────────────────────────────────────
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // The accepted quote that produced this order
            $table->foreignId('quote_id')->constrained('quotes');

            // Sell asset
            $table->foreignId('sell_currency_id')->constrained('currencies');
            $table->foreignId('sell_network_id')->nullable()->constrained('networks')->nullOnDelete();

            // Buy asset
            $table->foreignId('buy_currency_id')->constrained('currencies');
            $table->foreignId('buy_network_id')->nullable()->constrained('networks')->nullOnDelete();

            // ── Amounts (locked from the accepted quote — immutable) ──────────
            $table->decimal('sell_amount', 30, 8);
            $table->decimal('buy_amount', 30, 8);
            $table->decimal('fee_amount', 30, 8);
            $table->decimal('rate', 30, 8);

            // ── Customer destination ─────────────────────────────────────────
            // Where to send the buy asset after settlement
            $table->string('destination_address')->nullable();
            $table->string('destination_memo')->nullable();   // tag/memo for some networks

            // ── Deposit ──────────────────────────────────────────────────────
            $table->string('deposit_address')->nullable();    // platform address to receive sell asset
            $table->string('deposit_txid')->nullable();       // blockchain tx id of incoming deposit
            $table->unsignedInteger('deposit_confirmations')->default(0);

            // ── Settlement ───────────────────────────────────────────────────
            $table->string('settlement_txid')->nullable();    // blockchain tx id of outgoing settlement

            // ── Provider ─────────────────────────────────────────────────────
            // Populated in Step 4 by provider adapter
            $table->unsignedBigInteger('provider_id')->nullable()->index();
            $table->string('provider_execution_id')->nullable()->unique(); // must be unique — idempotency

            // ── Compliance / risk ────────────────────────────────────────────
            $table->enum('risk_status', ['pending', 'cleared', 'flagged', 'rejected'])->default('pending');

            // ── Idempotency ──────────────────────────────────────────────────
            $table->string('idempotency_key')->nullable()->unique();

            // ── Status ───────────────────────────────────────────────────────
            $table->enum('status', [
                'awaiting_deposit',
                'deposit_detected',
                'deposit_confirmed',
                'risk_review',
                'provider_execution_pending',
                'provider_executed',
                'settlement_pending',
                'completed',
                'failed',
                'cancelled',
                'refund_pending',
                'refunded',
            ])->default('awaiting_deposit');

            // ── Reconciliation ───────────────────────────────────────────────
            $table->enum('reconciliation_status', ['pending', 'matched', 'investigation', 'resolved'])
                ->default('pending');

            // ── Timestamps ───────────────────────────────────────────────────
            $table->timestamp('deposit_detected_at')->nullable();
            $table->timestamp('deposit_confirmed_at')->nullable();
            $table->timestamp('provider_executed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Indexes for common lookups
            $table->index(['user_id', 'status']);
            $table->index('status');
            $table->index('reconciliation_status');
            $table->index('created_at');
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();

            // The status the order moved FROM (null for the initial creation event)
            $table->string('from_status')->nullable();
            // The status the order moved TO
            $table->string('to_status');

            // Who/what caused the transition
            $table->string('actor_type');               // 'user', 'admin', 'system', 'provider'
            $table->unsignedBigInteger('actor_id')->nullable();

            // Free-text reason / note for the transition
            $table->text('reason')->nullable();

            // Structured metadata (e.g. txid, provider response, risk score)
            $table->json('metadata')->nullable();

            // Immutable — only created_at, never updated
            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('orders');
    }
};
