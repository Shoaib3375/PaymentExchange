<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Services\CacheService;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CurrencyController extends Controller
{
    /** [table, currency column] pairs for financial/transaction records. */
    private const REFERENCING_COLUMNS = [
        ['wallets', 'currency_id'],
        ['wallet_addresses', 'currency_id'],
        ['deposit_requests', 'currency_id'],
        ['withdraw_requests', 'currency_id'],
        ['ledger_accounts', 'currency_id'],
        ['ledger_postings', 'currency_id'],
        ['referral_rewards', 'currency_id'],
        ['orders', 'sell_currency_id'],
        ['orders', 'buy_currency_id'],
        ['quotes', 'sell_currency_id'],
        ['quotes', 'buy_currency_id'],
        ['exchange_requests', 'from_currency_id'],
        ['exchange_requests', 'to_currency_id'],
        ['guest_exchanges', 'give_currency_id'],
        ['guest_exchanges', 'receive_currency_id'],
    ];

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

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('currencies', 'public');
        }

        $data['type'] = $data['type'] ?? 'fiat';

        $currency = Currency::create($data);
        $this->ledger->snapshotRate($currency, (string) $currency->rate_to_base);

        CacheService::flushCurrencies();

        return response()->json(['data' => new CurrencyResource($currency)], 201);
    }

    public function show(Currency $currency): JsonResponse
    {
        return response()->json(['data' => new CurrencyResource($currency)]);
    }

    public function update(Request $request, Currency $currency): JsonResponse
    {
        $data = $this->validated($request, $currency->id);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('currencies', 'public');
        }

        $oldRate = (string) $currency->rate_to_base;
        $currency->update($data);

        if (isset($data['rate_to_base']) && (string) $data['rate_to_base'] !== $oldRate) {
            $this->ledger->snapshotRate($currency, (string) $currency->rate_to_base);
        }

        CacheService::flushCurrencies();

        activity()->performedOn($currency)->causedBy($request->user())->log('Currency updated');

        return response()->json(['data' => new CurrencyResource($currency->fresh())]);
    }

    public function destroy(Currency $currency): JsonResponse
    {
        $code = $currency->code;

        // H4: never delete a currency that financial records reference (the FKs cascade
        // or fail with a 500). Deactivate it instead.
        foreach (self::REFERENCING_COLUMNS as [$table, $column]) {
            if (DB::table($table)->where($column, $currency->id)->exists()) {
                return response()->json([
                    'message' => "Currency {$code} is referenced by existing records and cannot be deleted. Disable it instead.",
                ], 409);
            }
        }

        $currency->delete();

        CacheService::flushCurrencies();

        return response()->json(['message' => "Currency {$code} deleted successfully."]);
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'image' => ['nullable', 'file', 'image', 'max:2048'],
            'code' => ['required', 'string', 'max:10'],
            'name' => ['required', 'string'],
            'symbol' => ['required', 'string', 'max:10'],
            'type' => ['nullable', 'in:fiat,crypto,stablecoin'],
            'rate_to_base' => ['required', 'numeric', 'gt:0'],
            'wallet_id' => ['nullable', 'string', 'max:255'],
            'wallet_fields' => ['nullable', 'string'], // Accept as string from FormData, will parse below
            'gateway' => ['nullable', 'string', 'max:255'],
            'reserve' => ['required', 'numeric', 'gte:0'],
            'available_for_sell' => ['boolean'],
            'available_for_buy' => ['boolean'],
            'show_rate' => ['boolean'],
            'auto_rate_update' => ['boolean'],
            'percent_decrease_for_buy' => ['nullable', 'numeric', 'gte:0'],
            'percent_increase_for_sell' => ['nullable', 'numeric', 'gte:0'],
            'add_automatic_rate' => ['nullable', 'numeric', 'gte:0'],
            'decimal_places' => ['nullable', 'integer', 'gte:0', 'lte:8'],
            'min_buy' => ['required', 'numeric', 'gte:0'],
            'max_buy' => ['required', 'numeric', 'gt:0'],
            'buy_fixed_charge' => ['required', 'numeric', 'gte:0'],
            'buy_percent_charge' => ['required', 'numeric', 'gte:0'],
            'min_sell' => ['required', 'numeric', 'gte:0'],
            'max_sell' => ['required', 'numeric', 'gt:0'],
            'sell_fixed_charge' => ['required', 'numeric', 'gte:0'],
            'sell_percent_charge' => ['required', 'numeric', 'gte:0'],
            'instruction' => ['nullable', 'string'],
            'status' => ['nullable', 'in:active,disabled'],
        ]);

        // Parse wallet_fields from JSON string if provided
        if (!empty($data['wallet_fields'])) {
            try {
                $decoded = json_decode($data['wallet_fields'], true);
                if (is_array($decoded)) {
                    $data['wallet_fields'] = $decoded;
                }
            } catch (\Exception $e) {
                \Log::warning('Failed to parse wallet_fields JSON', ['value' => $data['wallet_fields']]);
            }
        }

        return $data;
    }
}
