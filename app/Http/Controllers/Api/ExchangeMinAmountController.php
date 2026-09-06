<?php

namespace App\Http\Controllers\Api;

use App\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Returns the minimum exchange amount for a given asset pair from ChangeNOW.
 *
 * Used by the frontend to display the real minimum so customers know
 * how much they need to send (e.g. BTC min ≈ 0.0003, not 10).
 *
 * Cached per pair for 5 minutes to avoid hammering ChangeNOW.
 */
class ExchangeMinAmountController
{
    public function __invoke(Request $request): JsonResponse
    {
        $sellAsset  = strtoupper($request->string('sell_asset',  'USDT'));
        $buyAsset   = strtoupper($request->string('buy_asset',   'USDC'));
        $sellNetwork = strtoupper($request->string('sell_network', ''));
        $buyNetwork  = strtoupper($request->string('buy_network',  ''));

        $cacheKey = "min_amount.{$sellAsset}.{$sellNetwork}.{$buyAsset}.{$buyNetwork}";

        $result = Cache::remember($cacheKey, 300, function () use ($sellAsset, $buyAsset, $sellNetwork, $buyNetwork) {
            return $this->fetchFromChangeNow($sellAsset, $sellNetwork, $buyAsset, $buyNetwork);
        });

        return response()->json($result);
    }

    private function fetchFromChangeNow(string $sellAsset, string $sellNetwork, string $buyAsset, string $buyNetwork): array
    {
        $apiKey = config('providers.changenow.api_key', '');

        if (empty($apiKey)) {
            return ['min_amount' => null, 'sell_asset' => $sellAsset, 'source' => 'unavailable'];
        }

        $netMap = [
            'ERC20'=>'eth','TRC20'=>'trx','BEP20'=>'bsc','SOL'=>'sol',
            'MATIC'=>'matic','ARB'=>'arbitrum','OP'=>'op','AVAX'=>'avaxc',
        ];

        // Parse codes like "USDT-ERC20" into ticker + network
        [$fromTicker, $fromNetSuffix] = $this->parseCode($sellAsset);
        [$toTicker,   $toNetSuffix]   = $this->parseCode($buyAsset);

        $fromNet = $netMap[$sellNetwork ?: strtoupper($fromNetSuffix)] ?? null;
        $toNet   = $netMap[$buyNetwork  ?: strtoupper($toNetSuffix)]   ?? null;

        try {
            $params = [
                'fromCurrency' => strtolower($fromTicker),
                'toCurrency'   => strtolower($toTicker),
                'flow'         => 'standard',
            ];
            if ($fromNet) $params['fromNetwork'] = $fromNet;
            if ($toNet)   $params['toNetwork']   = $toNet;

            $response = Http::withHeaders(['x-changenow-api-key' => $apiKey])
                ->timeout(6)
                ->get('https://api.changenow.io/v2/exchange/min-amount', $params);

            if ($response->successful()) {
                $min = $response->json('minAmount') ?? $response->json('min_amount');
                if ($min !== null && is_numeric($min) && (float) $min > 0) {
                    return [
                        'min_amount' => (string) $min,
                        'sell_asset' => $sellAsset,
                        'source'     => 'changenow',
                    ];
                }
            }
        } catch (\Exception $e) {
            Log::warning("ExchangeMinAmountController: {$e->getMessage()}");
        }

        return ['min_amount' => null, 'sell_asset' => $sellAsset, 'source' => 'unavailable'];
    }

    private function parseCode(string $code): array
    {
        $parts = explode('-', $code, 2);
        return [$parts[0], $parts[1] ?? ''];
    }
}
