<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M12 — Reconciliation cases table.
 *
 * A reconciliation case is a specific problem detected during swap lifecycle
 * comparison of internal DB ↔ provider ↔ blockchain. Unlike the generic
 * reconciliation_items (which cover wallet/ledger/webhook), cases are
 * swap-specific and carry richer context for support resolution.
 *
 * Design rules (M12 spec):
 *   - Idempotent: one open case per (order_id, case_type) — duplicate detection
 *     prevents creating the same case twice.
 *   - Never auto-complete a swap based on a case — only explicit resolution
 *     by a human or verified automated action closes a case.
 *   - Full audit trail: every status change is logged in reconciliation_items.
 *   - Never automatically switch providers after deposit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_cases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // The affected order
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            // The provider involved (denormalized from order for quick querying)
            $table->string('provider_identifier', 32)->nullable();

            // Provider's external transaction reference
            $table->string('provider_transaction_id')->nullable();

            // ── Case classification ───────────────────────────────────────────
            $table->enum('case_type', [
                'payout_missing',              // Provider reported finished but no payout tx found
                'payout_amount_mismatch',      // Payout amount differs from expected
                'payout_address_mismatch',     // Payout went to wrong address
                'payout_network_mismatch',     // Payout on wrong network
                'provider_status_mismatch',    // Provider and internal status disagree
                'deposit_mismatch',            // Deposit amount/address issue
                'duplicate_deposit',           // Multiple deposits to same address
                'settlement_pending_too_long', // In settlement_pending for too long
                'provider_api_error',          // Provider API consistently failing
                'provider_hold',               // AML/KYC hold requiring manual review
                'unknown_provider_state',      // Cannot determine provider status
                'refund_required',             // Customer needs a refund
            ]);

            // ── Severity ──────────────────────────────────────────────────────
            $table->enum('severity', ['low', 'medium', 'high', 'critical'])->default('medium');

            // ── State snapshot at time of case creation ───────────────────────
            $table->string('expected_state')->nullable();
            $table->string('actual_state')->nullable();
            $table->text('description');

            // ── Status lifecycle ──────────────────────────────────────────────
            // open        → case detected, awaiting action
            // investigating → being actively looked into
            // action_required → needs human decision
            // resolved    → case closed with resolution
            // auto_resolved → system resolved without human intervention
            $table->enum('status', [
                'open',
                'investigating',
                'action_required',
                'resolved',
                'auto_resolved',
            ])->default('open');

            // Who is working on this case
            $table->foreignId('assigned_to')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Resolution details (set when status = resolved/auto_resolved)
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();

            // Structured metadata (amounts, txids, provider raw response)
            $table->json('metadata')->nullable();

            $table->timestamps();

            // Idempotency: one open case per (order_id, case_type)
            // Multiple resolved cases for same type are allowed (history)
            $table->index(['order_id', 'case_type', 'status'], 'rec_cases_order_type_status');
            $table->index('status');
            $table->index('severity');
            $table->index('case_type');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_cases');
    }
};
