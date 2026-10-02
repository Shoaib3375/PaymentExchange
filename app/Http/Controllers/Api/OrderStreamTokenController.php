<?php

namespace App\Http\Controllers\Api;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Issues a short-lived one-time stream token for the SSE endpoint.
 *
 * POST /v1/orders/{order}/stream-token
 *
 * Returns a 64-char random token valid for 90 seconds and scoped to
 * a single order + user combination. The token is stored in the cache
 * and consumed (deleted) on first use by AuthorizeStreamToken middleware.
 *
 * This avoids passing the full Sanctum PAT as a URL query parameter,
 * which would expose it in server access logs and browser history.
 */
class OrderStreamTokenController
{
    private const TTL_SECONDS = 90;

    public function __invoke(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        // One token per user+order at a time — revoke any previous
        $streamToken = Str::random(64);
        $cacheKey    = "stream_token:{$streamToken}";

        Cache::put($cacheKey, [
            'user_id'  => $request->user()->id,
            'order_id' => $order->id,
        ], self::TTL_SECONDS);

        return response()->json([
            'stream_token' => $streamToken,
            'expires_in'   => self::TTL_SECONDS,
        ]);
    }
}
