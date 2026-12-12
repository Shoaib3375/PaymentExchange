<?php

declare(strict_types=1);

namespace App\Support\Fintech;

use App\Models\ApprovalRequest;
use App\Models\WithdrawRequest;

/**
 * FE-M09b large-withdrawal maker-checker gate, shared by the single/bulk approval core and (Phase 2B-3)
 * hold repair branch A, so both apply exactly the same binding rules. Only consulted while
 * fintech.governance.enforce is true.
 *
 * Known limitation (pre-existing, recorded as a risk): the threshold is configured "in USD" but is
 * compared with the withdrawal amount in the withdrawal's own currency.
 */
final class LargeWithdrawalApproval
{
    public static function exceedsThreshold(WithdrawRequest $withdrawal): bool
    {
        return bccomp((string) $withdrawal->amount, (string) config('fintech.governance.large_withdrawal_threshold', 10000), 8) > 0;
    }

    /** The APPROVED LARGE_WITHDRAWAL request bound to this withdrawal, or null. */
    public static function findMatching(WithdrawRequest $withdrawal): ?ApprovalRequest
    {
        return ApprovalRequest::where('status', 'APPROVED')
            ->where('operation_type', 'LARGE_WITHDRAWAL')
            ->whereRaw("payload->>'withdrawal_id' = ?", [(string) $withdrawal->id])
            ->get()
            ->first(fn (ApprovalRequest $a) => self::matches($a, $withdrawal));
    }

    /**
     * An APPROVED request satisfies the gate only if it carries all three binding fields
     * (withdrawal_id, user_id, amount) and every one matches this withdrawal. Reference-only
     * payloads no longer pass. withdrawal_reference is optional metadata; if present it
     * must still match.
     */
    public static function matches(ApprovalRequest $approval, WithdrawRequest $withdrawal): bool
    {
        $payload = (array) $approval->payload;

        foreach (['withdrawal_id', 'user_id', 'amount'] as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                return false;
            }
        }

        if ((string) $payload['withdrawal_id'] !== (string) $withdrawal->id) {
            return false;
        }

        if ((string) $payload['user_id'] !== (string) $withdrawal->user_id) {
            return false;
        }

        if (! preg_match('/^\d+(\.\d+)?$/', (string) $payload['amount']) || bccomp((string) $payload['amount'], (string) $withdrawal->amount, 8) !== 0) {
            return false;
        }

        if (isset($payload['withdrawal_reference']) && (string) $payload['withdrawal_reference'] !== (string) $withdrawal->reference) {
            return false;
        }

        return true;
    }
}
