<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 7 — Reconciliation
 *
 * Creates:
 *   - reconciliation_runs  : one row per daily reconciliation execution
 *   - reconciliation_items : individual break/match records within a run
 *
 * Break states (14_reconciliation.md):
 *   matched | timing_difference | investigation | adjustment_required | resolved
 *
 * Break types (14_reconciliation.md):
 *   missing_transaction | duplicate_transaction | amount_mismatch |
 *   wrong_asset | wrong_network | fee_mismatch | provider_timing |
 *   ledger_posting_missing | settlement_missing | wallet_drift
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Reconciliation runs ──────────────────────────────────────────────
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // What period this run covers
            $table->date('period_date');
            $table->enum('scope', [
                'wallet_balance',   // wallet.balance vs SUM(wallet_transactions)
                'ledger_invariant', // global SUM(debit) == SUM(credit) per currency
                'order_ledger',     // completed orders have matching ledger entries
                'provider_exposure',// unsettled orders vs provider account balance
                'webhook_events',   // failed/stuck webhook events
            ]);

            $table->enum('status', ['running', 'completed', 'failed'])->default('running');

            // Summary counts
            $table->unsignedInteger('total_checked')->default(0);
            $table->unsignedInteger('total_matched')->default(0);
            $table->unsignedInteger('total_breaks')->default(0);
            $table->unsignedInteger('total_warnings')->default(0);

            $table->text('notes')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['period_date', 'scope']);
            $table->index('status');
        });

        // ── Reconciliation items (individual breaks / matches) ────────────────
        Schema::create('reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reconciliation_run_id')
                ->constrained('reconciliation_runs')
                ->cascadeOnDelete();

            // What was being compared
            $table->string('reference_type');          // 'wallet', 'order', 'ledger_account', 'provider_execution'
            $table->unsignedBigInteger('reference_id');

            // Break classification
            $table->enum('break_type', [
                'missing_transaction',
                'duplicate_transaction',
                'amount_mismatch',
                'wrong_asset',
                'wrong_network',
                'fee_mismatch',
                'provider_timing',
                'ledger_posting_missing',
                'settlement_missing',
                'wallet_drift',
                'matched',             // explicit matched record for audit trail
            ]);

            $table->enum('status', [
                'matched',
                'timing_difference',
                'investigation',
                'adjustment_required',
                'resolved',
            ])->default('matched');

            // The values that differ
            $table->string('expected_value')->nullable();
            $table->string('actual_value')->nullable();
            $table->string('difference')->nullable();

            $table->text('description');
            $table->text('resolution_notes')->nullable();

            // Who resolved it
            $table->foreignId('resolved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();

            $table->index(['reconciliation_run_id', 'status']);
            $table->index(['reference_type', 'reference_id']);
            $table->index('break_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliation_runs');
    }
};
