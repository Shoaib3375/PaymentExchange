<?php

namespace App\Http\Controllers\Api;

use App\Services\MarketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketController
{
    public function __construct(
        private readonly MarketService $marketService
    ) {}

    /**
     * GET /v1/market/overview
     * Returns global crypto market capitalization, 24h change, BTC dominance, and Fear & Greed index.
     */
    public function overview(): JsonResponse
    {
        $data = $this->marketService->getOverview();

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/market/coins
     * Returns top ranked cryptocurrency coins with price, 24h/7d/30d change, volume, and sparkline.
     */
    public function coins(Request $request): JsonResponse
    {
        $period = $request->get('period', '30d');
        $data = $this->marketService->getCoins($period);

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/market/pairs
     * Returns popular exchange pairs with rates, 24h change, best provider, and offers fraction.
     */
    public function pairs(): JsonResponse
    {
        $data = $this->marketService->getPairs();

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/market/ticker
     * Live ticker pairs from our own currency rates with 24h change (null when no history baseline).
     */
    public function ticker(\App\Services\MarketTickerService $svc): JsonResponse
    {
        return response()->json($svc->getTicker())->header('Cache-Control', 'public, max-age=30');
    }

    /**
     * GET /v1/market/exchangers
     * Side-by-side comparison across all active providers for benchmark pair & amount.
     */
    public function exchangers(Request $request): JsonResponse
    {
        $sell = $request->get('sell', 'BTC');
        $buy = $request->get('buy', 'ETH');
        $amount = (float) $request->get('amount', 0.1);

        $result = $this->marketService->getExchangers($sell, $buy, $amount);

        return response()->json($result);
    }

    /**
     * GET /v1/market/exchangers/{identifier}
     * Full provider profile including speed metrics, AML/KYC policies, and ratings summary.
     */
    public function exchangerProfile(string $identifier): JsonResponse
    {
        $data = $this->marketService->getExchangerProfile($identifier);

        if (!$data) {
            return response()->json(['message' => 'Exchanger not found'], 404);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/partners
     * Return list of active providers / partners for the landing page ticker / showcase.
     */
    public function partners(): JsonResponse
    {
        $partners = \Illuminate\Support\Facades\Cache::remember('public_landing_partners', 300, function () {
            return \App\Models\LiquidityProvider::where('status', 'production')
                ->where('identifier', '!=', 'sandbox')
                ->where('active', true)
                ->where('is_partner_featured', true)
                ->orderBy('sort_order', 'asc')
                ->orderBy('legal_name', 'asc')
                ->get([
                    'id',
                    'identifier',
                    'legal_name',
                    'logo_url',
                    'logo_svg',
                    'website_url',
                    'avg_speed_minutes',
                    'on_time_rate',
                    'sort_order',
                    'notes',
                ]);
        });

        return response()->json([
            'success' => true,
            'data'    => $partners,
        ]);
    }
}
