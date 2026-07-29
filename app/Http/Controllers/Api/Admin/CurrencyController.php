<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyController extends Controller
{
    public function __construct(private WalletLedgerService $ledger) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => CurrencyResource::collection(Currency::orderBy('code')->get()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $currency = Currency::create($data);
        $this->ledger->snapshotRate($currency, (string) $currency->rate_to_base);

        return response()->json(['data' => new CurrencyResource($currency)], 201);
    }

    public function show(Currency $currency): JsonResponse
    {
        return response()->json(['data' => new CurrencyResource($currency)]);
    }

    public function update(Request $request, Currency $currency): JsonResponse
    {
        $data = $this->validated($request, $currency->id);
        $oldRate = (string) $currency->rate_to_base;
        $currency->update($data);

        if (isset($data['rate_to_base']) && (string) $data['rate_to_base'] !== $oldRate) {
            $this->ledger->snapshotRate($currency, (string) $currency->rate_to_base);
        }

        activity()->performedOn($currency)->causedBy($request->user())->log('Currency updated');

        return response()->json(['data' => new CurrencyResource($currency->fresh())]);
    }

    public function destroy(Currency $currency): JsonResponse
    {
        $currency->update(['status' => 'disabled']);

        return response()->json(['message' => 'Currency disabled.']);
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:10', 'unique:currencies,code,'.($ignoreId ?? 'NULL')],
            'name' => ['required', 'string'],
            'symbol' => ['required', 'string', 'max:10'],
            'type' => ['required', 'in:fiat,crypto,stablecoin'],
            'rate_to_base' => ['required', 'numeric', 'gt:0'],
            'reserve' => ['nullable', 'numeric', 'gte:0'],
            'min_reserve' => ['nullable', 'numeric', 'gte:0'],
            'min_buy' => ['required', 'numeric', 'gte:0'],
            'max_buy' => ['required', 'numeric', 'gt:0'],
            'min_sell' => ['required', 'numeric', 'gte:0'],
            'max_sell' => ['required', 'numeric', 'gt:0'],
            'daily_buy_limit' => ['nullable', 'numeric'],
            'daily_sell_limit' => ['nullable', 'numeric'],
            'buy_fee_type' => ['required', 'in:percent,fixed'],
            'buy_fee_value' => ['required', 'numeric', 'gte:0'],
            'sell_fee_type' => ['required', 'in:percent,fixed'],
            'sell_fee_value' => ['required', 'numeric', 'gte:0'],
            'requires_kyc' => ['boolean'],
            'status' => ['nullable', 'in:active,disabled'],
        ]);
    }
}
