<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\OrderResource;
use App\Models\BlockchainDeposit;
use App\Models\BlockchainPayout;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Models\RecoveryAction;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Admin order management.
 *
 * Admins can view all orders, manually drive transitions that require
 * human review (risk_review → cleared, refunds, etc.), and inspect
 * the full event history.
 *
 * Per 13_admin_operations.md — manual completion/refund must require:
 *   reason, operator, approval where required, immutable audit event.
 */
class OrderController
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    /** GET /v1/admin/orders */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Order::with(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote'])
            ->latest();

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('risk_status')) {
            $query->where('risk_status', $request->string('risk_status'));
        }

        if ($request->filled('reconciliation_status')) {
            $query->where('reconciliation_status', $request->string('reconciliation_status'));
        }

        return OrderResource::collection($query->paginate(50));
    }

    /** GET /v1/admin/orders/{order} */
    public function show(Order $order): OrderResource
    {
        $order->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return new OrderResource($order);
    }

    /**
     * POST /v1/admin/orders/{order}/clear-risk
     *
     * Clear a risk_review order and proceed to provider execution.
     */
    public function clearRisk(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->orderService->clearRiskReview(
                $order,
                $request->user()->id,
                $data['reason'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    /**
     * POST /v1/admin/orders/{order}/refund
     *
     * Initiate a refund from a failed or cancelled order.
     * Requires explicit reason per 13_admin_operations.md.
     */
    public function refund(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason'   => ['required', 'string', 'max:500'],
            'metadata' => ['nullable', 'array'],
        ]);

        try {
            $updated = $this->orderService->initiateRefund(
                $order,
                $request->user()->id,
                $data['reason'],
                $data['metadata'] ?? [],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    /**
     * POST /v1/admin/orders/{order}/mark-refunded
     *
     * Mark refund as completed (funds have been returned to customer).
     */
    public function markRefunded(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason'   => ['required', 'string', 'max:500'],
            'metadata' => ['nullable', 'array'],
        ]);

        try {
            $updated = $this->orderService->markRefunded(
                $order,
                $request->user()->id,
                $data['reason'],
                $data['metadata'] ?? [],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    /**
     * POST /v1/admin/orders/{order}/fail
     *
     * Manually mark an order as failed with a required reason.
     */
    public function fail(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason'   => ['required', 'string', 'max:500'],
            'metadata' => ['nullable', 'array'],
        ]);

        try {
            $updated = $this->orderService->fail(
                $order,
                $data['reason'],
                'admin',
                $request->user()->id,
                $data['metadata'] ?? [],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    /**
     * POST /v1/admin/orders/{order}/cancel
     *
     * Admin cancellation of any cancellable order.
     */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->orderService->cancel(
                $order,
                'admin',
                $request->user()->id,
                $data['reason'],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    // ── M17 additional admin actions ──────────────────────────────────────────

    /**
     * POST /v1/admin/orders/{order}/retry-payout
     *
     * Re-dispatch VerifyPayout for an order stuck in settlement_pending
     * or payout_pending. Records a RecoveryAction for the audit trail.
     */
    public function retryPayout(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (! in_array($order->status, ['settlement_pending', 'payout_pending', 'reconciliation_required'], true)) {
            return response()->json([
                'code'    => 'TRANSITION_INVALID',
                'message' => "Order status '{$order->status}' is not eligible for payout retry.",
            ], 422);
        }

        \App\Jobs\VerifyPayout::dispatch($order->id);

        RecoveryAction::create([
            'order_id'            => $order->id,
            'action_type'         => RecoveryAction::ACTION_RETRY_PAYOUT_VERIFICATION,
            'status'              => RecoveryAction::STATUS_COMPLETED,
            'requested_by'        => $request->user()->id,
            'reason'              => $data['reason'] ?? 'Admin-initiated payout retry.',
            'provider_identifier' => $order->quote?->selected_provider_identifier,
            'result'              => 'VerifyPayout job dispatched.',
            'completed_at'        => now(),
        ]);

        return response()->json(['message' => 'VerifyPayout job dispatched.', 'order_status' => $order->status]);
    }

    /**
     * POST /v1/admin/orders/{order}/resume-from-hold
     *
     * Resume an order from provider_hold or reconciliation_required.
     */
    public function resumeFromHold(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason'        => ['required', 'string', 'max:500'],
            'target_status' => ['required', 'string', Rule::in(['provider_execution_pending', 'settlement_pending', 'payout_pending'])],
        ]);

        if (! $order->isOnHold()) {
            return response()->json([
                'code'    => 'TRANSITION_INVALID',
                'message' => "Order is in status '{$order->status}' — not on hold.",
            ], 422);
        }

        try {
            $updated = $this->orderService->resumeFromHold(
                $order,
                $data['target_status'],
                'admin',
                $request->user()->id,
                $data['reason'],
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        RecoveryAction::create([
            'order_id'        => $order->id,
            'action_type'     => RecoveryAction::ACTION_RESUME_FROM_HOLD,
            'status'          => RecoveryAction::STATUS_COMPLETED,
            'requested_by'    => $request->user()->id,
            'reason'          => $data['reason'],
            'result'          => "Resumed to {$data['target_status']}.",
            'completed_at'    => now(),
        ]);

        $updated->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($updated));
    }

    /**
     * POST /v1/admin/orders/{order}/mark-payout-verified
     *
     * Manually mark a payout as verified when VerifyPayout gave a false negative.
     * Requires explicit reason and admin confirmation.
     */
    public function markPayoutVerified(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'reason'         => ['required', 'string', 'min:20', 'max:2000'],
            'settlement_txid'=> ['nullable', 'string', 'max:200'],
        ]);

        if (! in_array($order->status, ['settlement_pending', 'payout_pending', 'reconciliation_required'], true)) {
            return response()->json([
                'code'    => 'TRANSITION_INVALID',
                'message' => "Order status '{$order->status}' cannot be manually payout-verified.",
            ], 422);
        }

        $txid = $data['settlement_txid'] ?? $order->settlement_txid ?? ('ADMIN_OVERRIDE_' . now()->timestamp);

        try {
            if ($order->canTransitionTo('payout_pending')) {
                $order = $this->orderService->markPayoutPending($order, $txid, 'admin', $request->user()->id);
            }
            if ($order->canTransitionTo('payout_verified')) {
                $order = $this->orderService->markPayoutVerified($order, $txid, 'admin', $request->user()->id, [
                    'manual_override' => true,
                    'admin_id'        => $request->user()->id,
                    'reason'          => $data['reason'],
                ]);
            }
            if ($order->canTransitionTo('completed')) {
                $order = $this->orderService->complete($order, $txid, 'admin', $request->user()->id);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'TRANSITION_INVALID', 'message' => $e->getMessage()], 422);
        }

        RecoveryAction::create([
            'order_id'        => $order->id,
            'action_type'     => RecoveryAction::ACTION_VERIFY_PAYOUT,
            'status'          => RecoveryAction::STATUS_COMPLETED,
            'requested_by'    => $request->user()->id,
            'reason'          => $data['reason'],
            'metadata'        => ['settlement_txid' => $txid, 'manual_override' => true],
            'result'          => 'Payout manually verified. Order completed.',
            'completed_at'    => now(),
        ]);

        $order->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($order));
    }

    /**
     * GET /v1/admin/orders/{order}/swap-timeline
     *
     * Consolidated swap timeline combining:
     *   - Order events (state transitions)
     *   - BlockchainDeposit records
     *   - ProviderExecution record
     *   - BlockchainPayout records
     *   - ReconciliationCase records
     *   - RecoveryAction records
     */
    public function swapTimeline(Order $order): JsonResponse
    {
        $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        $execution = ProviderExecution::where('order_id', $order->id)->first();
        $deposits  = BlockchainDeposit::where('order_id', $order->id)->get();
        $payouts   = BlockchainPayout::where('order_id', $order->id)->get();
        $cases     = ReconciliationCase::forOrder($order->id)->orderBy('created_at')->get();
        $actions   = RecoveryAction::forOrder($order->id)->orderBy('created_at')->get();

        return response()->json([
            'order' => [
                'uuid'                   => $order->uuid,
                'status'                 => $order->status,
                'sell_currency'          => $order->sellCurrency?->code,
                'buy_currency'           => $order->buyCurrency?->code,
                'sell_network'           => $order->sellNetwork?->identifier,
                'buy_network'            => $order->buyNetwork?->identifier,
                'sell_amount'            => (string) $order->sell_amount,
                'buy_amount'             => (string) $order->buy_amount,
                'destination_address'    => $order->destination_address,
                'deposit_address'        => $order->deposit_address,
                'deposit_txid'           => $order->deposit_txid,
                'settlement_txid'        => $order->settlement_txid,
                'provider'               => $order->quote?->selected_provider_identifier,
                'provider_execution_id'  => $order->provider_execution_id,
                'risk_status'            => $order->risk_status,
                'reconciliation_status'  => $order->reconciliation_status,
                'created_at'             => $order->created_at->toIso8601String(),
            ],
            'events' => $order->events->map(fn ($e) => [
                'from'       => $e->from_status,
                'to'         => $e->to_status,
                'actor_type' => $e->actor_type,
                'reason'     => $e->reason,
                'created_at' => $e->created_at->toIso8601String(),
            ]),
            'provider_execution' => $execution ? [
                'provider_execution_id' => $execution->provider_execution_id,
                'status'                => $execution->status,
                'executed_sell_amount'  => $execution->executed_sell_amount,
                'executed_buy_amount'   => $execution->executed_buy_amount,
                'settlement_txid'       => $execution->settlement_txid,
                'executed_at'           => $execution->executed_at?->toIso8601String(),
            ] : null,
            'blockchain_deposits' => $deposits->map(fn ($d) => [
                'tx_hash'          => $d->tx_hash,
                'network'          => $d->network_identifier,
                'currency'         => $d->currency_code,
                'received_amount'  => $d->received_amount,
                'expected_amount'  => $d->expected_amount,
                'confirmations'    => $d->confirmations,
                'required'         => $d->required_confirmations,
                'status'           => $d->status,
                'detected_at'      => $d->detected_at?->toIso8601String(),
            ]),
            'blockchain_payouts' => $payouts->map(fn ($p) => [
                'tx_hash'          => $p->tx_hash,
                'network'          => $p->network_identifier,
                'currency'         => $p->currency_code,
                'payout_address'   => $p->payout_address,
                'received_amount'  => $p->received_amount,
                'expected_amount'  => $p->expected_amount,
                'confirmations'    => $p->confirmations,
                'required'         => $p->required_confirmations,
                'status'           => $p->status,
                'address_verified' => $p->address_verified,
                'amount_verified'  => $p->amount_verified,
                'verified_at'      => $p->verified_at?->toIso8601String(),
            ]),
            'reconciliation_cases' => $cases->map(fn ($c) => [
                'uuid'           => $c->uuid,
                'case_type'      => $c->case_type,
                'severity'       => $c->severity,
                'status'         => $c->status,
                'description'    => $c->description,
                'expected_state' => $c->expected_state,
                'actual_state'   => $c->actual_state,
                'created_at'     => $c->created_at->toIso8601String(),
                'resolved_at'    => $c->resolved_at?->toIso8601String(),
            ]),
            'recovery_actions' => $actions->map(fn ($a) => [
                'uuid'        => $a->uuid,
                'action_type' => $a->action_type,
                'status'      => $a->status,
                'reason'      => $a->reason,
                'result'      => $a->result,
                'created_at'  => $a->created_at->toIso8601String(),
                'completed_at'=> $a->completed_at?->toIso8601String(),
            ]),
        ]);
    }

    /**
     * GET /v1/admin/orders/{order}/execution
     *
     * Return the raw ProviderExecution record for this order — including
     * the full raw_response from the provider for debugging.
     */
    public function execution(Order $order): JsonResponse
    {
        $execution = ProviderExecution::where('order_id', $order->id)
            ->with('provider')
            ->first();

        if (! $execution) {
            return response()->json(['message' => 'No provider execution found for this order.'], 404);
        }

        return response()->json([
            'id'                    => $execution->id,
            'order_uuid'            => $order->uuid,
            'provider'              => $execution->provider?->identifier,
            'provider_execution_id' => $execution->provider_execution_id,
            'status'                => $execution->status,
            'executed_sell_amount'  => $execution->executed_sell_amount,
            'executed_buy_amount'   => $execution->executed_buy_amount,
            'settlement_txid'       => $execution->settlement_txid,
            'executed_at'           => $execution->executed_at?->toIso8601String(),
            'created_at'            => $execution->created_at->toIso8601String(),
            'updated_at'            => $execution->updated_at->toIso8601String(),
            'raw_response'          => $execution->raw_response,
        ]);
    }
}
