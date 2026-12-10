<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 (withdrawal holds): adds the MANUAL_HOLD_RELEASE operation type to approval_requests.
 *
 * operation_type is a Laravel enum() (varchar + CHECK approval_requests_operation_type_check on
 * PostgreSQL). The CHECK is dropped and re-added with the extra value. Idempotent.
 *
 * down() REFUSES while any approval_requests row uses MANUAL_HOLD_RELEASE.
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
