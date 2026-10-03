<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M13 — Recovery actions table.
 *
 * Records every discrete remediation action taken against a swap order
 * or reconciliation case. Unlike the reconciliation_cases table (which
 * tracks the problem), recovery_actions track each step taken to resolve it.
 *
 * Examples:
 *   "Admin dispatched VerifyPayout retry at 14:32"
 *   "Admin issued refund request to Changelly at 14:45"
 *   "System auto-resumed from provider_hold at 15:01"
 *
 * This provides a complete audit trail of WHAT WAS DONE, not just the
 * final resolution string on the case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_actions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // The affected order
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            // Optionally linked to a specific reconciliation case
            $table->foreignId('reconciliation_case_id')
                ->nullable()
                ->constrained('reconciliation_cases')
                ->nullOnDelete();

            // ── Action type ───────────────────────────────────────────────────
            $table->enum('action_type', [
                'retry_provider_status',      // re-poll provider for current status
                'retry_payout_verification',  // re-dispatch VerifyPayout job
                'retry_provider_request',     // re-create provider transaction
                'request_provider_refund',    // ask provider to refund the deposit
                'verify_refund',              // verify refund transaction on-chain
                'verify_payout',              // manually mark payout as verified
                'resume_from_hold',           // resume order from provider_hold
                'resume_from_reconciliation', // resume from reconciliation_required
                'mark_manual_review',         // flag for human review
                'contact_provider',           // log that provider support was contacted
                'mark_refunded',              // confirm customer refund is complete
                'force_complete',             // admin override — requires double confirmation
            ]);

            // ── Status lifecycle ──────────────────────────────────────────────
            // pending     → action queued, not yet executed
            // in_progress → action dispatched/executing
            // completed   → action finished successfully
            // failed      → action failed (see metadata for reason)
            // cancelled   → action was cancelled before execution
            $table->enum('status', [
                'pending',
                'in_progress',
                'completed',
                'failed',
                'cancelled',
            ])->default('pending');

            // Who requested this action (null = system-initiated)
            $table->foreignId('requested_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Mandatory reason for all admin-initiated actions
            $table->text('reason');

            // Provider involved (denormalized for quick querying)
            $table->string('provider_identifier', 32)->nullable();

            // Structured metadata: amounts, txids, provider responses, job IDs
            $table->json('metadata')->nullable();

            // Result / outcome when completed or failed
            $table->text('result')->nullable();

            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('reconciliation_case_id');
            $table->index('status');
            $table->index('action_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_actions');
    }
};
