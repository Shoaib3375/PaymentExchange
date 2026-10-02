<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->where('is_admin', false);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($kyc = $request->query('kyc_status')) {
            $query->where('kyc_status', $kyc);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        $users = $query
            ->withCount('exchangeRequests')
            ->withCount('orders as orders_count')
            ->withSum(['orders as orders_volume_usd' => function ($q) {
                $q->where('status', 'completed');
            }], 'sell_amount')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json(UserResource::collection($users)->response()->getData(true));
    }

    public function show(User $user): JsonResponse
    {
        $user->load(['wallets.currency', 'kycDocuments']);

        return response()->json(['data' => new UserResource($user)]);
    }

    public function suspend(User $user): JsonResponse
    {
        $user->update(['status' => 'suspended']);

        return response()->json(['data' => new UserResource($user->fresh())]);
    }

    public function ban(User $user): JsonResponse
    {
        $user->update(['status' => 'banned']);
        $user->tokens()->delete();

        return response()->json(['data' => new UserResource($user->fresh())]);
    }

    public function activate(User $user): JsonResponse
    {
        $user->update(['status' => 'active']);

        return response()->json(['data' => new UserResource($user->fresh())]);
    }
}
