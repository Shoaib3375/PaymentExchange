<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M12 — Add 4 new swap-specific scopes to reconciliation_runs.scope enum.
 *
 * New values:
 *   payout_missing              — orders with missing/failed payout records
 *   provider_status_mismatch    — internal ↔ provider status disagreements
 *   deposit_mismatch            — underpaid/overpaid deposit records
 *   settlement_pending_too_long — orders stuck in settlement_pending/payout_pending
 *
 * The reconciliation_runs.scope column is a VARCHAR/enum — same pattern as
 * orders.status: PostgreSQL uses a CHECK constraint, MySQL uses ENUM column.
 */
return new class extends Migration
{
    private const ALL_SCOPES = [
        // Original 5 scopes (from 2026_08_31_160000)
        'wallet_balance',
        'ledger_invariant',
        'order_ledger',
        'provider_exposure',
        'webhook_events',
        // M12 swap-specific scopes
        'payout_missing',
        'provider_status_mismatch',
        'deposit_mismatch',
        'settlement_pending_too_long',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT IF EXISTS reconciliation_runs_scope_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", self::ALL_SCOPES));
            DB::statement(
                "ALTER TABLE reconciliation_runs ADD CONSTRAINT reconciliation_runs_scope_check " .
                "CHECK (scope::text = ANY(ARRAY[{$values}]::text[]))"
            );
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $values = implode("', '", self::ALL_SCOPES);
            DB::unprepared(
                "ALTER TABLE reconciliation_runs MODIFY COLUMN scope ENUM('{$values}') NOT NULL"
            );
        }
        // SQLite: no-op
    }

    public function down(): void
    {
        $original = ['wallet_balance', 'ledger_invariant', 'order_ledger', 'provider_exposure', 'webhook_events'];

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT IF EXISTS reconciliation_runs_scope_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $original));
            DB::statement(
                "ALTER TABLE reconciliation_runs ADD CONSTRAINT reconciliation_runs_scope_check " .
                "CHECK (scope::text = ANY(ARRAY[{$values}]::text[]))"
            );
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $values = implode("', '", $original);
            DB::unprepared("ALTER TABLE reconciliation_runs MODIFY COLUMN scope ENUM('{$values}') NOT NULL");
        }
    }
};
