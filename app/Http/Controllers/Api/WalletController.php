<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Http\Resources\WalletResource;
use App\Http\Resources\WalletTransactionResource;
use App\Models\Currency;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $wallets = $request->user()->wallets()->with('currency')->get();

        return response()->json(['data' => WalletResource::collectionWithViews($wallets)]);
    }

    public function show(Request $request, string $currency): JsonResponse
    {
        $currencyModel = Currency::where('code', strtoupper($currency))
            ->orWhere('id', is_numeric($currency) ? (int) $currency : 0)
            ->firstOrFail();

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $request->user()->id, 'currency_id' => $currencyModel->id],
            ['balance' => 0, 'frozen_balance' => 0, 'pending_balance' => 0]
        );

        $wallet->load('currency');

        $transactions = $wallet->transactions()->orderByDesc('created_at')->limit(50)->get();

        return response()->json([
            'wallet' => new WalletResource($wallet),
            'transactions' => WalletTransactionResource::collection($transactions),
        ]);
    }
}
