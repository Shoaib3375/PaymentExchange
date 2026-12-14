<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\OutboxTableWriter;
use App\Models\ApprovalRequest;
use App\Exceptions\ApprovalBindingException;
use App\Models\User;
use App\Models\WithdrawRequest;
use App\Support\Fintech\AuditActivationGate;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FE-M09b: Maker-Checker approval workflow service.
 *
 * All state transitions are gated by shadow mode (fintech.governance.enforce).
 * The service itself is always usable — callers wire the gate externally when needed.
 *
 * Callbacks registered via registerCallback() are invoked after APPROVED transition
 * in approve() and emergencyOverride(). They receive the updated ApprovalRequest model.
 */
final class ApprovalRequestService
{
    /** @var array<string, callable> keyed by operation_type */
    private static array $callbacks = [];

    public function __construct(
        private readonly FinancialAuditWriter $audit,
        private readonly OutboxTableWriter $outbox,
        private readonly StepUpAuthService $stepUp,
    ) {}

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Submit a new approval request (maker action).
     */
    public function submit(
        string $type,
        int $makerId,
        array $payload,
        Carbon $expiresAt,
        bool $requiresStepUp = false,
    ): ApprovalRequest {
        AuditActivationGate::assertSatisfied('maker_checker');

        if ($type === 'LARGE_WITHDRAWAL') {
            $this->assertWithdrawalBinding($payload);
        }

        // Phase 2B-3 (O6): row, audit and outbox commit together (a savepoint inside a caller's transaction).
        return DB::transaction(function () use ($type, $makerId, $payload, $expiresAt, $requiresStepUp) {
            $request = ApprovalRequest::create([
                'id'               => (string) Str::uuid(),
                'operation_type'   => $type,
                'status'           => 'PENDING',
                'maker_id'         => $makerId,
                'payload'          => $payload,
                'requires_step_up' => $requiresStepUp,
                'expires_at'       => $expiresAt,
            ]);

            $this->writeAudit('approval_request.submitted', $request, $makerId, [
                'operation_type' => $type,
            ]);

            $this->dispatchOutbox('approval_request.submitted', $request);

            return $request;
        });
    }

    /**
     * Phase 2B-3: re-read the request under a row lock inside the caller's transaction, so the PENDING
     * check and the decision see committed state and concurrent decisions serialize.
     */
    private function lockRequest(string $requestId): ApprovalRequest
    {
        return ApprovalRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Approve a pending request (checker action).
     *
     * @throws DomainException if checker == maker, step-up invalid, or request not PENDING
     */
    public function approve(
        string $requestId,
        int $checkerId,
        string $reason,
        ?string $stepUpToken = null,
    ): ApprovalRequest {
        AuditActivationGate::assertSatisfied('maker_checker');

        // Phase 2B-3 (O6): status change, callback, audit and outbox commit or roll back together.
        return DB::transaction(function () use ($requestId, $checkerId, $reason, $stepUpToken) {
            $request = $this->lockRequest($requestId);

            $this->assertPending($request);

            if ($checkerId === (int) $request->maker_id) {
                throw new DomainException('Checker cannot be the same as the maker.');
            }

            if ($request->requires_step_up && config('fintech.governance.step_up.enabled', false)) {
                // stepUpToken is treated as sessionId in this context (the checker's session token)
                $valid = $this->stepUp->validate($checkerId, 'approve-maker-checker', $stepUpToken ?? '');
                if (! $valid) {
                    throw new DomainException('Step-up authentication required to approve this request.');
                }
            }

            $request->update([
                'status'          => 'APPROVED',
                'checker_id'      => $checkerId,
                'decided_at'      => now(),
                'decision_reason' => $reason,
            ]);

            $this->invokeCallback($request);

            $this->writeAudit('approval_request.approved', $request, $checkerId, [
                'reason' => $reason,
            ]);

            $this->dispatchOutbox('approval_request.approved', $request);

            return $request->refresh();
        });
    }

    /**
     * Reject a pending request (checker action).
     */
    public function reject(
        string $requestId,
        int $checkerId,
        string $reason,
    ): ApprovalRequest {
        AuditActivationGate::assertSatisfied('maker_checker');

        return DB::transaction(function () use ($requestId, $checkerId, $reason) {
            $request = $this->lockRequest($requestId);

            $this->assertPending($request);

            if ($checkerId === (int) $request->maker_id) {
                throw new DomainException('Checker cannot be the same as the maker.');
            }

            $request->update([
                'status'          => 'REJECTED',
                'checker_id'      => $checkerId,
                'decided_at'      => now(),
                'decision_reason' => $reason,
            ]);

            $this->writeAudit('approval_request.rejected', $request, $checkerId, [
                'reason' => $reason,
            ]);

            $this->dispatchOutbox('approval_request.rejected', $request);

            return $request->refresh();
        });
    }

    /**
     * Escalate a pending request to another user.
     *
     * @param string   $escalatedToId  String UUID or int (user id as string)
     * @param int|null $actorId        The user performing the escalation. When given it must
     *                                 not be the maker. The escalatee must never be the maker.
     *
     * @throws DomainException if actor or escalatee is the maker, or request not PENDING
     */
    public function escalate(
        string $requestId,
        string $escalatedToId,
        string $reason,
        ?int $actorId = null,
    ): ApprovalRequest {
        AuditActivationGate::assertSatisfied('maker_checker');

        return DB::transaction(function () use ($requestId, $escalatedToId, $reason, $actorId) {
            $request = $this->lockRequest($requestId);

            $this->assertPending($request);

            if ($actorId !== null && $actorId === (int) $request->maker_id) {
                throw new DomainException('Checker cannot be the same as the maker.');
            }

            if ((int) $escalatedToId === (int) $request->maker_id) {
                throw new DomainException('Cannot escalate a request to its own maker.');
            }

            $request->update([
                'status'          => 'ESCALATED',
                'escalated_to_id' => (int) $escalatedToId,
                'decision_reason' => $reason,
            ]);

            $this->writeAudit('approval_request.escalated', $request, (int) $request->maker_id, [
                'escalated_to_id' => $escalatedToId,
                'reason'          => $reason,
            ]);

            $this->dispatchOutbox('approval_request.escalated', $request);

            return $request->refresh();
        });
    }

    /**
     * Emergency override — bypasses normal checker flow.
     * Requires 'emergency-override' Spatie permission on the actor.
     *
     * @throws DomainException if actor lacks permission
     */
    public function emergencyOverride(
        string $requestId,
        int $actorId,
        string $reason,
    ): ApprovalRequest {
        AuditActivationGate::assertSatisfied('maker_checker');

        $actor = User::findOrFail($actorId);

        if (! $actor->hasPermissionTo('emergency-override')) {
            throw new DomainException("User {$actorId} does not have the 'emergency-override' permission.");
        }

        return DB::transaction(function () use ($requestId, $actorId, $reason) {
            $request = $this->lockRequest($requestId);

            // Phase 2B-3 (governance, enforce only): an override decides a PENDING request only. With
            // enforce off the override keeps today's behavior (no status precondition).
            if (config('fintech.governance.enforce', false)) {
                $this->assertPending($request);
            }

            $request->update([
                'status'             => 'APPROVED',
                'emergency_override' => true,
                'override_reason'    => $reason,
                'checker_id'         => $actorId,
                'decided_at'         => now(),
                'decision_reason'    => $reason,
            ]);

            $this->invokeCallback($request);

            // Write CRITICAL severity audit entry.
            // NOTE: FinancialAuditWriter does not accept a severity parameter. The
            // CRITICAL nature is encoded in the action string and afterState metadata.
            $this->writeAudit('approval_request.emergency_override', $request, $actorId, [
                'severity'        => 'CRITICAL',
                'override_reason' => $reason,
            ]);

            $this->dispatchOutbox('approval_request.emergency_override', $request, [
                'alert'    => 'CRITICAL',
                'actor_id' => $actorId,
                'reason'   => $reason,
            ]);

            return $request->refresh();
        });
    }

    /**
     * Expire all PENDING requests whose expires_at is in the past.
     *
     * @return int Count of expired records.
     */
    public function expireStale(): int
    {
        $stale = ApprovalRequest::where('status', 'PENDING')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;

        foreach ($stale as $stalePending) {
            // Phase 2B-3 (O6): one transaction per request; re-checked under the row lock so a request
            // decided meanwhile is not expired.
            $expired = DB::transaction(function () use ($stalePending): bool {
                $request = $this->lockRequest((string) $stalePending->id);
                if ($request->status !== 'PENDING') {
                    return false;
                }

                $request->update([
                    'status'     => 'EXPIRED',
                    'decided_at' => now(),
                ]);

                $this->writeAudit('approval_request.expired', $request, (int) $request->maker_id, [
                    'expired_at' => now()->toIso8601String(),
                ]);

                $this->dispatchOutbox('approval_request.expired', $request);

                return true;
            });

            if ($expired) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Register a callback to be invoked when a request of the given operation_type is approved.
     *
     * @param callable(ApprovalRequest): void $callback
     */
    public function registerCallback(string $type, callable $callback): void
    {
        self::$callbacks[$type] = $callback;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * LARGE_WITHDRAWAL requests must be bound to a specific, still-pending withdrawal:
     * withdrawal_id, user_id and amount are mandatory and must match the withdraw_request.
     * Amounts are compared as decimal strings with BCMath (no floats).
     *
     * @throws ApprovalBindingException
     */
    private function assertWithdrawalBinding(array $payload): void
    {
        foreach (['withdrawal_id', 'user_id', 'amount'] as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                throw new ApprovalBindingException("{$field}_required", "{$field} is required for LARGE_WITHDRAWAL approval requests.");
            }
        }

        foreach (['withdrawal_id', 'user_id'] as $field) {
            if (! is_int($payload[$field]) && ! (is_string($payload[$field]) && ctype_digit($payload[$field]))) {
                throw new ApprovalBindingException("{$field}_invalid", "{$field} must be a positive integer.");
            }
        }

        $amount = $payload['amount'];
        if (! is_string($amount) && ! is_int($amount)) {
            throw new ApprovalBindingException('amount_invalid', 'amount must be a decimal string.');
        }
        $amount = (string) $amount;
        if (! preg_match('/^\d+(\.\d{1,8})?$/', $amount) || bccomp($amount, '0', 8) <= 0) {
            throw new ApprovalBindingException('amount_invalid', 'amount must be a positive decimal string with at most 8 decimals.');
        }

        $withdrawal = WithdrawRequest::find((int) $payload['withdrawal_id']);
        if ($withdrawal === null) {
            throw new ApprovalBindingException('withdrawal_not_found', 'The referenced withdrawal request does not exist.');
        }

        if ((string) $withdrawal->user_id !== (string) (int) $payload['user_id']) {
            throw new ApprovalBindingException('withdrawal_owner_mismatch', 'The withdrawal request does not belong to the given user_id.');
        }

        if ($withdrawal->status !== 'pending') {
            throw new ApprovalBindingException('withdrawal_not_pending', 'Only pending withdrawals can be submitted for approval.');
        }

        if (bccomp($amount, (string) $withdrawal->amount, 8) !== 0) {
            throw new ApprovalBindingException('amount_mismatch', 'amount does not equal the withdrawal request amount.');
        }

        if (isset($payload['withdrawal_reference']) && (string) $payload['withdrawal_reference'] !== (string) $withdrawal->reference) {
            throw new ApprovalBindingException('withdrawal_reference_mismatch', 'withdrawal_reference does not match the withdrawal request.');
        }
    }

    private function assertPending(ApprovalRequest $request): void
    {
        if ($request->status !== 'PENDING') {
            throw new DomainException(
                "ApprovalRequest {$request->id} is not PENDING (current status: {$request->status})."
            );
        }
    }

    private function invokeCallback(ApprovalRequest $request): void
    {
        $type = $request->operation_type;
        if (isset(self::$callbacks[$type]) && is_callable(self::$callbacks[$type])) {
            (self::$callbacks[$type])($request);
        }
    }

    private function writeAudit(string $action, ApprovalRequest $request, int $actorId, array $afterState = []): void
    {
        // Gate on fintech.audit.enabled — FinancialAuditWriter already gates internally,
        // but we skip DTO construction if audit is explicitly disabled.
        if (! config('fintech.audit.enabled', false)) {
            return;
        }

        $this->audit->write(new FinancialAuditEntry(
            action:      $action,
            entityType:  ApprovalRequest::class,
            entityId:    $request->id,
            actorId:     $actorId,
            actorType:   'admin',
            afterState:  array_merge([
                'operation_type' => $request->operation_type,
                'status'         => $request->status,
            ], $afterState),
            requestId:     AuditContext::requestId(),
            correlationId: AuditContext::correlationId(),
            streamId:    'governance:' . now()->format('Y-m'),
        ));
    }

    private function dispatchOutbox(string $eventType, ApprovalRequest $request, array $extra = []): void
    {
        $this->outbox->write(
            eventType:  $eventType,
            entityType: 'approval_request',
            entityId:   $request->id,
            data:       array_merge([
                'approval_request_id' => $request->id,
                'operation_type'      => $request->operation_type,
                'status'              => $request->status,
                'maker_id'            => $request->maker_id,
            ], $extra),
        );
    }
}
