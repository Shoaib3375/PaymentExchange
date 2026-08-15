<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\PaymentProvider;
use App\Services\FeeCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ExchangeCalculateController extends Controller
{
    public function __construct(private FeeCalculator $feeCalculator) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:buy,sell'],
            'from_currency_id' => ['required', 'exists:currencies,id'],
            'to_currency_id' => ['required', 'exists:currencies,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'provider_code' => ['nullable', 'exists:payment_providers,code'],
            'volume_usd' => ['nullable', 'numeric'],
        ]);

        $from = Currency::active()->findOrFail($data['from_currency_id']);
        $to = Currency::active()->findOrFail($data['to_currency_id']);
        $provider = isset($data['provider_code']) ? PaymentProvider::where('code', $data['provider_code'])->first() : null;

        try {
            $result = $this->feeCalculator->calculate(
                $from,
                $to,
                (string) $data['amount'],
                $data['type'],
                isset($data['volume_usd']) ? (float) $data['volume_usd'] : null,
                $provider
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'from_currency' => $from->code,
            'to_currency' => $to->code,
            'amount' => (string) $data['amount'],
            'rate' => (float) $result['rate'],
            'fee' => $result['fee'],
            'fee_pct' => (float) $result['fee_percent'],
            'you_receive' => $result['receive_amount'],
            'provider' => $provider ? [
                'name' => $provider->name,
                'code' => $provider->code,
                'wallet_id' => $provider->wallet_id,
                'rate_to_bdt' => $provider->rate_to_bdt,
            ] : null,
        ]);
    }
}
