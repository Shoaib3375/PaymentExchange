<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\DepositRequest;
use App\Models\WalletAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class WalletFundingController extends Controller
{
    /**
     * Get currencies available for deposit
     */
    public function getCurrencies(): JsonResponse
    {
        $currencies = Currency::where('available_for_buy', true)
            ->where('status', 'active')
            ->with('walletAddresses:id,currency_id,address,label,extra_fields')
            ->select(['id', 'code', 'name', 'symbol', 'type', 'min_buy', 'max_buy', 'image_path'])
            ->get();

        return response()->json([
            'success' => true,
            'currencies' => $currencies
        ]);
    }

    /**
     * Get wallet addresses for a specific currency
     */
    public function getWalletAddresses(Currency $currency): JsonResponse
    {
        if (!$currency->available_for_buy || $currency->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Currency not available for deposits'
            ], 422);
        }

        $addresses = $currency->walletAddresses()
            ->where('is_active', true)
            ->select(['id', 'address', 'label', 'extra_fields', 'qr_code'])
            ->get();

        return response()->json([
            'success' => true,
            'currency' => [
                'id' => $currency->id,
                'code' => $currency->code,
                'name' => $currency->name,
                'symbol' => $currency->symbol,
                'min_buy' => $currency->min_buy,
                'max_buy' => $currency->max_buy,
                'instruction' => $currency->instruction,
            ],
            'addresses' => $addresses
        ]);
    }

    /**
     * Submit deposit request
     */
    public function submitDeposit(Request $request): JsonResponse
    {
        $request->validate([
            'currency_id' => 'required|exists:currencies,id',
            'wallet_address_id' => 'required|exists:wallet_addresses,id',
            'amount' => 'required|numeric|min:0.00000001',
            'transaction_hash' => 'nullable|string|max:255',
            'proof_document' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120', // 5MB
            'note' => 'nullable|string|max:500'
        ]);

        $currency = Currency::findOrFail($request->currency_id);
        
        if (!$currency->available_for_buy || $currency->status !== 'active') {
            throw ValidationException::withMessages([
                'currency_id' => 'Currency not available for deposits'
            ]);
        }

        // Validate amount limits
        if ($request->amount < $currency->min_buy) {
            throw ValidationException::withMessages([
                'amount' => "Minimum deposit amount is {$currency->min_buy} {$currency->code}"
            ]);
        }

        if ($request->amount > $currency->max_buy) {
            throw ValidationException::withMessages([
                'amount' => "Maximum deposit amount is {$currency->max_buy} {$currency->code}"
            ]);
        }

        // Validate wallet address belongs to currency
        $walletAddress = WalletAddress::where('id', $request->wallet_address_id)
            ->where('currency_id', $currency->id)
            ->where('is_active', true)
            ->firstOrFail();

        $proofPath = null;
        if ($request->hasFile('proof_document')) {
            $proofPath = $request->file('proof_document')->store('deposit-proofs', 'public');
        }

        $depositRequest = DepositRequest::create([
            'reference' => DepositRequest::generateReference(),
            'user_id' => $request->user()->id,
            'currency_id' => $currency->id,
            'wallet_address_id' => $walletAddress->id,
            'amount' => $request->amount,
            'transaction_hash' => $request->transaction_hash,
            'proof_document' => $proofPath,
            'note' => $request->note,
            'status' => 'pending'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Deposit request submitted successfully',
            'deposit_request' => [
                'reference' => $depositRequest->reference,
                'currency' => $currency->code,
                'amount' => $depositRequest->amount,
                'status' => $depositRequest->status,
                'created_at' => $depositRequest->created_at
            ]
        ], 201);
    }

    /**
     * Get user's deposit history
     */
    public function getDepositHistory(Request $request): JsonResponse
    {
        $deposits = $request->user()
            ->depositRequests()
            ->with(['currency:id,code,name,symbol', 'walletAddress:id,address,label'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'deposits' => $deposits
        ]);
    }

    /**
     * Get specific deposit request details
     */
    public function getDepositDetails(DepositRequest $depositRequest): JsonResponse
    {
        if ($depositRequest->user_id !== auth()->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 403);
        }

        $depositRequest->load([
            'currency:id,code,name,symbol',
            'walletAddress:id,address,label,extra_fields',
            'confirmedBy:id,name'
        ]);

        return response()->json([
            'success' => true,
            'deposit' => $depositRequest
        ]);
    }
}
