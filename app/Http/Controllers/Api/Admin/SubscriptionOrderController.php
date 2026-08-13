<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SubscriptionOrder::with('user:id,name,email')
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('reference', 'like', "%{$request->search}%")
                  ->orWhere('service_name', 'like', "%{$request->search}%")
                  ->orWhere('account_email', 'like', "%{$request->search}%")
                  ->orWhereHas('user', fn($u) => $u->where('name', 'like', "%{$request->search}%")
                      ->orWhere('email', 'like', "%{$request->search}%"));
            });
        }

        return response()->json($query->paginate(20));
    }

    public function show(SubscriptionOrder $subscriptionOrder): JsonResponse
    {
        return response()->json(['order' => $subscriptionOrder->load('user:id,name,email,phone')]);
    }

    public function updateStatus(Request $request, SubscriptionOrder $subscriptionOrder): JsonResponse
    {
        $data = $request->validate([
            'status'      => 'required|in:pending,processing,completed,rejected',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $subscriptionOrder->update([
            'status'      => $data['status'],
            'admin_notes' => $data['admin_notes'] ?? $subscriptionOrder->admin_notes,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return response()->json(['order' => $subscriptionOrder->fresh()]);
    }
}
