<?php

namespace App\Http\Controllers\Api;

use App\Exchange\LiquidityRouter;
use App\Models\Currency;
use App\Services\FeeCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Returns an estimated exchange output and rate for a given pair and send amount.
 *
 * Used by the frontend wizard (e.g. QuoteExchangeWizard) to provide real-time
 * receive amount feedback as the customer enters an amount to send.
 *
 * Does not create or persist a Quote record.
 */
class ExchangeEstimateController
{
    public function __construct(
        private readonly LiquidityRouter $liquidityRouter,
        private readonly FeeCalculator $feeCalculator,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $sellAsset   = strtoupper($request->string('sell_asset', ''));
        $buyAsset    = strtoupper($request->string('buy_asset', ''));
        $sellAmount  = (string) $request->input('sell_amount', '');
        $sellNetwork = strtoupper($request->string('sell_network', ''));
        $buyNetwork  = strtoupper($request->string('buy_network', ''));

        if (empty($sellAsset) || empty($buyAsset) || !is_numeric($sellAmount) || (float) $sellAmount <= 0) {
            return response()->json([
                'estimated_amount' => null,
                'rate'             => null,
                'message'          => 'Invalid parameters',
            ], 422);
        }

        $cacheKey = "estimate." . md5("{$sellAsset}.{$sellNetwork}.{$buyAsset}.{$buyNetwork}.{$sellAmount}");

        $result = Cache::remember($cacheKey, 30, function () use ($sellAsset, $buyAsset, $sellAmount, $sellNetwork, $buyNetwork) {
            return $this->calculateEstimate($sellAsset, $buyAsset, $sellAmount, $sellNetwork, $buyNetwork);
        });

        return response()->json($result);
    }

    private function calculateEstimate(string $sellAsset, string $buyAsset, string $sellAmount, string $sellNetwork, string $buyNetwork): array
    {
        // 1. Try LiquidityRouter for live currencies (ChangeNOW / SimpleSwap)
        try {
            $req = [
                'sell_asset'   => $sellAsset,
                'buy_asset'    => $buyAsset,
                'sell_amount'  => $sellAmount,
                'sell_network' => $sellNetwork,
                'buy_network'  => $buyNetwork,
            ];

            $liveEstimate = $this->liquidityRouter->getEstimatedQuote($req);
            if ($liveEstimate && is_numeric($liveEstimate['estimated_amount']) && (float) $liveEstimate['estimated_amount'] > 0) {
                return [
                    'sell_asset'       => $sellAsset,
                    'buy_asset'        => $buyAsset,
                    'sell_amount'      => $sellAmount,
                    'estimated_amount' => $liveEstimate['estimated_amount'],
                    'rate'             => $liveEstimate['rate'],
                    'provider'         => $liveEstimate['provider'],
                    'source'           => 'live',
                ];
            }
        } catch (\Throwable $e) {
            Log::warning("ExchangeEstimateController live error: {$e->getMessage()}");
        }

        // 2. Fallback to FeeCalculator if currencies exist in DB
        try {
            $from = Currency::where('code', $sellAsset)->active()->first();
            $to   = Currency::where('code', $buyAsset)->active()->first();

            if ($from && $to) {
                $calc = $this->feeCalculator->calculate(
                    from: $from,
                    to: $to,
                    amount: $sellAmount,
                    type: 'buy',
                );

                return [
                    'sell_asset'       => $sellAsset,
                    'buy_asset'        => $buyAsset,
                    'sell_amount'      => $sellAmount,
                    'estimated_amount' => $calc['receive_amount'],
                    'rate'             => (string) $calc['rate'],
                    'provider'         => null,
                    'source'           => 'classic',
                ];
            }
        } catch (\Throwable $e) {
            Log::warning("ExchangeEstimateController fallback error: {$e->getMessage()}");
        }

        return [
            'sell_asset'       => $sellAsset,
            'buy_asset'        => $buyAsset,
            'sell_amount'      => $sellAmount,
            'estimated_amount' => null,
            'rate'             => null,
            'provider'         => null,
            'source'           => 'unavailable',
        ];
    }
}
