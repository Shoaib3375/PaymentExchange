<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentMethodResource;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PaymentMethod::with('currency');

        if (! $request->user()?->is_admin) {
            $query->active();
        }

        if ($currencyId = $request->query('currency_id')) {
            $query->where(function ($q) use ($currencyId) {
                $q->whereNull('currency_id')->orWhere('currency_id', $currencyId);
            });
        }

        return response()->json([
            'data' => PaymentMethodResource::collection($query->orderBy('name')->get()),
        ]);
    }
}
