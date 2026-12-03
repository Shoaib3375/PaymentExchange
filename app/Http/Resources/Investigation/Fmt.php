<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Carbon\Carbon;

/** Output formatting helpers shared by the investigation API resources (FE-M11.2). */
final class Fmt
{
    public static function ts(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->utc()->toIso8601ZuluString();
    }

    public static function date(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Carbon::parse($value)->format('Y-m-d');
    }

    /** Money and quantities are decimal strings. A float is never emitted. */
    public static function dec(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.18F', $value), '0'), '.');
        }

        return (string) $value;
    }

    public static function int(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    public static function bool(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }

    /** {type, id}: orders resolve to their uuid, other numeric ids become opaque ids. */
    public static function reference(?string $type, mixed $id, ?string $orderUuid = null): ?array
    {
        if ($type === null && $id === null) {
            return null;
        }

        return [
            'type' => $type,
            'id'   => $orderUuid ?? ($type === null ? null : OpaqueId::refOut($type, $id)),
        ];
    }

    /** {type, id} of an actor or owner. */
    public static function party(?string $type, mixed $id): ?array
    {
        if ($type === null && $id === null) {
            return null;
        }

        return ['type' => $type ?? 'user', 'id' => OpaqueId::refOut($type ?? 'user', $id)];
    }

    /** Endpoint without scheme credentials or query string: host and path only. */
    public static function endpoint(?string $url): ?array
    {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        return [
            'host' => isset($parts['host']) ? (string) $parts['host'] : null,
            'path' => isset($parts['path']) ? (string) $parts['path'] : '/',
        ];
    }

    /** Sorted top-level keys of a JSON object column, never its values. */
    public static function jsonKeys(mixed $json): array
    {
        if (is_string($json)) {
            $json = json_decode($json, true);
        }

        if (! is_array($json)) {
            return [];
        }

        $keys = array_map('strval', array_keys($json));
        sort($keys);

        return $keys;
    }

    public static function hashOf(mixed $value): ?string
    {
        return $value === null ? null : hash('sha256', is_string($value) ? $value : (string) json_encode($value));
    }
}
