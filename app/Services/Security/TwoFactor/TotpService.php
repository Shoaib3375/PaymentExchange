<?php

namespace App\Services\Security\TwoFactor;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;

/**
 * TotpService — RFC 6238 TOTP operations using pragmarx/google2fa.
 *
 * Responsible for secret generation, QR code rendering, provisioning URI
 * construction, and code verification with replay protection support.
 */
class TotpService
{
    public function __construct(
        private readonly Google2FA $google2fa,
    ) {}

    /**
     * Generate a cryptographically secure 32-character base32 secret.
     */
    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    /**
     * Build the otpauth:// provisioning URI.
     *
     * @param  string  $secret  Base32-encoded TOTP secret.
     * @param  string  $email   User's email address (displayed in authenticator app).
     */
    public function getOtpauthUri(string $secret, string $email): string
    {
        return $this->google2fa->getQRCodeUrl('AGIO', $email, $secret);
    }

    /**
     * Render a QR code PNG (or SVG if Imagick unavailable) and return as
     * a base64-encoded data URI suitable for embedding in HTML/JSON.
     *
     * @param  string  $secret  Base32-encoded TOTP secret.
     * @param  string  $email   User's email address.
     * @return string  data:image/svg+xml;base64,... (or image/png if Imagick present)
     */
    public function generateQrCode(string $secret, string $email): string
    {
        $uri = $this->getOtpauthUri($secret, $email);

        $renderer = new ImageRenderer(
            new RendererStyle(300),
            new SvgImageBackEnd(),
        );

        $writer = new Writer($renderer);
        $svg    = $writer->writeString($uri);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Verify a user-supplied TOTP code with replay protection.
     *
     * Uses verifyKeyNewer() so each time-step index can only be used once.
     * The returned 'step' value MUST be stored as last_used_step in the DB.
     *
     * @param  string    $secret        Base32-encoded TOTP secret.
     * @param  string    $code          6-digit code submitted by the user.
     * @param  int|null  $lastUsedStep  Last accepted time-step counter (or null).
     * @return array{matched: bool, step: int|null}
     */
    public function verify(string $secret, string $code, ?int $lastUsedStep): array
    {
        $code = trim($code);

        if (! preg_match('/^\d{6}$/', $code)) {
            return ['matched' => false, 'step' => null];
        }

        // verifyKeyNewer returns the matched timestamp counter or false.
        // Window of 1 = ±1 step (±30 seconds) to tolerate clock skew.
        $matched = $this->google2fa->verifyKeyNewer(
            $secret,
            $code,
            $lastUsedStep,
            1,
        );

        if ($matched === false) {
            return ['matched' => false, 'step' => null];
        }

        return ['matched' => true, 'step' => (int) $matched];
    }
}
