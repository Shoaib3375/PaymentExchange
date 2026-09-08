<?php

namespace App\Http\Controllers\Api;

use App\Models\ExchangePair;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Public exchange pairs API.
 *
 * GET /v1/exchange-pairs/popular   → top N featured/popular pairs (landing page)
 * GET /v1/exchange-pairs           → paginated list of all available pairs (pair browser)
 */
class ExchangePairController
{
    /**
     * GET /v1/exchange-pairs/popular
     * Returns top featured/popular pairs for the landing page.
     * Cached for 5 minutes — invalidated whenever an admin mutates pairs.
     */
    public function popular(): JsonResponse
    {
        $pairs = Cache::remember(CacheService::KEY_POPULAR_PAIRS, 300, function () {
            return ExchangePair::with(['sellCurrency', 'buyCurrency'])
                ->available()
                ->orderByDesc('is_featured')
                ->orderByDesc('popularity_score')
                ->limit(24)
                ->get()
                ->map(fn (ExchangePair $p) => $this->formatPair($p))
                ->all();
        });

        return response()->json(['data' => $pairs]);
    }

    /**
     * GET /v1/exchange-pairs
     * Full paginated list — used by the pair browser page.
     */
    public function index(Request $request): JsonResponse
    {
        $query = ExchangePair::with(['sellCurrency', 'buyCurrency'])
            ->available();

        if ($request->filled('sell')) {
            $query->whereHas('sellCurrency', fn ($q) => $q->where('code', 'like', '%' . strtoupper($request->sell) . '%'));
        }

        if ($request->filled('buy')) {
            $query->whereHas('buyCurrency', fn ($q) => $q->where('code', 'like', '%' . strtoupper($request->buy) . '%'));
        }

        if ($request->filled('type')) {
            $query->whereHas('sellCurrency', fn ($q) => $q->where('type', $request->type));
        }

        $pairs = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('popularity_score')
            ->paginate(48);

        return response()->json([
            'data' => collect($pairs->items())->map(fn (ExchangePair $p) => $this->formatPair($p)),
            'meta' => [
                'current_page' => $pairs->currentPage(),
                'last_page'    => $pairs->lastPage(),
                'total'        => $pairs->total(),
                'per_page'     => $pairs->perPage(),
            ],
        ]);
    }

    private function formatPair(ExchangePair $p): array
    {
        $sellCode = $p->sellCurrency?->code ?? '';
        $buyCode  = $p->buyCurrency?->code  ?? '';

        return [
            'id'                  => $p->id,
            'sell_asset'          => $sellCode,
            'buy_asset'           => $buyCode,
            'sell_name'           => $p->sellCurrency?->name,
            'buy_name'            => $p->buyCurrency?->name,
            'sell_type'           => $p->sellCurrency?->type,
            'buy_type'            => $p->buyCurrency?->type,
            'sell_image_id'       => $p->sellCurrency?->id,
            'buy_image_id'        => $p->buyCurrency?->id,
            'sell_image_path'     => $p->sellCurrency?->image_path,
            'buy_image_path'      => $p->buyCurrency?->image_path,
            'estimated_rate'      => $p->estimated_rate,
            'providers_supporting'=> $p->providers_supporting,
            'is_featured'         => $p->is_featured,
            'popularity_score'    => $p->popularity_score,
        ];
    }
}
