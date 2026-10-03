<?php

namespace App\Http\Controllers\Api\Admin;

use App\Jobs\VerifyPayout;
use App\Models\Order;
use App\Models\ReconciliationCase;
use App\Models\RecoveryAction;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin controller for recovery actions (M13).
 *
 * Each action represents a discrete remediation step taken against a swap
 * order. All actions are audited with actor, reason, and outcome.
 *
 * Routes under /v1/admin/recovery-actions/
 */
class RecoveryActionsController
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    /**
     * GET /v1/admin/recovery-actions
     */
    public function index(Request $request): JsonResponse
    {
        $query = RecoveryAction::with(['order', 'requestedBy', 'reconciliationCase'])
            ->latest();

        if ($request->filled('order_uuid')) {
            $order = Order::where('uuid', $request->string('order_uuid'))->first();
            if ($order) $query->forOrder($order->id);
        }

        if ($request->filled('action_type')) {
            $query->where('action_type', $request->string('action_type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $actions = $query->paginate(50);

        return response()->json([
            'data' => $actions->map(fn ($a) => $this->format($a)),
            'meta' => [
                'current_page' => $actions->currentPage(),
                'last_page'    => $actions->lastPage(),
                'total'        => $actions->total(),
            ],
        ]);
    }

    /**
     * GET /v1/admin/recovery-actions/{action}
     */
    public function show(RecoveryAction $recoveryAction): JsonResponse
    {
        $recoveryAction->load(['order', 'requestedBy', 'reconciliationCase']);
        return response()->json($this->format($recoveryAction));
    }

    /**
     * POST /v1/admin/recovery-actions
     *
     * Create and immediately execute a recovery action.
     * The action is recorded then executed synchronously where possible
     * (jobs are dispatched for async actions).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_uuid'               => ['required', 'string'],
            'action_type'              => ['required', Rule::in(array_keys($this->actionDescriptions()))],
            'reason'                   => ['required', 'string', 'min:10', 'max:2000'],
            'reconciliation_case_uuid' => ['nullable', 'string'],
            'metadata'                 => ['nullable', 'array'],
            'target_status'            => ['nullable', 'string'], // for resume_from_hold
        ]);

        $order = Order::where('uuid', $data['order_uuid'])->first();
        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        $case = null;
        if (! empty($data['reconciliation_case_uuid'])) {
            $case = ReconciliationCase::where('uuid', $data['reconciliation_case_uuid'])->first();
        }

        $action = RecoveryAction::create([
            'order_id'                => $order->id,
            'reconciliation_case_id'  => $case?->id,
            'action_type'             => $data['action_type'],
            'status'                  => RecoveryAction::STATUS_PENDING,
            'requested_by'            => $request->user()->id,
            'reason'                  => $data['reason'],
            'provider_identifier'     => $order->quote?->selected_provider_identifier,
            'metadata'                => $data['metadata'] ?? [],
        ]);

        // Execute the action
        $result = $this->execute($action, $order, $data, $request->user()->id);

        return response()->json($this->format($action->fresh(['order', 'requestedBy'])), $result['status']);
    }

    /**
     * POST /v1/admin/recovery-actions/{action}/cancel
     */
    public function cancel(Request $request, RecoveryAction $recoveryAction): JsonResponse
    {
        if ($recoveryAction->isFinished()) {
            return response()->json(['message' => 'Action is already finished.'], 422);
        }

        $recoveryAction->cancel();

        return response()->json($this->format($recoveryAction->fresh()));
    }

    // ── Action execution ──────────────────────────────────────────────────────

    private function execute(RecoveryAction $action, Order $order, array $data, int $adminId): array
    {
        $action->markInProgress();

        try {
            $result = match ($action->action_type) {
                RecoveryAction::ACTION_RETRY_PAYOUT_VERIFICATION => $this->execRetryPayout($action, $order),
                RecoveryAction::ACTION_RESUME_FROM_HOLD          => $this->execResumeFromHold($action, $order, $data, $adminId),
                RecoveryAction::ACTION_RESUME_FROM_RECONCILIATION=> $this->execResumeFromReconciliation($action, $order, $data, $adminId),
                RecoveryAction::ACTION_VERIFY_PAYOUT             => $this->execVerifyPayout($action, $order, $adminId),
                RecoveryAction::ACTION_MARK_MANUAL_REVIEW        => $this->execMarkManualReview($action, $order),
                RecoveryAction::ACTION_CONTACT_PROVIDER          => $this->execContactProvider($action),
                RecoveryAction::ACTION_REQUEST_PROVIDER_REFUND   => $this->execRequestRefund($action, $order, $adminId),
                RecoveryAction::ACTION_MARK_REFUNDED             => $this->execMarkRefunded($action, $order, $adminId),
                RecoveryAction::ACTION_RETRY_PROVIDER_STATUS     => $this->execRetryStatus($action, $order),
                RecoveryAction::ACTION_FORCE_COMPLETE            => $this->execForceComplete($action, $order, $adminId),
                default => ['ok' => false, 'message' => "Unhandled action type: {$action->action_type}"],
            };
        } catch (\Throwable $e) {
            $action->markFailed($e->getMessage());
            return ['status' => 422];
        }

        if ($result['ok']) {
            $action->markCompleted($result['message'] ?? '');
            return ['status' => 201];
        }

        $action->markFailed($result['message'] ?? 'Action failed.');
        return ['status' => 422];
    }

    private function execRetryPayout(RecoveryAction $action, Order $order): array
    {
        if (! in_array($order->status, ['settlement_pending', 'payout_pending', 'reconciliation_required'], true)) {
            return ['ok' => false, 'message' => "Order status '{$order->status}' is not eligible for payout retry."];
        }
        VerifyPayout::dispatch($order->id);
        return ['ok' => true, 'message' => 'VerifyPayout job dispatched.'];
    }

    private function execResumeFromHold(RecoveryAction $action, Order $order, array $data, int $adminId): array
    {
        $target = $data['target_status'] ?? 'provider_execution_pending';
        try {
            $this->orderService->resumeFromHold($order, $target, 'admin', $adminId, $action->reason);
            return ['ok' => true, 'message' => "Order resumed to {$target}."];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function execResumeFromReconciliation(RecoveryAction $action, Order $order, array $data, int $adminId): array
    {
        $target = $data['target_status'] ?? 'settlement_pending';
        try {
            $this->orderService->resumeFromHold($order, $target, 'admin', $adminId, $action->reason);
            return ['ok' => true, 'message' => "Order resumed to {$target} from reconciliation_required."];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function execVerifyPayout(RecoveryAction $action, Order $order, int $adminId): array
    {
        // Manual admin override — marks payout as verified without on-chain check
        // This is for cases where VerifyPayout gave a false negative
        try {
            $settleTxid = $order->settlement_txid ?? ('ADMIN_VERIFIED_' . now()->timestamp);
            if ($order->canTransitionTo('payout_pending')) {
                $order = $this->orderService->markPayoutPending($order, $settleTxid, 'admin', $adminId);
            }
            if ($order->canTransitionTo('payout_verified')) {
                $order = $this->orderService->markPayoutVerified($order, $settleTxid, 'admin', $adminId,
                    ['manual_override' => true, 'recovery_action_uuid' => $action->uuid]);
            }
            if ($order->canTransitionTo('completed')) {
                $this->orderService->complete($order, $settleTxid, 'admin', $adminId);
            }
            return ['ok' => true, 'message' => "Payout manually verified. Order completed."];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function execMarkManualReview(RecoveryAction $action, Order $order): array
    {
        $action->update(['metadata' => array_merge($action->metadata ?? [], ['manual_review' => true])]);
        return ['ok' => true, 'message' => 'Order flagged for manual review.'];
    }

    private function execContactProvider(RecoveryAction $action): array
    {
        // Record only — no automated action
        return ['ok' => true, 'message' => 'Provider contact logged.'];
    }

    private function execRequestRefund(RecoveryAction $action, Order $order, int $adminId): array
    {
        try {
            $this->orderService->initiateRefund($order, $adminId, $action->reason);
            return ['ok' => true, 'message' => 'Refund initiated.'];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function execMarkRefunded(RecoveryAction $action, Order $order, int $adminId): array
    {
        try {
            $this->orderService->markRefunded($order, $adminId, $action->reason);
            return ['ok' => true, 'message' => 'Order marked as refunded.'];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function execRetryStatus(RecoveryAction $action, Order $order): array
    {
        \App\Jobs\SyncProviderStatuses::dispatch();
        return ['ok' => true, 'message' => 'SyncProviderStatuses dispatched.'];
    }

    private function execForceComplete(RecoveryAction $action, Order $order, int $adminId): array
    {
        // Requires explicit confirmation in metadata
        if (empty($action->metadata['confirmed'])) {
            return ['ok' => false, 'message' => 'force_complete requires metadata.confirmed=true.'];
        }
        $txid = $action->metadata['settlement_txid'] ?? ('FORCE_' . now()->timestamp);
        try {
            if ($order->canTransitionTo('payout_pending')) {
                $order = $this->orderService->markPayoutPending($order, $txid, 'admin', $adminId);
            }
            if ($order->canTransitionTo('payout_verified')) {
                $order = $this->orderService->markPayoutVerified($order, $txid, 'admin', $adminId);
            }
            if ($order->canTransitionTo('completed')) {
                $this->orderService->complete($order, $txid, 'admin', $adminId);
            }
            return ['ok' => true, 'message' => "Order force-completed with txid={$txid}."];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function actionDescriptions(): array
    {
        return [
            RecoveryAction::ACTION_RETRY_PROVIDER_STATUS      => 'Re-poll provider status',
            RecoveryAction::ACTION_RETRY_PAYOUT_VERIFICATION  => 'Re-dispatch VerifyPayout job',
            RecoveryAction::ACTION_RETRY_PROVIDER_REQUEST     => 'Re-create provider transaction',
            RecoveryAction::ACTION_REQUEST_PROVIDER_REFUND    => 'Initiate provider refund',
            RecoveryAction::ACTION_VERIFY_REFUND              => 'Verify refund on-chain',
            RecoveryAction::ACTION_VERIFY_PAYOUT              => 'Manually mark payout verified (override)',
            RecoveryAction::ACTION_RESUME_FROM_HOLD           => 'Resume from provider_hold',
            RecoveryAction::ACTION_RESUME_FROM_RECONCILIATION => 'Resume from reconciliation_required',
            RecoveryAction::ACTION_MARK_MANUAL_REVIEW         => 'Flag for manual review',
            RecoveryAction::ACTION_CONTACT_PROVIDER           => 'Log provider contact',
            RecoveryAction::ACTION_MARK_REFUNDED              => 'Mark refund as complete',
            RecoveryAction::ACTION_FORCE_COMPLETE             => 'Force-complete order (admin override)',
        ];
    }

    private function format(RecoveryAction $action): array
    {
        return [
            'id'                       => $action->id,
            'uuid'                     => $action->uuid,
            'order_uuid'               => $action->order?->uuid,
            'reconciliation_case_uuid' => $action->reconciliationCase?->uuid,
            'action_type'              => $action->action_type,
            'status'                   => $action->status,
            'requested_by'             => $action->requestedBy?->name,
            'reason'                   => $action->reason,
            'provider_identifier'      => $action->provider_identifier,
            'result'                   => $action->result,
            'metadata'                 => $action->metadata,
            'completed_at'             => $action->completed_at?->toIso8601String(),
            'created_at'               => $action->created_at->toIso8601String(),
        ];
    }
}
