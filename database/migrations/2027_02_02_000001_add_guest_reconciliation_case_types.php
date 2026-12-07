<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Guest-order reconciliation (Part C): additive extension of reconciliation_cases.
 *
 *  1. reconciliation_cases_case_type_check gains six lowercase guest case types.
 *  2. A partial UNIQUE index guarantees one open guest-order case per (case_type, internal_ref),
 *     so reruns of the detector are idempotent even under concurrency.
 *
 * PostgreSQL only (the check constraint and partial index are PostgreSQL features); a no-op elsewhere.
 * Idempotent: the constraint is dropped and re-added, the index uses IF NOT EXISTS.
 * Nothing is deleted or rewritten. No guest, wallet or ledger row is touched.
 *
 * down() refuses to run while any row uses one of the new case types (it would violate the restored
 * constraint). No data is changed when it refuses.
 */
return new class extends Migration
{
    private const CONSTRAINT = 'reconciliation_cases_case_type_check';

    private const INDEX = 'rec_cases_guest_open_unique';

    private const PREVIOUS = [
        'payout_missing', 'payout_amount_mismatch', 'payout_address_mismatch', 'payout_network_mismatch',
        'provider_status_mismatch', 'deposit_mismatch', 'duplicate_deposit', 'settlement_pending_too_long',
        'provider_api_error', 'provider_hold', 'unknown_provider_state', 'refund_required',
        'wallet_ledger_drift', 'hold_reserved_mismatch', 'trial_balance_break', 'duplicate_posting',
        'duplicate_provider_execution', 'duplicate_tx_hash', 'missing_journal', 'orphan_journal',
        'outbox_parity_break', 'rounding_residual', 'external_statement_break', 'agio_finding',
        'MISSING_INTERNAL', 'MISSING_EXTERNAL', 'AMOUNT_MISMATCH', 'ASSET_MISMATCH', 'STATUS_MISMATCH',
        'DUPLICATE_DETECTED', 'DELAYED_SETTLEMENT', 'UNMATCHED_DEPOSIT', 'FEE_DISCREPANCY',
    ];

    private const ADDED = [
        'guest_deposit_not_progressed',
        'guest_completed_without_payout',
        'guest_payout_unverified',
        'guest_payout_without_order',
        'guest_order_stalled',
        'guest_manual_review_stale',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function () {
            $this->replaceConstraint(array_merge(self::PREVIOUS, self::ADDED));

            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS '.self::INDEX.' ON reconciliation_cases (case_type, internal_ref) '
                ."WHERE source_a = 'guest_order' AND internal_ref IS NOT NULL "
                ."AND status IN ('open','investigating','action_required','awaiting_provider','awaiting_approval','escalated')"
            );
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $inUse = DB::table('reconciliation_cases')->whereIn('case_type', self::ADDED)->count();
        if ($inUse > 0) {
            throw new RuntimeException(
                "Cannot restore the previous reconciliation_cases_case_type_check: {$inUse} row(s) use a guest "
                .'reconciliation case type ('.implode(', ', self::ADDED).'). Resolve and re-type or archive them first; no data was changed.'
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
