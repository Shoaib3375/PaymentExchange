<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\DisableTwoFactorRequest;
use App\Http\Requests\Auth\VerifyTwoFactorRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Security\TwoFactor\RecoveryCodeService;
use App\Services\Security\TwoFactor\TotpService;
use App\Services\Security\TwoFactor\TwoFactorChallengeService;
use App\Services\Security\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * TwoFactorController — HTTP layer for all 2FA management and challenge-resolution
 * endpoints.
 *
 * Unauthenticated endpoints (verify, recovery): protected only by the
 * throttle:2fa-verify rate limiter + challenge token.
 *
 * Authenticated endpoints (setup, enable, status, disable, regenerate,
 * challenge): protected by auth:sanctum middleware.
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactorService          $twoFactorService,
        private readonly TwoFactorChallengeService $challengeService,
        private readonly TotpService               $totpService,
        private readonly RecoveryCodeService       $recoveryCodeService,
    ) {}

    // ── Enrollment ────────────────────────────────────────────────────────────

    /**
     * POST /api/v1/auth/2fa/setup
     *
     * Begin 2FA enrollment. Returns a QR code (SVG data URI), manual secret
     * key, issuer name, and enrollment expiry (10 minutes).
     */
    public function setup(Request $request): JsonResponse
    {
        try {
            $result = $this->twoFactorService->initSetup($request->user());
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Authenticator setup initiated.',
            'data'    => $result,
        ]);
    }

    /**
     * POST /api/v1/auth/2fa/enable
     *
     * Confirm enrollment by verifying the first TOTP code. Returns 10 plaintext
     * recovery codes (shown exactly once).
     */
    public function enable(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        try {
            $result = $this->twoFactorService->enable($request->user(), $request->code);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication enabled.',
            'data'    => $result,
        ]);
    }

    /**
     * GET /api/v1/auth/2fa/status
     *
     * Returns current 2FA status for the authenticated user.
     * Never returns the secret or recovery codes.
     */
    public function status(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication status retrieved.',
            'data'    => $this->twoFactorService->getStatus($request->user()),
        ]);
    }

    // ── Challenge resolution (unauthenticated) ────────────────────────────────

    /**
     * POST /api/v1/auth/2fa/verify
     *
     * Exchange a challenge token + valid TOTP code for a full access token.
     * On success: consumes the challenge, issues Sanctum token + HttpOnly cookie.
     */
    public function verify(VerifyTwoFactorRequest $request): JsonResponse
    {
        $user = $this->challengeService->validateChallenge($request->challenge_token);

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired challenge.',
            ], 422);
        }

        $tf = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            return response()->json([
                'success' => false,
                'message' => '2FA not enabled.',
            ], 422);
        }

        $result = $this->totpService->verify($tf->secret, $request->code, $tf->last_used_step);

        if (! $result['matched']) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid authenticator code.',
            ], 422);
        }

        DB::transaction(function () use ($tf, $result, $request): void {
            $tf->update(['last_used_step' => $result['step']]);
            $this->challengeService->consumeChallenge($request->challenge_token);
        });

        $token = $user->createToken('auth')->plainTextToken;
        $this->trackSession($user, $request);

        return $this->buildTokenResponse($user, $token);
    }

    /**
     * POST /api/v1/auth/2fa/recovery
     *
     * Exchange a challenge token + recovery code for a full access token.
     * Consumes the used recovery slot (nulls it out permanently).
     */
    public function recovery(Request $request): JsonResponse
    {
        $request->validate([
            'challenge_token' => ['required', 'string', 'size:40'],
            'recovery_code'   => ['required', 'string'],
        ]);

        $user = $this->challengeService->validateChallenge($request->challenge_token);

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired challenge.',
            ], 422);
        }

        $tf = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            return response()->json([
                'success' => false,
                'message' => '2FA not enabled.',
            ], 422);
        }

        $index = $this->recoveryCodeService->verify($request->recovery_code, $tf->recovery_codes ?? []);

        if ($index === false) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid recovery code.',
            ], 422);
        }

        DB::transaction(function () use ($tf, $index, $request): void {
            $this->recoveryCodeService->consume($tf, $index);
            $this->challengeService->consumeChallenge($request->challenge_token);
        });

        activity('security')
            ->causedBy($user)
            ->withProperties(['ip' => $request->ip()])
            ->log('2fa.recovery_code_used');

        $token = $user->createToken('auth')->plainTextToken;
        $this->trackSession($user, $request);

        return $this->buildTokenResponse($user, $token);
    }

    // ── Management (authenticated) ────────────────────────────────────────────

    /**
     * POST /api/v1/auth/2fa/disable
     *
     * Disable 2FA after verifying the user's password and a TOTP or recovery code.
     */
    public function disable(DisableTwoFactorRequest $request): JsonResponse
    {
        try {
            $this->twoFactorService->disable(
                $request->user(),
                $request->password,
                $request->code,
                $request->type ?? 'totp',
            );
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication disabled.',
        ]);
    }

    /**
     * POST /api/v1/auth/2fa/recovery-codes/regenerate
     *
     * Regenerate all 10 recovery codes. Requires password + current TOTP.
     * Returns 10 new plaintext codes (shown once only).
     */
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
            'code'     => ['required', 'string'],
        ]);

        try {
            $result = $this->twoFactorService->regenerateRecoveryCodes(
                $request->user(),
                $request->password,
                $request->code,
            );
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Recovery codes regenerated.',
            'data'    => ['recovery_codes' => $result['recovery_codes']],
        ]);
    }

    /**
     * POST /api/v1/auth/2fa/challenge
     *
     * Sensitive-operation TOTP verification for an already-authenticated user.
     * Does NOT issue a new token — only confirms the user has physical access
     * to their authenticator app at this moment.
     */
    public function challenge(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $user = $request->user();
        $tf   = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            return response()->json([
                'success' => false,
                'message' => '2FA not enabled.',
            ], 422);
        }

        $result = $this->totpService->verify($tf->secret, $request->code, $tf->last_used_step);

        if (! $result['matched']) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid code.',
            ], 422);
        }

        $tf->update(['last_used_step' => $result['step']]);

        return response()->json([
            'success' => true,
            'message' => 'Verified.',
            'data'    => ['verified_at' => now()->toIso8601String()],
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Record a session entry for the user (mirrors AuthController::trackSession).
     */
    private function trackSession(User $user, Request $request): void
    {
        UserSession::create([
            'user_id'        => $user->id,
            'device'         => Str::limit($request->userAgent() ?? 'Unknown device', 120),
            'ip_address'     => $request->ip() ?? '0.0.0.0',
            'last_active_at' => now(),
        ]);
    }

    /**
     * Build an authenticated JSON response with an HttpOnly cookie
     * (mirrors AuthController::tokenResponse).
     *
     * Cookie attributes:
     *   HttpOnly  — not accessible via JS / document.cookie
     *   Secure    — HTTPS-only in production (SESSION_SECURE_COOKIE overrides)
     *   SameSite=Lax — blocks CSRF from cross-site origins
     *   max-age=30d — matches Sanctum personal access token lifetime
     */
    private function buildTokenResponse(User $user, string $token, int $status = 200): JsonResponse
    {
        $secure = config('session.secure') ?? app()->isProduction();
        $maxAge = 60 * 60 * 24 * 30; // 30 days in seconds

        $cookie = cookie(
            name:     'auth_token',
            value:    $token,
            minutes:  $maxAge / 60,
            path:     '/',
            domain:   null,
            secure:   $secure,
            httpOnly: true,
            raw:      false,
            sameSite: 'Lax',
        );

        return response()
            ->json([
                'user'  => new UserResource($user),
                'token' => $token,
            ], $status)
            ->withCookie($cookie);
    }
}
