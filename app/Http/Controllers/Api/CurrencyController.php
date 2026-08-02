<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use App\Models\FeeTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Currency::query();

        if (! $request->user()?->is_admin) {
            $query->active();
        }

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        return response()->json([
            'data' => CurrencyResource::collection($query->orderBy('code')->get()),
            'base_currency' => \App\Services\SettingService::get('base_currency'),
        ]);
    }

    public function feeTiers(): JsonResponse
    {
        $tiers = FeeTier::orderBy('min_volume_usd')->get();

        return response()->json(['data' => $tiers]);
    }
}
