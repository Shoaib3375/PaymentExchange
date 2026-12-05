<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Models\ReconciliationCase;
use Psr\Log\LoggerInterface;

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
 *   - Unknown case types and run types fall back to the configured default
 *     (fintech.reconciliation.severity.default, shipped as 'high'). A missing or invalid
 *     default also falls back to 'high' (fail toward the safer level).
 *   - WALLET_BALANCE and LEDGER_INTEGRITY have a hard floor of 'high' in code. Config
 *     (by_run_type) can raise it but never lower it (clamped).
 *   - Classification only. It never changes a case, a wallet or the ledger
 *     (INV-REC-1).
 *
 * Amount normalization (Phase 1 decision 3). Raw units of different assets are
 * never compared with the 1,000 / 10,000 thresholds. In order:
 *   1. asset_thresholds[ASSET] (legacy alias amount_thresholds.assets[ASSET]) is
 *      compared against the raw amount, in that asset's own units. Method 'asset_threshold'.
 *   2. Else the amount is converted to USD with a trustworthy rate from the injected
 *      resolver (AssetUsdRateResolver) and compared with amount_thresholds.default,
 *      which is a USD value. Method 'usd_equivalent'.
 *   3. Else FAIL SAFE: no amount comparison. The base severity (case-type rule or
 *      run-type floor) is bumped one level, capped at 'high', and the evidence records
 *      reason 'unnormalized_amount' plus the resolver's reason code. A structured
 *      warning is logged (asset, case type, run type, reason; no amounts or secrets).
 *      Zero amounts and malformed amounts are not bumped.
 *   If no amount thresholds are configured at all, amounts do not affect severity.
 */
final class SeverityClassifier
{
    private const RANK = [
        ReconciliationCase::SEVERITY_LOW      => 0,
        ReconciliationCase::SEVERITY_MEDIUM   => 1,
        ReconciliationCase::SEVERITY_HIGH     => 2,
        ReconciliationCase::SEVERITY_CRITICAL => 3,
    ];

    private const SCALE = 16;

    /**
     * Run types whose cases never classify below this level, whatever the config says.
     * Wallet balance and ledger integrity breaks are money-integrity signals. Config that
     * tries to lower the floor (by_run_type = low/medium, missing, invalid) is clamped up.
     */
    private const HARD_FLOOR_RUN_TYPES = [
        'WALLET_BALANCE'   => ReconciliationCase::SEVERITY_HIGH,
        'LEDGER_INTEGRITY' => ReconciliationCase::SEVERITY_HIGH,
    ];

    /** Fallback when the configured default is missing or invalid. */
    private const FALLBACK_DEFAULT = ReconciliationCase::SEVERITY_HIGH;

    /** @var (\Closure(string): array{ok: bool, rate: ?string, source: ?string, timestamp: ?string, reason: ?string})|null */
    private readonly ?\Closure $rateResolver;

    /**
     * @param array<string, mixed> $config       Shape of fintech.reconciliation.severity
     * @param \Closure|null        $rateResolver fn(string $assetCode): array as returned by AssetUsdRateResolver::resolve
     */
    public function __construct(
        private readonly array $config = [],
        ?\Closure $rateResolver = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->rateResolver = $rateResolver;
    }

    public static function fromConfig(): self
    {
        $config = config('fintech.reconciliation.severity', []);

        return new self(
            is_array($config) ? $config : [],
            AssetUsdRateResolver::fromConfig()->resolve(...),
            app('log'),
        );
    }

    /**
     * @param  string       $caseType          e.g. 'AMOUNT_MISMATCH', 'DUPLICATE_DETECTED'
     * @param  string|null  $differenceAmount  Decimal string; sign is ignored
     * @param  string|null  $assetCode         Selects per-asset thresholds / the USD rate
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
        return $this->classifyDetailed($caseType, $differenceAmount, $assetCode, $ageMinutes, $runType)['severity'];
    }

    /**
     * Same as classify(), plus the normalization record to store in case evidence.
     *
     * @return array{severity: string, normalization: array<string, mixed>|null}
     */
    public function classifyDetailed(
        string $caseType,
        ?string $differenceAmount = null,
        ?string $assetCode = null,
        ?int $ageMinutes = null,
        ?string $runType = null,
    ): array {
        $severity = $this->baseForCaseType($caseType, $ageMinutes);

        if ($runType !== null) {
            $severity = $this->max($severity, $this->validOrNull($this->config['by_run_type'][$runType] ?? null));
            $severity = $this->max($severity, self::HARD_FLOOR_RUN_TYPES[strtoupper($runType)] ?? null);
        }

        $normalization = null;

        if ($differenceAmount !== null && $this->isDecimal($differenceAmount)) {
            $abs = ltrim($differenceAmount, '+-');

            if (bccomp($abs, '0', self::SCALE) !== 0) {
                [$escalated, $normalization] = $this->severityForAmount($abs, $assetCode);

                if ($normalization !== null && ($normalization['reason'] ?? null) === 'unnormalized_amount') {
                    $severity = $this->bumpOneLevelCappedAtHigh($severity);
                    $normalization['severity_after_bump'] = $severity;
                    $this->logUnnormalized($caseType, $assetCode, $runType, $normalization);
                } else {
                    $severity = $this->max($severity, $escalated);
                }
            }
        }

        return ['severity' => $severity, 'normalization' => $normalization];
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

    /**
     * @param  string  $abs  Absolute decimal amount, non-zero
     * @return array{0: ?string, 1: array<string, mixed>|null} [escalated severity|null, normalization record|null]
     */
    private function severityForAmount(string $abs, ?string $assetCode): array
    {
        $asset = strtoupper(trim($assetCode ?? ''));

        // 1. Per-asset thresholds, in the asset's own units.
        $perAsset = $this->config['asset_thresholds'][$asset] ?? $this->config['amount_thresholds']['assets'][$asset] ?? null;
        if ($asset !== '' && is_array($perAsset) && $this->hasUsableThreshold($perAsset)) {
            return [
                $this->levelFor($abs, $perAsset),
                [
                    'method'            => 'asset_threshold',
                    'asset_code'        => $asset,
                    'rate_source'       => null,
                    'rate_timestamp'    => null,
                    'normalized_amount' => $abs,
                    'normalized_unit'   => $asset,
                ],
            ];
        }

        // No usable USD thresholds configured: amounts do not affect severity.
        $default = $this->config['amount_thresholds']['default'] ?? [];
        if (! is_array($default) || ! $this->hasUsableThreshold($default)) {
            return [null, null];
        }

        // 2. USD-equivalent via a trustworthy rate.
        $rate = ($asset !== '' && $this->rateResolver !== null) ? ($this->rateResolver)($asset) : null;
        if (is_array($rate) && ($rate['ok'] ?? false) === true && is_string($rate['rate'] ?? null) && $this->isDecimal($rate['rate'])) {
            $usd = bcmul($abs, $rate['rate'], self::SCALE);

            return [
                $this->levelFor($usd, $default),
                [
                    'method'            => 'usd_equivalent',
                    'asset_code'        => $asset,
                    'rate'              => $rate['rate'],
                    'rate_source'       => $rate['source'] ?? null,
                    'rate_timestamp'    => $rate['timestamp'] ?? null,
                    'normalized_amount' => $usd,
                    'normalized_unit'   => 'USD',
                ],
            ];
        }

        // 3. Fail safe: never compare raw units against USD thresholds.
        return [
            null,
            [
                'method'            => 'unnormalized',
                'reason'            => 'unnormalized_amount',
                'detail'            => $asset === '' ? 'no_asset' : ($rate['reason'] ?? 'no_rate_resolver'),
                'asset_code'        => $asset !== '' ? $asset : null,
                'rate_source'       => null,
                'rate_timestamp'    => is_array($rate) ? ($rate['timestamp'] ?? null) : null,
                'normalized_amount' => null,
                'normalized_unit'   => null,
            ],
        ];
    }

    /** @param array<string, mixed> $thresholds */
    private function levelFor(string $amount, array $thresholds): ?string
    {
        foreach ([
            ReconciliationCase::SEVERITY_CRITICAL,
            ReconciliationCase::SEVERITY_HIGH,
            ReconciliationCase::SEVERITY_MEDIUM,
        ] as $level) {
            $limit = $thresholds[$level] ?? null;
            if (is_string($limit) && $this->isDecimal($limit) && bccomp($amount, $limit, self::SCALE) >= 0) {
                return $level;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $thresholds */
    private function hasUsableThreshold(array $thresholds): bool
    {
        foreach (['critical', 'high', 'medium'] as $level) {
            $limit = $thresholds[$level] ?? null;
            if (is_string($limit) && $this->isDecimal($limit)) {
                return true;
            }
        }

        return false;
    }

    private function bumpOneLevelCappedAtHigh(string $severity): string
    {
        return match ($severity) {
            ReconciliationCase::SEVERITY_LOW    => ReconciliationCase::SEVERITY_MEDIUM,
            ReconciliationCase::SEVERITY_MEDIUM => ReconciliationCase::SEVERITY_HIGH,
            default                             => $severity,
        };
    }

    /** @param array<string, mixed> $normalization */
    private function logUnnormalized(string $caseType, ?string $assetCode, ?string $runType, array $normalization): void
    {
        $this->logger?->warning('reconciliation.severity.unnormalized_amount', [
            'asset_code' => $normalization['asset_code'],
            'case_type'  => $caseType,
            'run_type'   => $runType,
            'detail'     => $normalization['detail'],
            'severity'   => $normalization['severity_after_bump'],
        ]);
    }

    private function defaultSeverity(): string
    {
        return $this->validOrNull($this->config['default'] ?? null) ?? self::FALLBACK_DEFAULT;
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