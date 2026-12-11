<?php

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 (withdrawal holds): adds the MANUAL_HOLD_RELEASE operation type to approval_requests.
 *
 * operation_type is a Laravel enum() (varchar + CHECK approval_requests_operation_type_check on
 * PostgreSQL). The CHECK is dropped and re-added with the extra value. Idempotent.
 *
 * down() REFUSES (Phase 2B-1, additional fix 1) while any approval_requests row uses
 * MANUAL_HOLD_RELEASE or HOLD_REPAIR (any status), any wallet hold is active, any hold-backed
 * withdrawal is pending or any hold_repair_ambiguous case exists. The check runs through
 * PhaseTwoRollbackGuard before any schema change.
 */
return new class extends Migration
{
    private const BASE = [
        'LARGE_WITHDRAWAL',
        'MANUAL_WALLET_ADJUSTMENT',
        'LEDGER_CORRECTION',
        'TREASURY_TRANSFER',
        'COLD_WALLET_MOVEMENT',
        'FEE_CHANGE',
        'RATE_OVERRIDE',
        'WITHDRAWAL_LIMIT_CHANGE',
        'PROVIDER_CONFIG_CHANGE',
    ];

    public function up(): void
    {
        $this->replaceConstraint([...self::BASE, 'MANUAL_HOLD_RELEASE']);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Phase 2B-1: shared guard. Refuses (before any change) while active holds, MANUAL_HOLD_RELEASE or
        // HOLD_REPAIR approval rows in ANY status, hold-backed pending withdrawals or repair cases exist.
        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        $used = DB::table('approval_requests')->where('operation_type', 'MANUAL_HOLD_RELEASE')->count();
        if ($used > 0) {
            throw new RuntimeException(
                "Cannot roll back MANUAL_HOLD_RELEASE operation type: {$used} approval request(s) use it. "
                .'They are part of the financial audit trail and must not be deleted or rewritten.'
            );
        }

        $this->replaceConstraint(self::BASE);
    }

    /** @param list<string> $values */
    private function replaceConstraint(array $values): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $list = implode(', ', array_map(fn (string $v) => "'".$v."'::character varying", $values));

        DB::statement('ALTER TABLE approval_requests DROP CONSTRAINT IF EXISTS approval_requests_operation_type_check');
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_operation_type_check CHECK (operation_type::text = ANY (ARRAY[{$list}]::text[]))");
    }
};
