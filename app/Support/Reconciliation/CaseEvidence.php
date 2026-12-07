<?php

declare(strict_types=1);

namespace App\Support\Reconciliation;

/**
 * Single place that turns a stored reconciliation_cases.evidence value into API shape.
 *
 * Stored shapes seen in the wild (nothing is rewritten; this only reads):
 *  1. Original (base 6f701b0): a JSON list of source refs, written with json_encode() into a
 *     json column that also has an array cast, so the cast returns a JSON *string* (double
 *     encoded) for every row written by ReconciliationService.
 *  2. Current: the same list plus one extra top-level key `severity_normalization`
 *     (keys "0".."n" are the original list positions).
 *  3. Transient (one close-out revision only): {match_evidence: <list>, severity_normalization: {...}}.
 *  4. Anything else (null, empty, scalar, undecodable): evidence null.
 *
 * Output keeps the legacy shape for `evidence` (the original list, or the original keyed
 * object for non-list rows) and returns `severity_normalization` separately.
 */
final class CaseEvidence
{
    private const MAX_DECODE_DEPTH = 3;

    /**
     * @return array{evidence: array<int|string, mixed>|null, severity_normalization: array<string, mixed>|null}
     */
    public static function normalize(mixed $raw): array
    {
        $value = self::decode($raw);

        if (! is_array($value)) {
            return ['evidence' => null, 'severity_normalization' => null];
        }

        $normalization = null;
        if (isset($value['severity_normalization'])) {
            $candidate = self::decode($value['severity_normalization']);
            $normalization = is_array($candidate) ? $candidate : null;
        }

        if (array_key_exists('match_evidence', $value) && array_key_exists('severity_normalization', $value) && count($value) === 2) {
            $match = self::decode($value['match_evidence']);
            $evidence = is_array($match) ? $match : null;
        } else {
            unset($value['severity_normalization']);
            $evidence = $value;
        }

        if ($evidence !== null && array_is_list(array_values($evidence)) && self::hasOnlyIntegerLikeKeys($evidence)) {
            $evidence = array_values($evidence);
        }

        return ['evidence' => $evidence, 'severity_normalization' => $normalization];
    }

    private static function decode(mixed $value): mixed
    {
        for ($i = 0; $i < self::MAX_DECODE_DEPTH && is_string($value); $i++) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE || (! is_array($decoded) && ! is_string($decoded))) {
                return null;
            }
            $value = $decoded;
        }

        return is_string($value) ? null : $value;
    }

    /** @param array<int|string, mixed> $array */
    private static function hasOnlyIntegerLikeKeys(array $array): bool
    {
        foreach (array_keys($array) as $key) {
            if (! is_int($key) && ! ctype_digit((string) $key)) {
                return false;
            }
        }

        return true;
    }
}
