<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Support\Fintech\AuditActivationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * WithdrawalHoldCoordinator (Phase 2, flag-gated, default OFF).
 *
 * The only code the withdrawal controllers call to reserve, settle or release funds for a
 * registered-user withdrawal. It delegates every hold write to HoldService (the sole writer of
 * balance_holds (wallet kind)) and never creates a hold row itself.
 *
 * Every method that writes MUST run inside a DB transaction owned by the caller, so the hold
 * change, the wallet debit, the status change and the outbox/audit rows commit or roll back
 * together. Lock order: withdraw_requests -> wallets -> balance_holds (wallet kind) (HoldService re-locks the
 * same wallet row, which is a no-op inside the caller's transaction).
 *
 * Money is always a BCMath string. The amount reserved is the gross withdrawal amount, which is
 * exactly what approval debits (the fee is retained inside it; net_amount is paid out off-platform).
 */
final class WithdrawalHoldCoordinator
{
    public const REFERENCE_TYPE = 'withdraw_request';

    // Hold classification for a withdrawal (see phase2-design.md section 5).
    public const LEGACY = 'LEGACY';

    public const ACTIVE = 'ACTIVE';

    public const DISABLED = 'DISABLED';

    public const EXPIRED_PENDING = 'EXPIRED_PENDING';

    public const EXPIRED = 'EXPIRED';

    public const SETTLED = 'SETTLED';

    public const RELEASED = 'RELEASED';

    public const MISSING = 'MISSING';

    public const INVALID = 'INVALID';

    public function __construct(
        private readonly HoldService $holds,
        private readonly WalletBalanceReader $reader,
    ) {}

    public function holdsEnabled(): bool
    {
        return (bool) config('fintech.wallet.holds_enabled', false);
    }

    /** Creation of new withdrawal holds needs both the master flag and the withdrawal flag. */
    public function isEnabledForSubmit(): bool
    {
        $enabled = $this->holdsEnabled() && (bool) config('fintech.wallet.withdrawal_holds.enabled', false);

        // Phase 2B-3 (O6): a reserving submit refuses with AUDIT_REQUIRED instead of silently falling
        // back to the legacy path while audit is off. Flags off: never reached.
        if ($enabled) {
            AuditActivationGate::assertSatisfied('withdrawal_submit');
        }

        return $enabled;
    }

    /**
     * Phase 2B-3 canary allow-list. Only meaningful after isEnabledForSubmit() returned true; the
     * caller evaluates it on the locked wallet row inside the submit transaction.
     * Empty fintech.wallet.withdrawal_holds.canary_wallet_ids = no restriction (every wallet).
     */
    public function appliesToWallet(Wallet $lockedWallet): bool
    {
        $ids = config('fintech.wallet.withdrawal_holds.canary_wallet_ids', []);
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        $ids = array_values(array_filter(array_map('intval', (array) $ids), fn (int $id) => $id > 0));

        return $ids === [] || in_array((int) $lockedWallet->id, $ids, true);
    }

    /**
     * Available balance for a new withdrawal, computed on the locked wallet row.
     * When the ledger reader and wallets.balance disagree the SMALLER available figure is used,
     * so a divergence can only make submit stricter.
     */
    public function availableForWithdrawal(Wallet $lockedWallet): string
    {
        $this->assertInTransaction();

        $b = $this->reader->getBalance((int) $lockedWallet->id, (int) $lockedWallet->currency_id);
        $legacy = bcsub((string) $lockedWallet->balance, $b['reserved'], 18);

        return bccomp($b['available'], $legacy, 18) <= 0 ? $b['available'] : $legacy;
    }

    /**
     * Reserve the withdrawal's gross amount and set the funds_reserved_at marker.
     * Any exception propagates so the caller's transaction rolls back the withdrawal row too.
     */
    public function reserveFor(WithdrawRequest $withdrawal, Wallet $wallet, int $actorId): WalletHold
    {
        $this->assertInTransaction();

        // Use the persisted decimal(24,8) value, never the raw request value (may arrive as float).
        $withdrawal->refresh();
        $amount = (string) $withdrawal->amount;

        $ttl = config('fintech.wallet.withdrawal_holds.ttl_minutes');
        $expiresAt = $ttl !== null && (int) $ttl > 0 ? now()->addMinutes((int) $ttl) : null;

        $hold = $this->holds->reserve(
            walletId: (int) $wallet->id,
            userId: (int) $withdrawal->user_id,
            assetId: (int) $withdrawal->currency_id,
            amount: $amount,
            purpose: WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: self::REFERENCE_TYPE,
            referenceId: (string) $withdrawal->id,
            expiresAt: $expiresAt,
            actorId: $actorId,
            metadata: ['withdrawal_reference' => $withdrawal->reference],
        );

        $withdrawal->funds_reserved_at = now();
        $withdrawal->saveQuietly();

        return $hold;
    }

    /**
     * Classify the withdrawal's hold under lock. Call AFTER the existing lock/pending/gate/
     * ownership/amount checks. Locks the wallet row, then the hold row (never the reverse).
     *
     * @return array{class:string, hold:?WalletHold}
     */
    public function classify(WithdrawRequest $withdrawal): array
    {
        $marker = $withdrawal->funds_reserved_at !== null;

        // Flag-off fast path: no balance_holds (wallet kind) query at all for legacy withdrawals.
        if (! $marker && ! $this->holdsEnabled()) {
            return ['class' => self::LEGACY, 'hold' => null];
        }

        $base = fn () => WalletHold::query()
            ->reference(self::REFERENCE_TYPE, (string) $withdrawal->id)
            ->where('purpose', WalletHold::PURPOSE_WITHDRAWAL);

        // Legacy pending withdrawal while holds are on: no locks unless a hold really exists.
        if (! $marker && ! $base()->exists()) {
            return ['class' => self::LEGACY, 'hold' => null];
        }

        $this->assertInTransaction();

        DB::table('wallets')
            ->where('user_id', $withdrawal->user_id)
            ->where('currency_id', $withdrawal->currency_id)
            ->lockForUpdate()
            ->first();

        // Latest attempt first (O3): earlier EXPIRED/RELEASED attempts are history.
        $holds = $base()->orderByDesc('attempt')->lockForUpdate()->get();

        if ($holds->isEmpty()) {
            return ['class' => $marker ? self::MISSING : self::LEGACY, 'hold' => null];
        }

        $hold = $holds->first();

        if ($holds->filter(fn (WalletHold $h) => in_array($h->state, WalletHold::ACTIVE_STATES, true))->count() > 1) {
            return ['class' => self::INVALID, 'hold' => $hold];
        }

        if (in_array($hold->state, WalletHold::ACTIVE_STATES, true)) {
            if (! $this->holdsEnabled()) {
                return ['class' => self::DISABLED, 'hold' => $hold];
            }
            if ($hold->expires_at !== null && $hold->expires_at->lte(now())) {
                return ['class' => self::EXPIRED_PENDING, 'hold' => $hold];
            }

            return ['class' => self::ACTIVE, 'hold' => $hold];
        }

        return match ($hold->state) {
            WalletHold::STATE_EXPIRED => ['class' => self::EXPIRED, 'hold' => $hold],
            WalletHold::STATE_SETTLED => ['class' => self::SETTLED, 'hold' => $hold],
            WalletHold::STATE_RELEASED => ['class' => self::RELEASED, 'hold' => $hold],
            default => ['class' => self::INVALID, 'hold' => $hold],
        };
    }

    /**
     * Approve decision for a PENDING withdrawal. Null = proceed; otherwise [code, message] and
     * nothing may be written.
     *
     * @param  array{class:string, hold:?WalletHold}  $ctx
     * @return array{0:string,1:string}|null
     */
    public function approveFailure(array $ctx, WithdrawRequest $withdrawal, Wallet $wallet): ?array
    {
        $hold = $ctx['hold'];

        $failure = match ($ctx['class']) {
            self::LEGACY, self::ACTIVE => null,
            self::DISABLED => ['HOLD_SERVICE_DISABLED', 'Wallet holds are disabled while this withdrawal has an active hold. Re-enable holds and finish the drain.'],
            self::EXPIRED_PENDING, self::EXPIRED => ['HOLD_EXPIRED', 'The funds reservation for this withdrawal has expired. Reject the withdrawal.'],
            self::MISSING => ['HOLD_MISSING', 'This withdrawal was created with a funds reservation but no hold exists. Investigate before acting.'],
            self::RELEASED => ['HOLD_NOT_ACTIVE', 'The funds reservation for this withdrawal is no longer active.'],
            default => ['HOLD_STATE_INVALID', 'The funds reservation for this withdrawal is in an invalid state.'],
        };
        if ($failure !== null) {
            $this->logServiceDisabled($ctx, $withdrawal, 'approve');

            return $failure;
        }

        if ($ctx['class'] === self::ACTIVE && $hold !== null) {
            if ((int) $hold->wallet_id !== (int) $wallet->id || (int) $hold->asset_id !== (int) $withdrawal->currency_id) {
                return ['HOLD_STATE_INVALID', 'The funds reservation does not belong to the withdrawal wallet.'];
            }
            if (bccomp((string) $hold->amount, (string) $withdrawal->amount, 8) !== 0) {
                return ['HOLD_AMOUNT_MISMATCH', 'The reserved amount does not equal the withdrawal amount.'];
            }
        }

        return null;
    }

    /**
     * Reject decision for a PENDING withdrawal. Null = proceed (see needsRelease()).
     *
     * @param  array{class:string, hold:?WalletHold}  $ctx
     * @return array{0:string,1:string}|null
     */
    public function rejectFailure(array $ctx): ?array
    {
        $this->logServiceDisabled($ctx, null, 'reject');

        return match ($ctx['class']) {
            self::LEGACY, self::ACTIVE, self::EXPIRED_PENDING, self::EXPIRED, self::RELEASED => null,
            self::DISABLED => ['HOLD_SERVICE_DISABLED', 'Wallet holds are disabled while this withdrawal has an active hold. Re-enable holds and finish the drain.'],
            self::MISSING => ['HOLD_MISSING', 'This withdrawal was created with a funds reservation but no hold exists. Investigate before acting.'],
            default => ['HOLD_STATE_INVALID', 'The funds reservation for this withdrawal is in an invalid state.'],
        };
    }

    /** @param array{class:string, hold:?WalletHold} $ctx */
    public function needsRelease(array $ctx): bool
    {
        return in_array($ctx['class'], [self::ACTIVE, self::EXPIRED_PENDING], true) && $ctx['hold'] !== null;
    }

    /**
     * Consume exactly this withdrawal's hold, after the wallet debit in the same transaction.
     * Throws (rolling the whole transaction back, debit included) unless the hold ends up
     * SETTLED with settled_amount == amount == the debited amount.
     */
    public function settleOnApprove(WalletHold $hold, string $debitedAmount, int $actorId): WalletHold
    {
        $this->assertInTransaction();

        $settled = $this->holds->fullSettle((int) $hold->id, $actorId, (string) Str::uuid());

        if (
            $settled->state !== WalletHold::STATE_SETTLED
            || bccomp((string) $settled->settled_amount, (string) $settled->amount, 18) !== 0
            || bccomp((string) $settled->settled_amount, $debitedAmount, 8) !== 0
        ) {
            throw new RuntimeException("Withdrawal hold #{$hold->id} did not settle exactly the debited amount.");
        }

        return $settled;
    }

    /** Release the hold in the caller's transaction (same transaction as the status change). */
    public function releaseOnReject(WalletHold $hold, string $withdrawalReference, int $actorId): WalletHold
    {
        $this->assertInTransaction();

        return $this->holds->release(
            (int) $hold->id,
            'Withdrawal rejected: '.$withdrawalReference,
            $actorId,
            (string) Str::uuid(),
        );
    }

    /**
     * Phase 2B-3 (D2 monitoring): structured line when a withdrawal action is refused with
     * HOLD_SERVICE_DISABLED (active hold while the master switch is off). Logging only.
     *
     * @param  array{class:string, hold:?WalletHold}  $ctx
     */
    private function logServiceDisabled(array $ctx, ?WithdrawRequest $withdrawal, string $action): void
    {
        if ($ctx['class'] !== self::DISABLED) {
            return;
        }

        Log::warning('fintech.hold.service_disabled action='.$action, [
            'hold_id' => $ctx['hold'] !== null ? (int) $ctx['hold']->id : null,
            'withdrawal_id' => $withdrawal?->id ?? $ctx['hold']?->reference_id,
            'code' => 'HOLD_SERVICE_DISABLED',
        ]);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('WithdrawalHoldCoordinator must run inside a database transaction.');
        }
    }
}
