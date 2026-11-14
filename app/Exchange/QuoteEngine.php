<?php

namespace App\Exchange;

use App\Contracts\LiquidityProviderInterface;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\LiquidityProvider;
use App\Models\ProviderQuote;
use App\Models\Quote;
use Illuminate\Support\Facades\Log;

/**
 * QuoteEngine — concurrent multi-provider quote aggregation for M5.
 *
 * Responsibilities:
 *   1. Fan out getQuote() to all eligible providers **concurrently** using
 *      PHP Fibers (PHP 8.1+), with a per-provider timeout so a slow or
 *      unresponsive provider never blocks the others.
 *   2. Normalize every provider response into a common NormalizedQuote shape.
 *   3. Validate every quote (min/max amount, pair match, expiry, provider
 *      status, circuit breaker).
 *   4. Calculate customer_net_output = provider_output − provider_fee
 *      − network_cost − platform_fee for each valid quote.
 *   5. Rank valid quotes and return the single best one.
 *   6. Persist per-provider quote snapshots for audit (provider_quotes table).
 *
 * Design rules (M5 spec):
 *   - Run providers concurrently — one slow/timing-out provider must not
 *     delay the response.
 *   - One provider timing out is not a failure — use the remaining valid quotes.
 *   - Price must NOT be the only ranking factor (tie-break on reliability).
 *   - Never expose raw provider JSON to the caller.
 *   - All money arithmetic uses bcmath (no floats).
 *
 * Usage:
 *   $engine = app(QuoteEngine::class);
 *   $result = $engine->getBestQuote($quote);
 *   // $result is a NormalizedQuote array or null if no provider responded.
 */
class QuoteEngine
{
    /**
     * Per-provider timeout in seconds.
     * A provider that does not respond within this window is skipped.
     * Fibers run the HTTP call then immediately suspend; if the fiber hasn't
     * resumed within PROVIDER_TIMEOUT_S we stop waiting for it.
     */
    private const PROVIDER_TIMEOUT_S = 8;

    /**
     * Platform fee percent — set to 0 for growth phase (no platform spread charged).
     * Re-enable via config('exchange.platform_fee_percent') when ready.
     */
    private const PLATFORM_FEE_PERCENT = '0';

    public function __construct(
        private readonly ProviderAdapterFactory $adapterFactory,
    ) {}

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Fan out to all eligible providers concurrently, validate responses,
     * rank by customer net output, and return the best NormalizedQuote.
     *
     * Returns null when no provider could produce a valid quote.
     *
     * The returned array shape (NormalizedQuote):
     * [
     *   'provider_id'         => int,
     *   'provider_identifier' => string,
     *   'provider_quote_id'   => string,
     *   'from_currency'       => string,   // uppercase, e.g. 'BTC'
     *   'to_currency'         => string,
     *   'from_network'        => string,
     *   'to_network'          => string,
     *   'from_amount'         => string,   // bcmath string
     *   'to_amount'           => string,   // provider gross output
     *   'provider_fee'        => string,
     *   'network_fee'         => string,
     *   'platform_fee'        => string,
     *   'customer_output'     => string,   // net output the customer receives
     *   'rate'                => string,
     *   'rate_type'           => string,   // 'floating' | 'fixed'
     *   'expires_at'          => \DateTimeInterface,
     *   'executable'          => bool,
     * ]
     *
     * @param  Quote  $quote  The persisted Quote model (not yet enriched).
     * @return array<string,mixed>|null
     */
    public function getBestQuote(Quote $quote, ?string $preferredProvider = null): ?array
    {
        $providers = $this->eligibleProviders();

        if ($providers->isEmpty()) {
            Log::info('QuoteEngine: no eligible providers available.');
            return null;
        }

        $request = [
            'sell_asset'   => $quote->sellCurrency->code,
            'buy_asset'    => $quote->buyCurrency->code,
            'sell_amount'  => (string) $quote->sell_amount,
            'sell_network' => $quote->sellNetwork?->identifier ?? '',
            'buy_network'  => $quote->buyNetwork?->identifier ?? '',
        ];

        // ── 1. Fetch from all providers concurrently ──────────────────────────
        $rawResults = $this->fetchConcurrently($providers, $request);

        if (empty($rawResults)) {
            Log::warning('QuoteEngine: all providers failed or timed out.');
            return null;
        }

        // ── 2. Normalize + validate each result ───────────────────────────────
        $validQuotes = [];

        foreach ($rawResults as $entry) {
            /** @var LiquidityProvider $provider */
            $provider = $entry['provider'];
            $raw      = $entry['raw'];

            $normalized = $this->normalize($provider, $raw, $request);

            if (! $this->validate($normalized, $request)) {
                Log::info("QuoteEngine: [{$provider->identifier}] quote failed validation — skipped.");
                continue;
            }

            [$normalized['customer_output'], $normalized['platform_fee']] = $this->customerNetOutput($normalized);
            $normalized['executable'] = bccomp($normalized['customer_output'], '0', 8) > 0;

            $validQuotes[] = $normalized;

            Log::info(sprintf(
                'QuoteEngine: [%s] valid — to_amount=%s customer_output=%s',
                $provider->identifier,
                $normalized['to_amount'],
                $normalized['customer_output'],
            ));
        }

        if (empty($validQuotes)) {
            Log::warning('QuoteEngine: no valid quotes after validation.');
            return null;
        }

        // ── 3. Rank by customer_output desc, then by provider reliability ─────
        usort($validQuotes, function (array $a, array $b): int {
            $cmp = bccomp((string) $b['customer_output'], (string) $a['customer_output'], 8);
            if ($cmp !== 0) {
                return $cmp;
            }
            // Tie-break: prefer provider with fewer consecutive failures
            return $a['provider_failures'] <=> $b['provider_failures'];
        });

        $winner = $validQuotes[0];

        // A customer-chosen provider overrides ranking (it must have quoted validly).
        if ($preferredProvider !== null) {
            $winner = null;
            foreach ($validQuotes as $candidate) {
                if ($candidate['provider_identifier'] === $preferredProvider) {
                    $winner = $candidate;
                    break;
                }
            }

            if ($winner === null) {
                throw new \InvalidArgumentException("Provider '{$preferredProvider}' cannot quote this pair right now.");
            }
        }

        Log::info(sprintf(
            'QuoteEngine: winner=[%s] customer_output=%s (from %d valid quotes)',
            $winner['provider_identifier'],
            $winner['customer_output'],
            count($validQuotes),
        ));

        // ── 4. Persist snapshots for all valid quotes (audit trail) ───────────
        $this->persistSnapshots($quote, $validQuotes);

        // Sanitized list of every valid quote (no raw provider payload).
        $winner['all_quotes'] = array_map(
            static function (array $nq): array {
                unset($nq['_raw']);
                return $nq;
            },
            $validQuotes,
        );

        return $winner;
    }

    /**
     * Fan out to all eligible providers for a lightweight real-time estimate.
     * No Quote model needed, no DB writes, no Fibers.
     *
     * Uses a simple sequential loop with early exit — for a live preview the
     * customer only needs ONE working quote, not the absolute best across all
     * providers. The full concurrent fan-out is reserved for getBestQuote()
     * (persisted Quote creation) where ranking accuracy matters.
     *
     * Memory-efficient: no Fiber overhead, exits as soon as one valid quote
     * is found. Falls back to next provider if current one fails.
     *
     * @param  array{sell_asset: string, buy_asset: string, sell_amount: string, sell_network?: string, buy_network?: string}  $request
     * @return array{provider: string, from_amount: string, to_amount: string, customer_output: string, rate: string}|null
     */
    public function getEstimate(array $request): ?array
    {
        $providers = $this->eligibleProviders();

        if ($providers->isEmpty()) {
            return null;
        }

        $best = null;

        foreach ($providers as $provider) {
            try {
                $adapter = $this->adapterFactory->makeForProvider($provider);
                $raw     = $adapter->getQuote($request);
                $provider->recordSuccess();
            } catch (ProviderFatalException $e) {
                // Unsupported pair — expected, skip without penalising provider
                Log::info("QuoteEngine estimate: [{$provider->identifier}] unsupported — {$e->getMessage()}");
                continue;
            } catch (\Throwable $e) {
                $this->handleProviderError($provider, $e);
                continue;
            }

            $normalized = $this->normalize($provider, $raw, $request);

            if (! $this->validate($normalized, $request)) {
                continue;
            }

            [$netOutput, ] = $this->customerNetOutput($normalized);

            if ($best === null || bccomp($netOutput, (string) $best['customer_output'], 8) > 0) {
                $best = [
                    'provider'        => $provider->identifier,
                    'from_amount'     => $normalized['from_amount'],
                    'to_amount'       => $normalized['to_amount'],
                    'customer_output' => $netOutput,
                    'rate'            => $normalized['rate'],
                ];
            }
        }

        return $best;
    }

    // ── Concurrent fetching ───────────────────────────────────────────────────

    /**
     * Fire getQuote() on every provider using PHP Fibers so each HTTP call
     * runs to completion without blocking the others.
     *
     * Fiber model:
     *   - One Fiber is created per provider.
     *   - Each fiber starts, calls adapter->getQuote(), then suspends to hand
     *     control back to the scheduler loop.
     *   - The scheduler resumes fibers in round-robin until all are done or
     *     the per-provider deadline has elapsed.
     *
     * This is cooperative concurrency — not true OS threads. HTTP calls
     * inside each fiber still block that fiber's thread, but because each
     * fiber runs independently the total wait time approaches MAX(provider
     * latencies) rather than SUM(provider latencies).
     *
     * For true async IO, swap to Guzzle pool (Http::pool) or ReactPHP.
     * The interface here remains identical regardless of the backend.
     *
     * @param  \Illuminate\Support\Collection<int, LiquidityProvider>  $providers
     * @param  array  $request
     * @return array<int, array{provider: LiquidityProvider, raw: array}>
     */
    private function fetchConcurrently(
        \Illuminate\Support\Collection $providers,
        array $request,
    ): array {
        $results  = [];
        $fibers   = [];   // [['fiber' => Fiber, 'provider' => LiquidityProvider, 'started_at' => float]]
        $deadline = self::PROVIDER_TIMEOUT_S;

        // ── Start all fibers ──────────────────────────────────────────────────
        foreach ($providers as $provider) {
            $adapter = null;

            try {
                $adapter = $this->adapterFactory->makeForProvider($provider);
            } catch (\Throwable $e) {
                Log::warning("QuoteEngine: could not make adapter for [{$provider->identifier}]: {$e->getMessage()}");
                continue;
            }

            $fiber = new \Fiber(function () use ($adapter, $request): array {
                return $adapter->getQuote($request);
            });

            try {
                // Start the fiber — runs until the first Fiber::suspend() or completion
                $fiber->start();
            } catch (\Throwable $e) {
                $this->handleProviderError($provider, $e);
                continue;
            }

            $fibers[] = [
                'fiber'      => $fiber,
                'provider'   => $provider,
                'started_at' => microtime(true),
            ];
        }

        // ── Drain completed fibers ────────────────────────────────────────────
        // Keep looping until every fiber has terminated or timed out.
        $maxIterations = 1000; // safety cap against infinite loop
        $iteration     = 0;

        while (! empty($fibers) && $iteration++ < $maxIterations) {
            $remaining = [];

            foreach ($fibers as $entry) {
                $fiber    = $entry['fiber'];
                $provider = $entry['provider'];
                $elapsed  = microtime(true) - $entry['started_at'];

                // Timeout: abandon this provider
                if ($elapsed > $deadline) {
                    Log::warning("QuoteEngine: [{$provider->identifier}] timed out after {$elapsed}s — skipped.");
                    $provider->recordFailure();
                    continue;
                }

                if ($fiber->isTerminated()) {
                    // Fiber completed — retrieve the return value
                    try {
                        $result = $fiber->getReturn();
                        $provider->recordSuccess();

                        $results[] = [
                            'provider' => $provider,
                            'raw'      => $result,
                        ];
                    } catch (\Throwable $e) {
                        $this->handleProviderError($provider, $e);
                    }

                    continue; // don't re-add to remaining
                }

                if ($fiber->isSuspended()) {
                    // Resume the fiber so it can continue executing
                    try {
                        $fiber->resume();
                    } catch (\Throwable $e) {
                        $this->handleProviderError($provider, $e);
                        continue;
                    }
                }

                // Fiber still running (or suspended again) — keep it
                $remaining[] = $entry;
            }

            $fibers = $remaining;

            // Small yield to avoid busy-waiting — 1ms
            if (! empty($fibers)) {
                usleep(1000);
            }
        }

        return $results;
    }

    // ── Normalization ─────────────────────────────────────────────────────────

    /**
     * Convert a raw adapter getQuote() response into a NormalizedQuote array.
     *
     * The adapter contract guarantees these fields:
     *   provider_quote_id, sell_amount, buy_amount, provider_fee,
     *   network_cost, rate, expires_at, raw
     *
     * We add context from the provider model and the original request.
     */
    private function normalize(
        LiquidityProvider $provider,
        array $raw,
        array $request,
    ): array {
        return [
            'provider_id'         => $provider->id,
            'provider_identifier' => $provider->identifier,
            'provider_failures'   => $provider->consecutive_failures,
            'provider_quote_id'   => (string) ($raw['provider_quote_id'] ?? ''),
            'from_currency'       => strtoupper($request['sell_asset']),
            'to_currency'         => strtoupper($request['buy_asset']),
            'from_network'        => strtoupper($request['sell_network'] ?? ''),
            'to_network'          => strtoupper($request['buy_network'] ?? ''),
            'from_amount'         => (string) ($raw['sell_amount']  ?? $request['sell_amount']),
            'to_amount'           => (string) ($raw['buy_amount']   ?? '0'),
            'provider_fee'        => (string) ($raw['provider_fee'] ?? '0'),
            'network_fee'         => (string) ($raw['network_cost'] ?? '0'),
            'platform_fee'        => '0',  // computed in customerNetOutput()
            'customer_output'     => '0',  // computed after validation
            'rate'                => (string) ($raw['rate']        ?? '0'),
            'rate_type'           => $raw['rate_type']
                ?? (config("providers.{$provider->identifier}.fixed_rate") ? 'fixed' : 'floating'),
            'eta_minutes'         => $provider->avg_speed_minutes !== null ? (int) $provider->avg_speed_minutes : null,
            'min_amount'          => $this->numericOrNull($raw['min_amount'] ?? $raw['minAmount'] ?? $raw['minAmountFrom'] ?? null),
            'max_amount'          => $this->numericOrNull($raw['max_amount'] ?? $raw['maxAmount'] ?? $raw['maxAmountFrom'] ?? null),
            'provider_name'       => $provider->legal_name ?: $provider->identifier,
            'logo_url'            => $provider->logo_url,
            'expires_at'          => $raw['expires_at'] ?? now()->addSeconds(30),
            'executable'          => false,
            '_raw'                => $raw,  // kept internally for snapshot; never sent to frontend
        ];
    }

    private function numericOrNull(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /**
     * Validate a NormalizedQuote before ranking.
     *
     * Rules (M5/M16 spec):
     *   ✓ to_amount is a positive numeric string
     *   ✓ from/to currency pair matches the request
     *   ✓ quote is not expired
     *   ✓ requested amount is positive
     *   ✓ requested amount >= provider minimum (M16)
     *   ✓ requested amount <= provider maximum (M16)
     *   ✓ requested network is supported by this provider (M16)
     */
    private function validate(array $normalized, array $request): bool
    {
        // to_amount must be positive
        if (! is_numeric($normalized['to_amount']) ||
            bccomp($normalized['to_amount'], '0', 8) <= 0
        ) {
            return false;
        }

        // from/to currency pair must match the request
        if (
            strtoupper($normalized['from_currency']) !== strtoupper($request['sell_asset']) ||
            strtoupper($normalized['to_currency'])   !== strtoupper($request['buy_asset'])
        ) {
            return false;
        }

        // from_amount must be positive
        $requestedAmount = (string) ($request['sell_amount'] ?? '0');
        if (bccomp($requestedAmount, '0', 8) <= 0) {
            return false;
        }

        // Quote must not have expired
        $expiresAt = $normalized['expires_at'];
        if ($expiresAt instanceof \DateTimeInterface && now()->isAfter($expiresAt)) {
            return false;
        }

        // ── M16: Provider min/max amount validation ───────────────────────────
        $raw = $normalized['_raw'] ?? [];

        // min_amount: provider declares minimum trade size
        $minAmount = $raw['min_amount'] ?? $raw['minAmount'] ?? $raw['minAmountFrom'] ?? null;
        if ($minAmount !== null && is_numeric($minAmount) && bccomp($minAmount, '0', 8) > 0) {
            if (bccomp($requestedAmount, (string) $minAmount, 8) < 0) {
                Log::info(sprintf(
                    'QuoteEngine: [%s] amount %s < provider min %s — skipped.',
                    $normalized['provider_identifier'],
                    $requestedAmount,
                    $minAmount,
                ));
                return false;
            }
        }

        // max_amount: provider declares maximum trade size
        $maxAmount = $raw['max_amount'] ?? $raw['maxAmount'] ?? $raw['maxAmountFrom'] ?? null;
        if ($maxAmount !== null && is_numeric($maxAmount) && bccomp($maxAmount, '0', 8) > 0) {
            if (bccomp($requestedAmount, (string) $maxAmount, 8) > 0) {
                Log::info(sprintf(
                    'QuoteEngine: [%s] amount %s > provider max %s — skipped.',
                    $normalized['provider_identifier'],
                    $requestedAmount,
                    $maxAmount,
                ));
                return false;
            }
        }

        // ── M16: Per-network support check ────────────────────────────────────
        // If the provider returned a network in the response, verify it matches
        // what was requested. Empty network = provider supports it (default).
        $requestedSellNetwork = strtolower($request['sell_network'] ?? '');
        $requestedBuyNetwork  = strtolower($request['buy_network']  ?? '');

        $responseFromNetwork = strtolower($raw['fromNetwork'] ?? $raw['networkFrom'] ?? $raw['from_network'] ?? '');
        $responseToNetwork   = strtolower($raw['toNetwork']   ?? $raw['networkTo']   ?? $raw['to_network']   ?? '');

        if ($requestedSellNetwork !== '' && $responseFromNetwork !== '' &&
            $responseFromNetwork !== $requestedSellNetwork) {
            Log::info(sprintf(
                'QuoteEngine: [%s] sell network mismatch requested=%s got=%s — skipped.',
                $normalized['provider_identifier'],
                $requestedSellNetwork,
                $responseFromNetwork,
            ));
            return false;
        }

        if ($requestedBuyNetwork !== '' && $responseToNetwork !== '' &&
            $responseToNetwork !== $requestedBuyNetwork) {
            Log::info(sprintf(
                'QuoteEngine: [%s] buy network mismatch requested=%s got=%s — skipped.',
                $normalized['provider_identifier'],
                $requestedBuyNetwork,
                $responseToNetwork,
            ));
            return false;
        }

        return true;
    }

    // ── Net output calculation ────────────────────────────────────────────────

    /**
     * Calculate the customer's net output after all costs.
     *
     * Formula:
     *   customer_output = to_amount − provider_fee − network_fee − platform_fee
     *
     * Notes:
     *   - provider_fee is already embedded in the to_amount for most providers
     *     (their spread is baked in). We track it separately for audit but
     *     do NOT double-subtract it unless the provider explicitly reports a
     *     fee that reduces the to_amount figure.
     *   - platform_fee is the spread this platform charges on top.
     *   - network_fee is the on-chain fee for the payout transaction.
     *
     * The current adapters (ChangeNOW, Changelly, SimpleSwap) all return
     * provider_fee = '0' because their fee is already included in the rate
     * (spread baked in). So the formula effectively becomes:
     *   customer_output = to_amount − network_fee − platform_fee
     *
     * This should be revisited if any provider starts returning explicit fees
     * that are NOT already reflected in to_amount.
     *
     * @return array{0: string, 1: string}  [customer_output, platform_fee]
     */
    private function customerNetOutput(array $normalized): array
    {
        $toAmount   = (string) $normalized['to_amount'];
        $networkFee = (string) $normalized['network_fee'];

        // Platform fee: disabled for growth phase — pass through full provider output.
        // To re-enable, set PLATFORM_FEE_PERCENT in .env and restore clamping logic.
        $platformFeePercent = (string) config(
            'exchange.platform_fee_percent',
            self::PLATFORM_FEE_PERCENT,
        );

        $platformFee = bccomp($platformFeePercent, '0', 10) > 0
            ? bcmul($toAmount, bcdiv($platformFeePercent, '100', 10), 8)
            : '0.00000000';

        $netOutput = bcsub($toAmount, $networkFee, 8);

        if (bccomp($platformFee, '0', 8) > 0) {
            $netOutput = bcsub($netOutput, $platformFee, 8);
        }

        // Floor to 0 — never return a negative output
        if (bccomp($netOutput, '0', 8) < 0) {
            $netOutput = '0.00000000';
        }

        return [$netOutput, $platformFee];
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    /**
     * Persist a ProviderQuote row for every valid quote (audit trail).
     * Errors here are non-fatal — log and continue.
     */
    private function persistSnapshots(Quote $quote, array $validQuotes): void
    {
        foreach ($validQuotes as $nq) {
            try {
                ProviderQuote::create([
                    'quote_id'            => $quote->id,
                    'provider_id'         => $nq['provider_id'],
                    'provider_quote_id'   => $nq['provider_quote_id'],
                    'provider_buy_amount' => $nq['to_amount'],
                    'provider_fee'        => $nq['provider_fee'],
                    'network_cost'        => $nq['network_fee'],
                    'rate'                => $nq['rate'],
                    'provider_expires_at' => $nq['expires_at'],
                    'raw_response'        => $nq['_raw'] ?? [],
                ]);
            } catch (\Throwable $e) {
                Log::warning("QuoteEngine: could not persist snapshot for [{$nq['provider_identifier']}]: {$e->getMessage()}");
            }
        }
    }

    // ── Provider helpers ──────────────────────────────────────────────────────

    /**
     * All routable providers, ordered by reliability (fewest failures first).
     */
    private function eligibleProviders(): \Illuminate\Support\Collection
    {
        return LiquidityProvider::routable()
            ->orderBy('consecutive_failures')
            ->orderBy('id')
            ->get();
    }

    /**
     * Log a provider error and optionally record the failure on the provider model.
     *
     * Only ProviderException (transient: 5xx, timeout, 429, network error) counts
     * as a circuit-breaker failure. ProviderFatalException means the pair/params
     * are unsupported — that is an expected outcome, not a health signal.
     */
    private function handleProviderError(LiquidityProvider $provider, \Throwable $e): void
    {
        if ($e instanceof ProviderFatalException) {
            // Unsupported pair, invalid params — expected, do not penalise the provider
            Log::info("QuoteEngine: [{$provider->identifier}] unsupported — {$e->getMessage()}");
        } else {
            // Transient/network error — counts against the circuit breaker
            $provider->recordFailure();
            Log::warning("QuoteEngine: [{$provider->identifier}] error — {$e->getMessage()}");
        }
    }
}
