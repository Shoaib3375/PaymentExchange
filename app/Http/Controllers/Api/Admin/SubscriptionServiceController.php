<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubscriptionServiceController extends Controller
{
    public function index(): JsonResponse
    {
        $services = SubscriptionService::withCount('plans')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $services]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'        => 'required|string|max:100',
            'provider'    => 'required|string|max:100',
            'category'    => 'required|string|max:50',
            'badge'       => 'required|string|max:10',
            'color'       => 'required|string|max:20',
            'description' => 'nullable|string|max:500',
            'status'      => 'in:active,disabled',
            'sort_order'  => 'integer|min:0',
            'image'       => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('subscription-services', 'public');
        }

        $service = SubscriptionService::create([...$data, 'image_path' => $imagePath]);

        return response()->json(['service' => $service->load('plans')], 201);
    }

    public function show(SubscriptionService $subscriptionService): JsonResponse
    {
        return response()->json(['service' => $subscriptionService->load('plans')]);
    }

    public function update(Request $request, SubscriptionService $subscriptionService): JsonResponse
    {
        $data = $request->validate([
            'name'        => 'sometimes|string|max:100',
            'provider'    => 'sometimes|string|max:100',
            'category'    => 'sometimes|string|max:50',
            'badge'       => 'sometimes|string|max:10',
            'color'       => 'sometimes|string|max:20',
            'description' => 'nullable|string|max:500',
            'status'      => 'in:active,disabled',
            'sort_order'  => 'integer|min:0',
            'image'       => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        if ($request->hasFile('image')) {
            if ($subscriptionService->image_path) {
                Storage::disk('public')->delete($subscriptionService->image_path);
            }
            $data['image_path'] = $request->file('image')->store('subscription-services', 'public');
        }

        $subscriptionService->update($data);

        return response()->json(['service' => $subscriptionService->fresh()->load('plans')]);
    }

    public function destroy(SubscriptionService $subscriptionService): JsonResponse
    {
        if ($subscriptionService->image_path) {
            Storage::disk('public')->delete($subscriptionService->image_path);
        }
        $subscriptionService->delete();

        return response()->json(null, 204);
    }
}
