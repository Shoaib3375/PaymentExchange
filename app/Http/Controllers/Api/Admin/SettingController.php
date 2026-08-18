<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => SettingService::all()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'base_currency' => ['sometimes', 'string', 'max:10'],
            'registrations_open' => ['sometimes', 'boolean'],
            'guest_exchange_enabled' => ['sometimes', 'boolean'],
            'kyc_required_before_exchange' => ['sometimes', 'boolean'],
            'maintenance_mode' => ['sometimes', 'boolean'],
            'email_notifications' => ['sometimes', 'boolean'],
            'api_enabled' => ['sometimes', 'boolean'],
            'usd_to_bdt_rate' => ['sometimes', 'numeric', 'min:0.01'],
        ]);

        $settings = SettingService::update($data, $request->user()->id);

        activity()->causedBy($request->user())->withProperties($data)->log('Settings updated');

        return response()->json(['data' => $settings]);
    }
}
