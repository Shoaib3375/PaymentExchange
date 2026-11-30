<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06 migration: adds intent_state, client_reference, and attempt columns
 * to provider_executions.
 *
 * Before writing this migration, the existing M05 migrations were checked:
 *   - 2026_12_03_000001 creates financial_workflows
 *   - 2026_12_03_000002 creates workflow_steps
 *   - 2026_12_03_000003 creates workflow_events
 * None of those M05 migrations touch provider_executions. The existing
 * provider_executions columns are: id, order_id, provider_id,
 * provider_execution_id, status, executed_sell_amount, executed_buy_amount,
 * settlement_txid, raw_response, executed_at, created_at, updated_at,
 * failure_reason. All three M06 columns are missing and must be added here.
 *
 * Design: m06-design.md §10.2 (migration 7 note)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_executions', function (Blueprint $table) {
            // intent_state: tracks the lifecycle state for the INV-PROV-1 guard.
            // Values: null (pre-M06), 'intent', 'unknown', 'submitted',
            //         'failed_safe', 'failed_definite', 'case_open'
            if (! Schema::hasColumn('provider_executions', 'intent_state')) {
                $table->string('intent_state', 32)
                    ->nullable()
                    ->after('status');
            }

            // client_reference: UUID generated before each createExecution call.
            // Used by ReconcileProviderExecution to look up the execution at the
            // original provider if the HTTP call result is ambiguous.
            if (! Schema::hasColumn('provider_executions', 'client_reference')) {
                $table->uuid('client_reference')
                    ->nullable()
                    ->unique()
                    ->after('intent_state');
            }

            // attempt: number of execution attempts for this order/provider pair.
            if (! Schema::hasColumn('provider_executions', 'attempt')) {
                $table->unsignedTinyInteger('attempt')
                    ->default(1)
                    ->after('client_reference');
            }
        });

        // Index for looking up unknown executions during reconciliation sweep
        Schema::table('provider_executions', function (Blueprint $table) {
            $table->index(['intent_state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('provider_executions', function (Blueprint $table) {
            $table->dropIndex(['intent_state', 'created_at']);
        });

        Schema::table('provider_executions', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('provider_executions', 'attempt')) $cols[] = 'attempt';
            if (Schema::hasColumn('provider_executions', 'client_reference')) $cols[] = 'client_reference';
            if (Schema::hasColumn('provider_executions', 'intent_state')) $cols[] = 'intent_state';

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
