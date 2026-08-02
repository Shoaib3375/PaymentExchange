<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\KycDocument;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserNotification;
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
                'users_total'               => User::where('is_admin', false)->count(),
                'users_active'              => User::where('is_admin', false)->where('status', 'active')->count(),
                'exchanges_pending'         => ExchangeRequest::where('status', 'pending')->count(),
                'exchanges_completed_today' => ExchangeRequest::where('status', 'completed')->whereDate('completed_at', today())->count(),
                'kyc_pending'               => KycDocument::where('status', 'pending')->count(),
                'tickets_open'              => SupportTicket::where('status', 'open')->count(),
                'guest_exchanges_pending'   => GuestExchange::whereIn('status', ['pending_payment', 'under_review'])->count(),
                'volume_today'              => (string) ExchangeRequest::whereDate('created_at', today())->sum('amount'),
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
