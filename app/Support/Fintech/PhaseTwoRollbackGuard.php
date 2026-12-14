<?php

declare(strict_types=1);

namespace App\Support\Fintech;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Shared rollback guard for EVERY Phase 2 / 2B-1 migration down() (Phase 2B-1, additional fix 1).
 *
 * Each down() calls assertSafe() as its FIRST statement. The guard evaluates ALL refusal
 * conditions that apply to the Phase 2 migration family, not only the ones of the migration being
 * rolled back. For the COMMON conditions, whichever Phase 2 migration a multi-step rollback reaches
 * first therefore refuses before any schema change (the partial-rollback finding of the Phase 2
 * acceptance package). The migration-specific conditions (STORAGE_HISTORY, WALLET_HOLDS_ROWS) are
 * evaluated only for their own migration, so newer SAFE migrations can still roll back first; the
 * preflight command reports that as PARTIAL ROLLBACK RISK (owner decision OD-12).
 *
 * Read-only: only SELECT statements. Conditions on tables or columns that no longer exist are
 * skipped (a state that is already rolled back is not an error).
 *
 * fintech:migration-rollback-preflight uses evaluate() with the same registry.
 */
final class PhaseTwoRollbackGuard
{
    public const ACTIVE_HOLDS = 'active_holds';

    public const OPERATION_RECORDS = 'operation_records';

    public const HOLD_BACKED_PENDING = 'hold_backed_pending_withdrawals';

    public const REPAIR_CASES = 'hold_repair_cases';

    public const STORAGE_HISTORY = 'storage_not_exact_copies';

    public const WALLET_HOLDS_ROWS = 'wallet_holds_rows';

    /** Operation types whose approval rows are financial audit trail (kept in any status). */
    public const OPERATION_TYPES = ['MANUAL_HOLD_RELEASE', 'HOLD_REPAIR'];

    public const ACTIVE_STATES = ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED', 'DISPUTED'];

    private const COMMON = [self::ACTIVE_HOLDS, self::OPERATION_RECORDS, self::HOLD_BACKED_PENDING, self::REPAIR_CASES];

    /**
     * Every Phase 2 / 2B-1 migration with its own extra conditions (the COMMON ones always apply).
     *
     * @return array<string, list<string>>
     */
    public static function registry(): array
    {
        return [
            '2026_12_01_000001_create_wallet_holds_table' => [...self::COMMON, self::WALLET_HOLDS_ROWS],
            '2026_12_01_000002_fix_wallet_holds_unique_constraint' => self::COMMON,
            '2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests' => self::COMMON,
            '2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release' => self::COMMON,
            '2027_06_02_000001_extend_balance_holds_for_wallet_holds' => [...self::COMMON, self::STORAGE_HISTORY],
            '2027_06_02_000002_extend_approval_requests_operation_type_hold_repair' => self::COMMON,
            '2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair' => self::COMMON,
        ];
    }

    public static function isRegistered(string $migration): bool
    {
        return array_key_exists($migration, self::registry());
    }

    /** @throws RuntimeException listing every violated condition; nothing has been changed */
    public static function assertSafe(string $migration): void
    {
        $violations = self::evaluate($migration);
        if ($violations !== []) {
            throw new RuntimeException(
                "Refusing to roll back {$migration}: ".implode(' ', $violations)
                .' Nothing was changed. Run fintech:migration-rollback-preflight and drain the listed items first.'
            );
        }
    }

    /**
     * Violations for one migration (empty = SAFE). Unregistered names evaluate the COMMON set.
     *
     * @return list<string> human readable, ids/counts only
     */
    public static function evaluate(string $migration): array
    {
        $conditions = self::registry()[$migration] ?? self::COMMON;
        $out = [];

        foreach ($conditions as $condition) {
            $message = match ($condition) {
                self::ACTIVE_HOLDS => self::activeHolds(),
                self::OPERATION_RECORDS => self::operationRecords(),
                self::HOLD_BACKED_PENDING => self::holdBackedPending(),
                self::REPAIR_CASES => self::repairCases(),
                self::STORAGE_HISTORY => self::storageHistory(),
                self::WALLET_HOLDS_ROWS => self::walletHoldsRows(),
                default => null,
            };
            if ($message !== null) {
                $out[] = $message;
            }
        }

        return $out;
    }

    private static function hasWalletKind(): bool
    {
        return Schema::hasTable('balance_holds') && Schema::hasColumn('balance_holds', 'hold_kind');
    }

    private static function activeHolds(): ?string
    {
        $in = "'".implode("','", self::ACTIVE_STATES)."'";
        $count = 0;

        if (self::hasWalletKind()) {
            $count = (int) DB::table('balance_holds')->where('hold_kind', 'wallet')->whereRaw("state IN ({$in})")->count();
        } elseif (Schema::hasTable('wallet_holds')) {
            // The storage migration is not applied (or already rolled back): wallet_holds is the live store.
            $count = (int) DB::table('wallet_holds')->whereRaw("state IN ({$in})")->count();
        }

        return $count > 0 ? "{$count} active wallet hold(s) exist (PENDING/RESERVED/PARTIALLY_SETTLED/DISPUTED); release or settle them." : null;
    }

    private static function operationRecords(): ?string
    {
        if (! Schema::hasTable('approval_requests')) {
            return null;
        }
        $count = (int) DB::table('approval_requests')->whereIn('operation_type', self::OPERATION_TYPES)->count();

        return $count > 0
            ? "{$count} approval_requests row(s) use MANUAL_HOLD_RELEASE or HOLD_REPAIR (any status); they are audit trail and are never deleted."
            : null;
    }

    private static function holdBackedPending(): ?string
    {
        if (! Schema::hasTable('withdraw_requests') || ! Schema::hasColumn('withdraw_requests', 'funds_reserved_at')) {
            return null;
        }
        $count = (int) DB::table('withdraw_requests')->whereNotNull('funds_reserved_at')->where('status', 'pending')->count();

        return $count > 0 ? "{$count} pending withdrawal(s) are hold-backed (funds_reserved_at set); approve or reject them first." : null;
    }

    private static function repairCases(): ?string
    {
        if (! Schema::hasTable('reconciliation_cases')) {
            return null;
        }
        $count = (int) DB::table('reconciliation_cases')->where('case_type', 'hold_repair_ambiguous')->count();

        return $count > 0 ? "{$count} reconciliation case(s) of type hold_repair_ambiguous exist; they are review evidence and are never deleted." : null;
    }

    private static function storageHistory(): ?string
    {
        if (! self::hasWalletKind()) {
            return null;
        }
        if (! Schema::hasTable('wallet_holds')) {
            $count = (int) DB::table('balance_holds')->where('hold_kind', 'wallet')->count();
        } else {
            $count = (int) DB::scalar("SELECT COUNT(*) FROM balance_holds b
                WHERE b.hold_kind = 'wallet' AND NOT EXISTS (
                    SELECT 1 FROM wallet_holds w WHERE w.id = b.source_wallet_hold_id
                      AND w.wallet_id = b.wallet_id AND w.user_id = b.user_id AND w.asset_id = b.asset_id
                      AND w.amount = b.amount AND w.settled_amount = b.settled_amount AND w.purpose = b.purpose
                      AND w.reference_type = b.reference_type AND w.reference_id = b.reference_key AND w.state = b.state)");
        }

        return $count > 0
            ? "{$count} wallet-kind balance_holds row(s) are not exact copies of wallet_holds rows; dropping the extension would destroy that history."
            : null;
    }

    private static function walletHoldsRows(): ?string
    {
        if (! Schema::hasTable('wallet_holds')) {
            return null;
        }
        $count = (int) DB::table('wallet_holds')->count();

        return $count > 0 ? "wallet_holds still has {$count} row(s) (deprecated history); archive them before dropping the table." : null;
    }
}
