<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPaymentMethod;
use Illuminate\Http\JsonResponse;

class SubscriptionPaymentMethodController extends Controller
{
    public function index(): JsonResponse
    {
        $methods = SubscriptionPaymentMethod::where('is_active', true)
            ->orderBy('method_type')
            ->get()
            ->map(function ($method) {
                return [
                    'type' => $method->method_type,
                    'name' => $method->method_name,
                    'account' => $method->full_account,
                ];
            });

        return response()->json(['data' => $methods]);
    }
}
