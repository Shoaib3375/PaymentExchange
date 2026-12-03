<?php

declare(strict_types=1);

namespace App\Domain\Investigation;

/**
 * Opaque, reversible identifiers for the investigation API (FE-M11).
 *
 * Internal numeric primary keys are never exposed. Each id is "<prefix>_<22 chars>", the
 * base64url of one AES-256 block that holds the integer id and a tag derived from the
 * entity type. The same (type, id) pair always yields the same string, so the consumer can
 * correlate records across endpoints, and Laravel can decode a filter value back to the
 * integer. A value built for another type fails to decode. The key is derived from
 * fintech.investigation.opaque_id_key, falling back to the application key. Rotating the
 * key changes every opaque id.
 *
 * This is obfuscation of internal keys, not a secret: it grants no access by itself.
 */
final class OpaqueId
{
    private const PREFIXES = [
        'user'   => 'usr',
        'wallet' => 'wal',
        'wallet_transaction' => 'wtx',
        'wallet_hold' => 'hld',
        'ledger_account' => 'lac',
        'ledger_posting' => 'lpo',
        'provider' => 'prv',
        'provider_execution' => 'pex',
        'audit_entry' => 'aud',
        'permission_change' => 'pch',
    ];

    /** Normalise an entity type such as "App\Models\User" to "user". */
    public static function typeKey(string $type): string
    {
        $base = str_contains($type, '\\') ? substr($type, (int) strrpos($type, '\\') + 1) : $type;

        return strtolower(trim($base));
    }

    public static function encode(string $type, int|string|null $id): ?string
    {
        if ($id === null || $id === '' || ! ctype_digit((string) $id)) {
            return null;
        }

        $type  = self::typeKey($type);
        $block = pack('J', (int) $id) . self::tag($type);
        $enc   = openssl_encrypt($block, 'aes-256-ecb', self::key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);

        return self::prefix($type) . '_' . rtrim(strtr(base64_encode((string) $enc), '+/', '-_'), '=');
    }

    /** Decode a value for the given type. Returns null when it is not a valid id of that type. */
    public static function decode(string $type, string $opaque): ?int
    {
        $type   = self::typeKey($type);
        $prefix = self::prefix($type) . '_';

        if (! str_starts_with($opaque, $prefix)) {
            return null;
        }

        $raw = base64_decode(strtr(substr($opaque, strlen($prefix)), '-_', '+/') . '==', true);

        if ($raw === false || strlen($raw) !== 16) {
            return null;
        }

        $block = openssl_decrypt($raw, 'aes-256-ecb', self::key(), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);

        if ($block === false || strlen($block) !== 16 || ! hash_equals(self::tag($type), substr($block, 8))) {
            return null;
        }

        $id = unpack('J', substr($block, 0, 8))[1];

        return $id >= 0 ? (int) $id : null;
    }

    /** Encode when the value is numeric, otherwise pass a non-numeric reference through. */
    public static function refOut(string $type, int|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ctype_digit((string) $value) ? self::encode($type, $value) : (string) $value;
    }

    /** Accept an opaque id (preferred) or a non-numeric reference value; raw integers are refused. */
    public static function refIn(string $type, string $value): ?string
    {
        $decoded = self::decode($type, $value);

        if ($decoded !== null) {
            return (string) $decoded;
        }

        return ctype_digit($value) ? null : $value;
    }

    private static function prefix(string $typeKey): string
    {
        return self::PREFIXES[$typeKey] ?? 'ent';
    }

    private static function tag(string $typeKey): string
    {
        return substr(hash('sha256', 'investigation-id:' . $typeKey, true), 0, 8);
    }

    private static function key(): string
    {
        $base = (string) (config('fintech.investigation.opaque_id_key') ?: config('app.key'));

        return hash_hkdf('sha256', $base, 32, 'fintech-investigation-opaque-id');
    }
}
