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
}
