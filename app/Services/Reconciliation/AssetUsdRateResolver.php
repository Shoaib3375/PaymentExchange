<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Models\Currency;
use Illuminate\Support\Carbon;

/**
 * Derives a TRUSTWORTHY USD-equivalent rate for an asset, for severity
 * classification only. Read-only. It never writes a rate, balance or ledger row.
 *
 * Why so narrow: currencies.rate_to_base / conversion_rate have no single
 * documented direction or base. ExchangeRateService stores crypto as 1/usdPrice,
 * FeeCalculator documents the same column as "USD per unit", and Currency::convertToBdt
 * treats it as BDT per unit. A BTC row therefore cannot be read as USD safely.
 * Only USD-pegged assets are accepted, and only while the stored rate sits inside
 * a peg band around 1, so a rate stored in another base is rejected, not guessed.
 *
 * Accepted (in order):
 *   1. fiat asset 'USD' -> identity rate '1' (no stored rate used).
 *   2. type 'stablecoin' with rate field conversion_rate (fallback rate_to_base, the
 *      same precedence FeeCalculator uses) inside [peg_band_min, peg_band_max] and a
 *      currencies.rate_updated_at (set only when the rate changes; NULL = unknown = stale)
 *      no older than max_age_hours. currencies.updated_at is deliberately not used: it moves
 *      on any edit, so it could keep a long-unchanged rate looking fresh.
 * Everything else is reported as not trustworthy, with a reason code.
 *
 * rate_snapshots (FE-M01) is deliberately not used: rows are per-quote, immutable
 * and expiring (customer pricing), not a general valuation feed.
 *
 * Config: fintech.reconciliation.severity.usd_rate.{max_age_hours,peg_band_min,peg_band_max}
 */
final class AssetUsdRateResolver
{
    private const SCALE = 16;

    /** @param array<string, mixed> $config Shape of fintech.reconciliation.severity.usd_rate */
    public function __construct(private readonly array $config = [], private readonly ?Carbon $now = null) {}

    public static function fromConfig(): self
    {
        $config = config('fintech.reconciliation.severity.usd_rate', []);

        return new self(is_array($config) ? $config : []);
    }

    /**
     * @return array{ok: bool, rate: ?string, source: ?string, timestamp: ?string, reason: ?string}
     */
    public function resolve(string $assetCode): array
    {
        $code = strtoupper(trim($assetCode));
        if ($code === '') {
            return $this->fail('no_asset');
        }

        $currency = Currency::query()->where('code', $code)->first();
        if ($currency === null) {
            return $this->fail('unknown_asset');
        }

        if ($currency->type === 'fiat' && $code === 'USD') {
            return ['ok' => true, 'rate' => '1', 'source' => 'identity:USD', 'timestamp' => null, 'reason' => null];
        }

        if ($currency->type !== 'stablecoin') {
            return $this->fail('not_usd_pegged');
        }

        $field = $currency->conversion_rate !== null ? 'conversion_rate' : 'rate_to_base';
        $rate = $currency->{$field} !== null ? (string) $currency->{$field} : '';
        if (preg_match('/^\d+(\.\d+)?$/', $rate) !== 1 || bccomp($rate, '0', self::SCALE) <= 0) {
            return $this->fail('rate_missing');
        }

        $min = $this->decimalOr($this->config['peg_band_min'] ?? null, '0.90');
        $max = $this->decimalOr($this->config['peg_band_max'] ?? null, '1.10');
        if (bccomp($rate, $min, self::SCALE) < 0 || bccomp($rate, $max, self::SCALE) > 0) {
            return $this->fail('rate_outside_peg_band');
        }

        $updatedAt = $currency->rate_updated_at;
        $maxAge = (int) ($this->config['max_age_hours'] ?? 720);
        if ($updatedAt === null || $maxAge < 0 || $updatedAt->lt(($this->now ?? Carbon::now())->copy()->subHours($maxAge))) {
            return $this->fail('rate_stale', $updatedAt?->toIso8601String());
        }

        return [
            'ok' => true,
            'rate' => $rate,
            'source' => "currencies.{$field}",
            'timestamp' => $updatedAt->toIso8601String(),
            'reason' => null,
        ];
    }

    private function decimalOr(mixed $value, string $default): string
    {
        return is_string($value) && preg_match('/^\d+(\.\d+)?$/', $value) === 1 ? $value : $default;
    }

    /** @return array{ok: bool, rate: ?string, source: ?string, timestamp: ?string, reason: ?string} */
    private function fail(string $reason, ?string $timestamp = null): array
    {
        return ['ok' => false, 'rate' => null, 'source' => null, 'timestamp' => $timestamp, 'reason' => $reason];
    }
}
