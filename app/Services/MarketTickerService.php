<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use Illuminate\Support\Facades\Cache;

/**
 * Live ticker pairs built from currencies.rate_to_base (USD value of 1 unit).
 * 24h change comes from exchange_rate_history; null when no baseline exists.
 */
class MarketTickerService
{
    private const CACHE_KEY = 'market:ticker';
    private const TTL       = 60;
    private const SCALE     = 8;

    public function getTicker(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $result = [
            'data' => $this->buildPairs(),
            'meta' => ['generated_at' => now()->toIso8601String(), 'ttl' => self::TTL],
        ];

        // Do not pin an empty result for the whole TTL.
        if ($result['data'] !== []) {
            Cache::put(self::CACHE_KEY, $result, self::TTL);
        }

        return $result;
    }

    private function buildPairs(): array
    {
        $pairs = (array) config('exchange.ticker_pairs', []);

        $codes = [];
        foreach ($pairs as $p) {
            foreach ([$p['base'], $p['quote']] as $c) {
                if (strtoupper($c) !== 'USD') {
                    $codes[strtoupper($c)] = true;
                }
            }
        }

        // code => ['now' => string, 'then' => ?string, 'updated_at' => ?Carbon]
        $info = [
            'USD' => ['now' => '1', 'then' => '1', 'updated_at' => null],
        ];
        foreach (array_keys($codes) as $code) {
            $currency = Currency::resolveActiveByCode($code);
            if (! $currency) {
                continue;
            }
            $now = number_format((float) $currency->rate_to_base, self::SCALE, '.', '');
            if (bccomp($now, '0', self::SCALE) <= 0) {
                continue;
            }
            // Skip stale or never-refreshed rates (e.g. placeholder 1.0 from a catalogue import).
            $maxAge = (int) config('exchange.ticker_max_age_minutes', 30);
            if ($maxAge > 0 && ($currency->rate_updated_at === null || $currency->rate_updated_at->lt(now()->subMinutes($maxAge)))) {
                continue;
            }
            $then = ExchangeRateHistory::where('currency_id', $currency->id)
                ->whereBetween('recorded_at', [now()->subHours(48), now()->subHours(24)])
                ->orderByDesc('recorded_at')
                ->value('rate');
            $then = $then !== null ? number_format((float) $then, self::SCALE, '.', '') : null;
            if ($then !== null && bccomp($then, '0', self::SCALE) <= 0) {
                $then = null;
            }
            $info[$code] = ['now' => $now, 'then' => $then, 'updated_at' => $currency->rate_updated_at];
        }

        $out = [];
        foreach ($pairs as $p) {
            $base  = strtoupper($p['base']);
            $quote = strtoupper($p['quote']);
            if (! isset($info[$base], $info[$quote])) {
                continue;
            }

            $rate = bcdiv($info[$base]['now'], $info[$quote]['now'], self::SCALE);
            if (bccomp($rate, '0', self::SCALE) <= 0) {
                continue;
            }

            $change = null;
            if ($info[$base]['then'] !== null && $info[$quote]['then'] !== null) {
                $rateThen = bcdiv($info[$base]['then'], $info[$quote]['then'], 12);
                if (bccomp($rateThen, '0', 12) > 0) {
                    $ratio  = bcdiv(bcmul($rate, '1', 12), $rateThen, 12);
                    $change = round(((float) $ratio - 1) * 100, 2);
                }
            }

            $stamps = array_filter([$info[$base]['updated_at'], $info[$quote]['updated_at']]);
            $updated = $stamps ? max($stamps) : null;

            $out[] = [
                'pair'       => "{$base} / {$quote}",
                'base'       => $base,
                'quote'      => $quote,
                'rate'       => $rate,
                'change_24h' => $change,
                'updated_at' => $updated?->toIso8601String(),
            ];
        }

        return $out;
    }
}
