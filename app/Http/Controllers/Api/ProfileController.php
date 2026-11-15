<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\UserResource;
use App\Models\UserSession;
use App\Services\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => new UserResource($request->user())]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string'],
            'country' => ['sometimes', 'string', 'max:100'],
            'avatar' => ['nullable', 'file', 'image', 'max:2048'],
        ]);

        if ($request->hasFile('avatar')) {
            $data['avatar_path'] = $request->file('avatar')->store('avatars', 'local');
        }

        unset($data['avatar']);
        $user->update($data);

        return response()->json(['user' => new UserResource($user->fresh())]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $user->update(['password' => $data['password']]);

        return response()->json(['message' => 'Password updated.']);
    }

    public function sessions(Request $request): JsonResponse
    {
        $sessions = $request->user()->sessions()
            ->whereNull('revoked_at')
            ->orderByDesc('last_active_at')
            ->get()
            ->map(fn (UserSession $s) => [
                'id' => $s->id,
                'device' => $s->device,
                'ip_address' => $s->ip_address,
                'last_active_at' => $s->last_active_at,
            ]);

        return response()->json(['data' => $sessions]);
    }

    public function revokeSession(Request $request, UserSession $session): JsonResponse
    {
        if ($session->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $session->update(['revoked_at' => now()]);

        return response()->json(['message' => 'Session revoked.']);
    }

    public function enableTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();

        /** @var TotpService $totp */
        $totp = app(TotpService::class);

        // Generate a proper base32 TOTP secret compatible with authenticator apps.
        // Store as pending (two_factor_enabled_at remains null until confirmed).
        $secret = $totp->generateSecret();

        $user->update([
            'two_factor_secret'     => encrypt($secret),
            'two_factor_enabled_at' => null, // not active until TOTP code confirmed
        ]);

        $otpauthUri = $totp->otpauthUri($secret, $user->email);

        return response()->json([
            'message'     => 'Scan the QR code in your authenticator app, then confirm with POST /me/2fa/confirm.',
            'secret'      => $secret,          // show once for manual entry
            'otpauth_uri' => $otpauthUri,       // for QR code generation on the frontend
        ]);
    }

    public function confirmTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->two_factor_secret) {
            return response()->json(['message' => '2FA setup not started.'], 422);
        }

        if ($user->two_factor_enabled_at) {
            return response()->json(['message' => '2FA is already active.'], 422);
        }

        // Require a valid TOTP code — proves the user has successfully scanned
        // the secret into their authenticator app before we activate 2FA.
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $secret = decrypt($user->two_factor_secret);

        /** @var TotpService $totp */
        $totp = app(TotpService::class);

        if (! $totp->verify($secret, $request->code)) {
            return response()->json(['message' => 'Invalid authenticator code.'], 422);
        }

        $user->update(['two_factor_enabled_at' => now()]);

        return response()->json(['message' => 'Two-factor authentication enabled.']);
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($request->password, $request->user()->password)) {
            return response()->json(['message' => 'Incorrect password.'], 403);
        }

        $request->user()->update([
            'two_factor_secret' => null,
            'two_factor_enabled_at' => null,
        ]);

        return response()->json(['message' => 'Two-factor authentication disabled.']);
    }
}
