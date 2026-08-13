<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionService;
use Illuminate\Http\JsonResponse;

class SubscriptionServiceController extends Controller
{
    public function index(): JsonResponse
    {
        $services = SubscriptionService::with('activePlans')
            ->where('status', 'active')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $services]);
    }
}
