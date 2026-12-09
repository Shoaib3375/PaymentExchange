<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use RuntimeException;

/**
 * One-way, keyed hashes for addresses and IP buckets. Raw values never reach monitoring tables.
 *
 * Address: HMAC-SHA256(key, normalized address || 0x00 || NETWORK). EVM-style 0x addresses are lowercased,
 * other formats are case-sensitive.
 * IP bucket: IPv4 truncated to /24, IPv6 to /48, then HMAC-SHA256 with a separate key context.
 *
 * Keys are derived with HKDF from FINTECH_MONITORING_HASH_KEY or, by default, APP_KEY.
 * Hashes are pseudonymous, not anonymous (decision D-11, legal review).
 */
final class SubjectHasher
{
    public static function address(?string $address, ?string $network): ?string
    {
        $normalized = self::normalizeAddress($address);
        if ($normalized === null) {
            return null;
        }

        return hash_hmac('sha256', $normalized."\0".strtoupper((string) $network), self::key('address.v1'));
    }

    public static function ipBucket(?string $ip): ?string
    {
        $bucket = self::bucketOf($ip);

        return $bucket === null ? null : hash_hmac('sha256', $bucket, self::key('ipbucket.v1'));
    }

    public static function normalizeAddress(?string $address): ?string
    {
        $address = trim((string) $address);
        if ($address === '') {
            return null;
        }

        return preg_match('/^0x[0-9a-fA-F]{40}$/', $address) === 1 ? strtolower($address) : $address;
    }

    /** IPv4 /24 prefix as "a.b.c." (used for a prefix query), or null for IPv6 / invalid. Transient, never stored. */
    public static function ipv4Prefix(?string $ip): ?string
    {
        $ip = self::stripMask($ip);
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $parts = explode('.', $ip);

        return $parts[0].'.'.$parts[1].'.'.$parts[2].'.';
    }

    private static function bucketOf(?string $ip): ?string
    {
        $ip = self::stripMask($ip);
        if ($ip === null) {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);

            return $parts[0].'.'.$parts[1].'.'.$parts[2].'.0/24';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);

            return $packed === false ? null : bin2hex(substr($packed, 0, 6)).'::/48';
        }

        return null;
    }

    private static function stripMask(?string $ip): ?string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return null;
        }

        return explode('/', $ip)[0];
    }

    private static function key(string $context): string
    {
        $override = config('fintech.monitoring.hash_key');
        $base = is_string($override) && $override !== '' ? $override : (string) config('app.key');
        if ($base === '') {
            throw new RuntimeException('monitoring hash key unavailable');
        }

        return hash_hkdf('sha256', $base, 32, 'agio.monitoring.'.$context);
    }
}
