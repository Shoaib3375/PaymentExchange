<?php

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2B-1 (O4): adds the HOLD_REPAIR operation type to approval_requests.
 *
 * Same pattern as 2027_06_01_000002 (MANUAL_HOLD_RELEASE): the CHECK
 * approval_requests_operation_type_check is dropped and re-added with the extra value. Additive and
 * idempotent. Nothing is deleted or rewritten.
 *
 * down() REFUSES (PhaseTwoRollbackGuard, before any change) while any approval_requests row uses
 * MANUAL_HOLD_RELEASE or HOLD_REPAIR in any status, any wallet hold is active, any hold-backed
 * withdrawal is pending or any hold_repair_ambiguous case exists.
 */
return new class extends Migration
{
    private const PREVIOUS = [
        'LARGE_WITHDRAWAL',
        'MANUAL_WALLET_ADJUSTMENT',
        'LEDGER_CORRECTION',
        'TREASURY_TRANSFER',
        'COLD_WALLET_MOVEMENT',
        'FEE_CHANGE',
        'RATE_OVERRIDE',
        'WITHDRAWAL_LIMIT_CHANGE',
        'PROVIDER_CONFIG_CHANGE',
        'MANUAL_HOLD_RELEASE',
    ];

    public function up(): void
    {
        $this->replaceConstraint([...self::PREVIOUS, 'HOLD_REPAIR']);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        $used = DB::table('approval_requests')->where('operation_type', 'HOLD_REPAIR')->count();
        if ($used > 0) {
            throw new RuntimeException(
                "Cannot roll back HOLD_REPAIR operation type: {$used} approval request(s) use it. They are financial audit trail."
            );
        }

        $this->replaceConstraint(self::PREVIOUS);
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
