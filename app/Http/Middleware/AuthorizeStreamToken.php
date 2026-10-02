<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the short-lived stream token issued by OrderStreamTokenController.
 *
 * Applied to GET /v1/orders/{order}/stream as a replacement for
 * AuthorizeTokenFromQuery (which passed the full Sanctum PAT in the URL).
 *
 * The stream token is:
 *   - 90-second TTL
 *   - Single-use (consumed on first successful validation)
 *   - Scoped to a specific user_id + order_id pair
 *   - Stored only in the cache (Redis / file), never in the DB
 *
 * If validation fails, returns 401 so the client can fall back to polling.
 */
class AuthorizeStreamToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $streamToken = (string) $request->query('stream_token', '');

        if (empty($streamToken)) {
            return response()->json(['message' => 'Stream token required.'], 401);
        }

        $cacheKey = "stream_token:{$streamToken}";
        $payload  = Cache::get($cacheKey);

        if (! $payload) {
            return response()->json(['message' => 'Stream token expired or invalid.'], 401);
        }

        // Consume the token — one-time use
        Cache::forget($cacheKey);

        // Bind the validated user_id onto the request so OrderStreamController
        // can authorise without re-doing a DB lookup for the user
        $request->attributes->set('stream_user_id', $payload['user_id']);
        $request->attributes->set('stream_order_id', $payload['order_id']);

        return $next($request);
    }
}
