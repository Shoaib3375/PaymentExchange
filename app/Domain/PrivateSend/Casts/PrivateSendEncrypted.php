<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Encrypts a string attribute with the dedicated Private Send data key (not APP_KEY).
 * Only local and testing environments may fall back to APP_KEY. Anywhere else a missing key throws,
 * so addresses are never stored with a shared key by accident.
 */
final class PrivateSendEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::encrypter()->decryptString((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::encrypter()->encryptString((string) $value);
    }

    public static function encrypter(): Encrypter
    {
        $raw = config('private_send.data_key');

        if (! is_string($raw) || $raw === '') {
            if (! app()->environment(['local', 'testing'])) {
                throw new RuntimeException('Private Send data key is not configured.');
            }
            $raw = (string) config('app.key');
        }

        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : $raw;
        if ($key === false || ! Encrypter::supported($key, 'aes-256-cbc')) {
            // Accept a base64 value without prefix.
            $decoded = base64_decode($raw, true);
            if ($decoded === false || ! Encrypter::supported($decoded, 'aes-256-cbc')) {
                throw new RuntimeException('Private Send data key must be a base64 encoded 32 byte key.');
            }
            $key = $decoded;
        }

        return new Encrypter($key, 'aes-256-cbc');
    }
}
