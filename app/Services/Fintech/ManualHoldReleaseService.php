<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Exceptions\Fintech\ManualHoldReleaseException;
use App\Models\ApprovalRequest;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Support\Fintech\AuditActivationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Maker-checker manual release of a STRANDED withdrawal hold (Phase 2, owner decision 4).
 *
 * Direct database edits are never an operational release mechanism. A release is valid only for
 * an ACTIVE withdrawal hold whose withdrawal is missing or rejected (terminal, not approved).
 * A hold on a still-pending withdrawal must be released by rejecting the withdrawal; a hold on an
 * approved/processing/completed withdrawal is refused here: it goes through the hold repair procedure
 * (fintech:withdrawal-holds-repair dry-run, then a HOLD_REPAIR maker-checker approval; runbook section 8).
 *
 * Maker != checker is enforced by ApprovalRequestService (service level) and the
 * chk_maker_checker_differ DB constraint. Execution runs in ONE transaction with the approval
 * decision, the hold release (HoldService::release) and the audit row; any failure rolls all back.
 */
final class ManualHoldReleaseService
{
    public const OPERATION = 'MANUAL_HOLD_RELEASE';

    public function __construct(
        private readonly ApprovalRequestService $approvals,
        private readonly HoldService $holds,
        private readonly FinancialAuditWriter $audit,
    ) {}

    /** Maker action. Validates, then files the approval request. Moves no money. */
    public function submit(int $makerId, int $holdId, int $withdrawalId, string $withdrawalReference, string $reason): ApprovalRequest
    {
        $reason = trim($reason);
        $min = (int) config('fintech.wallet.withdrawal_holds.manual_release_min_reason_length', 10);
        if (mb_strlen($reason) < $min) {
            throw new ManualHoldReleaseException('reason_required', "A reason of at least {$min} characters is required.");
        }
        if (trim($withdrawalReference) === '') {
            throw new ManualHoldReleaseException('reference_required', 'The withdrawal reference is required.');
        }

        AuditActivationGate::assertSatisfied('manual_hold_release');

        $hold = WalletHold::find($holdId);
        $withdrawal = WithdrawRequest::find($withdrawalId);
        $this->assertEligible($hold, $withdrawal, $withdrawalId, $withdrawalReference);
        $this->assertNotSelf($makerId, $hold);

        $alreadyPending = ApprovalRequest::where('operation_type', self::OPERATION)
            ->where('maker_id', $makerId)
            ->where('status', 'PENDING')
            ->exists();
        if ($alreadyPending) {
            throw new ManualHoldReleaseException('pending_request_exists', 'You already have a pending manual hold release request.');
        }

        return $this->approvals->submit(
            self::OPERATION,
            $makerId,
            [
                'hold_id' => $holdId,
                'withdrawal_id' => $withdrawalId,
                'withdrawal_reference' => $withdrawalReference,
                'reason' => $reason,
            ],
            now()->addHours(24),
            true,
        );
    }

    /**
     * Checker action: approve AND execute atomically.
     *
     * @throws \DomainException maker==checker, not pending, step-up missing, or ManualHoldReleaseException
     */
    public function approveAndExecute(string $requestId, int $checkerId, string $reason, ?string $stepUpToken = null): ApprovalRequest
    {
        AuditActivationGate::assertSatisfied('manual_hold_release');

        return DB::transaction(function () use ($requestId, $checkerId, $reason, $stepUpToken) {
            $request = ApprovalRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();
            if ($request->operation_type !== self::OPERATION) {
                throw new ManualHoldReleaseException('wrong_operation_type', 'This is not a manual hold release request.');
            }

            // Refuses checker == maker, a non-PENDING request (idempotent: a repeat fails here) and missing step-up.
            $approved = $this->approvals->approve($requestId, $checkerId, $reason, $stepUpToken);

            $payload = (array) $approved->payload;
            $holdId = (int) ($payload['hold_id'] ?? 0);
            $withdrawalId = (int) ($payload['withdrawal_id'] ?? 0);
            $reference = (string) ($payload['withdrawal_reference'] ?? '');

            // Lock order: withdraw_requests -> wallets -> balance_holds (wallet kind). The wallet id is immutable on a hold.
            $holdRaw = WalletHold::find($holdId);
            $withdrawal = WithdrawRequest::whereKey($withdrawalId)->lockForUpdate()->first();
            if ($holdRaw !== null) {
                DB::table('wallets')->where('id', $holdRaw->wallet_id)->lockForUpdate()->first();
            }
            $hold = $holdRaw === null ? null : WalletHold::whereKey($holdId)->lockForUpdate()->first();

            // Re-check eligibility under the locks; the state may have changed since submission.
            $this->assertEligible($hold, $withdrawal, $withdrawalId, $reference);
            $this->assertNotSelf($checkerId, $hold);

            $before = (string) $hold->state;
            $correlationId = (string) Str::uuid();
            $released = $this->holds->release(
                (int) $hold->id,
                'Manual release approved: request '.$approved->id,
                $checkerId,
                $correlationId,
            );

            $this->audit->write(new FinancialAuditEntry(
                action: 'wallet_hold.manual_release',
                entityType: 'wallet_hold',
                entityId: (string) $hold->id,
                actorId: $checkerId,
                actorType: 'admin',
                beforeState: ['state' => $before, 'amount' => (string) $hold->amount],
                afterState: [
                    'state' => (string) $released->state,
                    'withdrawal_id' => $withdrawalId,
                    'withdrawal_reference' => $reference,
                    'withdrawal_status' => $withdrawal?->status,
                    'maker_id' => (int) $approved->maker_id,
                    'checker_id' => $checkerId,
                    'maker_reason' => (string) ($payload['reason'] ?? ''),
                    'checker_reason' => $reason,
                    'approval_request_id' => (string) $approved->id,
                ],
                reason: $reason,
                correlationId: $correlationId,
                approvalReference: (string) $approved->id,
                streamId: 'wallet-hold-release:'.now()->format('Y-m'),
            ));

            return $approved;
        });
    }

    /**
     * Phase 2B-3 (governance, enforce only): neither the maker nor the checker may release a hold on
     * their own wallet. No-op while fintech.governance.enforce is false.
     *
     * @throws ManualHoldReleaseException
     */
    private function assertNotSelf(int $actorId, ?WalletHold $hold): void
    {
        if ($hold !== null && config('fintech.governance.enforce', false) && (int) $hold->user_id === $actorId) {
            throw new ManualHoldReleaseException('self_action_denied', 'Administrators cannot release a hold on their own wallet while governance is enforced.');
        }
    }

    /** @throws ManualHoldReleaseException */
    private function assertEligible(?WalletHold $hold, ?WithdrawRequest $withdrawal, int $withdrawalId, string $reference): void
    {
        if ($hold === null) {
            throw new ManualHoldReleaseException('hold_not_found', 'The hold does not exist.');
        }
        if ($hold->reference_type !== WithdrawalHoldCoordinator::REFERENCE_TYPE || $hold->purpose !== WalletHold::PURPOSE_WITHDRAWAL) {
            throw new ManualHoldReleaseException('not_a_withdrawal_hold', 'Only withdrawal holds can be released here.');
        }
        if ((string) $hold->reference_id !== (string) $withdrawalId) {
            throw new ManualHoldReleaseException('reference_mismatch', 'The hold does not belong to the given withdrawal id.');
        }
        if ($withdrawal !== null && (string) $withdrawal->reference !== $reference) {
            throw new ManualHoldReleaseException('reference_mismatch', 'The withdrawal reference does not match.');
        }
        if (! in_array($hold->state, WalletHold::ACTIVE_STATES, true)) {
            throw new ManualHoldReleaseException('hold_not_active', 'The hold is not active; nothing to release.');
        }
        if ($withdrawal === null || in_array($withdrawal->status, ['rejected', 'cancelled', 'failed'], true)) {
            return;
        }
        if ($withdrawal->status === 'pending') {
            throw new ManualHoldReleaseException('reject_withdrawal_instead', 'The withdrawal is still pending. Reject the withdrawal to release its hold.');
        }

        throw new ManualHoldReleaseException('requires_finance_investigation', 'The withdrawal was already approved. Its hold should be settled; use the hold repair procedure (fintech:withdrawal-holds-repair dry-run, then a HOLD_REPAIR maker-checker approval; runbook section 8).');
    }
}
