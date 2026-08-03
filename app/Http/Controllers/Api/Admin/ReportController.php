<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $days = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:365']])['days'] ?? 30;

        $exchangesByStatus = ExchangeRequest::query()
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $volumeByDay = ExchangeRequest::query()
            ->where('created_at', '>=', now()->subDays($days))
            ->select(DB::raw('DATE(created_at) as date'), DB::raw('SUM(amount) as volume'), DB::raw('count(*) as count'))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return response()->json([
            'exchanges_by_status' => $exchangesByStatus,
            'volume_by_day' => $volumeByDay,
            'new_users' => User::where('is_admin', false)
                ->where('created_at', '>=', now()->subDays($days))
                ->count(),
        ]);
    }

    public function exportExchanges(Request $request): JsonResponse
    {
        $exchanges = ExchangeRequest::with(['user', 'fromCurrency', 'toCurrency'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')
            ->limit(1000)
            ->get()
            ->map(fn ($e) => [
                'reference' => $e->reference,
                'user' => $e->user?->email,
                'type' => $e->type,
                'from' => $e->fromCurrency->code,
                'to' => $e->toCurrency->code,
                'amount' => $e->amount,
                'fee' => $e->fee,
                'status' => $e->status,
                'created_at' => $e->created_at,
            ]);

        return response()->json(['data' => $exchanges]);
    }
}
