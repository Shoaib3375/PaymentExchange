<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionPaymentMethodController extends Controller
{
    public function index(): JsonResponse
    {
        $methods = SubscriptionPaymentMethod::orderBy('method_type')->get();
        return response()->json(['data' => $methods]);
    }

    public function show(SubscriptionPaymentMethod $subscriptionPaymentMethod): JsonResponse
    {
        return response()->json(['data' => $subscriptionPaymentMethod]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method_type' => 'required|in:bkash,nagad,bank|unique:subscription_payment_methods',
            'method_name' => 'required|string|max:255',
            'account_number' => 'required|string|max:255',
            'account_label' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        $method = SubscriptionPaymentMethod::create($data);

        activity()->performedOn($method)->causedBy($request->user())->log('Subscription payment method created');

        return response()->json(['data' => $method], 201);
    }

    public function update(Request $request, SubscriptionPaymentMethod $subscriptionPaymentMethod): JsonResponse
    {
        $data = $request->validate([
            'method_name' => 'sometimes|string|max:255',
            'account_number' => 'sometimes|string|max:255',
            'account_label' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        $subscriptionPaymentMethod->update($data);

        activity()->performedOn($subscriptionPaymentMethod)->causedBy($request->user())->log('Subscription payment method updated');

        return response()->json(['data' => $subscriptionPaymentMethod]);
    }

    public function destroy(Request $request, SubscriptionPaymentMethod $subscriptionPaymentMethod): JsonResponse
    {
        activity()->performedOn($subscriptionPaymentMethod)->causedBy($request->user())->log('Subscription payment method deleted');

        $subscriptionPaymentMethod->delete();

        return response()->json(status: 204);
    }
}
