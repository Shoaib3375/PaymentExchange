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

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        $query = trim($data['q']);
        $results = [];

        // Search users
        $users = User::where('is_admin', false)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('email', 'like', "%{$query}%");
            })
            ->limit(5)
            ->get(['id', 'name', 'email', 'status'])
            ->map(function ($user) {
                return [
                    'type' => 'user',
                    'id' => $user->id,
                    'title' => $user->name,
                    'subtitle' => $user->email,
                    'badge' => ucfirst($user->status),
                    'url' => "/admin/users/{$user->id}",
                ];
            });

        // Search exchanges by reference or user
        $exchanges = ExchangeRequest::whereHas('user', function ($q) use ($query) {
            $q->where('name', 'like', "%{$query}%")
              ->orWhere('email', 'like', "%{$query}%");
        })
            ->orWhere('reference', 'like', "%{$query}%")
            ->with('user')
            ->limit(5)
            ->get(['id', 'reference', 'user_id', 'status', 'amount'])
            ->map(function ($exchange) {
                return [
                    'type' => 'exchange',
                    'id' => $exchange->id,
                    'title' => $exchange->reference,
                    'subtitle' => $exchange->user?->email ?? 'Unknown user',
                    'badge' => ucfirst($exchange->status),
                    'url' => "/admin/exchanges/{$exchange->id}",
                ];
            });

        // Search transactions (wallets)
        $wallets = \App\Models\Wallet::whereHas('user', function ($q) use ($query) {
            $q->where('name', 'like', "%{$query}%")
              ->orWhere('email', 'like', "%{$query}%");
        })
            ->with(['user', 'currency'])
            ->limit(5)
            ->get()
            ->map(function ($wallet) {
                return [
                    'type' => 'wallet',
                    'id' => $wallet->id,
                    'title' => $wallet->user?->name . ' (' . $wallet->currency?->code . ')',
                    'subtitle' => $wallet->user?->email ?? 'Unknown user',
                    'badge' => number_format($wallet->balance, 2),
                    'url' => "/admin/wallets/{$wallet->id}",
                ];
            });

        $results = array_merge(
            $users->toArray(),
            $exchanges->toArray(),
            $wallets->toArray()
        );

        return response()->json(['data' => $results]);
    }
}
