<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class VerifyInternalServiceToken
{
    public function handle(Request $request, Closure $next)
    {
        $bearerToken = $request->bearerToken();
        if (! $bearerToken) {
            return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Missing service token.'], 401);
        }
        $token = PersonalAccessToken::findToken($bearerToken);
        if (! $token) {
            return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Invalid service token.'], 401);
        }
        if (! $token->can('service:internal')) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'Token does not have the required ability.'], 403);
        }
        auth()->setUser($token->tokenable);
        return $next($request);
    }
}
