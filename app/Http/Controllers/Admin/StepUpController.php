<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Security\TwoFactor\TotpService;
use App\Services\Security\TwoFactor\TwoFactorChallengeService;
use App\Services\StepUpAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * FE-M09a: Step-up authentication HTTP layer.
 *
 * POST /api/admin/step-up/request  — sends a 2FA challenge for the current user.
 * POST /api/admin/step-up/verify   — verifies the challenge and issues a step-up token.
 *
 * Both endpoints require auth:sanctum. The step-up feature must be enabled in
 * config('fintech.governance.step_up.enabled') for the token to gate anything,
 * but the endpoints are always available so the client can always call them.
 */
class StepUpController extends Controller
{
    public function __construct(
        private readonly TwoFactorChallengeService $challengeService,
        private readonly TotpService               $totpService,
        private readonly StepUpAuthService         $stepUpService,
    ) {}

    /**
     * POST /api/admin/step-up/request
     *
     * Checks that the user has 2FA enabled, then returns information the client
     * needs to show the TOTP prompt. No challenge token is issued here — the
     * existing POST /auth/2fa/challenge endpoint handles TOTP verification.
     *
     * Response:
     *   200 { success: true, message, data: { method: 'totp'|'none', action } }
     */
    public function request(Request $request): JsonResponse
    {
        $request->validate([
            'action' => ['required', 'string', 'max:100'],
        ]);

        $user = $request->user();
        $tf   = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            // 2FA not enrolled — step-up will rely on password re-auth when
            // 2FA is eventually made mandatory. For now, return the method as
            // 'none' so the client knows it cannot issue a TOTP code.
            return response()->json([
                'success' => true,
                'message' => '2FA not enrolled. Step-up challenge unavailable.',
                'data'    => [
                    'method' => 'none',
                    'action' => $request->input('action'),
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Present your TOTP code at POST /api/admin/step-up/verify.',
            'data'    => [
                'method'     => 'totp',
                'action'     => $request->input('action'),
                'expires_in' => (int) config('fintech.governance.step_up.window_seconds', 900),
            ],
        ]);
    }

    /**
     * POST /api/admin/step-up/verify
     *
     * Verifies the user's TOTP code for the given action and issues a step-up
     * token stored in Redis cache.
     *
     * Request body:
     *   action  string  required — the action being stepped up for
     *   code    string  required — 6-digit TOTP code
     *
     * Response:
     *   200 { success: true, message, data: { action, expires_in, verified_at } }
     */
    public function verify(Request $request): JsonResponse
    {
        $request->validate([
            'action' => ['required', 'string', 'max:100'],
            'code'   => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $user = $request->user();
        $tf   = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            return response()->json([
                'success' => false,
                'message' => '2FA not enrolled. Cannot complete step-up verification.',
            ], 422);
        }

        $result = $this->totpService->verify($tf->secret, $request->input('code'), $tf->last_used_step);

        if (! $result['matched']) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired TOTP code.',
            ], 422);
        }

        // Update replay protection marker.
        $tf->update(['last_used_step' => $result['step']]);

        // Derive session identifier from the Sanctum token.
        $token     = $user->currentAccessToken();
        $sessionId = $token && method_exists($token, 'getKey')
            ? (string) $token->getKey()
            : hash('sha256', $request->bearerToken() ?? '');

        $ttl    = (int) config('fintech.governance.step_up.window_seconds', 900);
        $action = $request->input('action');

        $this->stepUpService->issue($user->id, $action, $sessionId, $ttl);

        activity('security')
            ->causedBy($user)
            ->withProperties([
                'action' => $action,
                'ip'     => $request->ip(),
            ])
            ->log('step_up.verified');

        return response()->json([
            'success' => true,
            'message' => 'Step-up verified.',
            'data'    => [
                'action'      => $action,
                'expires_in'  => $ttl,
                'verified_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
