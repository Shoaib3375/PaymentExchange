<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use App\Models\ExchangeRequest;
use App\Models\KycDocument;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    public function stats(): JsonResponse
    {
        $data = Cache::remember(CacheService::KEY_DASHBOARD_STATS, CacheService::TTL_DASHBOARD, function () {
            return [
                'total_users'          => User::where('is_admin', false)->count(),
                'active_users'         => User::where('is_admin', false)->where('status', 'active')->count(),
                'pending_exchanges'    => ExchangeRequest::where('status', 'pending')->count(),
                'total_exchanges'      => ExchangeRequest::count(),
                'active_currencies'    => Currency::where('status', 'active')->count(),
                'pending_kyc'          => KycDocument::where('status', 'pending')->count(),
                'open_tickets'         => SupportTicket::where('status', 'open')->count(),
                'total_volume_usd'     => (float) ExchangeRequest::where('status', 'completed')->sum('amount'),
            ];
        });

        return response()->json($data);
    }

    public function rateHistory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency_id' => ['required', 'exists:currencies,id'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $days = $data['days'] ?? 30;
        $history = ExchangeRateHistory::where('currency_id', $data['currency_id'])
            ->where('recorded_at', '>=', now()->subDays($days))
            ->orderBy('recorded_at')
            ->get(['rate', 'recorded_at']);

        return response()->json(['data' => $history]);
    }
}
