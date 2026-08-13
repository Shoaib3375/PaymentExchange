<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\UserNotification;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notifications = $request->user()->userNotifications()
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json(NotificationResource::collection($notifications)->response()->getData(true));
    }

    public function markRead(Request $request, UserNotification $notification): JsonResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $notification->update(['read_at' => now()]);
        CacheService::flushNotifBadge($request->user()->id);

        return response()->json(['data' => new NotificationResource($notification)]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->userNotifications()->whereNull('read_at')->update(['read_at' => now()]);
        CacheService::flushNotifBadge($request->user()->id);

        return response()->json(['message' => 'All notifications marked as read.']);
    }
}
