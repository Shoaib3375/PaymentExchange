<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentProvider;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    /**
     * List all payment providers
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => PaymentProvider::orderBy('name')->get()->map(fn($provider) => [
                'id' => $provider->id,
                'name' => $provider->name,
                'code' => $provider->code,
                'wallet_id' => $provider->wallet_id,
                'rate_to_bdt' => $provider->rate_to_bdt,
                'instructions' => $provider->instructions,
                'status' => $provider->status,
            ]),
        ]);
    }

    /**
     * Create a new payment provider
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $provider = PaymentProvider::create($data);

        CacheService::flushPaymentMethods();

        return response()->json(['data' => $provider], 201);
    }

    /**
     * Show a specific payment provider
     */
    public function show(PaymentProvider $paymentProvider): JsonResponse
    {
        return response()->json(['data' => $paymentProvider]);
    }

    /**
     * Update a payment provider
     */
    public function update(Request $request, PaymentProvider $paymentProvider): JsonResponse
    {
        $paymentProvider->update($this->validated($request));

        CacheService::flushPaymentMethods();

        return response()->json(['data' => $paymentProvider->fresh()]);
    }

    /**
     * Delete/Disable a payment provider
     */
    public function destroy(PaymentProvider $paymentProvider): JsonResponse
    {
        $paymentProvider->update(['status' => false]);

        CacheService::flushPaymentMethods();

        return response()->json(['message' => 'Payment provider disabled.']);
    }

    /**
     * Validate payment provider data
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', 'unique:payment_providers,code,' . ($request->route('paymentProvider')?->id ?? 'NULL')],
            'wallet_id' => ['required', 'string', 'max:255'],
            'rate_to_bdt' => ['required', 'numeric', 'min:0.01'],
            'instructions' => ['nullable', 'string'],
            'status' => ['nullable', 'boolean'],
        ]);
    }
}
