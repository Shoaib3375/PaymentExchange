<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Exceptions\Fintech\HoldRepairException;
use App\Models\ApprovalRequest;
use App\Models\Currency;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Services\Reconciliation\SeverityClassifier;
use App\Services\WalletLedgerService;
use App\Support\Fintech\AuditActivationGate;
use App\Support\Fintech\LargeWithdrawalApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * RepairWithdrawalHold (Phase 2B-1, owner decision O4). Flag-gated, default OFF.
 *
 * Controlled, idempotent repair of ONE state: a withdrawal that is no longer pending but still has an
 * ACTIVE wallet hold (RESERVED / PARTIALLY_SETTLED). Decision by evidence (see phase2b1-design.md 7):
 *
 *   A  no debit evidence, hold amount == withdrawal amount, wallet balance sufficient (under lock)
 *      -> debit through WalletLedgerService and settle the hold, in ONE transaction, exactly once.
 *   B  exactly one debit with amount == hold amount == withdrawal amount (journal verified when the
 *      ledger is enabled) -> settle the hold WITHOUT any debit (HoldService::settleReconciled). The
 *      wallet balance is read before and after and the repair throws (rolling back) if it moved.
 *   C  anything else -> ONE reconciliation case (type hold_repair_ambiguous, ids and hashes only) and
 *      NO financial change. Already-paid funds are never released and a second debit is never posted.
 *
 * Idempotent: after A or B the hold is SETTLED, so a re-run finds no active hold and writes nothing.
 * C is guarded by a partial unique index and a pre-check under the withdrawal lock.
 *
 * Execution ONLY after a maker-checker approval (operation type HOLD_REPAIR). Maker != checker is
 * enforced by ApprovalRequestService and the chk_maker_checker_differ DB constraint.
 * Lock order: approval request -> withdraw_requests -> wallets -> balance_holds (wallet kind).
 * Every hold write goes through HoldService. Money is a BCMath string; there is no float anywhere.
 *
 * Out of scope by construction: only reference_type 'withdraw_request' with purpose WITHDRAWAL is read.
 * Guest Exchange orders and every other reference type are never selected.
 */
final class RepairWithdrawalHold
{
    public const OPERATION = 'HOLD_REPAIR';

    public const CASE_TYPE = ReconciliationCase::TYPE_HOLD_REPAIR_AMBIGUOUS;

    public const BRANCH_A = 'A';

    public const BRANCH_B = 'B';

    public const BRANCH_C = 'C';

    public const BRANCH_NONE = 'NONE';

    public const OUTCOME_SETTLED_WITH_DEBIT = 'SETTLED_WITH_DEBIT';

    public const OUTCOME_RECONCILED = 'RECONCILED';

    public const OUTCOME_CASE_CREATED = 'CASE_CREATED';

    public const OUTCOME_CASE_EXISTS = 'CASE_EXISTS';

    public const OUTCOME_NOTHING_TO_DO = 'NOTHING_TO_DO';

    private const APPROVED_LIKE = ['approved', 'processing', 'completed'];

    private const REJECTED_LIKE = ['rejected', 'cancelled', 'failed'];

    public function __construct(
        private readonly ApprovalRequestService $approvals,
        private readonly HoldService $holds,
        private readonly WalletLedgerService $walletService,
        private readonly FinancialAuditWriter $audit,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('fintech.wallet.withdrawal_holds.repair_enabled', false);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Read-only plan (dry-run)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Read-only decision for a withdrawal. Writes nothing and takes no locks.
     *
     * @return array{decision:string, reason:string, withdrawal_id:int, hold_id:?int, evidence:array<string,mixed>, token:?string, severity:?string}
     */
    public function plan(int $withdrawalId): array
    {
        return $this->gather($withdrawalId, false);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Maker: file the request
    // ─────────────────────────────────────────────────────────────────────────

    /** Maker action. Validates and files a HOLD_REPAIR approval request. Moves no money. */
    public function submit(int $makerId, int $withdrawalId, string $withdrawalReference, string $reason): ApprovalRequest
    {
        $this->assertEnabled();
        AuditActivationGate::assertSatisfied('hold_repair');
        $this->assertAuthorized($makerId);

        $reason = trim($reason);
        $min = (int) config('fintech.wallet.withdrawal_holds.manual_release_min_reason_length', 10);
        if (mb_strlen($reason) < $min) {
            throw new HoldRepairException('reason_required', "A reason of at least {$min} characters is required.");
        }
        if (trim($withdrawalReference) === '') {
            throw new HoldRepairException('reference_required', 'The withdrawal reference is required.');
        }

        $withdrawal = WithdrawRequest::find($withdrawalId);
        if ($withdrawal === null || (string) $withdrawal->reference !== $withdrawalReference) {
            throw new HoldRepairException('reference_mismatch', 'The withdrawal does not exist or the reference does not match.');
        }
        $this->assertNotSelf($makerId, (int) $withdrawal->user_id);

        $plan = $this->gather($withdrawalId, false);
        if ($plan['decision'] === self::BRANCH_NONE) {
            throw new HoldRepairException('nothing_to_repair', 'No repair is needed or allowed for this withdrawal ('.$plan['reason'].').');
        }

        $alreadyPending = ApprovalRequest::where('operation_type', self::OPERATION)
            ->where('status', 'PENDING')
            ->whereRaw("payload->>'withdrawal_id' = ?", [(string) $withdrawalId])
            ->exists();
        if ($alreadyPending) {
            throw new HoldRepairException('pending_request_exists', 'A repair request for this withdrawal is already pending.');
        }

        return $this->approvals->submit(
            self::OPERATION,
            $makerId,
            [
                'withdrawal_id' => $withdrawalId,
                'withdrawal_reference' => $withdrawalReference,
                'reason' => $reason,
                'hold_id' => $plan['hold_id'],
                'decision' => $plan['decision'],
                'confirm_token' => $plan['token'],
                'idempotency_key' => hash('sha256', self::OPERATION.'|'.$withdrawalId.'|'.$plan['token']),
            ],
            now()->addHours(24),
            true,
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Checker: approve AND execute atomically
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Checker action. The approval decision and the repair commit or roll back together.
     *
     * @return array{approval:ApprovalRequest, result:array<string,mixed>}
     *
     * @throws HoldRepairException
     * @throws \DomainException maker == checker, request not PENDING, step-up missing
     */
    public function approveAndExecute(string $requestId, int $checkerId, string $reason, ?string $stepUpToken = null): array
    {
        $this->assertEnabled();
        AuditActivationGate::assertSatisfied('hold_repair');
        $this->assertAuthorized($checkerId);

        return DB::transaction(function () use ($requestId, $checkerId, $reason, $stepUpToken) {
            $request = ApprovalRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();
            if ($request->operation_type !== self::OPERATION) {
                throw new HoldRepairException('wrong_operation_type', 'This is not a hold repair request.');
            }

            // Refuses checker == maker, a non-PENDING request (a repeat fails here) and a missing step-up.
            $approved = $this->approvals->approve($requestId, $checkerId, $reason, $stepUpToken);

            $payload = (array) $approved->payload;
            $result = $this->executeLocked(
                (int) ($payload['withdrawal_id'] ?? 0),
                (string) ($payload['confirm_token'] ?? ''),
                $checkerId,
                (string) $approved->id,
                (int) $approved->maker_id,
                $reason,
            );

            return ['approval' => $approved, 'result' => $result];
        });
    }

    /**
     * Execute a repair that was ALREADY approved (command / worker path). Never bypasses maker-checker:
     * the approval must be APPROVED, of type HOLD_REPAIR, bound to this withdrawal and its evidence token,
     * and decided by someone other than the maker.
     *
     * @return array<string,mixed>
     *
     * @throws HoldRepairException
     */
    public function executeApproved(string $approvalId, int $withdrawalId, string $confirmToken, int $actorId): array
    {
        $this->assertEnabled();
        AuditActivationGate::assertSatisfied('hold_repair');

        $approval = ApprovalRequest::find($approvalId);
        if ($approval === null || $approval->operation_type !== self::OPERATION) {
            throw new HoldRepairException('approval_not_found', 'No HOLD_REPAIR approval request with this id exists.');
        }
        if ($approval->status !== 'APPROVED') {
            throw new HoldRepairException('approval_not_approved', 'The HOLD_REPAIR request is not APPROVED (status '.$approval->status.').');
        }
        if ($approval->checker_id === null || (int) $approval->checker_id === (int) $approval->maker_id) {
            throw new HoldRepairException('maker_checker_violation', 'The approval was not decided by a checker different from the maker.');
        }
        $payload = (array) $approval->payload;
        if ((int) ($payload['withdrawal_id'] ?? 0) !== $withdrawalId) {
            throw new HoldRepairException('approval_mismatch', 'The approval is bound to a different withdrawal.');
        }
        if (! hash_equals((string) ($payload['confirm_token'] ?? ''), $confirmToken)) {
            throw new HoldRepairException('stale_evidence', 'The confirm token does not match the evidence that was approved.');
        }

        return DB::transaction(fn () => $this->executeLocked(
            $withdrawalId,
            $confirmToken,
            $actorId,
            (string) $approval->id,
            (int) $approval->maker_id,
            (string) ($approval->decision_reason ?? ''),
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Execution (inside a transaction owned by the caller)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string,mixed> outcome, hold_id, case_id, branch, reason, evidence
     */
    private function executeLocked(int $withdrawalId, string $token, int $actorId, string $approvalId, int $makerId, string $checkerReason): array
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('RepairWithdrawalHold must run inside a database transaction.');
        }

        // Locks withdrawal -> wallet -> hold, then decides on the locked rows.
        $plan = $this->gather($withdrawalId, true);

        if ($plan['decision'] === self::BRANCH_NONE) {
            // Idempotent re-run (or nothing to repair): no write, no audit, no event.
            return $this->result(self::OUTCOME_NOTHING_TO_DO, $plan, null, null);
        }

        if (! hash_equals((string) $plan['token'], $token)) {
            throw new HoldRepairException('stale_evidence', 'The evidence changed since the confirm token was issued. Re-run the dry-run.');
        }

        // Phase 2B-3 (governance, enforce only; the withdrawal row is locked by gather()).
        $this->assertGoverned($plan, $actorId, $makerId);

        $correlationId = (string) Str::uuid();
        $ctx = ['approval_request_id' => $approvalId, 'maker_id' => $makerId, 'checker_id' => $actorId, 'checker_reason' => $checkerReason];

        return match ($plan['decision']) {
            self::BRANCH_A => $this->repairA($plan, $actorId, $correlationId, $ctx),
            self::BRANCH_B => $this->repairB($plan, $actorId, $correlationId, $ctx),
            default => $this->repairC($plan, $actorId, $correlationId, $ctx),
        };
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $ctx @return array<string,mixed> */
    private function repairA(array $plan, int $actorId, string $correlationId, array $ctx): array
    {
        $hold = WalletHold::findOrFail((int) $plan['hold_id']);
        $withdrawal = WithdrawRequest::findOrFail((int) $plan['withdrawal_id']);
        $wallet = Wallet::findOrFail((int) $hold->wallet_id);
        $amount = $this->n((string) $withdrawal->amount);
        $before = (string) $wallet->balance;

        // Phase 2B-2 (O2 exemption b): the debit consumes this withdrawal's own hold (compared against
        // total, verified under the wallet lock) and is settled below in the same transaction.
        $tx = $this->walletService->debitConsumingHold(
            wallet: $wallet,
            amount: $amount,
            holdId: (int) $hold->id,
            type: 'withdrawal',
            refType: 'withdraw_request',
            refId: (int) $withdrawal->id,
            note: "Hold repair: withdrawal {$withdrawal->reference}",
            createdBy: $actorId > 0 ? $actorId : null,
        );

        $settled = $this->holds->fullSettle((int) $hold->id, $actorId, $correlationId);
        $after = (string) Wallet::query()->whereKey($wallet->id)->value('balance');

        if (
            $settled->state !== WalletHold::STATE_SETTLED
            || bccomp((string) $settled->settled_amount, $amount, 8) !== 0
            || bccomp(bcsub($before, $after, 8), $amount, 8) !== 0
        ) {
            throw new RuntimeException("Hold repair A for withdrawal #{$withdrawal->id} did not debit and settle exactly {$amount}.");
        }

        $this->writeAudit('hold.repair.settled_with_debit', (string) $hold->id, $actorId, $correlationId, $ctx, [
            'branch' => self::BRANCH_A,
            'withdrawal_id' => (int) $withdrawal->id,
            'hold_id' => (int) $hold->id,
            'wallet_transaction_id' => (int) $tx->id,
            'amount' => $amount,
            'balance_before' => $this->n($before),
            'balance_after' => $this->n($after),
            'evidence_hash' => $plan['evidence']['evidence_hash'],
        ], ['state' => (string) $hold->state, 'settled_amount' => (string) $hold->settled_amount]);

        return $this->result(self::OUTCOME_SETTLED_WITH_DEBIT, $plan, (int) $hold->id, null);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $ctx @return array<string,mixed> */
    private function repairB(array $plan, int $actorId, string $correlationId, array $ctx): array
    {
        $hold = WalletHold::findOrFail((int) $plan['hold_id']);
        $debitId = (int) $plan['evidence']['debit_ids'][0];

        $before = (string) Wallet::query()->whereKey($hold->wallet_id)->value('balance');
        $txBefore = DB::table('wallet_transactions')->where('wallet_id', $hold->wallet_id)->count();

        $settled = $this->holds->settleReconciled((int) $hold->id, 'wallet_transaction:'.$debitId, $actorId, $correlationId);

        $after = (string) Wallet::query()->whereKey($hold->wallet_id)->value('balance');
        $txAfter = DB::table('wallet_transactions')->where('wallet_id', $hold->wallet_id)->count();

        // Branch B proof: the repair posts no debit and does not move the wallet balance.
        if ($before !== $after || $txBefore !== $txAfter || $settled->state !== WalletHold::STATE_SETTLED) {
            throw new RuntimeException("Hold repair B for hold #{$hold->id} changed the wallet or did not settle; rolled back.");
        }

        $this->writeAudit('hold.repair.reconciled', (string) $hold->id, $actorId, $correlationId, $ctx, [
            'branch' => self::BRANCH_B,
            'withdrawal_id' => (int) $plan['withdrawal_id'],
            'hold_id' => (int) $hold->id,
            'verified_debit_id' => $debitId,
            'journal_ids' => $plan['evidence']['journal_ids'],
            'balance_unchanged' => $this->n($after),
            'evidence_hash' => $plan['evidence']['evidence_hash'],
        ], ['state' => (string) $hold->state, 'settled_amount' => (string) $hold->settled_amount]);

        return $this->result(self::OUTCOME_RECONCILED, $plan, (int) $hold->id, null);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $ctx @return array<string,mixed> */
    private function repairC(array $plan, int $actorId, string $correlationId, array $ctx): array
    {
        $ref = 'withdraw_request:'.$plan['withdrawal_id'];

        $existing = ReconciliationCase::where('case_type', self::CASE_TYPE)
            ->where('internal_ref', $ref)
            ->whereIn('status', ReconciliationCase::OPEN_STATUSES)
            ->first();
        if ($existing !== null) {
            return $this->result(self::OUTCOME_CASE_EXISTS, $plan, (int) $plan['hold_id'], (int) $existing->id);
        }

        $ev = $plan['evidence'];
        $severity = (string) $plan['severity'];
        $hours = (int) config("fintech.reconciliation.default_sla_hours.{$severity}", 24);

        $case = ReconciliationCase::create([
            'order_id' => null,
            'case_type' => self::CASE_TYPE,
            'severity' => $severity,
            'status' => ReconciliationCase::STATUS_OPEN,
            'description' => 'Withdrawal is not pending but still has an active hold and the financial state is ambiguous ('.implode(',', $ev['reasons']).'). No financial change was made.',
            'internal_ref' => $ref,
            'asset_code' => $ev['asset_code'],
            'expected_amount' => $ev['withdrawal_amount'],
            'actual_amount' => $ev['hold_amount'],
            'difference_amount' => bcsub((string) $ev['hold_amount'], (string) $ev['withdrawal_amount'], 8),
            'source_a' => 'wallet_hold',
            'source_b' => 'wallet_transactions',
            'evidence' => $ev,
            'opened_at' => now(),
            'sla_due_at' => now()->addHours($hours),
        ]);

        $this->writeAudit('hold.repair.case_created', (string) $plan['hold_id'], $actorId, $correlationId, $ctx, [
            'branch' => self::BRANCH_C,
            'withdrawal_id' => (int) $plan['withdrawal_id'],
            'hold_id' => (int) $plan['hold_id'],
            'reconciliation_case_id' => (int) $case->id,
            'severity' => $severity,
            'reasons' => $ev['reasons'],
            'evidence_hash' => $ev['evidence_hash'],
        ], null);

        return $this->result(self::OUTCOME_CASE_CREATED, $plan, (int) $plan['hold_id'], (int) $case->id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Decision (evidence gathering)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Gathers the evidence and decides. With $lock = true (inside a transaction) the rows are locked in
     * the order withdrawal -> wallet -> hold, so the decision is taken on the locked state.
     *
     * @return array{decision:string, reason:string, withdrawal_id:int, hold_id:?int, evidence:array<string,mixed>, token:?string, severity:?string}
     */
    private function gather(int $withdrawalId, bool $lock): array
    {
        $none = fn (string $reason, ?int $holdId = null) => [
            'decision' => self::BRANCH_NONE, 'reason' => $reason, 'withdrawal_id' => $withdrawalId,
            'hold_id' => $holdId, 'evidence' => [], 'token' => null, 'severity' => null,
        ];

        $wq = WithdrawRequest::query()->whereKey($withdrawalId);
        $withdrawal = ($lock ? $wq->lockForUpdate() : $wq)->first();
        if ($withdrawal === null) {
            return $none('withdrawal_not_found');
        }
        if ($withdrawal->status === 'pending') {
            return $none('withdrawal_pending');
        }

        $activeQuery = fn () => WalletHold::query()
            ->reference(WithdrawalHoldCoordinator::REFERENCE_TYPE, (string) $withdrawal->id)
            ->where('purpose', WalletHold::PURPOSE_WITHDRAWAL)
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->orderBy('id');

        $activeRaw = $activeQuery()->get();
        if ($activeRaw->isEmpty()) {
            return $none('no_active_hold');
        }

        $first = $activeRaw->first();
        if ($lock) {
            // wallet row, then hold rows (never the reverse). wallet_id is immutable on a hold.
            DB::table('wallets')->where('id', $first->wallet_id)->lockForUpdate()->first();
            $activeRaw = $activeQuery()->lockForUpdate()->get();
            if ($activeRaw->isEmpty()) {
                return $none('no_active_hold');
            }
        }
        $hold = $activeRaw->first();

        $wallet = DB::table('wallets')->where('id', $hold->wallet_id)->first();
        $holdAmount = $this->n((string) $hold->amount);
        $settledAmount = $this->n((string) $hold->settled_amount);
        $withdrawalAmount = $this->n((string) $withdrawal->amount);

        $debits = DB::table('wallet_transactions')
            ->where('type', 'withdrawal')
            ->where('reference_type', 'withdraw_request')
            ->where('reference_id', $withdrawal->id)
            ->orderBy('id')
            ->get(['id', 'wallet_id', 'amount']);
        $debitIds = $debits->pluck('id')->map(fn ($i) => (int) $i)->all();
        $debitAmounts = $debits->map(fn ($d) => bcsub('0', (string) $d->amount, 8))->all();

        $ledgerChecked = (bool) config('fintech.ledger.enabled', false);
        $journalIds = [];
        $journalDebitTotal = '0.00000000';
        if ($ledgerChecked) {
            $journals = DB::table('journal_entries')
                ->where('reference_type', 'withdraw_request')
                ->where('reference_id', $withdrawal->id)
                ->orderBy('id')
                ->get(['id']);
            $journalIds = $journals->pluck('id')->map(fn ($i) => (int) $i)->all();
            if ($journalIds !== []) {
                $journalDebitTotal = $this->n((string) DB::table('ledger_postings')->whereIn('journal_entry_id', $journalIds)->selectRaw('COALESCE(SUM(debit), 0) AS s')->value('s'));
            }
        }

        $currencyCode = Currency::query()->whereKey($withdrawal->currency_id)->value('code');

        // ── Ambiguity checks (any hit means branch C, no financial change) ──
        $reasons = [];
        if ($activeRaw->count() > 1) {
            $reasons[] = 'multiple_active_holds';
        }
        if ($wallet === null) {
            $reasons[] = 'wallet_missing';
        } elseif ((int) $wallet->user_id !== (int) $withdrawal->user_id || (int) $wallet->currency_id !== (int) $withdrawal->currency_id
            || (int) $hold->user_id !== (int) $withdrawal->user_id || (int) $hold->asset_id !== (int) $withdrawal->currency_id) {
            $reasons[] = 'wallet_mismatch';
        }
        if ($hold->state === WalletHold::STATE_PARTIALLY_SETTLED || bccomp($settledAmount, '0', 8) !== 0) {
            $reasons[] = 'partial_settlement';
        }
        if (bccomp($holdAmount, $withdrawalAmount, 8) !== 0) {
            $reasons[] = 'hold_amount_mismatch';
        }

        $status = (string) $withdrawal->status;
        $rejectedLike = in_array($status, self::REJECTED_LIKE, true);
        $approvedLike = in_array($status, self::APPROVED_LIKE, true);
        if (! $rejectedLike && ! $approvedLike) {
            $reasons[] = 'unknown_withdrawal_status';
        }

        $debitCount = count($debitIds);

        if ($rejectedLike && $debitCount === 0) {
            // A stranded hold of a rejected withdrawal belongs to the MANUAL_HOLD_RELEASE path, not to repair.
            return $none('withdrawal_not_approved', (int) $hold->id);
        }
        if ($rejectedLike && $debitCount > 0) {
            $reasons[] = 'rejected_withdrawal_with_debit';
        }

        $branch = null;
        if ($reasons === [] && $approvedLike) {
            if ($debitCount === 0) {
                if ($ledgerChecked && $journalIds !== []) {
                    $reasons[] = 'journal_without_wallet_debit';
                } elseif ($wallet !== null && bccomp($this->n((string) $wallet->balance), $withdrawalAmount, 8) < 0) {
                    $reasons[] = 'insufficient_wallet_balance';
                } else {
                    $branch = self::BRANCH_A;
                }
            } elseif ($debitCount === 1) {
                if (bccomp($debitAmounts[0], $holdAmount, 8) !== 0) {
                    $reasons[] = 'debit_amount_mismatch';
                } elseif ((int) $debits[0]->wallet_id !== (int) $hold->wallet_id) {
                    $reasons[] = 'debit_wallet_mismatch';
                } elseif ($ledgerChecked && (count($journalIds) !== 1 || bccomp($journalDebitTotal, $holdAmount, 8) !== 0)) {
                    $reasons[] = 'ledger_disagrees_with_wallet';
                } else {
                    $branch = self::BRANCH_B;
                }
            } else {
                $reasons[] = 'duplicate_debits';
            }
        } elseif ($reasons === [] && $debitCount > 0) {
            $reasons[] = 'unclassified';
        }

        $decision = ($branch !== null && $reasons === []) ? $branch : self::BRANCH_C;
        if ($decision === self::BRANCH_C && $reasons === []) {
            $reasons[] = 'unclassified';
        }

        $evidence = [
            'withdrawal_id' => (int) $withdrawal->id,
            'withdrawal_status' => $status,
            'withdrawal_amount' => $withdrawalAmount,
            'hold_id' => (int) $hold->id,
            'hold_state' => (string) $hold->state,
            'hold_amount' => $holdAmount,
            'settled_amount' => $settledAmount,
            'active_hold_ids' => $activeRaw->pluck('id')->map(fn ($i) => (int) $i)->all(),
            'wallet_id' => (int) $hold->wallet_id,
            'asset_code' => $currencyCode !== null ? (string) $currencyCode : null,
            'debit_ids' => $debitIds,
            'debit_amounts' => $debitAmounts,
            'ledger_checked' => $ledgerChecked,
            'journal_ids' => $journalIds,
            'journal_debit_total' => $journalDebitTotal,
            'reasons' => $decision === self::BRANCH_C ? array_values(array_unique($reasons)) : [],
        ];
        $evidence['evidence_hash'] = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));

        $severity = null;
        if ($decision === self::BRANCH_C) {
            $severity = $this->severityFor($evidence, $rejectedLike && $debitCount > 0, $debitCount > 1);
        }

        return [
            'decision' => $decision,
            'reason' => $decision === self::BRANCH_C ? implode(',', $evidence['reasons']) : 'ok',
            'withdrawal_id' => (int) $withdrawal->id,
            'hold_id' => (int) $hold->id,
            'evidence' => $evidence,
            'token' => substr(hash_hmac('sha256', $decision.'|'.$evidence['evidence_hash'], (string) config('app.key')), 0, 32),
            'severity' => $severity,
        ];
    }

    /**
     * high by default (SeverityClassifier, WALLET_BALANCE floor); critical when money may already have
     * been paid and still be held (a debit on a rejected withdrawal, or duplicate debits).
     *
     * @param  array<string,mixed>  $evidence
     */
    private function severityFor(array $evidence, bool $rejectedWithDebit, bool $duplicateDebits): string
    {
        try {
            $severity = SeverityClassifier::fromConfig()->classify(
                self::CASE_TYPE,
                bcsub((string) $evidence['hold_amount'], (string) $evidence['withdrawal_amount'], 8),
                $evidence['asset_code'],
                null,
                'WALLET_BALANCE',
            );
        } catch (Throwable) {
            $severity = ReconciliationCase::SEVERITY_HIGH;
        }

        if (! in_array($severity, [ReconciliationCase::SEVERITY_HIGH, ReconciliationCase::SEVERITY_CRITICAL], true)) {
            $severity = ReconciliationCase::SEVERITY_HIGH;
        }

        return ($rejectedWithDebit || $duplicateDebits) ? ReconciliationCase::SEVERITY_CRITICAL : $severity;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    private function result(string $outcome, array $plan, ?int $holdId, ?int $caseId): array
    {
        return [
            'outcome' => $outcome,
            'branch' => $plan['decision'],
            'reason' => $plan['reason'],
            'withdrawal_id' => $plan['withdrawal_id'],
            'hold_id' => $holdId ?? $plan['hold_id'],
            'case_id' => $caseId,
            'evidence' => $plan['evidence'],
        ];
    }

    private function n(string $value): string
    {
        return bcadd($value, '0', 8);
    }

    /**
     * @param  array<string,mixed>  $ctx
     * @param  array<string,mixed>  $after
     * @param  array<string,mixed>|null  $before
     */
    private function writeAudit(string $action, string $entityId, int $actorId, string $correlationId, array $ctx, array $after, ?array $before): void
    {
        $this->audit->write(new FinancialAuditEntry(
            action: $action,
            entityType: 'wallet_hold',
            entityId: $entityId,
            actorId: $actorId > 0 ? $actorId : null,
            actorType: 'admin',
            beforeState: $before,
            afterState: $after + [
                'maker_id' => $ctx['maker_id'],
                'checker_id' => $ctx['checker_id'],
                'checker_reason' => $ctx['checker_reason'],
                'approval_request_id' => $ctx['approval_request_id'],
            ],
            reason: $ctx['checker_reason'] !== '' ? $ctx['checker_reason'] : null,
            correlationId: $correlationId,
            approvalReference: $ctx['approval_request_id'],
            streamId: 'wallet-hold-repair:'.now()->format('Y-m'),
        ));
    }

    private function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new HoldRepairException('repair_disabled', 'Withdrawal hold repair is disabled (fintech.wallet.withdrawal_holds.repair_enabled).');
        }
    }

    /** Phase 2B-3 (enforce only): nobody repairs a withdrawal of their own. */
    private function assertNotSelf(int $actorId, int $withdrawalUserId): void
    {
        if (config('fintech.governance.enforce', false) && $actorId === $withdrawalUserId) {
            throw new HoldRepairException('self_action_denied', 'Administrators cannot repair a hold on their own withdrawal while governance is enforced.');
        }
    }

    /**
     * Phase 2B-3 governance checks at execution, active ONLY while fintech.governance.enforce is true:
     *  - maker and checker are not the withdrawal owner (every branch);
     *  - branch A (the only branch that debits): the centralized WithdrawalApprovalPolicy::bindWallet runs on
     *    the locked wallet, and an amount above the large-withdrawal threshold needs the same APPROVED
     *    LARGE_WITHDRAWAL binding as a normal approval (LargeWithdrawalApproval).
     *
     * @param  array<string,mixed>  $plan
     */
    private function assertGoverned(array $plan, int $checkerId, int $makerId): void
    {
        if (! config('fintech.governance.enforce', false)) {
            return;
        }

        $withdrawal = WithdrawRequest::findOrFail((int) $plan['withdrawal_id']);
        $this->assertNotSelf($checkerId, (int) $withdrawal->user_id);
        $this->assertNotSelf($makerId, (int) $withdrawal->user_id);

        if ($plan['decision'] !== self::BRANCH_A) {
            return;
        }

        $approvalUserId = null;
        if (LargeWithdrawalApproval::exceedsThreshold($withdrawal)) {
            $matched = LargeWithdrawalApproval::findMatching($withdrawal);
            if ($matched === null) {
                throw new HoldRepairException('governance_denied', 'Governance approval (LARGE_WITHDRAWAL) is required to debit a large withdrawal through repair.');
            }
            $approvalUserId = ((array) $matched->payload)['user_id'];
        }

        $wallet = Wallet::find((int) $plan['evidence']['wallet_id']);
        if (Gate::forUser(User::find($checkerId))->denies('bindWallet', [$withdrawal, $wallet, $approvalUserId])) {
            throw new HoldRepairException('ownership_denied', 'Wallet ownership verification failed for this withdrawal.');
        }
    }

    private function assertAuthorized(int $userId): void
    {
        $user = User::find($userId);
        if ($user === null || ! $user->can('repair-wallet-hold')) {
            throw new HoldRepairException('not_authorized', 'The user does not hold the repair-wallet-hold permission.');
        }
    }
}
