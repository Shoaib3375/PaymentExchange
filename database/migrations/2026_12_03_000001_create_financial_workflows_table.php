<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M05: Durable workflow engine — financial_workflows table.
 *
 * Shadow-only: nothing reads this table while config('fintech.workflows.enabled') is false.
 * No floats. No real money operations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_workflows', function (Blueprint $table): void {
            // ── Primary key (UUID) ────────────────────────────────────────────
            $table->uuid('id')->primary();

            // ── Workflow identity ─────────────────────────────────────────────
            $table->string('type', 100);
            $table->string('reference_type', 100);
            $table->string('reference_id', 255);

            // ── State machine ─────────────────────────────────────────────────
            $table->enum('state', [
                'PENDING',
                'RUNNING',
                'COMPLETED',
                'FAILED',
                'COMPENSATED',
                'AWAITING_MANUAL_REVIEW',
            ])->default('PENDING');

            $table->string('current_step', 100)->nullable();

            // ── Step I/O context (jsonb on PostgreSQL) ────────────────────────
            $table->json('context');

            // ── Idempotency ───────────────────────────────────────────────────
            $table->string('idempotency_key', 255)->nullable();

            // ── Actor ─────────────────────────────────────────────────────────
            $table->unsignedBigInteger('actor_id');

            // ── Retry counters ────────────────────────────────────────────────
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->unsignedSmallInteger('max_retries');

            // ── Lifecycle timestamps ──────────────────────────────────────────
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failed_reason')->nullable();
            $table->timestamp('compensated_at')->nullable();
        });

        // ── Index: recovery query (RUNNING workflows that have gone stale) ────
        DB::statement(
            'CREATE INDEX fw_state_updated
             ON financial_workflows (state, updated_at)'
        );

        // ── Index: idempotency key lookup (partial — only non-null keys) ──────
        DB::statement(
            'CREATE INDEX fw_idempotency_key
             ON financial_workflows (idempotency_key)
             WHERE idempotency_key IS NOT NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_workflows');
    }
};
