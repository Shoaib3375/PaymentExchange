<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;

class SettingController extends Controller
{
    public function publicSettings(): JsonResponse
    {
        // Get from SettingService which handles the flatten
        $rate = \App\Services\SettingService::get('usd_to_bdt_rate', 121.4);
        
        // Ensure it's a float
        $rate = (float) $rate;
        
        return response()->json([
            'data' => [
                'usd_to_bdt_rate' => $rate,
            ],
        ]);
    }
}
