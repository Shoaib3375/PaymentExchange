<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UserSession;
use App\Services\SettingService;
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

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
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

        $token = $user->createToken('auth')->plainTextToken;
        $this->trackSession($user, $request);

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ]);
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

        return response()->json(['message' => 'Logged out.']);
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
}
