<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\QuoteResource;
use App\Models\Quote;
use App\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer-facing quote controller.
 *
 * Implements the API contract from 11_api_contracts.md:
 *   POST  /v1/quotes          — request a new quote
 *   GET   /v1/quotes/{uuid}   — retrieve a quote by public UUID
 *   POST  /v1/quotes/{uuid}/accept — accept a quote (used by OrderController in Step 3)
 */
class QuoteController
{
    public function __construct(
        private readonly QuoteService $quoteService,
    ) {}

    /**
     * POST /v1/quotes
     *
     * Request a new time-limited quote for an asset conversion.
     *
     * Example request body (from 11_api_contracts.md):
     * {
     *   "sell_asset":    "USDT",
     *   "buy_asset":     "USDC",
     *   "sell_amount":   "1000",
     *   "sell_network":  "TRC20",
     *   "buy_network":   "ERC20"
     * }
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sell_asset'   => ['required', 'string', 'max:20'],
            'buy_asset'    => ['required', 'string', 'max:20'],
            'sell_amount'  => ['required', 'numeric', 'gt:0'],
            'sell_network' => ['nullable', 'string', 'max:20'],
            'buy_network'  => ['nullable', 'string', 'max:20'],
            'provider'     => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
        ]);

        try {
            // Route has no auth middleware: resolve a bearer token explicitly via the
            // sanctum guard. Null for guests — allowed.
            $quote = $this->quoteService->requestQuote($request->user('sanctum'), $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'       => 'QUOTE_INVALID',
                'message'    => $e->getMessage(),
                'request_id' => $request->header('X-Request-ID'),
            ], 422);
        }

        $quote->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        return response()->json(new QuoteResource($quote), 201);
    }

    /**
     * GET /v1/quotes/{quote}
     *
     * Retrieve a quote by its public UUID.
     * Route model binding resolves by uuid (see Quote::getRouteKeyName).
     */
    public function show(Request $request, Quote $quote): JsonResponse
    {
        // Customers may only view their own quotes
        if ($quote->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $quote->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        return response()->json(new QuoteResource($quote));
    }

    /**
     * POST /v1/quotes/{quote}/accept
     *
     * Accept a pending quote. This locks the price and must be followed
     * immediately by creating an order (Step 3).
     *
     * Rules:
     *   - Quote must be pending and not expired.
     *   - Quote must belong to the authenticated user.
     *   - Acceptance is idempotent-safe via row-level locking (in QuoteService).
     */
    public function accept(Request $request, Quote $quote): JsonResponse
    {
        if ($quote->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $accepted = $this->quoteService->acceptQuote($request->user(), $quote);
        } catch (\InvalidArgumentException $e) {
            $code = match (true) {
                str_contains($e->getMessage(), 'expired') => 'QUOTE_EXPIRED',
                str_contains($e->getMessage(), 'accepted') => 'QUOTE_ALREADY_ACCEPTED',
                default => 'QUOTE_INVALID',
            };

            return response()->json([
                'code'       => $code,
                'message'    => $e->getMessage(),
                'request_id' => $request->header('X-Request-ID'),
            ], 422);
        }

        $accepted->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        return response()->json(new QuoteResource($accepted));
    }

    /**
     * GET /v1/quotes
     *
     * List the authenticated user's recent quotes (most recent first).
     */
    public function index(Request $request): JsonResponse
    {
        $quotes = Quote::where('user_id', $request->user()->id)
            ->with(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => QuoteResource::collection($quotes->items()),
            'meta' => [
                'current_page' => $quotes->currentPage(),
                'last_page'    => $quotes->lastPage(),
                'total'        => $quotes->total(),
            ],
        ]);
    }
}
