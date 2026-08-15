<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentProvider;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentMethodController extends Controller
{
    /**
     * Get all active payment providers with their conversion rates to BDT
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $isAdmin = (bool) $request->user()?->is_admin;
        $cacheKey = $isAdmin ? null : CacheService::KEY_PAYMENT_METHODS;

        $data = $cacheKey
            ? Cache::rememberForever($cacheKey, fn() => $this->buildIndex($isAdmin))
            : $this->buildIndex($isAdmin);

        return response()->json(['data' => $data]);
    }

    /**
     * Build the list of payment providers
     * 
     * @param bool $isAdmin
     * @return array
     */
    private function buildIndex(bool $isAdmin): array
    {
        $query = PaymentProvider::query();
        
        if (!$isAdmin) {
            $query->where('status', true);
        }

        return $query->orderBy('name')->get()->map(function ($provider) {
            return [
                'id' => $provider->id,
                'name' => $provider->name,
                'code' => $provider->code,
                'wallet_id' => $provider->wallet_id,
                'rate_to_bdt' => $provider->rate_to_bdt,
                'instructions' => $provider->instructions,
                'status' => $provider->status,
            ];
        })->toArray();
    }
}
