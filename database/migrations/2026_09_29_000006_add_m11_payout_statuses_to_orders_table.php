<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M11 — Extend orders.status with two payout-lifecycle states.
 *
 * New statuses:
 *   payout_pending  — provider says finished; payout txid obtained;
 *                     VerifyPayout job is actively checking the on-chain tx.
 *   payout_verified — all 5 verification checks passed (address, network,
 *                     currency, amount, confirmations). Order will move to
 *                     COMPLETED immediately after this status is set.
 *
 * Both are transient — they should not stay in these states for long.
 * The full status flow:
 *
 *   settlement_pending → payout_pending → payout_verified → completed
 *                      ↘ reconciliation_required (if payout fails/missing)
 *
 * Implementation note:
 *   The orders.status column is VARCHAR with a CHECK constraint on PostgreSQL
 *   (not a native pg_type enum). See 2026_09_29_000002 for the pattern.
 */
return new class extends Migration
{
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
        // M6–M10
        'provider_hold',
        'amount_mismatch',
        'reconciliation_required',
        // M11
        'payout_pending',
        'payout_verified',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');

            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", self::ALL_STATUSES));

            DB::statement(
                "ALTER TABLE orders ADD CONSTRAINT orders_status_check " .
                "CHECK (status::text = ANY(ARRAY[{$values}]::text[]))"
            );
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $values = implode("', '", self::ALL_STATUSES);
            DB::unprepared(
                "ALTER TABLE orders MODIFY COLUMN status ENUM('{$values}') NOT NULL DEFAULT 'awaiting_deposit'"
            );
        }
        // SQLite: no-op — string column has no constraint
    }

    public function down(): void
    {
        $without = array_filter(
            self::ALL_STATUSES,
            fn (string $s) => ! in_array($s, ['payout_pending', 'payout_verified'], true),
        );

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
            $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $without));
            DB::statement(
                "ALTER TABLE orders ADD CONSTRAINT orders_status_check " .
                "CHECK (status::text = ANY(ARRAY[{$values}]::text[]))"
            );
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $values = implode("', '", $without);
            DB::unprepared(
                "ALTER TABLE orders MODIFY COLUMN status ENUM('{$values}') NOT NULL DEFAULT 'awaiting_deposit'"
            );
        }
    }
};
