<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class TwoFactorService
{
    /** Store a verified-password challenge pending code entry. */
    public static function storeChallenge(int $userId, string $code): void
    {
        Cache::put(
            CacheService::twoFaKey($userId),
            hash('sha256', $code),
            CacheService::TTL_2FA
        );
    }

    /** Verify the submitted code against the stored challenge. */
    public static function verifyChallenge(int $userId, string $code): bool
    {
        $stored = Cache::get(CacheService::twoFaKey($userId));

        if (! $stored || ! hash_equals($stored, hash('sha256', $code))) {
            return false;
        }

        Cache::forget(CacheService::twoFaKey($userId));

        return true;
    }

    public static function clearChallenge(int $userId): void
    {
        Cache::forget(CacheService::twoFaKey($userId));
    }
}
