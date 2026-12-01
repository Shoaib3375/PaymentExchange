<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M05: Durable workflow engine — workflow_events table.
 *
 * Append-only audit trail of lifecycle events for each workflow.
 * Shadow-only: nothing reads this table while config('fintech.workflows.enabled') is false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_events', function (Blueprint $table): void {
            // ── Primary key ───────────────────────────────────────────────────
            $table->bigIncrements('id');

            // ── Parent workflow ───────────────────────────────────────────────
            $table->uuid('workflow_id');
            $table->foreign('workflow_id')
                  ->references('id')
                  ->on('financial_workflows')
                  ->cascadeOnDelete();

            // ── Optional step reference ───────────────────────────────────────
            $table->unsignedBigInteger('step_id')->nullable();
            $table->foreign('step_id')
                  ->references('id')
                  ->on('workflow_steps')
                  ->nullOnDelete();

            // ── Event ─────────────────────────────────────────────────────────
            $table->string('event_type', 100);
            $table->json('payload')->nullable();

            // ── Timestamp (insert-only; no updated_at) ────────────────────────
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_events');
    }
};
