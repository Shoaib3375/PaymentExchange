<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M08 — Extend reconciliation_cases with M08 columns.
 *
 * Additive only. Existing M12 cases are unaffected.
 *
 * New columns:
 *   - reconciliation_run_id  : FK to reconciliation_runs (M08 engine)
 *   - internal_ref / external_ref : opaque references for matching
 *   - expected_amount / actual_amount / difference_amount : decimal (BCMath-safe)
 *   - asset_code             : currency code
 *   - root_cause             : freeform analysis text
 *   - correcting_journal_ref : link to M09b adjustment (nullable until M09b)
 *   - responsible_operator_id / approver_id : opaque operator strings
 *   - evidence               : jsonb (NO PII)
 *   - opened_at / resolved_at / escalated_at : lifecycle timestamps
 *   - owner_id               : FK to users (SLA ownership)
 *   - sla_due_at             : computed SLA deadline
 *   - source_a / source_b    : left/right source identifiers
 *   - amount_a / amount_b    : per-side amounts (decimal)
 *
 * Also extends case_type CHECK constraint with M08 types.
 */
return new class extends Migration
{
    private const M08_CASE_TYPES = [
        // Existing M12 types
        'payout_missing',
        'payout_amount_mismatch',
        'payout_address_mismatch',
        'payout_network_mismatch',
        'provider_status_mismatch',
        'deposit_mismatch',
        'duplicate_deposit',
        'settlement_pending_too_long',
        'provider_api_error',
        'provider_hold',
        'unknown_provider_state',
        'refund_required',
        // M08 new types
        'wallet_ledger_drift',
        'hold_reserved_mismatch',
        'trial_balance_break',
        'duplicate_posting',
        'duplicate_provider_execution',
        'duplicate_tx_hash',
        'missing_journal',
        'orphan_journal',
        'outbox_parity_break',
        'rounding_residual',
        'external_statement_break',
        'agio_finding',
        // M08 task-specified types
        'MISSING_INTERNAL',
        'MISSING_EXTERNAL',
        'AMOUNT_MISMATCH',
        'ASSET_MISMATCH',
        'STATUS_MISMATCH',
        'DUPLICATE_DETECTED',
        'DELAYED_SETTLEMENT',
        'UNMATCHED_DEPOSIT',
        'FEE_DISCREPANCY',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement("
                ALTER TABLE reconciliation_cases
                    ADD COLUMN IF NOT EXISTS reconciliation_run_id   BIGINT        REFERENCES reconciliation_runs(id) ON DELETE RESTRICT,
                    ADD COLUMN IF NOT EXISTS internal_ref            VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS external_ref            VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS expected_amount         NUMERIC(20,8) DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS actual_amount           NUMERIC(20,8) DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS asset_code              VARCHAR(30)   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS difference_amount       NUMERIC(20,8) DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS root_cause              TEXT          DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS correcting_journal_ref  VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS responsible_operator_id VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS approver_id             VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS evidence                JSONB         DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS opened_at               TIMESTAMPTZ   DEFAULT NOW(),
                    ADD COLUMN IF NOT EXISTS escalated_at            TIMESTAMPTZ   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS owner_id                BIGINT        REFERENCES users(id) ON DELETE SET NULL,
                    ADD COLUMN IF NOT EXISTS sla_due_at              TIMESTAMPTZ   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS source_a                VARCHAR(64)   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS source_b                VARCHAR(64)   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS amount_a                NUMERIC(40,8) DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS amount_b                NUMERIC(40,8) DEFAULT NULL
            ");

            // Extend case_type CHECK constraint
            DB::statement('ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS reconciliation_cases_case_type_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", self::M08_CASE_TYPES));
            DB::statement(
                "ALTER TABLE reconciliation_cases ADD CONSTRAINT reconciliation_cases_case_type_check " .
                "CHECK (case_type::text = ANY(ARRAY[{$values}]::text[]))"
            );

            // Indexes for new columns
            DB::statement('CREATE INDEX IF NOT EXISTS rec_cases_run_idx ON reconciliation_cases (reconciliation_run_id)');
            DB::statement(
                "CREATE INDEX IF NOT EXISTS rec_cases_owner_sla_idx ON reconciliation_cases (owner_id, sla_due_at) " .
                "WHERE status NOT IN ('resolved', 'auto_resolved')"
            );
            DB::statement(
                "CREATE INDEX IF NOT EXISTS rec_cases_asset_idx ON reconciliation_cases (asset_code) " .
                "WHERE asset_code IS NOT NULL"
            );
        } else {
            Schema::table('reconciliation_cases', function (Blueprint $table) {
                $table->foreignId('reconciliation_run_id')->nullable()->constrained('reconciliation_runs')->after('metadata');
                $table->string('internal_ref', 191)->nullable()->after('reconciliation_run_id');
                $table->string('external_ref', 191)->nullable()->after('internal_ref');
                $table->decimal('expected_amount', 20, 8)->nullable()->after('external_ref');
                $table->decimal('actual_amount', 20, 8)->nullable()->after('expected_amount');
                $table->string('asset_code', 30)->nullable()->after('actual_amount');
                $table->decimal('difference_amount', 20, 8)->nullable()->after('asset_code');
                $table->text('root_cause')->nullable()->after('difference_amount');
                $table->string('correcting_journal_ref', 191)->nullable()->after('root_cause');
                $table->string('responsible_operator_id', 191)->nullable()->after('correcting_journal_ref');
                $table->string('approver_id', 191)->nullable()->after('responsible_operator_id');
                $table->json('evidence')->nullable()->after('approver_id');
                $table->timestamp('opened_at')->nullable()->after('evidence');
                $table->timestamp('escalated_at')->nullable()->after('opened_at');
                $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete()->after('escalated_at');
                $table->timestamp('sla_due_at')->nullable()->after('owner_id');
                $table->string('source_a', 64)->nullable()->after('sla_due_at');
                $table->string('source_b', 64)->nullable()->after('source_a');
                $table->decimal('amount_a', 40, 8)->nullable()->after('source_b');
                $table->decimal('amount_b', 40, 8)->nullable()->after('amount_a');
            });
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // Guard: refuse if any M08-type cases exist
            $m08Types = array_slice(self::M08_CASE_TYPES, 12); // M08-only types start at index 12
            $count = DB::table('reconciliation_cases')
                ->whereIn('case_type', $m08Types)
                ->count();
            if ($count > 0) {
                throw new \RuntimeException(
                    "Cannot roll back FE-M08 case_type extension: {$count} row(s) use M08-only case types. " .
                    'Remove or archive those rows first.'
                );
            }

            // Drop indexes
            DB::statement('DROP INDEX IF EXISTS rec_cases_run_idx');
            DB::statement('DROP INDEX IF EXISTS rec_cases_owner_sla_idx');
            DB::statement('DROP INDEX IF EXISTS rec_cases_asset_idx');

            // Restore previous CHECK constraint (M12 types only)
            $m12Types = array_slice(self::M08_CASE_TYPES, 0, 12);
            DB::statement('ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS reconciliation_cases_case_type_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $m12Types));
            DB::statement(
                "ALTER TABLE reconciliation_cases ADD CONSTRAINT reconciliation_cases_case_type_check " .
                "CHECK (case_type::text = ANY(ARRAY[{$values}]::text[]))"
            );

            // Drop columns
            DB::statement("
                ALTER TABLE reconciliation_cases
                    DROP COLUMN IF EXISTS reconciliation_run_id,
                    DROP COLUMN IF EXISTS internal_ref,
                    DROP COLUMN IF EXISTS external_ref,
                    DROP COLUMN IF EXISTS expected_amount,
                    DROP COLUMN IF EXISTS actual_amount,
                    DROP COLUMN IF EXISTS asset_code,
                    DROP COLUMN IF EXISTS difference_amount,
                    DROP COLUMN IF EXISTS root_cause,
                    DROP COLUMN IF EXISTS correcting_journal_ref,
                    DROP COLUMN IF EXISTS responsible_operator_id,
                    DROP COLUMN IF EXISTS approver_id,
                    DROP COLUMN IF EXISTS evidence,
                    DROP COLUMN IF EXISTS opened_at,
                    DROP COLUMN IF EXISTS escalated_at,
                    DROP COLUMN IF EXISTS owner_id,
                    DROP COLUMN IF EXISTS sla_due_at,
                    DROP COLUMN IF EXISTS source_a,
                    DROP COLUMN IF EXISTS source_b,
                    DROP COLUMN IF EXISTS amount_a,
                    DROP COLUMN IF EXISTS amount_b
            ");
        } else {
            Schema::table('reconciliation_cases', function (Blueprint $table) {
                $table->dropColumn([
                    'reconciliation_run_id', 'internal_ref', 'external_ref',
                    'expected_amount', 'actual_amount', 'asset_code', 'difference_amount',
                    'root_cause', 'correcting_journal_ref', 'responsible_operator_id', 'approver_id',
                    'evidence', 'opened_at', 'escalated_at',
                    'owner_id', 'sla_due_at', 'source_a', 'source_b', 'amount_a', 'amount_b',
                ]);
            });
        }
    }
};
