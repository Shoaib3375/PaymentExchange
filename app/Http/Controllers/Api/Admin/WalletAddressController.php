<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\WalletAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WalletAddressController extends Controller
{
    /**
     * List all wallet addresses (optionally filtered by currency)
     */
    public function index(Request $request): JsonResponse
    {
        $query = WalletAddress::with('currency:id,code,name,symbol,type');

        if ($request->currency_id) {
            $query->where('currency_id', $request->currency_id);
        }

        if ($request->has('active')) {
            $query->where('is_active', (bool) $request->active);
        }

        $addresses = $query->orderBy('currency_id')->orderBy('id')->get();

        return response()->json([
            'success'   => true,
            'addresses' => $addresses,
        ]);
    }

    /**
     * Show a single wallet address
     */
    public function show(WalletAddress $walletAddress): JsonResponse
    {
        $walletAddress->load('currency:id,code,name,symbol,type');

        return response()->json([
            'success' => true,
            'address' => $walletAddress,
        ]);
    }

    /**
     * Create a new wallet address for a currency
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'currency_id'   => 'required|exists:currencies,id',
            'address'       => 'required|string|max:255|unique:wallet_addresses,address',
            'label'         => 'nullable|string|max:255',
            'extra_fields'  => 'nullable|array',
            'qr_code'       => 'nullable|string',
            'is_active'     => 'boolean',
        ]);

        $currency = Currency::findOrFail($request->currency_id);

        if ($currency->status !== 'active') {
            throw ValidationException::withMessages([
                'currency_id' => 'Cannot add address for a disabled currency',
            ]);
        }

        $address = WalletAddress::create([
            'currency_id'  => $currency->id,
            'address'      => $request->address,
            'label'        => $request->label,
            'extra_fields' => $request->extra_fields,
            'qr_code'      => $request->qr_code,
            'is_active'    => $request->input('is_active', true),
        ]);

        $address->load('currency:id,code,name,symbol');

        return response()->json([
            'success' => true,
            'message' => 'Wallet address created successfully',
            'address' => $address,
        ], 201);
    }

    /**
     * Update an existing wallet address
     */
    public function update(Request $request, WalletAddress $walletAddress): JsonResponse
    {
        $request->validate([
            'address'      => 'sometimes|string|max:255|unique:wallet_addresses,address,' . $walletAddress->id,
            'label'        => 'nullable|string|max:255',
            'extra_fields' => 'nullable|array',
            'qr_code'      => 'nullable|string',
            'is_active'    => 'boolean',
        ]);

        $walletAddress->update($request->only(['address', 'label', 'extra_fields', 'qr_code', 'is_active']));

        $walletAddress->load('currency:id,code,name,symbol');

        return response()->json([
            'success' => true,
            'message' => 'Wallet address updated successfully',
            'address' => $walletAddress,
        ]);
    }

    /**
     * Toggle active status
     */
    public function toggleActive(WalletAddress $walletAddress): JsonResponse
    {
        $walletAddress->update(['is_active' => !$walletAddress->is_active]);

        return response()->json([
            'success'   => true,
            'message'   => 'Wallet address ' . ($walletAddress->is_active ? 'activated' : 'deactivated'),
            'is_active' => $walletAddress->is_active,
        ]);
    }

    /**
     * Delete a wallet address (only if no deposit requests reference it)
     */
    public function destroy(WalletAddress $walletAddress): JsonResponse
    {
        $hasDeposits = $walletAddress->depositRequests()->exists();

        if ($hasDeposits) {
            // Soft-disable instead of delete to preserve referential integrity
            $walletAddress->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Wallet address has associated deposits — it has been deactivated instead of deleted',
            ]);
        }

        $walletAddress->delete();

        return response()->json([
            'success' => true,
            'message' => 'Wallet address deleted successfully',
        ]);
    }
}
