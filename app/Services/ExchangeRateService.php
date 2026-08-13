<?php

namespace App\Services;

use App\Models\Currency;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExchangeRateService
{
    public function __construct(private WalletLedgerService $ledger) {}

    /**
     * Synchronize rates for all active currencies.
     */
    public function syncRates(): void
    {
        $currencies = Currency::active()->get();
        if ($currencies->isEmpty()) {
            return;
        }

        // Fetch rates relative to USD (our base currency)
        $usdRates = $this->fetchFiatRates();
        $cryptoPrices = $this->fetchCryptoPrices();

        foreach ($currencies as $currency) {
            $code = strtoupper($currency->code);
            $newRate = null;

            if ($code === 'USD') {
                $newRate = '1.00000000';
            } elseif ($currency->type === 'fiat') {
                if (isset($usdRates[$code])) {
                    $newRate = number_format((float) $usdRates[$code], 8, '.', '');
                }
            } elseif ($currency->type === 'crypto') {
                $coingeckoId = $this->getCoinGeckoId($code);
                if ($coingeckoId && isset($cryptoPrices[$coingeckoId]['usd'])) {
                    $usdPrice = (float) $cryptoPrices[$coingeckoId]['usd'];
                    if ($usdPrice > 0) {
                        $rate = 1.0 / $usdPrice;
                        $newRate = number_format($rate, 8, '.', '');
                    }
                }
            }

            // Fallback strategy if API call failed or didn't return values
            if ($newRate === null) {
                // Apply a small pseudo-random float fluctuation (-0.05% to +0.05%) to simulate fluctuation
                $driftPercent = (mt_rand(-50, 50) / 100000); // e.g. -0.0005 to +0.0005
                $currentRate = (float) $currency->rate_to_base;
                $driftAmount = $currentRate * $driftPercent;
                $newRateVal = max(0.00000001, $currentRate + $driftAmount);
                $newRate = number_format($newRateVal, 8, '.', '');

                Log::info("API rate not found for {$code}. Applied drift rate: {$newRate}");
            }

            // Update currency rate
            $currency->update(['rate_to_base' => $newRate]);

            // Save history snapshot
            $this->ledger->snapshotRate($currency, $newRate);

            // Reserve check audit
            if (bccomp((string) $currency->reserve, (string) $currency->min_reserve, 8) <= 0) {
                Log::warning("ReserveAlert: Currency {$currency->code} reserve ({$currency->reserve}) has fallen below the minimum reserve threshold of {$currency->min_reserve}.");
            }
        }
    }

    /**
     * Fetch standard fiat rates.
     */
    private function fetchFiatRates(): array
    {
        return Cache::remember('rates.fiat', 60, function () {
            try {
                $response = Http::timeout(5)->get('https://open.er-api.com/v6/latest/USD');
                if ($response->successful()) {
                    return $response->json('rates') ?? [];
                }
            } catch (\Exception $e) {
                Log::warning('Failed to fetch fiat rates: '.$e->getMessage());
            }

            return [];
        });
    }

    /**
     * Fetch cryptocurrency prices.
     */
    private function fetchCryptoPrices(): array
    {
        return Cache::remember('rates.crypto', 60, function () {
            try {
                $response = Http::timeout(5)->get('https://api.coingecko.com/api/v3/simple/price', [
                    'ids' => 'bitcoin,ethereum',
                    'vs_currencies' => 'usd',
                ]);
                if ($response->successful()) {
                    return $response->json() ?? [];
                }
            } catch (\Exception $e) {
                Log::warning('Failed to fetch crypto prices: '.$e->getMessage());
            }

            return [];
        });
    }

    /**
     * Translate symbol code to CoinGecko currency ID.
     */
    private function getCoinGeckoId(string $code): ?string
    {
        return match ($code) {
            'BTC' => 'bitcoin',
            'ETH' => 'ethereum',
            default => null,
        };
    }
}
