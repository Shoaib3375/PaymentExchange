<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Models\FeeTier;
use App\Services\CacheService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CurrencyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $isAdmin = $request->user()?->is_admin;
        $type    = $request->query('type');
        $cacheKey = $isAdmin ? null : CacheService::KEY_CURRENCIES.($type ? '.'.$type : '');

        $payload = $cacheKey
            ? Cache::rememberForever($cacheKey, fn () => $this->buildIndex($isAdmin, $type))
            : $this->buildIndex($isAdmin, $type);

        return response()->json($payload);
    }

    private function buildIndex(?bool $isAdmin, ?string $type): array
    {
        $query = Currency::query();
        if (! $isAdmin) {
            $query->active();
        }
        if ($type) {
            $query->where('type', $type);
        }

        return [
            'data' => CurrencyResource::collection($query->orderBy('code')->get()),
            'base_currency' => SettingService::get('base_currency'),
        ];
    }

    public function feeTiers(): JsonResponse
    {
        $data = Cache::rememberForever(CacheService::KEY_FEE_TIERS, fn () => FeeTier::orderBy('min_volume_usd')->get());

        return response()->json(['data' => $data]);
    }
}
