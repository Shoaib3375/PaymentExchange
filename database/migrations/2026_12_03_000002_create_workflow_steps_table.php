<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M05: Durable workflow engine — workflow_steps table.
 *
 * Each row tracks a single named step within a FinancialWorkflow.
 * Shadow-only: nothing reads this table while config('fintech.workflows.enabled') is false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_steps', function (Blueprint $table): void {
            // ── Primary key ───────────────────────────────────────────────────
            $table->bigIncrements('id');

            // ── Parent workflow ───────────────────────────────────────────────
            $table->uuid('workflow_id');
            $table->foreign('workflow_id')
                  ->references('id')
                  ->on('financial_workflows')
                  ->cascadeOnDelete();

            // ── Step identity ─────────────────────────────────────────────────
            $table->string('step_name', 100);

            // ── State machine ──────────────────────���──────────────────────────
            $table->enum('state', [
                'PENDING',
                'RUNNING',
                'COMPLETED',
                'FAILED',
                'SKIPPED',
                'COMPENSATING',
                'COMPENSATED',
            ])->default('PENDING');

            // ── Retry counters ────────────────────────────────────────────────
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts');

            // ── Lifecycle timestamps ──────────────────────────────────────────
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failed_reason')->nullable();

            // ── Step I/O ──────────────────────────────────────────────────────
            $table->json('output')->nullable();
            $table->json('compensation_output')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_steps');
    }
};
