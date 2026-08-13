<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentMethodResource;
use App\Models\PaymentMethod;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => PaymentMethodResource::collection(PaymentMethod::with('currency')->orderBy('name')->get()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $method = PaymentMethod::create($data);

        CacheService::flushPaymentMethods();

        return response()->json(['data' => new PaymentMethodResource($method->load('currency'))], 201);
    }

    public function show(PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->load('currency');

        return response()->json(['data' => new PaymentMethodResource($paymentMethod)]);
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update($this->validated($request));

        CacheService::flushPaymentMethods();

        return response()->json(['data' => new PaymentMethodResource($paymentMethod->fresh()->load('currency'))]);
    }

    public function destroy(PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update(['status' => 'disabled']);

        CacheService::flushPaymentMethods();

        return response()->json(['message' => 'Payment method disabled.']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:bank,card_gateway,mobile_wallet,crypto'],
            'currency_id' => ['nullable', 'exists:currencies,id'],
            'account_details' => ['required', 'array'],
            'instructions' => ['nullable', 'string'],
            'status' => ['nullable', 'in:active,disabled'],
        ]);
    }
}
