<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UserSession;
use App\Services\SettingService;
use App\Services\TotpService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        if (! SettingService::get('registrations_open', true)) {
            return response()->json(['message' => 'Registrations are currently closed.'], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:50', 'unique:users,username', 'alpha_dash'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
            'phone' => ['nullable', 'string', 'max:30'],
            'country' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string'],
            'referral_code' => ['nullable', 'string'],
        ]);

        $referrerId = null;
        if (! empty($data['referral_code'])) {
            $referrerId = User::where('referral_code', $data['referral_code'])
                ->orWhere('username', $data['referral_code'])
                ->value('id');
        }

        $user = User::create([
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => $data['password'],
            'country' => $data['country'],
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'referred_by' => $referrerId,
            'status' => 'active',
        ]);

        $user->assignRole('customer');

        $token = $user->createToken('auth')->plainTextToken;
        $this->trackSession($user, $request);

        return $this->tokenResponse($user, $token, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'login'    => ['required', 'string'],
            'password' => ['required', 'string'],
            'code'     => ['nullable', 'string', 'size:6', 'regex:/^\d{6}$/'], // TOTP code when 2FA active
        ]);

        $user = User::where('email', $credentials['login'])
            ->orWhere('username', $credentials['login'])
            ->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['login' => ['Invalid credentials.']]);
        }

        if (! $user->isActive()) {
            throw ValidationException::withMessages(['login' => ['Account is not active.']]);
        }

        // ── 2FA check ─────────────────────────────────────────────────────────
        // If the user has 2FA enabled, require a valid TOTP code before issuing a token.
        if ($user->two_factor_enabled_at && $user->two_factor_secret) {
            if (empty($credentials['code'])) {
                // Tell the client a code is required — do NOT issue a token.
                return response()->json([
                    'two_factor_required' => true,
                    'message' => 'Two-factor authentication code required.',
                ], 403);
            }

            $secret = decrypt($user->two_factor_secret);

            /** @var TotpService $totp */
            $totp = app(TotpService::class);

            if (! $totp->verify($secret, $credentials['code'])) {
                throw ValidationException::withMessages(['code' => ['Invalid authenticator code.']]);
            }
        }

        $token = $user->createToken('auth')->plainTextToken;
        $this->trackSession($user, $request);

        return $this->tokenResponse($user, $token);
    }

    public function sendVerificationEmail(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email already verified.'], 422);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'Verification email sent.']);
    }

    public function verifyEmail(Request $request): \Illuminate\Http\RedirectResponse
    {
        $frontendUrl = config('app.url', env('APP_URL', 'http://localhost:3000'));

        $user = User::find($request->query('id'));

        if (! $user || ! hash_equals((string) $request->route('hash'), sha1($user->getEmailForVerification()))) {
            return redirect($frontendUrl . '/profile?verified=invalid');
        }

        if (! $request->hasValidSignature()) {
            return redirect($frontendUrl . '/profile?verified=expired');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return redirect($frontendUrl . '/profile?verified=1');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        // Clear the HttpOnly auth cookie
        return response()
            ->json(['message' => 'Logged out.'])
            ->withCookie(cookie()->forget('auth_token'));
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::sendResetLink($request->only('email'));

        return response()->json(['message' => 'If that email exists, a reset link has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::reset(
            $request->only('email', 'token', 'password', 'password_confirmation'),
            function (User $user, string $password) {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => __($status)], 422);
        }

        return response()->json(['message' => 'Password has been reset. Please log in.']);
    }

    private function trackSession(User $user, Request $request): void
    {
        UserSession::create([
            'user_id' => $user->id,
            'device' => Str::limit($request->userAgent() ?? 'Unknown device', 120),
            'ip_address' => $request->ip() ?? '0.0.0.0',
            'last_active_at' => now(),
        ]);
    }

    /**
     * Build an authenticated JSON response with an HttpOnly cookie.
     *
     * The token is set as an HttpOnly, SameSite=Lax cookie so it cannot be
     * read by JavaScript (XSS protection). The JSON body still returns the
     * token for backwards compatibility with non-browser clients (mobile apps,
     * API integrations) but the cookie is the secure browser-side channel.
     *
     * Cookie attributes:
     *   HttpOnly  — not accessible via document.cookie or JS
     *   Secure    — only sent over HTTPS (omitted in local HTTP dev)
     *   SameSite=Lax — sent on same-site navigations, blocks CSRF from cross-site
     *   max-age=30d — matches Sanctum personal access token lifetime
     */
    private function tokenResponse(User $user, string $token, int $status = 200): JsonResponse
    {
        $secure   = app()->isProduction();
        $maxAge   = 60 * 60 * 24 * 30; // 30 days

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
                'token' => $token, // kept for non-browser API clients
            ], $status)
            ->withCookie($cookie);
    }
}
