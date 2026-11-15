<?php

namespace App\Http\Controllers\Api;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketReviewController
{
    /**
     * GET /v1/market/exchangers/{identifier}/reviews
     * Paginated reviews feed for this provider.
     */
    public function index(string $identifier, Request $request): JsonResponse
    {
        $provider = LiquidityProvider::where('identifier', $identifier)->first();
        if (!$provider) {
            return response()->json(['message' => 'Exchanger not found'], 404);
        }

        $query = ProviderReview::where('liquidity_provider_id', $provider->id)
            ->approved()
            ->with('user:id,name')
            ->orderByDesc('helpful_votes')
            ->orderByDesc('created_at');

        if ($request->filled('rating')) {
            $query->where('rating', (int) $request->rating);
        }

        $reviews = $query->paginate(15);

        return response()->json([
            'data' => collect($reviews->items())->map(fn (ProviderReview $r) => [
                'id'                   => $r->id,
                'user_name'            => $r->user?->name ?? 'Verified User',
                'rating'               => $r->rating,
                'speed_rating'         => $r->speed_rating,
                'rate_accuracy_rating' => $r->rate_accuracy_rating,
                'reliability_rating'   => $r->reliability_rating,
                'title'                => $r->title,
                'review_text'          => $r->review_text,
                'is_verified_swap'     => $r->is_verified_swap,
                'swap_pair'            => $r->swap_pair,
                'swap_amount_usd'      => $r->swap_amount_usd ? (float) $r->swap_amount_usd : null,
                'helpful_votes'        => $r->helpful_votes,
                'created_at'           => $r->created_at?->toIso8601String(),
            ]),
            'meta' => [
                'current_page' => $reviews->currentPage(),
                'last_page'    => $reviews->lastPage(),
                'total'        => $reviews->total(),
            ],
        ]);
    }

    /**
     * POST /v1/market/exchangers/{identifier}/reviews
     * Submit a user review. If order_id is provided and verified, marks is_verified_swap = true.
     */
    public function store(string $identifier, Request $request): JsonResponse
    {
        $provider = LiquidityProvider::where('identifier', $identifier)->first();
        if (!$provider) {
            return response()->json(['message' => 'Exchanger not found'], 404);
        }

        $validated = $request->validate([
            'order_id'             => 'nullable|uuid',
            'rating'               => 'required|integer|min:1|max:5',
            'speed_rating'         => 'nullable|integer|min:1|max:5',
            'rate_accuracy_rating' => 'nullable|integer|min:1|max:5',
            'reliability_rating'   => 'nullable|integer|min:1|max:5',
            'title'                => 'required|string|max:120',
            'review_text'          => 'required|string|min:10|max:2000',
        ]);

        $isVerified = false;
        $swapPair = null;
        $swapAmountUsd = null;

        // Check if user has a matching order with this provider
        if (!empty($validated['order_id'])) {
            $order = Order::where('id', $validated['order_id'])
                ->where('user_id', $request->user()->id)
                ->first();

            if ($order) {
                $isVerified = true;
                $swapPair = ($order->sell_asset ?? 'CRYPTO') . ' -> ' . ($order->buy_asset ?? 'CRYPTO');
                $swapAmountUsd = $order->sell_amount;
            }
        }

        $review = ProviderReview::create([
            'liquidity_provider_id' => $provider->id,
            'user_id'               => $request->user()->id,
            'order_id'              => $validated['order_id'] ?? null,
            'rating'                => $validated['rating'],
            'speed_rating'          => $validated['speed_rating'] ?? $validated['rating'],
            'rate_accuracy_rating'  => $validated['rate_accuracy_rating'] ?? $validated['rating'],
            'reliability_rating'    => $validated['reliability_rating'] ?? $validated['rating'],
            'title'                 => $validated['title'],
            'review_text'           => $validated['review_text'],
            'swap_pair'             => $swapPair,
            'swap_amount_usd'       => $swapAmountUsd,
            'is_verified_swap'      => $isVerified,
            'status'                => 'approved',
        ]);

        return response()->json([
            'message' => 'Review submitted successfully',
            'data'    => $review,
        ], 201);
    }

    /**
     * POST /v1/market/reviews/{review}/helpful
     * Upvote a review as helpful.
     */
    public function voteHelpful(int $reviewId): JsonResponse
    {
        $review = ProviderReview::findOrFail($reviewId);
        $review->increment('helpful_votes');

        return response()->json([
            'message'       => 'Vote recorded',
            'helpful_votes' => $review->helpful_votes,
        ]);
    }
}
