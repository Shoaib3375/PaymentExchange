<?php

declare(strict_types=1);

namespace App\Http\Middleware\Investigation;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * FE-M11.1: strict identity check, applied after auth:sanctum and abilities:service:investigation:read.
 *
 * The ability middleware alone is not enough: a wildcard token ('*') and a stateful SPA session
 * (TransientToken) both satisfy any ability. This middleware requires that
 *   - the credential is a real personal access token (no cookie session),
 *   - its abilities are exactly [service:investigation:read],
 *   - it has an expiry date that is still in the future,
 *   - the owner is an active user whose only role is service_account and who is not an admin.
 */
class EnsureInvestigationServiceIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        $user  = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user || ! $token instanceof PersonalAccessToken) {
            return $this->deny('INVESTIGATION_TOKEN_REQUIRED', 'A personal access token is required.');
        }

        $ability = (string) config('fintech.investigation.ability');

        if (array_values((array) $token->abilities) !== [$ability]) {
            return $this->deny('INVESTIGATION_TOKEN_SCOPE', 'The token must hold only the investigation read ability.');
        }

        if ($token->expires_at === null || $token->expires_at->isPast()) {
            return $this->deny('INVESTIGATION_TOKEN_EXPIRY', 'The token must have a future expiry date.');
        }

        $roles = $user->getRoleNames()->all();

        if ($user->is_admin || $roles !== ['service_account'] || ($user->status ?? 'active') !== 'active') {
            return $this->deny('INVESTIGATION_IDENTITY', 'The token owner is not a dedicated investigation service account.');
        }

        return $next($request);
    }

    private function deny(string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message], 403);
    }
}
