<?php

declare(strict_types=1);

namespace App\Http\Middleware\Investigation;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * FE-M11.1: a token that carries the investigation ability may only be used on the investigation
 * API. Sanctum does not enforce abilities on ordinary routes, so without this guard the read-only
 * AGIO credential could call any route that accepts "any authenticated user", including write routes.
 *
 * Runs in the api group, before route authentication. It only acts when a bearer token is present
 * and the path is outside /api/internal/investigation/v1/. Requests without a bearer token, and
 * every token that does not hold the investigation ability, pass through unchanged.
 */
class RestrictInvestigationTokenScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer === null || $request->is(AuditInvestigationRequest::PATH_PATTERN)) {
            return $next($request);
        }

        $token = PersonalAccessToken::findToken($bearer);

        if ($token !== null && in_array((string) config('fintech.investigation.ability'), (array) $token->abilities, true)) {
            return response()->json([
                'code'    => 'INVESTIGATION_TOKEN_SCOPE_RESTRICTED',
                'message' => 'This token is restricted to the investigation read API.',
            ], 403);
        }

        return $next($request);
    }
}
