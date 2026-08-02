<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentMethodResource;
use App\Models\PaymentMethod;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $isAdmin   = $request->user()?->is_admin;
        $cacheKey  = $isAdmin ? null : CacheService::KEY_PAYMENT_METHODS;
        $currencyId = $request->query('currency_id');

        $data = $cacheKey && ! $currencyId
            ? Cache::rememberForever($cacheKey, fn () => $this->buildIndex($isAdmin, null))
            : $this->buildIndex($isAdmin, $currencyId);

        return response()->json(['data' => $data]);
    }

    private function buildIndex(?bool $isAdmin, ?string $currencyId): mixed
    {
        $query = PaymentMethod::with('currency');
        if (! $isAdmin) {
            $query->active();
        }
        if ($currencyId) {
            $query->where(function ($q) use ($currencyId) {
                $q->whereNull('currency_id')->orWhere('currency_id', $currencyId);
            });
        }

        return PaymentMethodResource::collection($query->orderBy('name')->get());
    }
}
