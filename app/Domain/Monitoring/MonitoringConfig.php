<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use Illuminate\Support\Facades\Log;

/**
 * Reads fintech.monitoring.*. Shadow only: any mode other than 'shadow' is treated as shadow and logged.
 */
final class MonitoringConfig
{
    public const MODE_SHADOW = 'shadow';

    public const RULESET_VERSION = '0.1.0-placeholder';

    public static function enabled(): bool
    {
        return (bool) config('fintech.monitoring.enabled', false);
    }

    /** Always returns 'shadow'. Warns once per call when the configured value differs. */
    public static function mode(): string
    {
        $mode = config('fintech.monitoring.mode', self::MODE_SHADOW);
        if ($mode !== self::MODE_SHADOW) {
            Log::warning('monitoring.mode.unsupported_treated_as_shadow', ['configured' => is_string($mode) ? $mode : gettype($mode)]);
        }

        return self::MODE_SHADOW;
    }

    public static function queue(): string
    {
        $queue = config('fintech.monitoring.queue', 'monitoring');

        return is_string($queue) && $queue !== '' ? $queue : 'monitoring';
    }

    /** @return array<string, mixed> */
    public static function rule(string $ruleId): array
    {
        $cfg = config("fintech.monitoring.rules.{$ruleId}", []);

        return is_array($cfg) ? $cfg : [];
    }

    public static function ruleEnabled(string $ruleId): bool
    {
        return (self::rule($ruleId)['enabled'] ?? true) !== false;
    }

    /** Decimal string threshold or null (inert). */
    public static function decimal(string $ruleId, string $key): ?string
    {
        $v = self::rule($ruleId)[$key] ?? null;
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }

        return is_string($v) && preg_match('/^\d+(\.\d+)?$/', $v) === 1 ? $v : null;
    }

    public static function int(string $ruleId, string $key): ?int
    {
        $v = self::rule($ruleId)[$key] ?? null;

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    public static function severity(string $ruleId, string $key = 'severity', string $fallback = 'medium'): string
    {
        $v = self::rule($ruleId)[$key] ?? null;

        return is_string($v) && SeverityMapper::isValid($v) ? $v : $fallback;
    }

    public static function windowSeconds(): int
    {
        $v = (int) config('fintech.monitoring.window_seconds', 3600);

        return $v > 0 ? $v : 3600;
    }

    /** sha256 over the effective rule config and jurisdiction policy, so any edit is visible in the audit chain. */
    public static function rulesetHash(): string
    {
        $payload = [
            'version' => self::RULESET_VERSION,
            'rules' => config('fintech.monitoring.rules', []),
            'jurisdiction' => config('fintech.monitoring.jurisdiction', []),
            'sanctions' => config('fintech.monitoring.sanctions', []),
            'cases' => config('fintech.monitoring.cases', []),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES));
    }
}
