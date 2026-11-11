<?php

namespace App\Services\Security\TwoFactor;

use App\Models\User;
use App\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * TwoFactorService — orchestrates 2FA enrollment, enabling, disabling,
 * status checks, and recovery-code regeneration.
 *
 * Relies on TotpService for TOTP operations and RecoveryCodeService for
 * recovery code lifecycle management.
 */
class TwoFactorService
{
    public function __construct(
        private readonly TotpService          $totpService,
        private readonly RecoveryCodeService  $recoveryCodeService,
    ) {}

    /**
     * Begin 2FA enrollment.
     *
     * Generates a new TOTP secret, stores it encrypted as pending_secret,
     * sets an expiry 10 minutes out, and returns the QR code / manual key
     * for the user to scan.
     *
     * @throws \Exception if 2FA is already enabled.
     * @return array{qr_code: string, manual_key: string, issuer: string, expires_in: int}
     */
    public function initSetup(User $user): array
    {
        if ($user->twoFactor?->isEnabled()) {
            throw new \Exception('2FA already enabled.');
        }

        $secret = $this->totpService->generateSecret();
        $qrCode = $this->totpService->generateQrCode($secret, $user->email);

        // Upsert — allow re-enrollment if previous pending record exists
        UserTwoFactor::updateOrCreate(
            ['user_id' => $user->id],
            [
                'pending_secret'    => $secret,
                'pending_expires_at' => now()->addMinutes(10),
                // Clear any previously active secret when re-enrolling
                'secret'            => null,
                'enabled_at'        => null,
                'last_used_step'    => null,
                'recovery_codes'    => null,
                'confirmed_at'      => null,
            ],
        );

        return [
            'qr_code'    => $qrCode,
            'manual_key' => $secret,
            'issuer'     => 'AGIO',
            'expires_in' => 600,
        ];
    }

    /**
     * Confirm enrollment by verifying the first TOTP code.
     *
     * Promotes pending_secret → secret, generates 10 recovery codes, writes
     * an audit event, and returns the plaintext codes (shown once only).
     *
     * @throws \Exception on expired enrollment or invalid TOTP code.
     * @return array{recovery_codes: string[]}
     */
    public function enable(User $user, string $code): array
    {
        // Force a fresh DB query — the in-memory $user may have the relationship
        // cached as null if the record was just created by initSetup() in the
        // same request (Eloquent caches relationship results on the model instance).
        $user->load('twoFactor');
        $tf = $user->twoFactor;

        if (! $tf || ! $tf->pending_secret) {
            throw new \Exception('No pending 2FA enrollment found.');
        }

        if ($tf->isPendingExpired()) {
            throw new \Exception('2FA enrollment has expired. Please start setup again.');
        }

        $result = $this->totpService->verify($tf->pending_secret, $code, null);

        if (! $result['matched']) {
            throw new \Exception('Invalid authenticator code.');
        }

        $plainCodes  = $this->recoveryCodeService->generate();
        $hashedCodes = $this->recoveryCodeService->hash($plainCodes);

        DB::transaction(function () use ($tf, $result, $hashedCodes): void {
            $tf->secret             = $tf->pending_secret;
            $tf->pending_secret     = null;
            $tf->pending_expires_at = null;
            $tf->enabled_at         = now();
            $tf->confirmed_at       = now();
            $tf->last_used_step     = $result['step'];
            $tf->recovery_codes     = $hashedCodes;
            $tf->save();
        });

        activity('security')
            ->causedBy($user)
            ->withProperties(['ip' => request()->ip()])
            ->log('2fa.enabled');

        // Notify user that 2FA was enabled on their account
        try {
            \Illuminate\Support\Facades\Mail::to($user->email)->queue(
                new \App\Mail\SecurityAlertEmail(
                    $user,
                    'Two-Factor Authentication Enabled',
                    'Two-factor authentication has been successfully enabled on your account. You will now need your authenticator app to sign in.',
                    request()->ip(),
                )
            );
        } catch (\Throwable) {}

        return ['recovery_codes' => $plainCodes];
    }

    /**
     * Disable 2FA after verifying the user's password and a TOTP or recovery code.
     *
     * @param  string  $type  'totp' or 'recovery'
     * @throws \Exception on invalid password or invalid code.
     */
    public function disable(User $user, string $password, string $code, string $type = 'totp'): void
    {
        if (! Hash::check($password, $user->password)) {
            throw new \Exception('Invalid password.');
        }

        $tf = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            throw new \Exception('2FA is not enabled.');
        }

        if ($type === 'recovery' || $type === 'recovery_code') {
            $index = $this->recoveryCodeService->verify($code, $tf->recovery_codes ?? []);
            if ($index === false) {
                throw new \Exception('Invalid recovery code.');
            }
        } else {
            $result = $this->totpService->verify($tf->secret, $code, $tf->last_used_step);
            if (! $result['matched']) {
                throw new \Exception('Invalid authenticator code.');
            }
        }

        DB::transaction(function () use ($tf): void {
            $tf->delete();
        });

        activity('security')
            ->causedBy($user)
            ->withProperties(['ip' => request()->ip()])
            ->log('2fa.disabled');

        // Alert user that 2FA was disabled
        try {
            \Illuminate\Support\Facades\Mail::to($user->email)->queue(
                new \App\Mail\SecurityAlertEmail(
                    $user,
                    'Two-Factor Authentication Disabled',
                    'Two-factor authentication has been disabled on your account. If you did not do this, please secure your account immediately.',
                    request()->ip(),
                )
            );
        } catch (\Throwable) {}
    }

    /**
     * Return the current 2FA status for a user.
     *
     * @return array{enabled: bool, enabled_at: string|null, recovery_codes_remaining: int}
     */
    public function getStatus(User $user): array
    {
        $tf = $user->twoFactor;

        return [
            'enabled'                  => $tf?->isEnabled() ?? false,
            'enabled_at'               => $tf?->enabled_at?->toIso8601String(),
            'recovery_codes_remaining' => $tf?->remainingRecoveryCodes() ?? 0,
        ];
    }

    /**
     * Regenerate all 10 recovery codes after verifying password + TOTP.
     *
     * Returns the new plaintext codes (shown once only).
     *
     * @throws \Exception on invalid password or TOTP code, or if 2FA not enabled.
     * @return array{recovery_codes: string[]}
     */
    public function regenerateRecoveryCodes(User $user, string $password, string $code): array
    {
        if (! Hash::check($password, $user->password)) {
            throw new \Exception('Invalid password.');
        }

        $tf = $user->twoFactor;

        if (! $tf || ! $tf->isEnabled()) {
            throw new \Exception('2FA is not enabled.');
        }

        $result = $this->totpService->verify($tf->secret, $code, $tf->last_used_step);

        if (! $result['matched']) {
            throw new \Exception('Invalid authenticator code.');
        }

        $plainCodes  = $this->recoveryCodeService->generate();
        $hashedCodes = $this->recoveryCodeService->hash($plainCodes);

        DB::transaction(function () use ($tf, $result, $hashedCodes): void {
            $tf->recovery_codes = $hashedCodes;
            $tf->last_used_step = $result['step'];
            $tf->save();
        });

        activity('security')
            ->causedBy($user)
            ->withProperties(['ip' => request()->ip()])
            ->log('2fa.recovery_codes_regenerated');

        return ['recovery_codes' => $plainCodes];
    }
}
