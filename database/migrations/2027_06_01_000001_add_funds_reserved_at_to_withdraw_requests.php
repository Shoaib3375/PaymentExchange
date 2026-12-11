<?php

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 (withdrawal holds): additive nullable marker on withdraw_requests.
 *
 * funds_reserved_at IS NULL     = old workflow (debit at approval, no hold). Every existing row.
 * funds_reserved_at IS NOT NULL = a wallet_holds row was created in the same transaction as the
 *                                 withdrawal, and approval must settle it.
 *
 * Nothing writes the column unless fintech.wallet.withdrawal_holds.enabled is true (default false).
 * Idempotent (IF NOT EXISTS). PostgreSQL only; other drivers are a no-op.
 *
 * down() REFUSES (via PhaseTwoRollbackGuard, before any change) while a hold-backed pending
 * withdrawal, an ACTIVE wallet hold, a MANUAL_HOLD_RELEASE/HOLD_REPAIR approval row or a
 * hold_repair_ambiguous reconciliation case exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE withdraw_requests ADD COLUMN IF NOT EXISTS funds_reserved_at timestamptz NULL');
        DB::statement("CREATE INDEX IF NOT EXISTS withdraw_requests_funds_reserved_pending_idx ON withdraw_requests (funds_reserved_at) WHERE funds_reserved_at IS NOT NULL AND status = 'pending'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Phase 2B-1: shared guard first (hold-backed pending withdrawals, active holds in the CURRENT
        // storage, dependent operation records). Refuses before any change; see PhaseTwoRollbackGuard.
        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        DB::statement('DROP INDEX IF EXISTS withdraw_requests_funds_reserved_pending_idx');
        DB::statement('ALTER TABLE withdraw_requests DROP COLUMN IF EXISTS funds_reserved_at');
    }
};
