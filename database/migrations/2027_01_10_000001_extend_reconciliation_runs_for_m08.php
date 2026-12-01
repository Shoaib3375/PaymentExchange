<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M08 — Extend reconciliation_runs with M08 columns.
 *
 * Additive only. Existing rows remain valid because all new columns are
 * nullable or have defaults.
 *
 * New columns:
 *   - type             : M08 run type enum (kept separate from legacy 'scope')
 *   - period_from/to   : explicit period timestamps (scope used period_date before)
 *   - source_snapshot_path : jsonb path/key to stored snapshots
 *   - records_fetched/matched/unmatched/disputed : detailed counters
 *   - initiated_by     : opaque operator ID string
 *   - is_dry_run       : shadow-mode flag
 *   - error_message    : structured error storage
 *
 * Also extends the scope CHECK constraint to include all M08 scopes.
 */
return new class extends Migration
{
    private const M08_RUN_TYPES = [
        'WALLET_BALANCE',
        'BLOCKCHAIN_DEPOSIT',
        'BLOCKCHAIN_PAYOUT',
        'PROVIDER_SETTLEMENT',
        'FEE_RECONCILIATION',
        'LEDGER_INTEGRITY',
    ];

    private const ALL_SCOPES = [
        // Original 5 scopes (from 2026_08_31_160000)
        'wallet_balance',
        'ledger_invariant',
        'order_ledger',
        'provider_exposure',
        'webhook_events',
        // M12 swap-specific scopes (from 2026_09_29_000007)
        'payout_missing',
        'provider_status_mismatch',
        'deposit_mismatch',
        'settlement_pending_too_long',
        // M08 new scopes
        'wallet_vs_ledger',
        'holds_verifier',
        'trial_balance',
        'duplicate_postings',
        'duplicate_provider_executions',
        'duplicate_tx_hashes',
        'journal_business_parity',
        'outbox_business_parity',
        'unprocessed_webhooks',
        'stuck_orders',
        'rounding_residuals',
        'external_statement',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // Add new columns (IF NOT EXISTS is PostgreSQL-safe)
            DB::statement("
                ALTER TABLE reconciliation_runs
                    ADD COLUMN IF NOT EXISTS type                   VARCHAR(64)   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS period_from            TIMESTAMPTZ   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS period_to              TIMESTAMPTZ   DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS source_snapshot_path   JSONB         DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS records_fetched        INTEGER       NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS records_matched        INTEGER       NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS records_unmatched      INTEGER       NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS records_disputed       INTEGER       NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS initiated_by           VARCHAR(191)  DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS is_dry_run             BOOLEAN       NOT NULL DEFAULT FALSE,
                    ADD COLUMN IF NOT EXISTS error_message          TEXT          DEFAULT NULL
            ");

            // Extend the scope CHECK constraint to include M08 scopes
            DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT IF EXISTS reconciliation_runs_scope_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", self::ALL_SCOPES));
            DB::statement(
                "ALTER TABLE reconciliation_runs ADD CONSTRAINT reconciliation_runs_scope_check " .
                "CHECK (scope::text = ANY(ARRAY[{$values}]::text[]))"
            );

            // Index for type+status queries
            DB::statement('CREATE INDEX IF NOT EXISTS rec_runs_type_status_idx ON reconciliation_runs (type, status)');
            DB::statement('CREATE INDEX IF NOT EXISTS rec_runs_period_idx ON reconciliation_runs (period_from, period_to)');
        } else {
            // MySQL / MariaDB fallback
            Schema::table('reconciliation_runs', function (Blueprint $table) {
                $table->string('type', 64)->nullable()->after('status');
                $table->timestamp('period_from')->nullable()->after('type');
                $table->timestamp('period_to')->nullable()->after('period_from');
                $table->json('source_snapshot_path')->nullable()->after('period_to');
                $table->unsignedInteger('records_fetched')->default(0)->after('source_snapshot_path');
                $table->unsignedInteger('records_matched')->default(0)->after('records_fetched');
                $table->unsignedInteger('records_unmatched')->default(0)->after('records_matched');
                $table->unsignedInteger('records_disputed')->default(0)->after('records_unmatched');
                $table->string('initiated_by', 191)->nullable()->after('records_disputed');
                $table->boolean('is_dry_run')->default(false)->after('initiated_by');
                $table->text('error_message')->nullable()->after('is_dry_run');
            });
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // Guard: refuse if any M08-scope rows exist
            $m08Scopes = array_slice(self::ALL_SCOPES, 9); // The M08-specific ones
            $count = DB::table('reconciliation_runs')
                ->whereIn('scope', $m08Scopes)
                ->count();
            if ($count > 0) {
                throw new \RuntimeException(
                    "Cannot roll back FE-M08 scope extension: {$count} row(s) use M08-only scopes. " .
                    'Remove or archive those rows first.'
                );
            }

            // Restore previous CHECK constraint (original 5 + M12 swap-specific 4)
            $previous = array_slice(self::ALL_SCOPES, 0, 9);
            DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT IF EXISTS reconciliation_runs_scope_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $previous));
            DB::statement(
                "ALTER TABLE reconciliation_runs ADD CONSTRAINT reconciliation_runs_scope_check " .
                "CHECK (scope::text = ANY(ARRAY[{$values}]::text[]))"
            );

            DB::statement('DROP INDEX IF EXISTS rec_runs_type_status_idx');
            DB::statement('DROP INDEX IF EXISTS rec_runs_period_idx');

            DB::statement("
                ALTER TABLE reconciliation_runs
                    DROP COLUMN IF EXISTS type,
                    DROP COLUMN IF EXISTS period_from,
                    DROP COLUMN IF EXISTS period_to,
                    DROP COLUMN IF EXISTS source_snapshot_path,
                    DROP COLUMN IF EXISTS records_fetched,
                    DROP COLUMN IF EXISTS records_matched,
                    DROP COLUMN IF EXISTS records_unmatched,
                    DROP COLUMN IF EXISTS records_disputed,
                    DROP COLUMN IF EXISTS initiated_by,
                    DROP COLUMN IF EXISTS is_dry_run,
                    DROP COLUMN IF EXISTS error_message
            ");
        } else {
            Schema::table('reconciliation_runs', function (Blueprint $table) {
                $table->dropColumn([
                    'type', 'period_from', 'period_to', 'source_snapshot_path',
                    'records_fetched', 'records_matched', 'records_unmatched', 'records_disputed',
                    'initiated_by', 'is_dry_run', 'error_message',
                ]);
            });
        }
    }
};
