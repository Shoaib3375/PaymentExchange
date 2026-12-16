<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExchangeRateService
{
    public function __construct(private WalletLedgerService $ledger) {}

    /**
     * Synchronize rates for all active currencies.
     *
     * Strategy:
     *   classic currencies → open.er-api.com (fiat) + CoinGecko (BTC/ETH)
     *   live currencies    → ChangeNOW estimated-amount endpoint (USD as reference)
     *   stablecoins        → 1.00000000 always (by definition pegged to USD)
     *   fallback           → previous rate kept unchanged (no random drift)
     */
    public function syncRates(): void
    {
        $currencies = Currency::active()->get();
        if ($currencies->isEmpty()) {
            return;
        }

        $usdRates    = $this->fetchFiatRates();
        $cryptoPrices = $this->fetchCryptoPrices();
        $changenowRates = $this->fetchChangeNowRates();

        foreach ($currencies as $currency) {
            $code   = strtoupper($currency->code);
            $source = $currency->source ?? 'classic';
            $newRate = null;

            // ── Stablecoins ───────────────────────────────────────────────────
            if ($currency->type === 'stablecoin') {
                if ($source === 'live') {
                    // Live stablecoin (from ChangeNOW catalogue): get real cross-rate
                    $newRate = $changenowRates[$code] ?? null;
                }
                // Classic stablecoins: admin sets rates manually — do not overwrite
                // (rate_to_base of 1.0 for USDT/USDC is intentional in classic flow)

            // ── Live currencies: rate from ChangeNOW ─────────────────────────
            } elseif ($source === 'live') {
                $newRate = $changenowRates[$code] ?? null;

            // ── Classic fiat ─────────────────────────────────────────────────
            } elseif ($currency->type === 'fiat') {
                // Only sync rates for simple ISO codes (EUR, GBP, etc.)
                // Custom gateways like USD-WISE, USD-VOLET have admin-set rates.
                // open.er-api returns X per 1 USD, so 1 unit = 1/X USD.
                if ($code === 'USD') {
                    $newRate = '1.00000000';
                } elseif (! str_contains($code, '-') && isset($usdRates[$code])) {
                    // Convert: rates['EUR'] = EUR per 1 USD → 1 EUR = 1/rates['EUR'] USD
                    $perUsd = (float) $usdRates[$code];
                    if ($perUsd > 0) {
                        $newRate = number_format(1.0 / $perUsd, 8, '.', '');
                    }
                }
                // USD-WISE, USD-VOLET etc. — leave as-is (admin configured)

            // ── Classic crypto (BTC/ETH only via CoinGecko) ───────────────────
            } elseif ($currency->type === 'crypto') {
                $cgId = $this->getCoinGeckoId($code);
                if ($cgId && isset($cryptoPrices[$cgId]['usd'])) {
                    $usdPrice = (float) $cryptoPrices[$cgId]['usd'];
                    if ($usdPrice > 0) {
                        $newRate = number_format(1.0 / $usdPrice, 8, '.', '');
                    }
                }
            }

            // ── No source rate: keep the previous rate unchanged (H2) ─────────
            // Stale marker/alert and max-age policy are pending owner decision Q21.
            if ($newRate === null) {
                Log::debug("ExchangeRateService: no source rate for {$code}; previous rate kept.");
                continue;
            }

            // Read the previous rate before update(): afterwards getOriginal() equals the new value.
            $oldRate = (float) $currency->rate_to_base;

            $currency->update([
                'rate_to_base'    => $newRate,
                'conversion_rate' => $newRate,
            ]);

            // Snapshot when the rate changed by more than dust (0.001%), or no history exists yet
            $changed = $oldRate <= 0
                || abs((float) $newRate - $oldRate) / $oldRate > 0.00001
                || ! ExchangeRateHistory::where('currency_id', $currency->id)->exists();

            if ($changed) {
                $this->ledger->snapshotRate($currency, $newRate);
            }
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function fetchFiatRates(): array
    {
        return Cache::remember('rates.fiat', 60, function () {
            try {
                $r = Http::timeout(5)->get('https://open.er-api.com/v6/latest/USD');
                if ($r->successful()) return $r->json('rates') ?? [];
            } catch (\Exception $e) {
                Log::warning('Fiat rate fetch failed: ' . $e->getMessage());
            }
            return [];
        });
    }

    private function fetchCryptoPrices(): array
    {
        return Cache::remember('rates.crypto', 60, function () {
            try {
                $r = Http::timeout(5)->get('https://api.coingecko.com/api/v3/simple/price', [
                    'ids' => 'bitcoin,ethereum', 'vs_currencies' => 'usd',
                ]);
                if ($r->successful()) return $r->json() ?? [];
            } catch (\Exception $e) {
                Log::warning('Crypto price fetch failed: ' . $e->getMessage());
            }
            return [];
        });
    }

    /**
     * Fetch USD-equivalent rates for ALL live (ChangeNOW) currencies in bulk.
     *
     * Strategy: ask ChangeNOW for estimated-amount on each currency against USDT-TRC20.
     * 1 USDT ≈ 1 USD. We use fromAmount=100 to clear minimum-amount restrictions,
     * then divide toAmount by 100 to get the USD value of 1 unit.
     * Results are cached for 5 minutes.
     */
    private function fetchChangeNowRates(): array
    {
        return Cache::remember('rates.changenow', 300, function () {
            $apiKey = config('providers.changenow.api_key', '');
            if (empty($apiKey)) {
                Log::warning('ExchangeRateService: CHANGENOW_API_KEY not set — live rates will drift.');
                return [];
            }

            // Only sync live currencies that are actually referenced in quotes or orders,
            // plus all stablecoins and the 50 most-common (highest reserve) others.
            // Syncing all 1275+ ChangeNOW currencies every 5 minutes is impractical.
            $usedInQuotes = \Illuminate\Support\Facades\DB::table('quotes')
                ->selectRaw('sell_currency_id as id')
                ->union(\Illuminate\Support\Facades\DB::table('quotes')->selectRaw('buy_currency_id as id'))
                ->pluck('id')
                ->unique();

            $usedInOrders = \Illuminate\Support\Facades\DB::table('orders')
                ->selectRaw('sell_currency_id as id')
                ->union(\Illuminate\Support\Facades\DB::table('orders')->selectRaw('buy_currency_id as id'))
                ->pluck('id')
                ->unique();

            $usedIds = $usedInQuotes->merge($usedInOrders)->unique();

            $liveCodes = Currency::active()
                ->where('source', 'live')
                ->where(function ($q) use ($usedIds) {
                    $q->where('type', 'stablecoin')          // always sync stablecoins
                      ->orWhereIn('id', $usedIds)            // used in quotes/orders
                      ->orWhere('auto_rate_update', true);   // admin explicitly enabled
                })
                ->pluck('code')
                ->toArray();

            if (empty($liveCodes)) return [];

            $rates = [];

            foreach (array_chunk($liveCodes, 20) as $chunk) {
                foreach ($chunk as $code) {
                    [$ticker, $network] = $this->parseLiveCode($code);

                    // Skip USDT-TRC20 itself — it IS the reference (1.0)
                    if (strtolower($ticker) === 'usdt' && strtoupper($network) === 'TRC20') {
                        $rates[$code] = '1.00000000';
                        continue;
                    }

                    try {
                        $cnNetwork = $this->tickerToChangeNowNetwork($network);

                        // For currencies with no explicit network, try TRX first then ETH
                        $networksToTry = $cnNetwork ? [$cnNetwork] : ['trx', 'eth', ''];

                        $toAmount100 = 0.0;
                        foreach ($networksToTry as $tryNet) {
                            // Use fromAmount=100 to avoid minimum-amount errors
                            $params = [
                                'fromCurrency' => strtolower($ticker),
                                'toCurrency'   => 'usdt',
                                'toNetwork'    => 'trx',   // USDT-TRC20 as reference
                                'fromAmount'   => '100',
                                'flow'         => 'standard',
                                'type'         => 'direct',
                            ];
                            // Don't send fromNetwork=trx when ticker is also usdt (self-pair ChangeNOW rejects)
                            if ($tryNet && !(strtolower($ticker) === 'usdt' && $tryNet === 'trx')) {
                                $params['fromNetwork'] = $tryNet;
                            }

                            $r = Http::withHeaders(['x-changenow-api-key' => $apiKey])
                                ->timeout(5)
                                ->get('https://api.changenow.io/v2/exchange/estimated-amount', $params);

                            if ($r->successful()) {
                                $toAmount100 = (float) ($r->json('toAmount') ?? $r->json('estimatedAmount') ?? 0);
                                if ($toAmount100 > 0) break; // got a valid rate
                            }
                        }

                        if ($toAmount100 > 0) {
                            // toAmount100 USDT for 100 units → per-unit USD value
                            $perUnit = $toAmount100 / 100.0;
                            $rates[$code] = number_format($perUnit, 8, '.', '');
                        } else {
                            // ChangeNOW couldn't price this — inherit from a sibling
                            // with the same ticker but a known network (e.g. ETH from ETH-ERC20)
                            $inheritedRate = $this->inheritRateFromSibling($ticker, $rates);
                            if ($inheritedRate !== null) {
                                $rates[$code] = $inheritedRate;
                            }
                        }
                    } catch (\Exception) {
                        // Silently skip — fallback drift handles it
                    }

                    usleep(60000); // 60ms between requests
                }
            }

            Log::info('ExchangeRateService: fetched ' . count($rates) . ' live rates from ChangeNOW.');
            return $rates;
        });
    }

    /**
     * Parse a live currency code like "USDT-ERC20" into [ticker, network].
     * Returns ["USDT", "ERC20"] or ["BTC", ""] for plain codes.
     */
    private function parseLiveCode(string $code): array
    {
        $parts = explode('-', $code, 2);
        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * Map our network identifier to ChangeNOW's network param value.
     */
    private function tickerToChangeNowNetwork(string $network): ?string
    {
        if (empty($network)) return null;

        return match (strtoupper($network)) {
            'ERC20'        => 'eth',
            'TRC20'        => 'trx',
            'BEP20'        => 'bsc',
            'SOL'          => 'sol',
            'MATIC'        => 'matic',
            'ARB', 'ARBITRUM' => 'arbitrum',
            'OP'           => 'op',
            'AVAX', 'AVAXC' => 'avaxc',
            'BASE'         => 'base',
            'ZKSYNC'       => 'zksync',
            'TON'          => 'ton',
            'ALGO'         => 'algo',
            'LNA', 'LINEA', 'LINEAETH' => 'lna',
            'STRK', 'STARKNET' => 'strk',
            'MANTA'        => 'manta',
            'APT'          => 'apt',
            'SUI'          => 'sui',
            'RON'          => 'ron',
            'OPBNB'        => 'opbnb',
            'MNT'          => 'mnt',
            'CELO'         => 'celo',
            'FANTOM'       => 'ftm',
            'KAIA'         => 'kaia',
            'KAVAEVM'      => 'kavaevm',
            'SCROLL'       => 'scroll',
            'ZKSERA'       => 'zksera',
            'SONIC'        => 'sonic',
            'ASSETHUB', 'STATEMINT' => 'statemint',
            default        => null,
        };
    }

    private function getCoinGeckoId(string $code): ?string
    {
        return match ($code) {
            'BTC' => 'bitcoin',
            'ETH' => 'ethereum',
            default => null,
        };
    }

    /**
     * When a currency (e.g. plain "ETH" from SimpleSwap) can't be priced by ChangeNOW,
     * inherit the rate from the best sibling with the same ticker.
     * e.g. ETH → look up ETH-ERC20 which ChangeNOW knows.
     *
     * Priority: prefer sibling rates already in $alreadyFetched (current run),
     * then fall back to what's stored in the DB.
     */
    private function inheritRateFromSibling(string $ticker, array $alreadyFetched): ?string
    {
        // Check already-fetched rates in current run (e.g. ETH-ERC20 was processed first)
        $tickerUpper = strtoupper($ticker);
        foreach ($alreadyFetched as $code => $rate) {
            if (strtoupper(explode('-', $code)[0]) === $tickerUpper && bccomp($rate, '1', 8) !== 0) {
                return $rate;
            }
        }

        // Fall back to DB: find sibling with same ticker prefix and non-trivial rate
        $sibling = Currency::active()
            ->where('source', 'live')
            ->where('code', 'like', $tickerUpper . '-%')
            ->where('conversion_rate', '>', '1.00')
            ->orderByDesc('conversion_rate')
            ->first();

        if ($sibling) {
            return number_format((float) $sibling->conversion_rate, 8, '.', '');
        }

        return null;
    }
}
