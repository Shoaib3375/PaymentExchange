<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use RuntimeException;

/**
 * Keyed hashing for lookup and dedupe. HMAC-SHA256 with a key derived by HKDF from the dedicated hash key
 * (never APP_KEY outside local and testing, never fintech.monitoring.hash_key). Raw values are never stored.
 */
final class PrivateSendAddressHasher
{
    public const CONTEXT_ADDRESS = 'agio.private_send.address.v1';

    public const CONTEXT_EVENT = 'agio.private_send.event.v1';

    public const CONTEXT_RESPONSE = 'agio.private_send.response.v1';

    public const CONTEXT_FINGERPRINT = 'agio.private_send.fingerprint.v1';

    public const CONTEXT_IP = 'agio.private_send.ip.v1';

    /** Keyed hash of an address (or memo) scoped to a network. 64 hex chars. */
    public function hash(string $value, string $network = ''): string
    {
        return $this->hmac(self::CONTEXT_ADDRESS, strtolower($network).'|'.$this->normalize($value));
    }

    public function last4(string $value): string
    {
        $value = trim($value);

        return substr($value, -4);
    }

    public function hmac(string $context, string $data): string
    {
        return hash_hmac('sha256', $data, $this->derivedKey($context));
    }

    private function normalize(string $value): string
    {
        $value = trim($value);

        return preg_match('/\A0x[0-9a-fA-F]{40}\z/', $value) === 1 ? strtolower($value) : $value;
    }

    private function derivedKey(string $context): string
    {
        $raw = config('private_send.hash_key');
        if (! is_string($raw) || $raw === '') {
            if (! app()->environment(['local', 'testing'])) {
                throw new RuntimeException('Private Send hash key is not configured.');
            }
            $raw = (string) config('app.key');
        }

        $ikm = str_starts_with($raw, 'base64:') ? (base64_decode(substr($raw, 7), true) ?: $raw) : $raw;

        return hash_hkdf('sha256', $ikm, 32, $context);
    }
}
