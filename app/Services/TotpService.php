<?php

namespace App\Services;

/**
 * TotpService — RFC 6238 Time-based One-Time Password implementation.
 *
 * No external dependencies. Uses PHP's built-in hash_hmac() with SHA-1
 * per the TOTP/HOTP standard (RFC 4226 / RFC 6238).
 *
 * Generates base32-encoded secrets compatible with Google Authenticator,
 * Authy, Aegis, and any RFC 6238-compliant app.
 */
class TotpService
{
    /** Time step in seconds (standard = 30). */
    private const STEP = 30;

    /** Number of digits in the OTP (standard = 6). */
    private const DIGITS = 6;

    /**
     * How many time-step windows to accept either side of the current time.
     * 1 = ±30 seconds (accounts for clock skew between server and device).
     */
    private const WINDOW = 1;

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Generate a cryptographically random base32-encoded secret.
     * 20 bytes → 160 bits → 32 base32 characters.
     */
    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(20));
    }

    /**
     * Generate the current TOTP code for a given secret.
     * Useful for testing and QR code setup confirmation.
     */
    public function currentCode(string $base32Secret): string
    {
        $counter = (int) floor(time() / self::STEP);
        return $this->hotp($base32Secret, $counter);
    }

    /**
     * Verify a user-supplied TOTP code against the secret.
     * Accepts codes within ±WINDOW time steps to handle clock skew.
     *
     * @param  string  $base32Secret  The user's stored secret (base32-encoded).
     * @param  string  $code          The 6-digit code the user submitted.
     */
    public function verify(string $base32Secret, string $code): bool
    {
        $code = trim($code);

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $counter = (int) floor(time() / self::STEP);

        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            if (hash_equals($this->hotp($base32Secret, $counter + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build an otpauth:// URI for QR code generation.
     * Compatible with Google Authenticator and all major TOTP apps.
     *
     * @param  string  $secret   Base32-encoded secret.
     * @param  string  $email    User's email (shown in the authenticator app).
     * @param  string  $issuer   App name shown in the authenticator app.
     */
    public function otpauthUri(string $secret, string $email, string $issuer = 'PaymentExchange'): string
    {
        $params = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::STEP,
        ]);

        $label = rawurlencode($issuer) . ':' . rawurlencode($email);

        return "otpauth://totp/{$label}?{$params}";
    }

    // ── Private: HOTP core ────────────────────────────────────────────────────

    /**
     * RFC 4226 HMAC-based OTP for a given counter value.
     */
    private function hotp(string $base32Secret, int $counter): string
    {
        $key = $this->base32Decode($base32Secret);

        // Pack counter as big-endian 64-bit unsigned int
        $counterBytes = pack('N*', 0) . pack('N*', $counter);

        $hmac = hash_hmac('sha1', $counterBytes, $key, true);

        // Dynamic truncation (RFC 4226 §5.3)
        $offset = ord($hmac[19]) & 0x0F;
        $code = (
            ((ord($hmac[$offset])     & 0x7F) << 24) |
            ((ord($hmac[$offset + 1]) & 0xFF) << 16) |
            ((ord($hmac[$offset + 2]) & 0xFF) <<  8) |
            ( ord($hmac[$offset + 3]) & 0xFF)
        ) % (10 ** self::DIGITS);

        return str_pad((string) $code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    // ── Private: Base32 ───────────────────────────────────────────────────────

    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function base32Encode(string $data): string
    {
        $bits    = '';
        $output  = '';

        foreach (str_split($data) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        // Pad to a multiple of 5
        $bits = str_pad($bits, (int) ceil(strlen($bits) / 5) * 5, '0', STR_PAD_RIGHT);

        foreach (str_split($bits, 5) as $chunk) {
            $output .= self::BASE32_ALPHABET[bindec($chunk)];
        }

        return $output;
    }

    private function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(trim($encoded));
        $bits    = '';

        foreach (str_split($encoded) as $char) {
            $index = strpos(self::BASE32_ALPHABET, $char);
            if ($index === false) {
                continue; // skip padding / invalid chars
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        // Trim to full bytes
        $bits   = substr($bits, 0, (int) floor(strlen($bits) / 8) * 8);
        $output = '';

        foreach (str_split($bits, 8) as $byte) {
            $output .= chr(bindec($byte));
        }

        return $output;
    }
}
