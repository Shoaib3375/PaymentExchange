<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionOrder;
use App\Services\ReferenceGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubscriptionOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $orders = $request->user()
            ->subscriptionOrders()
            ->latest()
            ->paginate(20);

        return response()->json($orders);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_name'     => 'required|string|max:100',
            'service_provider' => 'required|string|max:100',
            'service_category' => 'required|string|max:50',
            'plan_label'       => 'required|string|max:100',
            'amount_usd'       => 'required|numeric|min:0.01',
            'amount_bdt'       => 'required|numeric|min:1',
            'account_email'    => 'required|string|max:255',
            'payment_method'   => 'required|in:bkash,nagad,bank',
            'proof'            => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('subscription-proofs', 'private');
        }

        $order = SubscriptionOrder::create([
            ...$data,
            'user_id'    => $request->user()->id,
            'reference'  => ReferenceGenerator::generate('SUB'),
            'proof_path' => $proofPath,
        ]);

        return response()->json(['order' => $order], 201);
    }

    public function show(Request $request, SubscriptionOrder $subscriptionOrder): JsonResponse
    {
        abort_if($subscriptionOrder->user_id !== $request->user()->id, 403);

        return response()->json(['order' => $subscriptionOrder]);
    }
}
