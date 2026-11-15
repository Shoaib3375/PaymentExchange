<?php

namespace App\Services;

use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\LiquidityProvider;
use App\Models\Network;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * QuoteService — generates, validates, and accepts customer quotes.
 *
 * Design rules (from 07_quote_engine.md):
 *   - Every calculation is stored in full so the quote is completely auditable.
 *   - Never guarantee a quote after its expiry.
 *   - Never silently re-price an accepted quote.
 *   - All money arithmetic uses bcmath; no floating point.
 *   - The TTL is read from config/exchange.php (default 30 s per 03_exchange_flows.md).
 *   - provider_id / provider_quote_id are null for Phase 1 (platform pricing only).
 *     They will be populated by the ProviderAdapter in Step 4.
 */
class QuoteService
{
    /** Current pricing rule version — bump when fee/spread logic changes. */
    private const PRICING_VERSION = 'v1';

    public function __construct(
        private readonly FeeCalculator $feeCalculator,
    ) {}

    // ── Public API ───────────────────────────────────────────────────────────

    /**
     * Request a new quote for a customer.
     *
     * @param  array{
     *   sell_asset: string,
     *   buy_asset: string,
     *   sell_amount: string,
     *   sell_network?: string,
     *   buy_network?: string,
     * }  $data
     *
     * @throws InvalidArgumentException when the pair, network, or amount is invalid.
     */
    public function requestQuote(?User $user, array $data): Quote
    {
        // ── 1. Resolve assets ────────────────────────────────────────────────
        $sellCurrency = $this->resolveCurrency($data['sell_asset']);
        $buyCurrency  = $this->resolveCurrency($data['buy_asset']);

        if ($sellCurrency->id === $buyCurrency->id) {
            throw new InvalidArgumentException('Sell and buy assets must be different.');
        }

        // ── 2. Resolve networks ──────────────────────────────────────────────
        $sellNetwork = isset($data['sell_network'])
            ? $this->resolveNetwork($data['sell_network'])
            : null;

        $buyNetwork = isset($data['buy_network'])
            ? $this->resolveNetwork($data['buy_network'])
            : null;

        // Validate the sell asset+network combination is supported for deposits
        if ($sellNetwork !== null) {
            $this->assertDepositSupported($sellCurrency, $sellNetwork);
        }

        // Validate the buy asset+network combination is supported for withdrawals
        if ($buyNetwork !== null) {
            $this->assertWithdrawalSupported($buyCurrency, $buyNetwork);
        }

        // ── 3. Validate amount ───────────────────────────────────────────────
        $sellAmount = $this->normalizeAmount((string) $data['sell_amount']);

        $this->validateAmount($sellCurrency, $sellNetwork, $sellAmount);

        // ── 4. Calculate pricing ─────────────────────────────────────────────
        // For live currencies (ChangeNOW / SimpleSwap), the provider IS the
        // pricing engine. FeeCalculator uses stored conversion_rates which may
        // be stale for exotic pairs (e.g. USDT-KAIA, plain ETH from SimpleSwap).
        // We create placeholder values here; LiquidityRouter overwrites buy_amount,
        // rate, and fee fields with real provider data in step 6.
        //
        // For classic currencies (manual rates), FeeCalculator remains authoritative.
        $isLive = ($sellCurrency->source ?? 'classic') === 'live';

        // Optional customer-chosen provider (live pairs only). Validate before
        // the Quote row is created so a bad choice leaves no stray row.
        $preferredProvider = isset($data['provider']) && $data['provider'] !== ''
            ? (string) $data['provider']
            : null;

        if ($isLive && $preferredProvider !== null) {
            $known = in_array($preferredProvider, app(ProviderAdapterFactory::class)->registeredIdentifiers(), true)
                && LiquidityProvider::routable()->where('identifier', $preferredProvider)->exists();

            if (! $known) {
                throw new InvalidArgumentException("Provider '{$preferredProvider}' cannot quote this pair right now.");
            }
        }

        if ($isLive) {
            // Placeholder — will be overwritten by provider quote in step 6
            $calc = [
                'receive_amount' => $sellAmount,  // 1:1 placeholder
                'fee'            => '0.00000000',
                'fee_percent'    => '0',
                'rate'           => '1.00000000',
            ];
        } else {
            // Classic: use platform pricing via FeeCalculator
            $calc = $this->feeCalculator->calculate(
                from: $sellCurrency,
                to: $buyCurrency,
                amount: $sellAmount,
                type: 'buy',
            );
        }

        // Network cost for the sell network (withdrawal fee of the sell asset on
        // that network, charged to the platform — stored for full audit trail).
        $networkCost = $sellNetwork
            ? $this->networkWithdrawalFee($sellCurrency, $sellNetwork)
            : '0.00000000';

        // ── 5. Persist the quote ─────────────────────────────────────────────
        $ttlSeconds = (int) config('exchange.quote_ttl_seconds', 30);

        $quote = Quote::create([
            'user_id'          => $user?->id,
            'sell_currency_id' => $sellCurrency->id,
            'buy_currency_id'  => $buyCurrency->id,
            'sell_network_id'  => $sellNetwork?->id,
            'buy_network_id'   => $buyNetwork?->id,
            'sell_amount'      => $sellAmount,
            'buy_amount'       => $calc['receive_amount'],
            'fee_amount'       => $calc['fee'],
            'fee_percent'      => $calc['fee_percent'],
            'rate'             => $calc['rate'],
            'provider_fee'     => '0.00000000',  // populated by provider adapter (Step 4)
            'network_cost'     => $networkCost,
            'provider_id'      => null,           // populated by provider adapter (Step 4)
            'provider_quote_id'=> null,
            'pricing_version'  => self::PRICING_VERSION,
            'status'           => 'pending',
            'expires_at'       => now()->addSeconds($ttlSeconds),
        ]);

        // ── 6. Enrich with best live-provider quote (live currencies only) ───
        if ($isLive) {
            try {
                /** @var LiquidityRouter $router */
                $router    = app(LiquidityRouter::class);
                $enriched  = $router->fetchBestProviderQuote($quote, $preferredProvider);

                // If no provider could price this pair, the quote still has
                // placeholder amounts — reject it now with a clear error.
                if ($enriched->selected_provider_id === null) {
                    $quote->update(['status' => 'cancelled']);
                    throw new InvalidArgumentException(
                        "No liquidity provider supports the {$sellCurrency->code} → {$buyCurrency->code} pair at this time. Please try a different currency pair."
                    );
                }

                $quote = $enriched;
            } catch (InvalidArgumentException $e) {
                $quote->update(['status' => 'cancelled']);
                throw $e;  // re-throw user-visible errors
            } catch (\Throwable $e) {
                // Non-fatal: if routing fails unexpectedly, cancel and surface error
                $quote->update(['status' => 'cancelled']);
                \Illuminate\Support\Facades\Log::warning(
                    "QuoteService: provider routing failed for quote #{$quote->id} — {$e->getMessage()}"
                );
                throw new InvalidArgumentException(
                    "Unable to get a live quote for this pair right now. Please try again."
                );
            }
        }

        return $quote;
    }

    /**
     * Accept a quote on behalf of a customer.
     *
     * Rules:
     *   - Quote must be pending and not expired.
     *   - Quote must belong to this user.
     *   - Status is set atomically inside a DB transaction.
     *   - Returns the accepted Quote (used by OrderService in Step 3 to create the order).
     *
     * @throws InvalidArgumentException when the quote cannot be accepted.
     */
    public function acceptQuote(?User $user, Quote $quote): Quote
    {
        // $user === null is the guest path: only a quote with no owner may be accepted.
        if ($quote->user_id !== $user?->id) {
            throw new InvalidArgumentException('Quote does not belong to this user.');
        }

        if (! $quote->isValid()) {
            // Give the caller a specific error reason
            $reason = match ($quote->status) {
                'accepted'  => 'This quote has already been accepted.',
                'expired'   => 'This quote has expired.',
                'cancelled' => 'This quote has been cancelled.',
                default     => 'This quote has expired.',
            };

            throw new InvalidArgumentException($reason);
        }

        return DB::transaction(function () use ($quote): Quote {
            // Re-read inside the transaction and lock the row to prevent
            // double-acceptance from concurrent requests.
            /** @var Quote $locked */
            $locked = Quote::whereKey($quote->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isValid()) {
                throw new InvalidArgumentException('This quote is no longer valid.');
            }

            $locked->update([
                'status'      => 'accepted',
                'accepted_at' => now(),
            ]);

            return $locked->fresh([
                'sellCurrency', 'buyCurrency',
                'sellNetwork', 'buyNetwork',
            ]);
        });
    }

    /**
     * Mark a single quote as expired (called by the ExpireQuotes job).
     */
    public function expireQuote(Quote $quote): void
    {
        if ($quote->status === 'pending') {
            $quote->update(['status' => 'expired']);
        }
    }

    /**
     * Bulk-expire all quotes whose TTL has passed.
     * Returns the number of quotes expired.
     */
    public function expireStaleQuotes(): int
    {
        return Quote::query()
            ->where('status', 'pending')
            ->where('expires_at', '<', now())
            ->update(['status' => 'expired']);
    }

    // ── Private helpers ──────────────────────────────────────────────────────

    private function resolveCurrency(string $code): Currency
    {
        $currency = Currency::resolveActiveByCode($code);

        if (! $currency) {
            throw new InvalidArgumentException("Asset '{$code}' is not supported.");
        }

        return $currency;
    }

    private function resolveNetwork(string $identifier): Network
    {
        $network = Network::where('identifier', strtoupper($identifier))
            ->where('active', true)
            ->first();

        if (! $network) {
            throw new InvalidArgumentException("Network '{$identifier}' is not supported.");
        }

        return $network;
    }

    private function assertDepositSupported(Currency $currency, Network $network): void
    {
        $an = AssetNetwork::where('currency_id', $currency->id)
            ->where('network_id', $network->id)
            ->where('deposit_enabled', true)
            ->first();

        if (! $an || ! $network->deposit_enabled) {
            throw new InvalidArgumentException(
                "Deposits of {$currency->code} on {$network->identifier} are not supported."
            );
        }
    }

    private function assertWithdrawalSupported(Currency $currency, Network $network): void
    {
        $an = AssetNetwork::where('currency_id', $currency->id)
            ->where('network_id', $network->id)
            ->where('withdrawal_enabled', true)
            ->first();

        if (! $an || ! $network->withdrawal_enabled) {
            throw new InvalidArgumentException(
                "Withdrawals of {$currency->code} on {$network->identifier} are not supported."
            );
        }
    }

    private function validateAmount(Currency $currency, ?Network $network, string $amount): void
    {
        $source = $currency->source ?? 'classic';

        if ($source === 'live') {
            // Live currencies: fetch real minimum from ChangeNOW API
            // DB min_sell is unreliable (was seeded as generic 10.0)
            $liveMin = $this->fetchChangeNowMinAmount($currency, $network);
            if ($liveMin !== null && bccomp($amount, $liveMin, 8) < 0) {
                throw new InvalidArgumentException(
                    "Amount {$amount} is below the minimum of {$liveMin} {$currency->code} for this pair. Please increase your amount."
                );
            }
            // No DB max check for live — ChangeNOW has no enforced maximum on most pairs
            return;
        }

        // Classic currencies: use DB limits set by admin
        if (bccomp($amount, (string) $currency->min_sell, 8) < 0) {
            throw new InvalidArgumentException(
                "Amount is below the minimum of {$currency->min_sell} {$currency->code}."
            );
        }

        if (bccomp($amount, (string) $currency->max_sell, 8) > 0) {
            throw new InvalidArgumentException(
                "Amount exceeds the maximum of {$currency->max_sell} {$currency->code}."
            );
        }

        // Per-network limits (if a network was specified)
        if ($network) {
            $an = AssetNetwork::where('currency_id', $currency->id)
                ->where('network_id', $network->id)
                ->first();

            if ($an) {
                if (bccomp($amount, (string) $an->min_deposit, 8) < 0) {
                    throw new InvalidArgumentException(
                        "Amount is below the minimum deposit of {$an->min_deposit} {$currency->code} on {$network->identifier}."
                    );
                }

                if ($an->max_deposit && bccomp($amount, (string) $an->max_deposit, 8) > 0) {
                    throw new InvalidArgumentException(
                        "Amount exceeds the maximum deposit of {$an->max_deposit} {$currency->code} on {$network->identifier}."
                    );
                }
            }
        }
    }

    /**
     * Fetch the minimum exchange amount from ChangeNOW for a live currency pair.
     * Returns null if the API call fails (allow the quote to proceed; ChangeNOW
     * will return its own error on the estimated-amount call).
     */
    private function fetchChangeNowMinAmount(Currency $currency, ?Network $network): ?string
    {
        $apiKey = config('providers.changenow.api_key', '');
        if (empty($apiKey)) return null;

        $netMap = ['ERC20'=>'eth','TRC20'=>'trx','BEP20'=>'bsc','SOL'=>'sol','MATIC'=>'matic','ARB'=>'arbitrum','OP'=>'op'];

        [$ticker, $networkSuffix] = $this->parseLiveCode($currency->code);
        $cnNetwork = $network ? ($netMap[strtoupper($network->identifier)] ?? null)
                               : ($netMap[strtoupper($networkSuffix)]     ?? null);

        try {
            $params = [
                'fromCurrency' => strtolower($ticker),
                'toCurrency'   => 'usdt',
                'toNetwork'    => 'trx',
                'flow'         => 'standard',
            ];
            if ($cnNetwork) $params['fromNetwork'] = $cnNetwork;

            $response = \Illuminate\Support\Facades\Http::withHeaders(['x-changenow-api-key' => $apiKey])
                ->timeout(5)
                ->get('https://api.changenow.io/v2/exchange/min-amount', $params);

            if ($response->successful()) {
                $min = $response->json('minAmount') ?? $response->json('min_amount');
                if ($min !== null && is_numeric($min) && (float) $min > 0) {
                    // Add 1% buffer so user doesn't hit edge cases
                    $withBuffer = (float) $min * 1.01;
                    return number_format($withBuffer, 8, '.', '');
                }
            }
        } catch (\Exception) {
            // Fail open — let ChangeNOW reject on their end if truly below min
        }

        return null;
    }

    /**
     * Split a live currency code like "USDT-ERC20" into ["USDT", "ERC20"].
     */
    private function parseLiveCode(string $code): array
    {
        $parts = explode('-', $code, 2);
        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * Retrieve the network withdrawal fee for a given asset+network.
     * Returns '0.00000000' when no specific fee is configured.
     */
    private function networkWithdrawalFee(Currency $currency, Network $network): string
    {
        $an = AssetNetwork::where('currency_id', $currency->id)
            ->where('network_id', $network->id)
            ->first();

        return $an ? (string) $an->withdrawal_fee : '0.00000000';
    }

    private function normalizeAmount(string $value): string
    {
        // Ensure 8 decimal places — matches FeeCalculator's internal precision
        if (! str_contains($value, '.')) {
            return $value . '.00000000';
        }

        $parts    = explode('.', $value);
        $decimals = strlen($parts[1] ?? '');

        if ($decimals < 8) {
            return $value . str_repeat('0', 8 - $decimals);
        }

        return $value;
    }
}
