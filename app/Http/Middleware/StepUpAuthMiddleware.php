<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\StepUpAuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * FE-M09a: Step-up authentication gate.
 *
 * Usage: add 'step-up:action-name' to route middleware.
 *
 * When fintech.governance.step_up.enabled is false, the middleware is a
 * complete no-op (passes through). Feature flags default to false so this
 * never blocks requests in a fresh deployment.
 *
 * Token cache key: stepup:{userId}:{action}:{sessionId}
 * TTL is read from config('fintech.governance.step_up.window_seconds'), default 900.
 */
final class StepUpAuthMiddleware
{
    public function __construct(
        private readonly StepUpAuthService $stepUpService,
    ) {}

    public function handle(Request $request, Closure $next, string $action = ''): Response
    {
        // Feature flag: if disabled, pass through unconditionally.
        if (! config('fintech.governance.step_up.enabled', false)) {
            return $next($request);
        }

        $user = $request->user();

        // Unauthenticated requests are rejected before the step-up check.
        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // Derive session identifier from the Sanctum token ID (most reliable per-token key).
        $sessionId = $this->resolveSessionId($request);

        if (! $this->stepUpService->validate($user->id, $action, $sessionId)) {
            return response()->json([
                'message'          => 'Step-up authentication required.',
                'error'            => 'STEP_UP_REQUIRED',
                'required_action'  => $action,
            ], 403);
        }

        return $next($request);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function resolveSessionId(Request $request): string
    {
        // Sanctum stores the current token on the user object; use its ID as the
        // session identifier so each token gets an independent step-up bucket.
        $token = $request->user()?->currentAccessToken();

        if ($token && method_exists($token, 'getKey')) {
            return (string) $token->getKey();
        }

        // Fallback: sha256 of the raw bearer token (never stored, opaque).
        $bearer = $request->bearerToken() ?? '';

        return hash('sha256', $bearer);
    }
}
