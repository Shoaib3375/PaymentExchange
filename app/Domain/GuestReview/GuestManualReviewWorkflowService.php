<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\Order;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Services\OrderManualReviewService;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Operator workflow for guest orders in manual review (sign-off B).
 *
 * What this is NOT: it moves no money. "Refund" is a recorded manual case (recommendation, approval, and the
 * evidence of a refund executed outside this system). It never touches wallets, holds, the ledger, payouts
 * or provider APIs. Guest endpoints are not changed by it.
 *
 * Every action goes through perform(): permission check, row lock, idempotent self-edge (no write, no audit),
 * transition-map check (GuestReviewTransitionMap), separation-of-duties check, then the state change with its
 * transition row and audit entry in ONE transaction. A refused SoD attempt writes an audit row AFTER the rollback,
 * so the attempt is on record while state is unchanged.
 */
class GuestManualReviewWorkflowService
{
    /** action => [permission, category]. Categories drive the strict separation-of-duties rule. */
    public const ACTIONS = [
        'assign' => ['review-guest-manual-review', 'ops'],
        'review' => ['review-guest-manual-review', 'ops'],
        'escalate' => ['escalate-guest-manual-review', 'ops'],
        'compliance_decision' => ['decide-guest-compliance-hold', 'compliance'],
        'recommend_refund' => ['recommend-guest-refund', 'ops'],
        'approve_refund' => ['approve-guest-refund', 'finance'],
        'reject_refund' => ['approve-guest-refund', 'finance'],
        'record_refund' => ['record-guest-refund', 'finance'],
        'cancel' => ['cancel-guest-manual-review-order', 'ops'],
        'resolve' => ['resolve-guest-manual-review', 'ops'],
    ];

    private const DECISIONS = [
        'clear' => 'cleared',
        'hold' => 'compliance_hold',
        'report_escalate' => 'external_report_pending',
    ];

    public function __construct(private readonly GuestReviewAuditWriter $audit) {}

    // ── case creation and guest-side sync (hooked from OrderManualReviewService, flag ON only) ─────────

    public function open(Order $order, string $reasonCode): GuestReviewCase
    {
        return DB::transaction(function () use ($order, $reasonCode): GuestReviewCase {
            $opened = now();
            $inserted = DB::table('guest_review_cases')->insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'order_uuid' => $order->uuid,
                'state' => 'pending_review',
                'reason_code' => $reasonCode,
                'opened_at' => $opened,
                'initial_review_due_at' => $opened->copy()->addMinutes(max(1, (int) config('fintech.guest.manual_review.sla.initial_review_minutes', 60))),
                'resolution_due_at' => $opened->copy()->addMinutes(max(1, (int) config('fintech.guest.manual_review.sla.resolution_minutes', 1440))),
                'created_at' => $opened,
                'updated_at' => $opened,
            ]);

            $case = GuestReviewCase::where('order_uuid', $order->uuid)->firstOrFail();
            if ($inserted > 0) {
                $this->transitionRow($case, null, 'pending_review', null, 'system', $reasonCode, 'create', null);
                $this->audit->write('case.created', $order->uuid, null, 'system', $case->id, null, 'pending_review', $reasonCode, [
                    'initial_review_due_at' => $case->initial_review_due_at?->toIso8601String(),
                    'resolution_due_at' => $case->resolution_due_at?->toIso8601String(),
                ]);
            }

            return $case;
        });
    }

    /**
     * The guest cancelled their own order. Keeps the operator case in step (system actor) without changing the
     * guest endpoint, and links the refund_required reconciliation case when the guest-cancel path opened one.
     */
    public function onGuestCancelled(Order $order, ?ReconciliationCase $refundCase = null): void
    {
        DB::transaction(function () use ($order, $refundCase): void {
            $case = GuestReviewCase::where('order_uuid', $order->uuid)->lockForUpdate()->first();
            if (! $case || $case->state === 'cancelled') {
                return;
            }

            if ($refundCase !== null && $case->reconciliation_case_uuid === null) {
                $case->forceFill(['reconciliation_case_uuid' => $refundCase->uuid])->save();
            }

            $from = (string) $case->state;
            if (in_array($from, GuestReviewTransitionMap::GUEST_CANCEL_FROM, true)) {
                $case->forceFill(['state' => 'cancelled', 'resolved_at' => now()])->save();
                $this->transitionRow($case, $from, 'cancelled', null, 'system', 'GUEST_CANCELLED', 'guest_cancelled', null);
                $this->audit->write('case.guest_cancelled', $case->order_uuid, null, 'system', $case->id, $from, 'cancelled', 'GUEST_CANCELLED', null);
            } else {
                $this->audit->write('case.guest_cancelled', $case->order_uuid, null, 'system', $case->id, $from, null, 'GUEST_CANCELLED', ['state_kept' => true]);
            }
        });
    }

    // ── operator actions ─────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array{case: GuestReviewCase, unchanged: bool}
     *
     * @throws GuestReviewException
     */
    public function perform(string $action, string $caseUuid, User $actor, array $input = []): array
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new GuestReviewException(GuestReviewException::INVALID_INPUT, "Unknown action {$action}.", 422);
        }
        [$permission] = self::ACTIONS[$action];
        if (! $actor->can($permission)) {
            throw new GuestReviewException(GuestReviewException::FORBIDDEN, "Missing permission {$permission}.", 403);
        }

        try {
            return DB::transaction(fn (): array => $this->run($action, $caseUuid, $actor, $input));
        } catch (GuestReviewException $e) {
            // Write the attempt AFTER the rollback so it survives while state stays unchanged.
            if ($e->isSod() || $e->errorCode === GuestReviewException::REFUND_AMOUNT_MISMATCH) {
                try {
                    $this->audit->write(
                        $e->isSod() ? 'sod.violation_attempt' : 'refund.record_amount_mismatch',
                        $e->orderUuid ?? 'unknown',
                        (int) $actor->id,
                        $this->roleAtTime($actor, $permission),
                        $e->caseId,
                        $e->fromState,
                        null,
                        $e->errorCode,
                        ['attempted_action' => $action],
                    );
                } catch (\Throwable $auditError) {
                    Log::error('guest review attempt audit failed', ['error' => $auditError->getMessage()]);
                }
            }
            throw $e;
        }
    }

    /** @return array{case: GuestReviewCase, unchanged: bool} */
    private function run(string $action, string $caseUuid, User $actor, array $input): array
    {
        $note = GuestReviewNote::clean($input['note'] ?? null);
        $case = Str::isUuid($caseUuid) ? GuestReviewCase::where('uuid', $caseUuid)->lockForUpdate()->first() : null;
        if (! $case) {
            throw new GuestReviewException(GuestReviewException::NOT_FOUND, 'Guest review case not found.', 404);
        }

        $from = (string) $case->state;
        $role = $this->roleAtTime($actor, self::ACTIONS[$action][0]);
        $ctx = new class($case, $actor, $role, $from, $note, $input, $action)
        {
            public function __construct(
                public GuestReviewCase $case,
                public User $actor,
                public string $role,
                public string $from,
                public ?string $note,
                public array $input,
                public string $action,
            ) {}
        };

        try {
            return match ($action) {
                'assign' => $this->assign($ctx),
                'review' => $this->review($ctx),
                'escalate' => $this->escalate($ctx),
                'compliance_decision' => $this->complianceDecision($ctx),
                'recommend_refund' => $this->recommendRefund($ctx),
                'approve_refund' => $this->decideRefund($ctx, true),
                'reject_refund' => $this->decideRefund($ctx, false),
                'record_refund' => $this->recordRefund($ctx),
                'cancel' => $this->cancel($ctx),
                'resolve' => $this->resolve($ctx),
            };
        } catch (GuestReviewException $e) {
            $e->caseId = (int) $case->id;
            $e->orderUuid = (string) $case->order_uuid;
            $e->fromState = $from;
            $e->attemptedAction = $action;
            throw $e;
        }
    }

    // ── individual actions ──────────────────────────────────────────────────────────────────────────

    private function assign(object $c): array
    {
        $case = $c->case;
        if (GuestReviewTransitionMap::isTerminal($c->from)) {
            throw $this->invalid($c->from);
        }
        $assignee = $c->actor;
        if (isset($c->input['assignee_id']) && (int) $c->input['assignee_id'] !== (int) $c->actor->id) {
            $assignee = User::find((int) $c->input['assignee_id']);
            if (! $assignee || ! $assignee->can('review-guest-manual-review')) {
                throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'assignee_id must be a user who may review guest cases.', 422, ['field' => 'assignee_id']);
            }
        }
        if ((int) $case->reviewer_id === (int) $assignee->id) {
            return $this->unchanged($case);
        }
        $this->enforceSod($c);

        $case->forceFill([
            'reviewer_id' => $assignee->id,
            'reviewer_role' => $this->roleAtTime($assignee, 'review-guest-manual-review'),
            'assigned_at' => now(),
        ])->save();
        $this->audit->write('case.assign', $case->order_uuid, (int) $c->actor->id, $c->role, $case->id, $c->from, $c->from, null, [
            'assignee_id' => (int) $assignee->id,
        ]);

        return $this->changed($case);
    }

    private function review(object $c): array
    {
        return $this->move($c, 'in_review', GuestReviewNote::reasonCode($c->input['reason_code'] ?? null, false, 'REVIEW_STARTED'), function (GuestReviewCase $case) use ($c): array {
            return [
                'reviewer_id' => $c->actor->id,
                'reviewer_role' => $c->role,
                'first_reviewed_at' => $case->first_reviewed_at ?? now(),
            ];
        });
    }

    private function escalate(object $c): array
    {
        $reason = GuestReviewNote::reasonCode($c->input['reason_code'] ?? null, true);

        return $this->move($c, 'escalated_compliance', $reason, fn () => [
            'escalated_by_id' => $c->actor->id,
            'escalated_by_role' => $c->role,
            'escalated_at' => now(),
            'escalation_reason_code' => $reason,
        ]);
    }

    private function complianceDecision(object $c): array
    {
        $decision = $c->input['decision'] ?? null;
        if (! is_string($decision) || ! isset(self::DECISIONS[$decision])) {
            throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'decision must be one of: '.implode(', ', array_keys(self::DECISIONS)).'.', 422, ['field' => 'decision']);
        }
        $reason = GuestReviewNote::reasonCode($c->input['reason_code'] ?? null, true);
        $ownerId = (int) $c->actor->id;
        if ($decision === 'report_escalate' && isset($c->input['owner_id']) && (int) $c->input['owner_id'] !== $ownerId) {
            $owner = User::find((int) $c->input['owner_id']);
            if (! $owner || ! $owner->can('decide-guest-compliance-hold')) {
                throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'owner_id must be a compliance user.', 422, ['field' => 'owner_id']);
            }
            $ownerId = (int) $owner->id;
        }

        return $this->move($c, self::DECISIONS[$decision], $reason, function () use ($c, $decision, $reason, $ownerId): array {
            $cols = [
                'compliance_decider_id' => $c->actor->id,
                'compliance_decider_role' => $c->role,
                'compliance_decision' => $decision,
                'compliance_decision_code' => $reason,
                'compliance_decided_at' => now(),
            ];
            if ($decision === 'report_escalate') {
                // A human-run external reporting procedure (defined by legal counsel). The system only records
                // that it is pending and who owns it. Nothing is filed or concluded here.
                $cols['external_report_owner_id'] = $ownerId;
                $cols['external_report_owner_role'] = 'compliance_officer';
            }

            return $cols;
        }, ['decision' => $decision]);
    }

    private function recommendRefund(object $c): array
    {
        $in = $c->input;
        $asset = strtoupper(trim((string) ($in['asset'] ?? '')));
        $network = trim((string) ($in['network'] ?? ''));
        $reason = (string) ($in['reason_code'] ?? '');
        $destination = trim((string) ($in['destination'] ?? ''));
        if (preg_match('/^[A-Z0-9]{2,32}$/', $asset) !== 1) {
            throw $this->field('asset', 'asset must be 2 to 32 letters or digits.');
        }
        if (preg_match('/^[A-Za-z0-9_\-]{2,64}$/', $network) !== 1) {
            throw $this->field('network', 'network must be 2 to 64 letters, digits, "_" or "-".');
        }
        if (! in_array($reason, GuestReviewNote::REFUND_REASONS, true)) {
            throw $this->field('reason_code', 'reason_code must be one of: '.implode(', ', GuestReviewNote::REFUND_REASONS).'.');
        }
        $amount = $this->amount($in['amount'] ?? null, 'amount');
        if ($destination === '' || preg_match('/^\S{10,128}$/', $destination) !== 1) {
            throw $this->field('destination', 'destination is required (10 to 128 characters, no spaces). Only a keyed hash and the last 4 characters are stored.');
        }

        return $this->move($c, 'refund_recommended', $reason, function (GuestReviewCase $case) use ($c, $asset, $network, $amount, $reason, $destination): array {
            $order = Order::where('uuid', $case->order_uuid)->first();
            if ($order === null) {
                throw $this->field('order', 'The order for this case no longer exists.');
            }
            // The refund_required reconciliation case must exist so that recording the refund can close it.
            $recon = app(OrderManualReviewService::class)->ensureRefundReviewCase($order, 'OPERATOR_REFUND_RECOMMENDED', 'medium');

            return [
                // A new recommendation replaces any earlier (rejected) one. The earlier values stay in the audit trail.
                'refund_approver_id' => null, 'refund_approver_role' => null, 'refund_decision_code' => null, 'refund_decided_at' => null,
                'refund_recorded_by_id' => null, 'refund_recorded_by_role' => null, 'refund_external_tx_ref' => null,
                'refund_executed_amount' => null, 'refund_recorded_at' => null,
                'refund_asset' => $asset,
                'refund_network' => $network,
                'refund_amount' => $amount,
                'refund_destination_hash' => hash_hmac('sha256', $destination, hash_hmac('sha256', 'guest_review_refund_destination', (string) config('app.key'))),
                'refund_destination_last4' => mb_substr($destination, -4),
                'refund_reason_code' => $reason,
                'refund_recommended_by_id' => $c->actor->id,
                'refund_recommended_by_role' => $c->role,
                'refund_recommended_at' => now(),
                'reconciliation_case_uuid' => $recon->uuid,
            ];
        }, ['asset' => $asset, 'network' => $network, 'amount' => self::dec($amount)]);
    }

    private function decideRefund(object $c, bool $approve): array
    {
        $reason = GuestReviewNote::reasonCode($c->input['reason_code'] ?? null, true);
        $to = $approve ? 'refund_approved' : 'refund_rejected';

        return $this->move($c, $to, $reason, fn () => [
            'refund_approver_id' => $c->actor->id,
            'refund_approver_role' => $c->role,
            'refund_decision_code' => $reason,
            'refund_decided_at' => now(),
        ]);
    }

    private function recordRefund(object $c): array
    {
        $case = $c->case;
        $txRef = trim((string) ($c->input['tx_ref'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_\-:.]{6,128}$/', $txRef) !== 1) {
            throw $this->field('tx_ref', 'tx_ref (external transaction reference) must be 6 to 128 characters: letters, digits, "_", "-", ":" or ".".');
        }
        $executed = $this->amount($c->input['executed_amount'] ?? null, 'executed_amount');

        if ($c->from === 'refund_recorded') {
            // Natural-key idempotency: the same evidence again is a no-op, different evidence is refused.
            if ($case->refund_external_tx_ref === $txRef && bccomp((string) $case->refund_executed_amount, $executed, 8) === 0) {
                return $this->unchanged($case);
            }
            throw new GuestReviewException(GuestReviewException::ALREADY_RECORDED_DIFFERENTLY, 'A refund was already recorded for this case with different evidence.', 422);
        }
        if ($c->from === 'refund_approved') {
            $this->enforceSod($c);
            if (DB::table('guest_review_cases')->where('refund_external_tx_ref', $txRef)->where('id', '<>', $case->id)->exists()) {
                throw new GuestReviewException(GuestReviewException::TX_REF_DUPLICATE, 'This external transaction reference is already recorded on another case.', 422);
            }
            if (bccomp($executed, (string) $case->refund_amount, 8) !== 0) {
                throw new GuestReviewException(
                    GuestReviewException::REFUND_AMOUNT_MISMATCH,
                    'The executed amount does not equal the approved amount. Revoke the approval (reject_refund) and recommend and approve the corrected amount.',
                    422,
                    ['approved_amount' => self::dec((string) $case->refund_amount), 'executed_amount' => self::dec($executed)],
                );
            }
        }

        return $this->move($c, 'refund_recorded', 'REFUND_RECORDED', function (GuestReviewCase $case) use ($c, $txRef, $executed): array {
            $closed = $this->closeReconciliationCase($case, (int) $c->actor->id);

            return [
                'refund_recorded_by_id' => $c->actor->id,
                'refund_recorded_by_role' => $c->role,
                'refund_external_tx_ref' => $txRef,
                'refund_executed_amount' => $executed,
                'refund_recorded_at' => now(),
            ] + ['__audit' => ['tx_ref_sha256' => hash('sha256', $txRef), 'executed_amount' => self::dec($executed), 'reconciliation_case_closed' => $closed]];
        });
    }

    private function cancel(object $c): array
    {
        $case = $c->case;
        if ($c->from === 'cancelled') {
            return $this->unchanged($case);
        }
        $this->requireFromOrInvalid($c, ['in_review', 'cancel_requested']);
        $this->enforceSod($c);

        $order = Order::where('uuid', $case->order_uuid)->lockForUpdate()->first();
        if ($order === null) {
            throw new GuestReviewException(GuestReviewException::ORDER_NOT_CANCELLABLE, 'The order for this case no longer exists.', 422);
        }

        if ($c->from === 'in_review') {
            $case->forceFill(['state' => 'cancel_requested', 'cancel_requested_by_id' => $c->actor->id, 'cancel_requested_by_role' => $c->role, 'cancel_requested_at' => now()])->save();
            $this->transitionRow($case, 'in_review', 'cancel_requested', (int) $c->actor->id, $c->role, 'OPERATOR_CANCEL', 'cancel', $c->note);
        }

        // Reuse the existing cancel path unchanged. No provider API call is made: a provider-side cancel is a
        // manual step that the operator performs and records in a note.
        if ($order->status !== 'cancelled') {
            try {
                app(OrderService::class)->cancel($order, 'admin', (int) $c->actor->id, 'Cancelled by operator during manual review.');
            } catch (InvalidArgumentException $e) {
                throw new GuestReviewException(GuestReviewException::ORDER_NOT_CANCELLABLE, $e->getMessage(), 422);
            }
        }

        $linked = false;
        if ($this->fundsMayHaveBeenReceived($order)) {
            $recon = app(OrderManualReviewService::class)->ensureRefundReviewCase($order->fresh() ?? $order, 'OPERATOR_CANCELLED_REVIEW_ORDER', 'medium');
            $case->reconciliation_case_uuid = $recon->uuid;
            $linked = true;
        }

        $case->forceFill(['state' => 'cancelled', 'resolved_at' => now()])->save();
        $this->transitionRow($case, 'cancel_requested', 'cancelled', (int) $c->actor->id, $c->role, 'OPERATOR_CANCEL', 'cancel', $c->note);
        $this->audit->write('case.cancel', $case->order_uuid, (int) $c->actor->id, $c->role, $case->id, $c->from, 'cancelled', 'OPERATOR_CANCEL', [
            'note_length' => $c->note === null ? 0 : mb_strlen($c->note),
            'refund_review_case_linked' => $linked,
        ]);

        return $this->changed($case);
    }

    private function resolve(object $c): array
    {
        $case = $c->case;
        if ($c->from === 'resolved_release') {
            return $this->unchanged($case);
        }
        $this->requireFromOrInvalid($c, ['in_review', 'cleared']);

        return $this->move($c, 'resolved_release', 'RESOLVED_RELEASE', function (GuestReviewCase $case): array {
            $order = Order::where('uuid', $case->order_uuid)->lockForUpdate()->first();
            if ($order === null || $order->user_id !== null || $order->status !== 'awaiting_deposit') {
                throw new GuestReviewException(GuestReviewException::ORDER_NOT_RESOLVABLE, 'The order is not an awaiting-deposit guest order.', 422);
            }
            // Read-only check. The address is never changed or fabricated here.
            $address = is_string($order->deposit_address) ? trim($order->deposit_address) : '';
            if ($address === '' || preg_match('/\s/', $address) === 1 || strlen($address) > 255) {
                throw new GuestReviewException(GuestReviewException::NO_DEPOSIT_ADDRESS, 'The order has no valid deposit address yet. The pending-verification state is kept.', 422);
            }
            // Additive marker only; OrderManualReviewService::isInReview() reads it. Query builder on purpose (no model event).
            DB::table('orders')->where('id', $order->id)->whereNull('manual_review_resolved_at')->update(['manual_review_resolved_at' => now()]);

            return [];
        }, [], resolvedBy: true);
    }

    // ── core ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Idempotent self-edge, map check, SoD check, then apply columns + transition row + audit.
     *
     * @param  callable(GuestReviewCase): array<string, mixed>  $columns  may carry '__audit' extra metadata
     * @param  array<string, mixed>  $auditMeta
     * @return array{case: GuestReviewCase, unchanged: bool}
     */
    private function move(object $c, string $to, ?string $reason, callable $columns, array $auditMeta = [], bool $resolvedBy = false): array
    {
        $case = $c->case;
        if ($c->from === $to) {
            return $this->unchanged($case);
        }
        if (! GuestReviewTransitionMap::canMove($c->from, $to)) {
            throw $this->invalid($c->from);
        }
        $this->enforceSod($c);

        $cols = $columns($case);
        $extra = $cols['__audit'] ?? [];
        unset($cols['__audit']);
        if ($resolvedBy) {
            $cols['resolved_by_id'] = $c->actor->id;
            $cols['resolved_by_role'] = $c->role;
        }
        $cols['state'] = $to;
        if (GuestReviewTransitionMap::isTerminal($to)) {
            $cols['resolved_at'] = now();
        }
        $case->forceFill($cols)->save();

        $this->transitionRow($case, $c->from, $to, (int) $c->actor->id, $c->role, $reason, $c->action, $c->note);
        $this->audit->write('case.'.$c->action, $case->order_uuid, (int) $c->actor->id, $c->role, $case->id, $c->from, $to, $reason, $auditMeta + $extra + [
            'note_length' => $c->note === null ? 0 : mb_strlen($c->note),
        ]);

        return $this->changed($case);
    }

    /**
     * Separation of duties. Always on (also enforced by DB CHECK constraints where a column exists):
     *   R1 recommender != approver/rejecter   R2 approver != recorder
     *   R3 escalator != compliance decider    R4 compliance decider != refund approver (both directions)
     * With fintech.guest.manual_review.sod.strict (default true) additionally R5: one person cannot act in two of the
     * three duty groups (operations, compliance, finance) on the same case. This reads per-case actor history from the
     * audit trail, not role names, so it holds for users who hold several roles.
     */
    private function enforceSod(object $c): void
    {
        $case = $c->case;
        $me = (int) $c->actor->id;
        $by = $this->historyByAction($case);
        $did = fn (string ...$actions): bool => (bool) array_filter($actions, fn (string $a): bool => in_array($me, $by[$a] ?? [], true));

        switch ($c->action) {
            case 'approve_refund':
            case 'reject_refund':
                if ($did('recommend_refund') || (int) $case->refund_recommended_by_id === $me) {
                    throw $this->sod(GuestReviewException::SOD_RECOMMENDER_IS_APPROVER, 'The person who recommended the refund cannot decide it.');
                }
                if ($did('compliance_decision') || (int) $case->compliance_decider_id === $me) {
                    throw $this->sod(GuestReviewException::SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER, 'The compliance decider on this case cannot decide the refund.');
                }
                break;
            case 'record_refund':
                if ($did('approve_refund') || (int) $case->refund_approver_id === $me) {
                    throw $this->sod(GuestReviewException::SOD_APPROVER_IS_RECORDER, 'The person who approved the refund cannot record its execution.');
                }
                break;
            case 'compliance_decision':
                if ($did('escalate') || (int) $case->escalated_by_id === $me) {
                    throw $this->sod(GuestReviewException::SOD_ESCALATOR_IS_COMPLIANCE_DECIDER, 'The person who escalated this case cannot decide it as compliance officer.');
                }
                if ($did('approve_refund', 'reject_refund') || (int) $case->refund_approver_id === $me) {
                    throw $this->sod(GuestReviewException::SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER, 'A refund approver on this case cannot make the compliance decision.');
                }
                break;
        }

        if ((bool) config('fintech.guest.manual_review.sod.strict', true)) {
            $mine = $this->categoriesOf($me, $by);
            $mine[self::ACTIONS[$c->action][1]] = true;
            if (count($mine) > 1) {
                throw $this->sod(GuestReviewException::SOD_CONFLICTING_CASE_ROLES, 'One person cannot act as operations reviewer, compliance officer and finance approver on the same case.');
            }
        }
    }

    /** @return array<string, list<int>> action => distinct actor ids, from successful audited actions only */
    private function historyByAction(GuestReviewCase $case): array
    {
        $actions = array_map(fn (string $a): string => 'case.'.$a, array_keys(self::ACTIONS));
        $rows = DB::table('guest_review_audit_entries')
            ->where('case_id', $case->id)->whereIn('action', $actions)->whereNotNull('actor_id')
            ->get(['actor_id', 'action']);

        $by = [];
        foreach ($rows as $r) {
            $by[substr((string) $r->action, 5)][] = (int) $r->actor_id;
        }

        return array_map('array_values', array_map('array_unique', $by));
    }

    /** @param  array<string, list<int>>  $by @return array<string, true> */
    private function categoriesOf(int $userId, array $by): array
    {
        $cats = [];
        foreach ($by as $action => $ids) {
            if (in_array($userId, $ids, true)) {
                $cats[self::ACTIONS[$action][1]] = true;
            }
        }

        return $cats;
    }

    private function requireFromOrInvalid(object $c, array $allowedFrom): void
    {
        if (! in_array($c->from, $allowedFrom, true)) {
            throw $this->invalid($c->from);
        }
    }

    private function invalid(string $from): GuestReviewException
    {
        return new GuestReviewException(
            GuestReviewException::INVALID_TRANSITION,
            "This action is not allowed while the case is in '{$from}'.",
            422,
            ['current_state' => $from, 'allowed' => GuestReviewTransitionMap::allowedFrom($from)],
        );
    }

    private function sod(string $code, string $message): GuestReviewException
    {
        return new GuestReviewException($code, $message, 403, ['rule' => $code]);
    }

    private function field(string $field, string $message): GuestReviewException
    {
        return new GuestReviewException(GuestReviewException::INVALID_INPUT, $message, 422, ['field' => $field]);
    }

    /** @return array{case: GuestReviewCase, unchanged: bool} */
    private function unchanged(GuestReviewCase $case): array
    {
        return ['case' => $case, 'unchanged' => true];
    }

    /** @return array{case: GuestReviewCase, unchanged: bool} */
    private function changed(GuestReviewCase $case): array
    {
        return ['case' => $case->fresh() ?? $case, 'unchanged' => false];
    }

    private function transitionRow(GuestReviewCase $case, ?string $from, string $to, ?int $actorId, string $role, ?string $reason, string $action, ?string $note): void
    {
        DB::table('guest_review_transitions')->insert([
            'case_id' => $case->id,
            'order_uuid' => $case->order_uuid,
            'from_state' => $from,
            'to_state' => $to,
            'actor_id' => $actorId,
            'actor_role' => $role,
            'reason_code' => $reason,
            'action' => $action,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    private function roleAtTime(User $user, string $permission): string
    {
        foreach ($user->roles as $role) {
            if ($role->hasPermissionTo($permission)) {
                return (string) $role->name;
            }
        }

        return $user->roles->first()?->name ?? 'direct_permission';
    }

    /** Positive decimal string with at most 18 fraction digits (BCMath-safe). */
    private function amount(mixed $value, string $field): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || preg_match('/^\d{1,20}(\.\d{1,18})?$/', $value) !== 1 || bccomp($value, '0', 18) <= 0) {
            throw $this->field($field, "{$field} must be a positive decimal string (up to 18 fraction digits).");
        }

        return $value;
    }

    /** Decimal string without trailing zeros. */
    public static function dec(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** Funds may have been received when the provider executed, or a deposit was seen (existing refund_required logic). */
    private function fundsMayHaveBeenReceived(Order $order): bool
    {
        return ! empty($order->provider_execution_id)
            || ! empty($order->deposit_txid)
            || DB::table('blockchain_deposits')->where('order_id', $order->id)->exists();
    }

    /**
     * Closes the linked refund_required reconciliation case through its own transition map (never edits balances).
     * Already-closed cases are left alone (idempotent). Returns whether this call closed it.
     */
    private function closeReconciliationCase(GuestReviewCase $case, int $actorId): bool
    {
        if ($case->reconciliation_case_uuid === null) {
            return false;
        }
        $recon = ReconciliationCase::where('uuid', $case->reconciliation_case_uuid)->lockForUpdate()->first();
        if (! $recon || $recon->isResolved() || ! $recon->canTransitionTo(ReconciliationCase::STATUS_RESOLVED)) {
            return false;
        }
        $recon->update([
            'status' => ReconciliationCase::STATUS_RESOLVED,
            'resolution' => 'Refund executed outside this system and recorded in guest review case '.$case->uuid.'. No balance was changed by this record.',
            'resolved_by' => $actorId,
            'resolved_at' => now(),
        ]);

        return true;
    }
}
