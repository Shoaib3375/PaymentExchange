<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use Illuminate\Support\Str;

/**
 * Guest access token: 40 random characters returned once, only the sha256 is stored.
 * matches() always does one hash and one constant-time compare, so a wrong, missing or unknown token costs the same.
 */
final class PrivateSendAccessTokenService
{
    public const LENGTH = 40;

    /** @return array{token: string, hash: string} */
    public function mint(): array
    {
        $token = Str::random(self::LENGTH);

        return ['token' => $token, 'hash' => $this->hash($token)];
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function matches(?string $presentedToken, ?string $storedHash): bool
    {
        $presented = $this->hash($presentedToken ?? '');
        $expected = $storedHash ?? $this->hash('private-send-dummy-token');
        $equal = hash_equals($expected, $presented);

        return $equal && $storedHash !== null && $presentedToken !== null && strlen($presentedToken) === self::LENGTH;
    }
}
