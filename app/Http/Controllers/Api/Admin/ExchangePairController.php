<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\ExchangePair;
use App\Jobs\SyncExchangePairs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangePairController
{
    public function index(Request $request): JsonResponse
    {
        $query = ExchangePair::with(['sellCurrency', 'buyCurrency']);

        if ($request->filled('available')) {
            $query->where('is_available', (bool) $request->available);
        }
        if ($request->filled('featured')) {
            $query->where('is_featured', (bool) $request->featured);
        }

        $pairs = $query->orderByDesc('popularity_score')->paginate(50);

        return response()->json($pairs);
    }

    public function toggleFeatured(ExchangePair $pair): JsonResponse
    {
        $pair->update(['is_featured' => ! $pair->is_featured]);
        return response()->json(['is_featured' => $pair->is_featured]);
    }

    public function triggerSync(): JsonResponse
    {
        dispatch(new SyncExchangePairs());
        return response()->json(['message' => 'Pair sync job dispatched.']);
    }
}
