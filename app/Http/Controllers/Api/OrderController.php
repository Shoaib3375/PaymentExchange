<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Quote;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer-facing Order controller.
 *
 * API contract (11_api_contracts.md):
 *   POST /v1/orders                — create an order from an accepted quote
 *   GET  /v1/orders                — list the user's orders
 *   GET  /v1/orders/{uuid}         — get order detail (includes deposit instructions)
 *   POST /v1/orders/{uuid}/cancel  — cancel a pending order
 */
class OrderController
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    /**
     * POST /v1/orders
     *
     * Create an order from an accepted quote.
     *
     * Request body (11_api_contracts.md):
     * {
     *   "quote_id":            "uuid-of-accepted-quote",
     *   "destination_address": "TYourWalletAddress...",
     *   "destination_memo":    null,          // optional, for networks that need a memo/tag
     *   "idempotency_key":     "unique-key"   // optional but strongly recommended
     * }
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'quote_id'            => ['required', 'string'],
            'destination_address' => ['required', 'string', 'max:200'],
            'destination_memo'    => ['nullable', 'string', 'max:100'],
            'idempotency_key'     => ['nullable', 'string', 'max:64'],
        ]);

        // Resolve the quote by its public UUID
        $quote = Quote::where('uuid', $data['quote_id'])->first();

        if (! $quote) {
            return response()->json([
                'code'    => 'QUOTE_NOT_FOUND',
                'message' => 'Quote not found.',
            ], 404);
        }

        if ($quote->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data['created_from_ip'] = $request->ip();

        try {
            $order = $this->orderService->createFromQuote($request->user(), $quote, $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => 'ORDER_INVALID',
                'message' => $e->getMessage(),
            ], 422);
        }

        $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($order), 201);
    }

    /**
     * GET /v1/orders
     *
     * List the authenticated user's orders (most recent first).
     */
    public function index(Request $request): JsonResponse
    {
        $orders = Order::forUser($request->user()->id)
            ->with(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => OrderResource::collection($orders->items()),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page'    => $orders->lastPage(),
                'total'        => $orders->total(),
            ],
        ]);
    }

    /**
     * GET /v1/orders/{order}
     *
     * Get order details, deposit instructions, and event history.
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($order));
    }

    /**
     * POST /v1/orders/{order}/cancel
     *
     * Cancel an order that is still awaiting a deposit.
     * Once a deposit has been detected, cancellation must go through admin.
     */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $cancelled = $this->orderService->cancel(
                order: $order,
                actorType: 'user',
                actorId: $request->user()->id,
                reason: $data['reason'] ?? 'Cancelled by customer.',
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => 'ORDER_NOT_CANCELLABLE',
                'message' => $e->getMessage(),
            ], 422);
        }

        $cancelled->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($cancelled));
    }
}
