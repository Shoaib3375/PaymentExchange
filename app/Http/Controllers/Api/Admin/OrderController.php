<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\OrderResource;
use App\Models\Order;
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
}
