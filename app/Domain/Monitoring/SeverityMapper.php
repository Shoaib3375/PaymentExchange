<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use App\Models\ReconciliationCase;

/**
 * Severity vocabulary and ordering for monitoring. Uses the same lowercase values and constants as
 * reconciliation (ReconciliationCase::SEVERITY_*). It does NOT reuse SeverityClassifier amount
 * thresholds (1000 / 10000): those are reconciliation thresholds, not risk or regulatory thresholds.
 * Severity never maps to a transaction action.
 */
final class SeverityMapper
{
    private const RANK = [
        ReconciliationCase::SEVERITY_LOW => 0,
        ReconciliationCase::SEVERITY_MEDIUM => 1,
        ReconciliationCase::SEVERITY_HIGH => 2,
        ReconciliationCase::SEVERITY_CRITICAL => 3,
    ];

    public static function isValid(string $severity): bool
    {
        return isset(self::RANK[$severity]);
    }

    public static function rank(string $severity): int
    {
        return self::RANK[$severity] ?? 0;
    }

    public static function max(string $a, string $b): string
    {
        return self::rank($b) > self::rank($a) ? $b : $a;
    }

    public static function atLeast(string $severity, string $threshold): bool
    {
        return self::rank($severity) >= self::rank($threshold);
    }

    /** Fail-safe bump used for unnormalized amounts, same convention as reconciliation: one level, capped at high. */
    public static function bumpCappedAtHigh(string $severity): string
    {
        return match ($severity) {
            ReconciliationCase::SEVERITY_LOW => ReconciliationCase::SEVERITY_MEDIUM,
            ReconciliationCase::SEVERITY_MEDIUM => ReconciliationCase::SEVERITY_HIGH,
            default => $severity,
        };
    }
}
