<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->enum('operation_type', [
                'LARGE_WITHDRAWAL',
                'MANUAL_WALLET_ADJUSTMENT',
                'LEDGER_CORRECTION',
                'TREASURY_TRANSFER',
                'COLD_WALLET_MOVEMENT',
                'FEE_CHANGE',
                'RATE_OVERRIDE',
                'WITHDRAWAL_LIMIT_CHANGE',
                'PROVIDER_CONFIG_CHANGE',
            ]);

            $table->enum('status', [
                'PENDING',
                'APPROVED',
                'REJECTED',
                'EXPIRED',
                'CANCELLED',
                'ESCALATED',
            ])->default('PENDING');

            $table->unsignedBigInteger('maker_id');
            $table->unsignedBigInteger('checker_id')->nullable();

            $table->json('payload');
            $table->json('metadata')->nullable();

            $table->boolean('requires_step_up')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();

            $table->unsignedBigInteger('escalated_to_id')->nullable();

            $table->boolean('emergency_override')->default(false);
            $table->text('override_reason')->nullable();

            $table->timestamps();

            $table->foreign('maker_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('checker_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('escalated_to_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['status', 'operation_type']);
            $table->index('maker_id');
            $table->index('expires_at');
        });

        // DB-level constraint: maker and checker must differ (NULL checker is allowed)
        DB::statement(
            'ALTER TABLE approval_requests ADD CONSTRAINT chk_maker_checker_differ CHECK (maker_id != checker_id OR checker_id IS NULL)'
        );

        // Partial unique index: a maker may only have one PENDING request per operation type
        // Laravel schema builder does not support partial indexes, so we use raw SQL.
        DB::statement(
            "CREATE UNIQUE INDEX idx_approval_pending_maker_type ON approval_requests (operation_type, maker_id) WHERE status = 'PENDING'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');
    }
};
