<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Models\ReconciliationCase;

/**
 * Phase 1 hardening (item 5) — derives a case severity from configuration.
 *
 * Replaces the hardcoded severity = 'medium' in ReconciliationService::run().
 * Driven by config('fintech.reconciliation.severity'):
 *
 *   result = max( case-type rule, run-type floor, amount-threshold escalation )
 *
 * Rules:
 *   - Returns the lowercase values stored by the schema CHECK constraint
 *     (low | medium | high | critical).
 *   - Amount comparisons use BCMath on decimal strings. No floats.
 *   - Unknown case types, run types or invalid config values fall back to
 *     the configured default (medium), preserving the previous behaviour.
 *   - Classification only. It never changes a case, a wallet or the ledger
 *     (INV-REC-1).
 */
final class SeverityClassifier
{
    private const RANK = [
        ReconciliationCase::SEVERITY_LOW      => 0,
        ReconciliationCase::SEVERITY_MEDIUM   => 1,
        ReconciliationCase::SEVERITY_HIGH     => 2,
        ReconciliationCase::SEVERITY_CRITICAL => 3,
    ];

    private const SCALE = 8;

    /** @param array<string, mixed> $config Shape of fintech.reconciliation.severity */
    public function __construct(private readonly array $config = [])
    {
    }

    public static function fromConfig(): self
    {
        $config = config('fintech.reconciliation.severity', []);

        return new self(is_array($config) ? $config : []);
    }

    /**
     * @param  string       $caseType          e.g. 'AMOUNT_MISMATCH', 'DUPLICATE_DETECTED'
     * @param  string|null  $differenceAmount  Decimal string; sign is ignored
     * @param  string|null  $assetCode         Selects per-asset thresholds when configured
     * @param  int|null     $ageMinutes        Only used for DELAYED_SETTLEMENT
     * @param  string|null  $runType           e.g. 'WALLET_BALANCE', 'LEDGER_INTEGRITY'
     */
    public function classify(
        string $caseType,
        ?string $differenceAmount = null,
        ?string $assetCode = null,
        ?int $ageMinutes = null,
        ?string $runType = null,
    ): string {
        $severity = $this->baseForCaseType($caseType, $ageMinutes);

        if ($runType !== null) {
            $severity = $this->max($severity, $this->validOrNull($this->config['by_run_type'][$runType] ?? null));
        }

        if ($differenceAmount !== null) {
            $severity = $this->max($severity, $this->severityForAmount($differenceAmount, $assetCode));
        }

        return $severity;
    }

    private function baseForCaseType(string $caseType, ?int $ageMinutes): string
    {
        $default = $this->defaultSeverity();

        if ($caseType === 'DELAYED_SETTLEMENT' && $ageMinutes !== null) {
            $after = $this->config['delayed_settlement']['medium_after_minutes'] ?? null;
            if (is_numeric($after)) {
                return $ageMinutes >= (int) $after
                    ? ReconciliationCase::SEVERITY_MEDIUM
                    : ReconciliationCase::SEVERITY_LOW;
            }
        }

        return $this->validOrNull($this->config['by_case_type'][$caseType] ?? null) ?? $default;
    }

    private function severityForAmount(string $amount, ?string $assetCode): ?string
    {
        if (! $this->isDecimal($amount)) {
            return null;
        }

        $abs        = ltrim($amount, '+-');
        $thresholds = $this->config['amount_thresholds']['assets'][$assetCode ?? ''] ??
            $this->config['amount_thresholds']['default'] ?? [];

        foreach ([
            ReconciliationCase::SEVERITY_CRITICAL,
            ReconciliationCase::SEVERITY_HIGH,
            ReconciliationCase::SEVERITY_MEDIUM,
        ] as $level) {
            $limit = $thresholds[$level] ?? null;
            if (is_string($limit) && $this->isDecimal($limit) && bccomp($abs, $limit, self::SCALE) >= 0) {
                return $level;
            }
        }

        return null;
    }

    private function defaultSeverity(): string
    {
        return $this->validOrNull($this->config['default'] ?? null) ?? ReconciliationCase::SEVERITY_MEDIUM;
    }

    private function validOrNull(mixed $value): ?string
    {
        return is_string($value) && isset(self::RANK[$value]) ? $value : null;
    }

    private function max(string $a, ?string $b): string
    {
        return $b !== null && self::RANK[$b] > self::RANK[$a] ? $b : $a;
    }

    private function isDecimal(string $value): bool
    {
        return preg_match('/^[+-]?\d+(\.\d+)?$/', $value) === 1;
    }
}
