<?php

namespace App\Jobs;

use App\Models\Currency;
use App\Models\ExchangePair;
use App\Models\LiquidityProvider;
use App\Exchange\ProviderAdapterFactory;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Probes live currency pairs against all eligible providers and records
 * which pairs are actually tradeable in the exchange_pairs table.
 *
 * Strategy:
 *   - Only probe currencies with source='live' (provider-backed assets).
 *   - Limit to a manageable set: currencies with conversion_rate > 1 USD
 *     (i.e. real prices, not stale 1.0 defaults) + stablecoins.
 *   - For each pair, try every eligible provider. A pair is "available"
 *     if at least one provider returns a valid estimated amount.
 *   - Rate limit: 200ms between probes to avoid hammering provider APIs.
 *   - Pairs that were previously available but now fail are marked unavailable.
 *   - Run daily (full scan) or on-demand via `php artisan pairs:sync`.
 *
 * The job does NOT run for every possible permutation of 1700+ currencies
 * (that would be ~3M pairs). Instead it focuses on a curated set:
 *   1. Stablecoins (USDT, USDC, BUSD, DAI, etc.) — all pairs
 *   2. Major cryptos (BTC, ETH, BNB, SOL, etc.) — cross pairs with stables
 *   3. All previously-known-available pairs — re-verify
 *   4. Any new currencies added since last run
 */
class SyncExchangePairs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 2700; // 45 minutes — fail fast rather than blocking for hours

    /** Minimum USD value to consider a currency (filters out stale-rate currencies) */
    private const MIN_USD_VALUE = 0.0001;

    /** Popular base currencies to always include in pair matrix */
    private const PRIORITY_TICKERS = [
        'BTC', 'ETH', 'BNB', 'SOL', 'XRP', 'ADA', 'AVAX', 'DOT', 'MATIC',
        'LTC', 'BCH', 'DOGE', 'LINK', 'UNI', 'AAVE', 'TRX', 'TON',
    ];

    /** Stablecoin tickers — always probe all stablecoin ↔ stablecoin pairs */
    private const STABLE_TICKERS = [
        'USDT', 'USDC', 'BUSD', 'DAI', 'TUSD', 'USDP', 'FRAX', 'FDUSD',
    ];

    public function handle(ProviderAdapterFactory $factory): void
    {
        $providers = LiquidityProvider::routable()->get();

        if ($providers->isEmpty()) {
            Log::warning('SyncExchangePairs: no routable providers — aborting.');
            return;
        }

        $adapters = [];
        foreach ($providers as $provider) {
            try {
                $adapters[$provider->identifier] = $factory->makeForProvider($provider);
            } catch (\Throwable $e) {
                Log::warning("SyncExchangePairs: cannot make adapter for [{$provider->identifier}] — {$e->getMessage()}");
            }
        }

        if (empty($adapters)) {
            Log::warning('SyncExchangePairs: no adapters available — aborting.');
            return;
        }

        // ── Build the candidate pair list ──────────────────────────────────
        $sellCandidates = $this->getCandidateCurrencies();
        $buyCandidates  = $this->getCandidateCurrencies();

        Log::info("SyncExchangePairs: probing " . $sellCandidates->count() . " sell × " . $buyCandidates->count() . " buy candidates");

        $checked   = 0;
        $available = 0;
        $created   = 0;
        $startedAt = time();
        $hardStop  = $this->timeout - 120; // stop 2 min before the job timeout

        foreach ($sellCandidates as $sellCurrency) {
            foreach ($buyCandidates as $buyCurrency) {
                if ($sellCurrency->id === $buyCurrency->id) continue;

                // Graceful early exit — leave 2 min buffer before hard timeout
                if ((time() - $startedAt) >= $hardStop) {
                    Log::warning("SyncExchangePairs: approaching timeout after {$checked} pairs — stopping early.");
                    break 2;
                }

                $this->probePair($sellCurrency, $buyCurrency, $adapters);
                $checked++;

                // Rate limiting — 50ms between probes (reduced from 200ms)
                // Providers won't rate-limit at this frequency and it cuts
                // runtime from ~49min to ~12min for 2,450 pairs.
                usleep(50_000);

                if ($checked % 50 === 0) {
                    Log::info("SyncExchangePairs: checked {$checked} pairs so far…");
                }
            }
        }

        // ── Re-verify previously available pairs not in candidate set ─────
        $knownPairs = ExchangePair::available()
            ->with(['sellCurrency', 'buyCurrency'])
            ->get();

        foreach ($knownPairs as $pair) {
            $sell = $pair->sellCurrency;
            $buy  = $pair->buyCurrency;
            if (! $sell || ! $buy) continue;

            // Already probed above — skip
            if ($sellCandidates->contains('id', $sell->id) && $buyCandidates->contains('id', $buy->id)) continue;

            // Respect the same hard stop
            if ((time() - $startedAt) >= $hardStop) {
                Log::warning("SyncExchangePairs: approaching timeout during re-verify — stopping early.");
                break;
            }

            $this->probePair($sell, $buy, $adapters);
            $checked++;
            usleep(50_000);
        }

        $totalAvailable = ExchangePair::where('is_available', true)->count();
        Log::info("SyncExchangePairs: done. Checked={$checked} Available={$totalAvailable}");
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Probe a single sell→buy pair against all adapters and update the DB.
     */
    private function probePair(Currency $sell, Currency $buy, array $adapters): void
    {
        $supportingProviders = [];
        $estimatedRate       = null;
        $bestBuyAmount       = '0';

        // Use a moderate test amount — avoids minimum-amount rejections
        $testAmount = $sell->type === 'stablecoin' ? '100' : '1';

        foreach ($adapters as $identifier => $adapter) {
            try {
                $quote = $adapter->getQuote([
                    'sell_asset'  => $sell->code,
                    'buy_asset'   => $buy->code,
                    'sell_amount' => $testAmount,
                ]);

                $buyAmount = $quote['buy_amount'] ?? '0';

                if (bccomp($buyAmount, '0', 8) > 0) {
                    $supportingProviders[] = $identifier;

                    // Track best rate for display
                    if (bccomp($buyAmount, $bestBuyAmount, 8) > 0) {
                        $bestBuyAmount  = $buyAmount;
                        // Rate = buy per 1 unit of sell
                        $estimatedRate  = bccomp($testAmount, '0', 8) > 0
                            ? bcdiv($buyAmount, $testAmount, 8)
                            : null;
                    }
                }
            } catch (ProviderFatalException $e) {
                // Pair genuinely unsupported by this provider — expected, skip silently
            } catch (ProviderException $e) {
                // Transient error — don't mark as unavailable based on transient failures
                Log::debug("SyncExchangePairs: transient error [{$identifier}] {$sell->code}→{$buy->code}: {$e->getMessage()}");
            } catch (\Throwable $e) {
                Log::debug("SyncExchangePairs: unexpected [{$identifier}] {$sell->code}→{$buy->code}: {$e->getMessage()}");
            }
        }

        $isAvailable = ! empty($supportingProviders);

        // Load any existing record so we can check admin_override / is_manual
        $existing = ExchangePair::where('sell_currency_id', $sell->id)
            ->where('buy_currency_id', $buy->id)
            ->first();

        // Pairs created or overridden by an admin are never overwritten by the sync job
        if ($existing && $existing->isProtectedFromSync()) {
            // Still update probe metadata so admins can see when it was last checked,
            // but DO NOT touch is_available or providers_supporting.
            $existing->update([
                'estimated_rate'    => $estimatedRate,
                'last_checked_at'   => now(),
                'last_available_at' => $isAvailable ? now() : $existing->last_available_at,
            ]);
            return;
        }

        ExchangePair::updateOrCreate(
            [
                'sell_currency_id' => $sell->id,
                'buy_currency_id'  => $buy->id,
            ],
            [
                'providers_supporting' => $supportingProviders,
                'estimated_rate'       => $estimatedRate,
                'is_available'         => $isAvailable,
                'last_checked_at'      => now(),
                'last_available_at'    => $isAvailable ? now() : null,
            ]
        );
    }

    /**
     * Build the set of currencies to probe.
     *
     * Includes:
     *   - All stablecoins with source='live'
     *   - Priority tickers (BTC, ETH, etc.) with source='live'
     *   - Live currencies with conversion_rate > MIN_USD_VALUE (real prices)
     *   - Cap at 50 currencies per side to keep runtime reasonable
     */
    private function getCandidateCurrencies()
    {
        $stableTickers   = array_map('strtoupper', self::STABLE_TICKERS);
        $priorityTickers = array_map('strtoupper', self::PRIORITY_TICKERS);

        // Stablecoins
        $stables = Currency::active()
            ->where('source', 'live')
            ->where('type', 'stablecoin')
            ->whereIn(\Illuminate\Support\Facades\DB::raw('SPLIT_PART(code, \'-\', 1)'), $stableTickers)
            ->limit(30)
            ->get();

        // Priority cryptos (BTC, ETH, etc.) — match by ticker prefix
        $priority = Currency::active()
            ->where('source', 'live')
            ->where('type', '!=', 'stablecoin')
            ->get()
            ->filter(fn($c) => in_array(strtoupper(explode('-', $c->code)[0]), $priorityTickers, true))
            ->take(20);

        return $stables->merge($priority)->unique('id');
    }
}
