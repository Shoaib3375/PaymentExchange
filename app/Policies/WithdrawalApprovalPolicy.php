<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

/**
 * Centralized wallet-ownership authorization for withdrawal approval.
 *
 * Ownership is verified from independent sources rather than by re-comparing the value
 * that was used to look the wallet up:
 *   1. the withdrawal's own user_id / currency_id,
 *   2. the wallet row that was actually locked for update (its user_id / currency_id),
 *   3. the governance approval payload user_id (only when governance enforcement matched one),
 *   4. wallet_transactions history already recorded against this withdrawal, if any.
 *
 * Invoke as Gate::forUser($admin)->inspect('bindWallet', [$withdrawal, $lockedWallet, $approvalUserId]).
 */
class WithdrawalApprovalPolicy
{
    // $actor is nullable so the ownership checks run whether or not the request carries a resolved
    // user (the old inline check did not depend on the actor; route middleware enforces auth).
    public function bindWallet(?User $actor, ?WithdrawRequest $withdrawal, ?Wallet $wallet, mixed $approvalPayloadUserId = null): Response
    {
        if ($withdrawal === null || $wallet === null || ! $wallet->exists || ! $withdrawal->exists) {
            return Response::deny('Wallet or withdrawal is missing.');
        }

        $withdrawalUserId = $this->positiveInt($withdrawal->user_id);
        $withdrawalCurrencyId = $this->positiveInt($withdrawal->currency_id);
        $walletUserId = $this->positiveInt($wallet->user_id);
        $walletCurrencyId = $this->positiveInt($wallet->currency_id);

        if ($withdrawalUserId === null || $withdrawalCurrencyId === null || $walletUserId === null || $walletCurrencyId === null) {
            return Response::deny('Ownership data is invalid.');
        }

        if ($walletUserId !== $withdrawalUserId) {
            return Response::deny('Wallet does not belong to the withdrawal owner.');
        }

        if ($walletCurrencyId !== $withdrawalCurrencyId) {
            return Response::deny('Wallet currency does not match the withdrawal currency.');
        }

        if ($approvalPayloadUserId !== null && (string) $approvalPayloadUserId !== (string) $withdrawalUserId) {
            return Response::deny('Approval request user does not match the withdrawal owner.');
        }

        // Any ledger history already tied to this withdrawal must point at this same wallet.
        $foreign = DB::table('wallet_transactions')
            ->where('reference_type', 'withdraw_request')
            ->where('reference_id', $withdrawal->getKey())
            ->where('wallet_id', '!=', $wallet->getKey())
            ->exists();

        if ($foreign) {
            return Response::deny('Ledger history for this withdrawal references a different wallet.');
        }

        return Response::allow();
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }
}
