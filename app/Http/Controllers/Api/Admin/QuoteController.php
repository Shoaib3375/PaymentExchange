<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Resources\QuoteResource;
use App\Models\Quote;
use App\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Admin visibility into quotes.
 *
 * Admins can list and inspect any quote, and can manually cancel
 * a pending quote when needed (e.g. suspicious activity).
 */
class QuoteController
{
    public function __construct(
        private readonly QuoteService $quoteService,
    ) {}

    /**
     * GET /v1/admin/quotes
     *
     * List all quotes with optional filters.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Quote::with(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork'])
            ->latest();

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('sell_asset')) {
            $query->whereHas('sellCurrency', fn ($q) => $q->where('code', strtoupper($request->string('sell_asset'))));
        }

        if ($request->filled('buy_asset')) {
            $query->whereHas('buyCurrency', fn ($q) => $q->where('code', strtoupper($request->string('buy_asset'))));
        }

        return QuoteResource::collection($query->paginate(50));
    }

    /**
     * GET /v1/admin/quotes/{quote}
     *
     * Show a single quote. Admin can look up by UUID or integer PK.
     */
    public function show(Quote $quote): QuoteResource
    {
        $quote->load(['user', 'sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        return new QuoteResource($quote);
    }

    /**
     * POST /v1/admin/quotes/{quote}/cancel
     *
     * Manually cancel a pending quote.
     * Used when operations identifies a problem before the customer accepts.
     */
    public function cancel(Quote $quote): JsonResponse
    {
        if ($quote->status !== 'pending') {
            return response()->json([
                'code'    => 'QUOTE_NOT_CANCELLABLE',
                'message' => "Quote is in '{$quote->status}' status and cannot be cancelled.",
            ], 422);
        }

        $quote->update(['status' => 'cancelled']);

        return response()->json(['message' => 'Quote cancelled.']);
    }
}
