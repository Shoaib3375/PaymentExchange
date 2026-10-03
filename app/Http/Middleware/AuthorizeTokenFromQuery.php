<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allows EventSource / SSE clients to pass a Bearer token via ?token= query
 * parameter, since the EventSource Web API does not support custom headers.
 *
 * Applied only to the SSE stream route — do NOT apply globally.
 *
 * Security considerations:
 *   - Tokens in query strings may appear in server logs. This is acceptable
 *     for short-lived SSE connections where the token is a Sanctum PAT with
 *     the same expiry as the session.
 *   - The route is also protected by throttle:sse (10/min per user).
 *   - If you add HTTP access log scrubbing, exclude the `token` param.
 */
class AuthorizeTokenFromQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        // If a Bearer token is already present in the Authorization header,
        // don't override it.
        if (! $request->bearerToken() && $request->query('token')) {
            $token = (string) $request->query('token');
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        return $next($request);
    }
}
