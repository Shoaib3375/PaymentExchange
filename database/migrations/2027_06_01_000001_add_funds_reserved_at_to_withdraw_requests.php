<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
 * down() REFUSES while a hold-backed pending withdrawal or an ACTIVE withdrawal hold exists.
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

        if (Schema::hasColumn('withdraw_requests', 'funds_reserved_at')) {
            $pending = DB::table('withdraw_requests')
                ->whereNotNull('funds_reserved_at')
                ->where('status', 'pending')
                ->count();

            if ($pending > 0) {
                throw new RuntimeException(
                    "Cannot roll back withdraw_requests.funds_reserved_at: {$pending} pending withdrawal(s) are hold-backed. "
                    .'Approve or reject them first (run fintech:withdrawal-holds-rollback-check). '
                    .'Dropping the marker later only loses the historical flag on terminal withdrawals.'
                );
            }
        }

        if (Schema::hasTable('wallet_holds')) {
            $active = DB::table('wallet_holds')
                ->where('reference_type', 'withdraw_request')
                ->whereIn('state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
                ->count();

            if ($active > 0) {
                throw new RuntimeException(
                    "Cannot roll back withdraw_requests.funds_reserved_at: {$active} active withdrawal hold(s) exist. "
                    .'Drain them first (run fintech:withdrawal-holds-rollback-check).'
                );
            }
        }

        DB::statement('DROP INDEX IF EXISTS withdraw_requests_funds_reserved_pending_idx');
        DB::statement('ALTER TABLE withdraw_requests DROP COLUMN IF EXISTS funds_reserved_at');
    }
};
