<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionPlanController extends Controller
{
    public function store(Request $request, SubscriptionService $subscriptionService): JsonResponse
    {
        $data = $request->validate([
            'label'           => 'required|string|max:100',
            'tier'            => 'nullable|string|max:50',
            'duration_months' => 'required|integer|min:1',
            'price_usd'       => 'required|numeric|min:0.01',
            'is_popular'      => 'boolean',
            'status'          => 'in:active,disabled',
            'sort_order'      => 'integer|min:0',
        ]);

        $plan = $subscriptionService->plans()->create($data);

        return response()->json(['plan' => $plan], 201);
    }

    public function update(Request $request, SubscriptionService $subscriptionService, SubscriptionPlan $plan): JsonResponse
    {
        abort_if($plan->subscription_service_id !== $subscriptionService->id, 404);

        $data = $request->validate([
            'label'           => 'sometimes|string|max:100',
            'tier'            => 'nullable|string|max:50',
            'duration_months' => 'sometimes|integer|min:1',
            'price_usd'       => 'sometimes|numeric|min:0.01',
            'is_popular'      => 'boolean',
            'status'          => 'in:active,disabled',
            'sort_order'      => 'integer|min:0',
        ]);

        $plan->update($data);

        return response()->json(['plan' => $plan->fresh()]);
    }

    public function destroy(SubscriptionService $subscriptionService, SubscriptionPlan $plan): JsonResponse
    {
        abort_if($plan->subscription_service_id !== $subscriptionService->id, 404);
        $plan->delete();

        return response()->json(null, 204);
    }
}
