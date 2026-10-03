<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6–M10 — Extend orders.status with three new operational states.
 *
 * New statuses:
 *   provider_hold          — provider flagged the transaction for AML/KYC review.
 *                            Swap is paused, not failed.
 *   amount_mismatch        — customer sent a different amount than expected.
 *                            Swap is paused for reconciliation.
 *   reconciliation_required — provider API unavailable or unknown status.
 *                            Swap needs manual or automated reconciliation.
 *
 * Laravel's enum() migration method creates a VARCHAR column with a CHECK
 * constraint (not a native PostgreSQL enum type). To extend it we must:
 *   1. DROP the existing CHECK constraint.
 *   2. ADD a new CHECK constraint with the full updated value list.
 *
 * On MySQL/MariaDB we MODIFY COLUMN with the updated ENUM definition.
 * On SQLite (testing) there are no CHECK constraints on enums — no-op.
 */
return new class extends Migration
{
    /** All status values after this migration (original 12 + 3 new). */
    private const ALL_STATUSES = [
        'awaiting_deposit',
        'deposit_detected',
        'deposit_confirmed',
        'risk_review',
        'provider_execution_pending',
        'provider_executed',
        'settlement_pending',
        'completed',
        'failed',
        'cancelled',
        'refund_pending',
        'refunded',
        // M6–M10 operational states
        'provider_hold',
        'amount_mismatch',
        'reconciliation_required',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->upPostgres();
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $this->upMysql();
        }
        // SQLite: no CHECK constraint on enum columns — nothing to do.
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->downPostgres();
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $this->downMysql();
        }
    }

    // ── PostgreSQL ────────────────────────────────────────────────────────────

    private function upPostgres(): void
    {
        // Drop the existing check constraint (name set by Laravel's enum() migration helper)
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');

        // Build the new constraint with all 15 values
        $values = implode(', ', array_map(
            fn (string $v) => "'{$v}'",
            self::ALL_STATUSES,
        ));

        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check " .
            "CHECK (status::text = ANY(ARRAY[{$values}]::text[]))"
        );
    }

    private function downPostgres(): void
    {
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');

        $originalValues = [
            'awaiting_deposit', 'deposit_detected', 'deposit_confirmed',
            'risk_review', 'provider_execution_pending', 'provider_executed',
            'settlement_pending', 'completed', 'failed', 'cancelled',
            'refund_pending', 'refunded',
        ];

        $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $originalValues));

        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check " .
            "CHECK (status::text = ANY(ARRAY[{$values}]::text[]))"
        );
    }

    // ── MySQL / MariaDB ───────────────────────────────────────────────────────

    private function upMysql(): void
    {
        $values = implode("', '", self::ALL_STATUSES);

        DB::unprepared(
            "ALTER TABLE orders MODIFY COLUMN status ENUM('{$values}') NOT NULL DEFAULT 'awaiting_deposit'"
        );
    }

    private function downMysql(): void
    {
        $originalValues = implode("', '", [
            'awaiting_deposit', 'deposit_detected', 'deposit_confirmed',
            'risk_review', 'provider_execution_pending', 'provider_executed',
            'settlement_pending', 'completed', 'failed', 'cancelled',
            'refund_pending', 'refunded',
        ]);

        DB::unprepared(
            "ALTER TABLE orders MODIFY COLUMN status ENUM('{$originalValues}') NOT NULL DEFAULT 'awaiting_deposit'"
        );
    }
};
