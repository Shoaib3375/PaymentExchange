<?php

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2B-1 (O4): reconciliation case type hold_repair_ambiguous.
 *
 * Opened by RepairWithdrawalHold when the financial state of an approved withdrawal with an active
 * hold is ambiguous. The case carries ids and hashes only and changes no financial state.
 *
 *  1. reconciliation_cases_case_type_check gains 'hold_repair_ambiguous' (same drop/re-add pattern
 *     as 2027_02_02_000001).
 *  2. A partial UNIQUE index guarantees ONE open case per withdrawal reference, so a repeated or
 *     concurrent repair can never open a second case.
 *
 * PostgreSQL only; a no-op elsewhere. Idempotent. Nothing is deleted or rewritten.
 *
 * down() REFUSES (PhaseTwoRollbackGuard, before any change) while a hold_repair_ambiguous row
 * exists, and under the other Phase 2 refusal conditions.
 */
return new class extends Migration
{
    private const CONSTRAINT = 'reconciliation_cases_case_type_check';

    private const INDEX = 'rec_cases_hold_repair_open_unique';

    private const PREVIOUS = [
        'payout_missing', 'payout_amount_mismatch', 'payout_address_mismatch', 'payout_network_mismatch',
        'provider_status_mismatch', 'deposit_mismatch', 'duplicate_deposit', 'settlement_pending_too_long',
        'provider_api_error', 'provider_hold', 'unknown_provider_state', 'refund_required',
        'wallet_ledger_drift', 'hold_reserved_mismatch', 'trial_balance_break', 'duplicate_posting',
        'duplicate_provider_execution', 'duplicate_tx_hash', 'missing_journal', 'orphan_journal',
        'outbox_parity_break', 'rounding_residual', 'external_statement_break', 'agio_finding',
        'MISSING_INTERNAL', 'MISSING_EXTERNAL', 'AMOUNT_MISMATCH', 'ASSET_MISMATCH', 'STATUS_MISMATCH',
        'DUPLICATE_DETECTED', 'DELAYED_SETTLEMENT', 'UNMATCHED_DEPOSIT', 'FEE_DISCREPANCY',
        'guest_deposit_not_progressed', 'guest_completed_without_payout', 'guest_payout_unverified',
        'guest_payout_without_order', 'guest_order_stalled', 'guest_manual_review_stale',
    ];

    private const ADDED = 'hold_repair_ambiguous';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function () {
            $this->replaceConstraint([...self::PREVIOUS, self::ADDED]);

            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS '.self::INDEX.' ON reconciliation_cases (case_type, internal_ref) '
                ."WHERE case_type = '".self::ADDED."' AND internal_ref IS NOT NULL "
                ."AND status IN ('open','investigating','action_required','awaiting_provider','awaiting_approval','escalated')"
            );
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        $inUse = DB::table('reconciliation_cases')->where('case_type', self::ADDED)->count();
        if ($inUse > 0) {
            throw new RuntimeException(
                "Cannot restore the previous reconciliation_cases_case_type_check: {$inUse} row(s) use ".self::ADDED.'. No data was changed.'
            );
        }

        DB::transaction(function () {
            DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
            $this->replaceConstraint(self::PREVIOUS);
        });
    }

    /** @param list<string> $types */
    private function replaceConstraint(array $types): void
    {
        $values = implode(', ', array_map(fn (string $v) => "'{$v}'", $types));

        DB::statement('ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        DB::statement(
            'ALTER TABLE reconciliation_cases ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK (case_type::text = ANY(ARRAY[{$values}]::text[]))"
        );
    }
};
