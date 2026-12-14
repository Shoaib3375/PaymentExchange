<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\LedgerOutboxWriter;
use App\Exceptions\Fintech\GuestExchangeHoldException;
use App\Exceptions\Fintech\HoldsDisabledException;
use App\Exceptions\Fintech\InsufficientFundsException;
use App\Exceptions\Fintech\InvalidHoldTransitionException;
use App\Models\WalletHold;
use App\Support\Fintech\AuditActivationGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * HoldService — FE-M04 (shadow-only)
 *
 * The ONLY application-level writer of wallet-kind rows (hold_kind = 'wallet') of balance_holds
 * (Phase 2B-1, O1; wallet_holds is deprecated).
 * Direct WalletHold::create() calls outside this class are forbidden
 * (enforced by architecture tests).
 *
 * All public methods:
 *   - Are gated by config('fintech.wallet.holds_enabled', false).
 *   - Open their own DB::transaction.
 *   - Acquire the wallet row lock BEFORE the hold row lock (consistent lock
 *     order prevents deadlocks, R13).
 *   - Write an outbox event inside the same transaction.
 *   - Write an audit entry (gated on config('fintech.audit.enabled', false)).
 *
 * Q15 decision (D-01, D-07): holds are off-ledger encumbrances.
 *   reserve() inserts a hold row. No journal entry is posted.
 *   settle(s) posts one journal entry AND increments settled_amount by s
 *             in the same DB transaction.
 *   release() sets state=RELEASED. No journal entry.
 *   expire()  sets state=EXPIRED.  No journal entry.
 *
 * PROTECTED MODULE: Guest Exchange.
 *   reference_type = 'guest_exchange' throws GuestExchangeHoldException.
 *
 * @see WalletBalanceReader  for balance computation
 * @see WalletHold           for state constants
 */
final class HoldService
{
    public function __construct(
        private readonly WalletBalanceReader  $balanceReader,
        private readonly ?FinancialAuditWriter $audit,
        private readonly ?LedgerOutboxWriter   $outbox,
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // reserve
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Reserve funds by creating a PENDING → RESERVED wallet hold.
     *
     * No journal entry is posted (INV-HOLD-1).
     *
     * Lock order inside the transaction:
     *   1. wallets row (SELECT FOR UPDATE)
     *   2. balance_holds row (latest attempt FOR UPDATE, or a new insert)
     *
     * @param  int         $walletId
     * @param  int         $userId
     * @param  int         $assetId        Currency id (FK to currencies table)
     * @param  string      $amount         BCMath string; must be > 0
     * @param  string      $purpose        One of WalletHold::PURPOSE_* constants
     * @param  string      $referenceType  Source entity type (e.g. 'withdraw_request')
     * @param  string      $referenceId    Source entity id (string to support UUIDs)
     * @param  Carbon|null $expiresAt      Null = no expiry (MANUAL holds only)
     * @param  int         $actorId        Acting user id; 0 = system
     * @param  array       $metadata       Free-form JSONB metadata
     *
     * @return WalletHold  The created hold (state = RESERVED)
     *
     * @throws HoldsDisabledException
     * @throws GuestExchangeHoldException
     * @throws \InvalidArgumentException
     * @throws InsufficientFundsException
     */
    public function reserve(
        int     $walletId,
        int     $userId,
        int     $assetId,
        string  $amount,
        string  $purpose,
        string  $referenceType,
        string  $referenceId,
        ?Carbon $expiresAt,
        int     $actorId,
        array   $metadata = [],
    ): WalletHold {
        $this->assertHoldsEnabled();
        $this->assertNotGuestExchange($referenceType);
        $this->assertAmountPositive($amount, 'reserve');

        $correlationId = (string) Str::uuid();

        return DB::transaction(function () use (
            $walletId, $userId, $assetId, $amount, $purpose,
            $referenceType, $referenceId, $expiresAt, $actorId,
            $metadata, $correlationId
        ) {
            // 1. Lock wallet row
            $wallet = DB::table('wallets')->where('id', $walletId)->lockForUpdate()->first();
            if ($wallet === null) {
                throw new \RuntimeException("HoldService::reserve: wallet #{$walletId} not found.");
            }

            // ── Idempotency / O3 attempts ──
            // Read the LATEST attempt for this reference AFTER the wallet row lock so concurrent
            // reserve() calls for the same (wallet, reference) are serialised (F-01).
            //  - latest attempt active            -> return it (idempotent)
            //  - latest attempt EXPIRED/RELEASED  -> terminal; never touched, a NEW row with attempt+1 is created
            //  - latest attempt SETTLED/DISPUTED  -> refuse (funds already consumed / under dispute)
            $existing = WalletHold::where('wallet_id', $walletId)
                ->where('asset_id', $assetId)
                ->reference($referenceType, $referenceId)
                ->where('purpose', $purpose)
                ->orderByDesc('attempt')
                ->lockForUpdate()
                ->first();

            $attempt = 1;
            $previousHoldId = null;
            if ($existing !== null) {
                if (! $existing->isTerminal()) {
                    return $existing;
                }
                if (! in_array($existing->state, [WalletHold::STATE_EXPIRED, WalletHold::STATE_RELEASED], true)) {
                    throw new InvalidHoldTransitionException(sprintf(
                        'HoldService::reserve: latest attempt #%d for this reference is %s; no new attempt is allowed.',
                        $existing->id,
                        $existing->state,
                    ));
                }
                $attempt = ((int) $existing->attempt) + 1;
                $previousHoldId = (int) $existing->id;
            }
            // 2. Compute available balance (wallet lock already held)
            $balance = $this->balanceReader->getBalance($walletId, $assetId);

            // 3. Insufficient funds check
            if (bccomp($balance['available'], $amount, 18) < 0) {
                throw new InsufficientFundsException(sprintf(
                    'Insufficient available funds: requested %s, available %s (wallet %d, asset %d).',
                    $amount,
                    $balance['available'],
                    $walletId,
                    $assetId,
                ));
            }

            // 4. Create hold (PENDING → RESERVED in a single write)
            /** @var WalletHold $hold */
            $hold = WalletHold::create([
                'wallet_id'      => $walletId,
                'user_id'        => $userId,
                'asset_id'       => $assetId,
                'amount'         => $amount,
                'settled_amount' => '0',
                'purpose'        => $purpose,
                'reference_type' => $referenceType,
                'reference_id'   => $referenceId,
                'attempt'        => $attempt,
                'state'          => WalletHold::STATE_RESERVED,
                'expires_at'     => $expiresAt,
                'actor_id'       => $actorId ?: null,
                'metadata'       => $metadata ?: null,
            ]);

            // 5. Outbox event
            $this->writeOutbox('hold.reserved', $hold, $correlationId, $previousHoldId);

            // 6. Audit entry
            $this->writeAudit(
                action: 'hold.reserved',
                hold: $hold,
                beforeState: null,
                afterState: WalletHold::STATE_RESERVED,
                actorId: $actorId,
                correlationId: $correlationId,
                previousHoldId: $previousHoldId,
            );

            return $hold;
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // partialSettle
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Partially settle a hold by incrementing settled_amount.
     *
     * When settled_amount reaches the full amount the hold transitions to SETTLED.
     * Otherwise it transitions to PARTIALLY_SETTLED.
     *
     * Lock order: wallet row → hold row.
     *
     * @throws HoldsDisabledException
     * @throws InvalidHoldTransitionException
     * @throws \InvalidArgumentException
     */
    public function partialSettle(int $holdId, string $amount, int $actorId, string $correlationId): WalletHold
    {
        $this->assertHoldsEnabled();
        $this->assertAmountPositive($amount, 'partialSettle');

        return DB::transaction(function () use ($holdId, $amount, $actorId, $correlationId) {
            // 1. Load hold (un-locked) to get wallet_id for the wallet lock.
            //
            // Safety: this read is intentionally unlocked. Between this read and
            // the wallet lock below, the hold row is unprotected. However, the
            // RESTRICT FK on wallet_id prevents deletion of the hold while it
            // references an active wallet, and no code path reassigns wallet_id
            // on an existing hold (the column is immutable after creation).
            // Therefore the wallet_id read here is safe and reliable.
            $holdRaw = WalletHold::findOrFail($holdId);

            // 2. Lock wallet row first
            DB::table('wallets')->where('id', $holdRaw->wallet_id)->lockForUpdate()->firstOrFail();

            // 3. Lock hold row
            /** @var WalletHold $hold */
            $hold = WalletHold::where('id', $holdId)->lockForUpdate()->firstOrFail();

            // 4. Assert valid source states
            $this->assertSourceStates($hold, [
                WalletHold::STATE_RESERVED,
                WalletHold::STATE_PARTIALLY_SETTLED,
            ], 'partialSettle');

            // 5. Increment settled_amount using BCMath (scale 18)
            $newSettled = bcadd((string) $hold->settled_amount, $amount, 18);

            // Guard: settled_amount must not exceed hold amount
            if (bccomp($newSettled, (string) $hold->amount, 18) > 0) {
                throw new \InvalidArgumentException(sprintf(
                    'HoldService::partialSettle: settlement amount %s would exceed hold amount %s (hold %d).',
                    $newSettled,
                    $hold->amount,
                    $holdId,
                ));
            }

            $isFullySettled = bccomp($newSettled, (string) $hold->amount, 18) === 0;
            $newState       = $isFullySettled ? WalletHold::STATE_SETTLED : WalletHold::STATE_PARTIALLY_SETTLED;
            $beforeState    = $hold->state;

            // 6. Persist
            $hold->settled_amount = $newSettled;
            $hold->state          = $newState;
            if ($isFullySettled) {
                $hold->settled_at = now();
            }
            $hold->save();

            // 7. Outbox event
            $eventType = $isFullySettled ? 'hold.settled' : 'hold.partially_settled';
            $this->writeOutbox($eventType, $hold, $correlationId);

            // 8. Audit
            $this->writeAudit(
                action: $eventType,
                hold: $hold,
                beforeState: $beforeState,
                afterState: $newState,
                actorId: $actorId,
                correlationId: $correlationId,
            );

            return $hold;
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // fullSettle
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Fully settle a hold, setting settled_amount = amount and state = SETTLED.
     *
     * Lock order: wallet row → hold row.
     *
     * @throws HoldsDisabledException
     * @throws InvalidHoldTransitionException
     */
    public function fullSettle(int $holdId, int $actorId, string $correlationId): WalletHold
    {
        return $this->settleFully($holdId, $actorId, $correlationId, null);
    }

    /**
     * Phase 2B-1 (O4 branch B): fully settle a hold WITHOUT any wallet write because the debit
     * already exists. Identical hold transition to fullSettle(); the hold metadata records the
     * debit reference that was verified (reconciled_debit_ref). The caller (RepairWithdrawalHold)
     * proves and asserts that the wallet balance is unchanged.
     *
     * @param  string  $debitReference  e.g. "wallet_transaction:123"
     *
     * @throws HoldsDisabledException
     * @throws InvalidHoldTransitionException
     */
    public function settleReconciled(int $holdId, string $debitReference, int $actorId, string $correlationId): WalletHold
    {
        return $this->settleFully($holdId, $actorId, $correlationId, $debitReference);
    }

    private function settleFully(int $holdId, int $actorId, string $correlationId, ?string $reconciledDebitRef): WalletHold
    {
        $this->assertHoldsEnabled();

        return DB::transaction(function () use ($holdId, $actorId, $correlationId, $reconciledDebitRef) {
            // Load hold (un-locked) to get wallet_id for the wallet lock.
            // Safety: unlocked read is safe here — wallet_id is immutable after
            // creation, and the RESTRICT FK prevents hold deletion while active.
            $holdRaw = WalletHold::findOrFail($holdId);
            DB::table('wallets')->where('id', $holdRaw->wallet_id)->lockForUpdate()->firstOrFail();

            /** @var WalletHold $hold */
            $hold = WalletHold::where('id', $holdId)->lockForUpdate()->firstOrFail();

            $this->assertSourceStates($hold, [
                WalletHold::STATE_RESERVED,
                WalletHold::STATE_PARTIALLY_SETTLED,
            ], 'fullSettle');

            $beforeState = $hold->state;

            $hold->settled_amount = (string) $hold->amount;
            $hold->state          = WalletHold::STATE_SETTLED;
            $hold->settled_at     = now();
            if ($reconciledDebitRef !== null) {
                $hold->metadata = array_merge((array) ($hold->metadata ?? []), ['reconciled_debit_ref' => $reconciledDebitRef]);
            }
            $hold->save();

            $this->writeOutbox('hold.settled', $hold, $correlationId);

            $this->writeAudit(
                action: $reconciledDebitRef !== null ? 'hold.settled_reconciled' : 'hold.settled',
                hold: $hold,
                beforeState: $beforeState,
                afterState: WalletHold::STATE_SETTLED,
                actorId: $actorId,
                correlationId: $correlationId,
            );

            return $hold;
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // release
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Release a hold, returning the reserved funds to available balance.
     *
     * No journal entry is posted. Available increases by the remaining amount.
     *
     * Lock order: wallet row → hold row.
     *
     * @throws HoldsDisabledException
     * @throws InvalidHoldTransitionException
     */
    public function release(int $holdId, string $reason, int $actorId, string $correlationId): WalletHold
    {
        $this->assertHoldsEnabled();

        return DB::transaction(function () use ($holdId, $reason, $actorId, $correlationId) {
            // Load hold (un-locked) to get wallet_id for the wallet lock.
            // Safety: unlocked read is safe here — wallet_id is immutable after
            // creation, and the RESTRICT FK prevents hold deletion while active.
            $holdRaw = WalletHold::findOrFail($holdId);
            DB::table('wallets')->where('id', $holdRaw->wallet_id)->lockForUpdate()->firstOrFail();

            /** @var WalletHold $hold */
            $hold = WalletHold::where('id', $holdId)->lockForUpdate()->firstOrFail();

            // DISPUTED is terminal (isTerminal() === true); it cannot be released.
            // A dedicated dispute() method is planned for a later milestone.
            $this->assertSourceStates($hold, [
                WalletHold::STATE_PENDING,
                WalletHold::STATE_RESERVED,
                WalletHold::STATE_PARTIALLY_SETTLED,
            ], 'release');

            $beforeState = $hold->state;

            $hold->state           = WalletHold::STATE_RELEASED;
            $hold->released_at     = now();
            $hold->released_reason = $reason;
            $hold->save();

            $this->writeOutbox('hold.released', $hold, $correlationId);

            $this->writeAudit(
                action: 'hold.released',
                hold: $hold,
                beforeState: $beforeState,
                afterState: WalletHold::STATE_RELEASED,
                actorId: $actorId,
                correlationId: $correlationId,
            );

            return $hold;
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // expire
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Expire a hold whose expires_at has passed.
     *
     * Called by the fintech:expire-holds command. No journal entry posted.
     *
     * Lock order: wallet row → hold row (re-fetched under lock).
     *
     * @throws HoldsDisabledException
     * @throws InvalidHoldTransitionException
     */
    public function expire(WalletHold $hold, string $correlationId): WalletHold
    {
        $this->assertHoldsEnabled();

        return DB::transaction(function () use ($hold, $correlationId) {
            DB::table('wallets')->where('id', $hold->wallet_id)->lockForUpdate()->firstOrFail();

            /** @var WalletHold $lockedHold */
            $lockedHold = WalletHold::where('id', $hold->id)->lockForUpdate()->firstOrFail();

            $this->assertSourceStates($lockedHold, [
                WalletHold::STATE_PENDING,
                WalletHold::STATE_RESERVED,
            ], 'expire');

            $beforeState = $lockedHold->state;

            $lockedHold->state = WalletHold::STATE_EXPIRED;
            $lockedHold->save();

            $this->writeOutbox('hold.expired', $lockedHold, $correlationId);

            $this->writeAudit(
                action: 'hold.expired',
                hold: $lockedHold,
                beforeState: $beforeState,
                afterState: WalletHold::STATE_EXPIRED,
                actorId: 0,
                correlationId: $correlationId,
            );

            return $lockedHold;
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function assertHoldsEnabled(): void
    {
        if (! config('fintech.wallet.holds_enabled', false)) {
            throw new HoldsDisabledException();
        }

        // Phase 2B-3 (O6): holds on while audit is off -> AUDIT_REQUIRED before any hold write.
        AuditActivationGate::assertSatisfied('hold_service');
    }

    /**
     * Phase 2B-3 (D2 monitoring): one structured line per hold transition, emitted only after the
     * outermost transaction commits (a rolled-back transition logs nothing). The event name is in the
     * message body because promtail forwards only the message to Loki. No PII: ids, state, amount.
     */
    private function logLifecycle(string $action, WalletHold $hold, string $afterState): void
    {
        $event = str_starts_with($action, 'hold.') ? substr($action, 5) : $action;
        $context = [
            'hold_id' => (int) $hold->id,
            'wallet_id' => (int) $hold->wallet_id,
            'asset_id' => (int) $hold->asset_id,
            'amount' => (string) $hold->amount,
            'state' => $afterState,
            'reference_type' => (string) $hold->reference_type,
            'reference_id' => (string) $hold->reference_id,
        ];

        DB::afterCommit(static function () use ($event, $context): void {
            Log::info('fintech.hold.lifecycle event='.$event, $context);
        });
    }

    private function assertNotGuestExchange(string $referenceType): void
    {
        if ($referenceType === 'guest_exchange') {
            throw new GuestExchangeHoldException();
        }
    }

    private function assertAmountPositive(string $amount, string $method): void
    {
        if (bccomp($amount, '0', 18) <= 0) {
            throw new \InvalidArgumentException(
                "HoldService::{$method}: amount must be > 0, got '{$amount}'."
            );
        }
    }

    /**
     * @param  string[]  $allowedStates
     */
    private function assertSourceStates(WalletHold $hold, array $allowedStates, string $method): void
    {
        if (! in_array($hold->state, $allowedStates, true)) {
            throw new InvalidHoldTransitionException(sprintf(
                'HoldService::%s: hold #%d is in state "%s"; allowed source states: [%s].',
                $method,
                $hold->id,
                $hold->state,
                implode(', ', $allowedStates),
            ));
        }
    }

    /**
     * Write an outbox event inside the current transaction.
     *
     * Null safety: when no outbox writer is injected, behaviour depends on
     * the application environment.
     *   - In 'testing': logs a debug notice and skips (allows unit tests to
     *     run without a real outbox writer).
     *   - In all other environments: throws \LogicException so a service
     *     container misconfiguration fails loudly rather than silently dropping
     *     financial outbox events.
     */
    private function writeOutbox(string $eventType, WalletHold $hold, string $correlationId, ?int $previousHoldId = null): void
    {
        if ($this->outbox === null) {
            if (app()->environment('testing') || ! config('fintech.ledger.enabled', false)) {
                Log::debug('HoldService: outbox writer not injected; skipping outbox event (test environment).', [
                    'event_type' => $eventType,
                    'hold_id'    => $hold->id,
                ]);
                return;
            }

            throw new \LogicException(sprintf(
                'HoldService: outbox writer is null in a non-test environment. '
                . 'The service container is misconfigured. '
                . 'Event "%s" for hold #%d would have been silently dropped.',
                $eventType,
                $hold->id,
            ));
        }

        $this->outbox->write(
            eventType:     $eventType,
            entityType:    'wallet_hold',
            entityId:      (string) $hold->id,
            data: [
                'hold_id'        => $hold->id,
                'wallet_id'      => $hold->wallet_id,
                'asset_id'       => $hold->asset_id,
                'amount'         => (string) $hold->amount,
                'state'          => $hold->state,
                'reference_type' => $hold->reference_type,
                'reference_id'   => $hold->reference_id,
                'attempt'        => (int) $hold->attempt,
                'previous_hold_id' => $previousHoldId,
                'correlation_id' => $correlationId,
            ],
            correlationId: $correlationId,
        );
    }

    /**
     * Write an audit entry inside the current transaction.
     * Gated on config('fintech.audit.enabled', false).
     *
     * Null safety: when the audit writer is not injected, behaviour depends on
     * the application environment.
     *   - In 'testing': logs a debug notice and skips (allows unit tests to
     *     run without a real audit writer).
     *   - In all other environments: throws \LogicException so a service
     *     container misconfiguration fails loudly rather than silently dropping
     *     financial audit entries.
     */
    private function writeAudit(
        string    $action,
        WalletHold $hold,
        ?string   $beforeState,
        string    $afterState,
        int       $actorId,
        string    $correlationId,
        ?int      $previousHoldId = null,
    ): void {
        $this->logLifecycle($action, $hold, $afterState);

        if ($this->audit === null) {
            if (app()->environment('testing') || ! config('fintech.audit.enabled', false)) {
                Log::debug('HoldService: audit writer not injected; skipping audit entry (test environment).', [
                    'action'  => $action,
                    'hold_id' => $hold->id,
                ]);
                return;
            }

            throw new \LogicException(sprintf(
                'HoldService: audit writer is null in a non-test environment. '
                . 'The service container is misconfigured. '
                . 'Action "%s" for hold #%d would have been silently dropped.',
                $action,
                $hold->id,
            ));
        }

        // FinancialAuditWriter is internally gated on fintech.audit.enabled
        $this->audit->write(new FinancialAuditEntry(
            action:        $action,
            entityType:    'wallet_hold',
            entityId:      (string) $hold->id,
            actorId:       $actorId ?: null,
            actorType:     $actorId ? 'user' : 'system',
            beforeState:   $beforeState !== null ? ['state' => $beforeState] : null,
            afterState:    ['state' => $afterState, 'attempt' => (int) $hold->attempt, 'previous_hold_id' => $previousHoldId],
            correlationId: $correlationId,
        ));
    }
}
