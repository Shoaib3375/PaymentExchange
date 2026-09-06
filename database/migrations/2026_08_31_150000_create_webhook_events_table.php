<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 6 — Webhook handling
 *
 * Creates:
 *   - webhook_events : persisted raw provider webhook payloads
 *
 * Rules (10_security.md / 18_agent_instructions.md):
 *   1. Verify signature before persisting.
 *   2. Verify timestamp (replay protection window).
 *   3. Verify event_id uniqueness (idempotency — unique constraint).
 *   4. Persist the raw body before any processing.
 *   5. Process idempotently — dispatched job checks status before acting.
 *   6. Return 200 acknowledgement immediately; process asynchronously.
 *   7. Reconcile later via the reconciliation job (Step 7).
 *
 * Never make a financial decision solely from an unverified webhook
 * (rule 12 of 18_agent_instructions.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // Which provider sent this event
            $table->foreignId('provider_id')
                ->constrained('liquidity_providers')
                ->cascadeOnDelete();

            // Provider's own event identifier — unique constraint enforces idempotency
            $table->string('provider_event_id')->index();
            $table->unique(['provider_id', 'provider_event_id']); // idempotency gate

            // Event metadata
            $table->string('event_type');            // e.g. 'execution.completed', 'deposit.detected'
            $table->json('payload');                 // full parsed payload
            $table->text('raw_body');                // verbatim body as received (for audit/re-process)
            $table->string('signature')->nullable(); // signature header as received

            // Linked order (resolved during processing)
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->nullOnDelete();

            // Processing lifecycle
            $table->enum('status', [
                'received',     // persisted, not yet processed
                'processing',   // job is running
                'processed',    // successfully acted upon
                'ignored',      // valid but no action needed (duplicate state, etc.)
                'failed',       // processing error — will be retried / needs manual review
            ])->default('received');

            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('event_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
