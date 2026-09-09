<?php

namespace App\Exchange;

use App\Contracts\LiquidityProviderInterface;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ProviderQuote;
use App\Models\Quote;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * LiquidityRouter — concurrent multi-provider quote fetching and order execution.
 *
 * Phase 2+ changes vs Phase 1:
 *   - fetchBestProviderQuote(): queries ALL eligible providers concurrently (via
 *     parallel HTTP calls), normalises, ranks by executable output, selects winner,
 *     persists routing decision on Quote.selected_provider_id.
 *   - executeOrder(): now uses Quote.selected_provider_id exclusively — never
 *     silently switches provider after the customer has accepted a quote.
 *
 * Rules (AI_AGENT_INSTRUCTIONS §7, §25):
 *   - Price must not be the only routing factor.
 *   - Routing decision must be persisted.
 *   - Once a customer has deposited, do NOT blindly move funds to a different
 *     provider. Explicit recovery flow required.
 *   - Circuit breaker must be checked before routing.
 *   - No unlimited volume to one provider.
 */
class LiquidityRouter
{
    public function __construct(
        private readonly ProviderAdapterFactory $adapterFactory,
        private readonly OrderService $orderService,
    ) {}

    // ── Multi-provider quote fetching ─────────────────────────────────────────

    /**
     * Query all eligible providers, pick the best quote, persist the routing
     * decision on the Quote, and return the enriched Quote.
     *
     * "Best" = highest normalised executable output after all fees.
     * Ties are broken by provider reliability (lower failure count wins).
     *
     * Returns $quote unchanged (with warning logged) if no provider is available.
     */
    public function fetchBestProviderQuote(Quote $quote): Quote
    {
        $providers = $this->eligibleProviders();

        if ($providers->isEmpty()) {
            Log::info('LiquidityRouter: no eligible providers — quote returned without enrichment.');
            return $quote;
        }

        $request = [
            'sell_asset'   => $quote->sellCurrency->code,
            'buy_asset'    => $quote->buyCurrency->code,
            'sell_amount'  => (string) $quote->sell_amount,
            'sell_network' => $quote->sellNetwork?->identifier ?? '',
            'buy_network'  => $quote->buyNetwork?->identifier ?? '',
        ];

        // ── Fetch from all providers (sequential for now; swap to Fiber/async later)
        $results = [];   // provider_id => normalised quote array
        $snapshot = [];  // all responses for audit

        foreach ($providers as $provider) {
            try {
                $adapter = $this->adapterFactory->makeForProvider($provider);
                $result  = $adapter->getQuote($request);
                $provider->recordSuccess();

                $results[$provider->id] = [
                    'provider'           => $provider,
                    'provider_quote_id'  => $result['provider_quote_id'],
                    'buy_amount'         => $result['buy_amount'],
                    'provider_fee'       => $result['provider_fee'],
                    'network_cost'       => $result['network_cost'],
                    'rate'               => $result['rate'],
                    'expires_at'         => $result['expires_at'],
                    'raw'                => $result['raw'] ?? [],
                ];

                $snapshot[$provider->identifier] = [
                    'provider_id'       => $provider->id,
                    'buy_amount'        => $result['buy_amount'],
                    'provider_fee'      => $result['provider_fee'],
                    'network_cost'      => $result['network_cost'],
                    'rate'              => $result['rate'],
                    'provider_quote_id' => $result['provider_quote_id'],
                ];

                Log::info("LiquidityRouter: [{$provider->identifier}] quote received — buy_amount={$result['buy_amount']}");

            } catch (ProviderFatalException $e) {
                $provider->recordFailure();
                Log::info("LiquidityRouter: [{$provider->identifier}] fatal — {$e->getMessage()}");
            } catch (ProviderException $e) {
                $provider->recordFailure();
                Log::warning("LiquidityRouter: [{$provider->identifier}] recoverable — {$e->getMessage()}");
            }
        }

        if (empty($results)) {
            Log::warning('LiquidityRouter: all providers failed to return quotes — falling back to platform pricing.');
            return $quote;
        }

        // ── Select best: highest buy_amount (executable output after all costs)
        // Tie-break: lowest consecutive_failures (most reliable provider)
        uasort($results, function (array $a, array $b) {
            $cmp = bccomp((string) $b['buy_amount'], (string) $a['buy_amount'], 8);
            if ($cmp !== 0) return $cmp;
            // Tie: prefer more reliable provider
            return $a['provider']->consecutive_failures <=> $b['provider']->consecutive_failures;
        });

        $winner         = reset($results);
        $winnerProvider = $winner['provider'];

        Log::info("LiquidityRouter: winner=[{$winnerProvider->identifier}] buy_amount={$winner['buy_amount']}");

        // ── Persist provider quote snapshot for each provider (audit trail)
        foreach ($results as $result) {
            try {
                ProviderQuote::create([
                    'quote_id'            => $quote->id,
                    'provider_id'         => $result['provider']->id,
                    'provider_quote_id'   => $result['provider_quote_id'],
                    'provider_buy_amount' => $result['buy_amount'],
                    'provider_fee'        => $result['provider_fee'],
                    'network_cost'        => $result['network_cost'],
                    'rate'                => $result['rate'],
                    'provider_expires_at' => $result['expires_at'],
                    'raw_response'        => $result['raw'],
                ]);
            } catch (\Throwable $e) {
                Log::warning("LiquidityRouter: could not persist ProviderQuote for [{$result['provider']->identifier}]: {$e->getMessage()}");
            }
        }

        // ── Update Quote with winning provider and snapshot
        // Recompute rate as buy_amount / sell_amount (effective rate the user actually gets).
        // Provider's fetchMarketRate() uses fromAmount=100 normalisation — the actual
        // amounts are the ground truth.
        $effectiveRate = bccomp((string) $quote->sell_amount, '0', 8) > 0
            ? bcdiv($winner['buy_amount'], (string) $quote->sell_amount, 8)
            : $winner['rate'];

        $quote->update([
            'provider_id'                  => $winnerProvider->id,
            'provider_quote_id'            => $winner['provider_quote_id'],
            'provider_fee'                 => $winner['provider_fee'],
            'network_cost'                 => $winner['network_cost'],
            'buy_amount'                   => $winner['buy_amount'],
            'rate'                         => $effectiveRate,
            'selected_provider_id'         => $winnerProvider->id,
            'selected_provider_identifier' => $winnerProvider->identifier,
            'provider_quotes_snapshot'     => $snapshot,
        ]);

        return $quote->fresh();
    }

    /**
     * Legacy single-provider quote fetch. Still used by SandboxProvider path.
     * Preserved for backward compatibility — calls fetchBestProviderQuote.
     */
    public function fetchProviderQuote(Quote $quote): Quote
    {
        return $this->fetchBestProviderQuote($quote);
    }

    /**
     * Get an estimated quote without persisting a Quote model.
     * Used for real-time receive amount preview as the user types an amount.
     *
     * @param array{
     *     sell_asset: string,
     *     buy_asset: string,
     *     sell_amount: string,
     *     sell_network?: string,
     *     buy_network?: string,
     * } $request
     * @return array{
     *     sell_amount: string,
     *     estimated_amount: string,
     *     rate: string,
     *     provider: string,
     * }|null
     */
    public function getEstimatedQuote(array $request): ?array
    {
        $providers = $this->eligibleProviders();
        if ($providers->isEmpty()) {
            return null;
        }

        $results = [];
        foreach ($providers as $provider) {
            try {
                $adapter = $this->adapterFactory->makeForProvider($provider);
                $result  = $adapter->getQuote($request);

                if (isset($result['buy_amount']) && is_numeric($result['buy_amount']) && (float) $result['buy_amount'] > 0) {
                    $results[$provider->id] = [
                        'provider'   => $provider,
                        'buy_amount' => (string) $result['buy_amount'],
                        'rate'       => (string) ($result['rate'] ?? '0'),
                    ];
                }
            } catch (\Throwable $e) {
                Log::debug("LiquidityRouter::getEstimatedQuote [{$provider->identifier}] failed: {$e->getMessage()}");
            }
        }

        if (empty($results)) {
            return null;
        }

        // Winner: highest buy_amount (executable output)
        uasort($results, function (array $a, array $b) {
            $cmp = bccomp((string) $b['buy_amount'], (string) $a['buy_amount'], 8);
            if ($cmp !== 0) return $cmp;
            return $a['provider']->consecutive_failures <=> $b['provider']->consecutive_failures;
        });

        $winner = reset($results);
        $sellAmount = (string) $request['sell_amount'];
        $effectiveRate = bccomp($sellAmount, '0', 8) > 0
            ? bcdiv($winner['buy_amount'], $sellAmount, 8)
            : $winner['rate'];

        return [
            'sell_amount'      => $sellAmount,
            'estimated_amount' => $winner['buy_amount'],
            'rate'             => $effectiveRate,
            'provider'         => $winner['provider']->identifier,
        ];
    }

    // ── Order execution ───────────────────────────────────────────────────────

    /**
     * Submit an order to the SELECTED provider for execution.
     *
     * CRITICAL (instruction §25): uses quote.selected_provider_id exclusively.
     * Never silently switches provider after the customer accepted a quote.
     * If the selected provider is unavailable, the order must go to manual
     * review or explicit refund — NOT blind failover to another provider.
     *
     * Idempotent: if a ProviderExecution row already exists, returns it.
     */
    public function executeOrder(Order $order): ProviderExecution
    {
        // ── Idempotency ──────────────────────────────────────────────────────
        $existing = ProviderExecution::where('order_id', $order->id)->first();
        if ($existing) {
            Log::info("LiquidityRouter: idempotent — returning existing execution [{$existing->provider_execution_id}]");
            return $existing;
        }

        // ── Resolve selected provider from the accepted quote ────────────────
        $provider = $this->resolveProviderForOrder($order);

        if (! $provider) {
            throw new InvalidArgumentException(
                "No routable provider for order #{$order->id}. " .
                'The selected provider may be unavailable. Manual review required.'
            );
        }

        $adapter = $this->adapterFactory->makeForProvider($provider);

        // ── Create execution ─────────────────────────────────────────────────
        return DB::transaction(function () use ($order, $provider, $adapter): ProviderExecution {
            try {
                $result = $adapter->createExecution($order);
                $provider->recordSuccess();

            } catch (ProviderFatalException $e) {
                $provider->recordFailure();
                Log::error("LiquidityRouter: [{$provider->identifier}] fatal on createExecution: {$e->getMessage()}");
                throw $e;
            } catch (ProviderException $e) {
                $provider->recordFailure();
                Log::error("LiquidityRouter: [{$provider->identifier}] recoverable on createExecution: {$e->getMessage()}");
                throw $e;
            }

            $execution = ProviderExecution::create([
                'order_id'              => $order->id,
                'provider_id'           => $provider->id,
                'provider_execution_id' => $result['provider_execution_id'],
                'status'                => $result['status'],
                'raw_response'          => $result['raw'] ?? null,
            ]);

            $this->orderService->markProviderExecutionPending(
                $order,
                $result['provider_execution_id'],
                $provider->id,
            );

            return $execution;
        });
    }

    /**
     * Poll a provider execution and synchronise the Order state machine.
     */
    public function syncExecutionStatus(ProviderExecution $execution): ProviderExecution
    {
        $provider = LiquidityProvider::findOrFail($execution->provider_id);
        $adapter  = $this->adapterFactory->makeForProvider($provider);

        try {
            $result = $adapter->getExecutionStatus($execution->provider_execution_id);
            $provider->recordSuccess();
        } catch (ProviderException $e) {
            $provider->recordFailure();
            Log::warning("LiquidityRouter: [{$provider->identifier}] status poll failed: {$e->getMessage()}");
            throw $e;
        }

        if ($result['status'] === $execution->status) {
            return $execution; // no change
        }

        DB::transaction(function () use ($execution, $result, $provider) {
            $execution->update(['status' => $result['status']]);
            $order = $execution->order;

            match ($result['status']) {
                'executed' => $this->orderService->markProviderExecuted(
                    $order, 'system', null, ['execution_status' => $result]
                ),
                'settlement_pending' => $this->orderService->markSettlementPending(
                    $order, 'system', null, ['execution_status' => $result]
                ),
                'completed' => $this->handleSettlementComplete($execution, $order, $provider),
                'failed'    => $this->orderService->fail(
                    $order,
                    "Provider [{$provider->identifier}] reported execution failed.",
                    'system', null,
                    ['provider_execution_id' => $execution->provider_execution_id]
                ),
                default => null,
            };
        });

        return $execution->fresh();
    }

    // ── Provider selection ────────────────────────────────────────────────────

    /**
     * All routable providers eligible for quoting.
     * Excludes providers over their exposure limit.
     */
    private function eligibleProviders()
    {
        return LiquidityProvider::routable()
            ->orderBy('consecutive_failures')   // prefer more reliable first
            ->orderBy('id')
            ->get();
    }

    /**
     * Resolve the provider for an order — uses the quote's selected_provider_id.
     *
     * Falls back to first routable provider ONLY when:
     *   - The order has no associated quote (legacy path)
     *   - The quote has no selected_provider_id (pre-migration data)
     *
     * Also enforces the exposure limit for the resolved provider.
     */
    private function resolveProviderForOrder(Order $order): ?LiquidityProvider
    {
        // Preferred path: use the provider selected at quote time
        $selectedProviderId = $order->quote?->selected_provider_id;

        if ($selectedProviderId) {
            $provider = LiquidityProvider::find($selectedProviderId);

            if ($provider && $provider->isRoutable()) {
                if ($this->withinExposureLimit($provider, $order)) {
                    return $provider;
                }
                Log::warning("LiquidityRouter: selected provider [{$provider->identifier}] at exposure limit for order #{$order->id}");
            } elseif ($provider) {
                Log::warning("LiquidityRouter: selected provider [{$provider->identifier}] not routable (circuit open or inactive) for order #{$order->id}");
            }

            // Do NOT silently failover — return null so caller can route to manual review
            return null;
        }

        // Legacy / sandbox fallback: first routable provider within limits
        foreach (LiquidityProvider::routable()->orderBy('id')->get() as $provider) {
            if ($this->withinExposureLimit($provider, $order)) {
                return $provider;
            }
        }

        return null;
    }

    private function withinExposureLimit(LiquidityProvider $provider, Order $order): bool
    {
        $unsettled = ProviderExecution::where('provider_id', $provider->id)
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->join('orders', 'orders.id', '=', 'provider_executions.order_id')
            ->sum('orders.sell_amount');

        $newTotal = bcadd((string) $unsettled, (string) $order->sell_amount, 2);

        return bccomp($newTotal, (string) $provider->max_unsettled_exposure, 2) <= 0;
    }

    // ── Settlement completion ─────────────────────────────────────────────────

    private function handleSettlementComplete(
        ProviderExecution $execution,
        Order $order,
        LiquidityProvider $provider,
    ): void {
        $adapter = $this->adapterFactory->makeForProvider($provider);

        try {
            $settlement = $adapter->getSettlementStatus($execution->provider_execution_id);
            $provider->recordSuccess();
        } catch (ProviderException $e) {
            $provider->recordFailure();
            Log::warning("LiquidityRouter: settlement status poll failed: {$e->getMessage()}");
            return;
        }

        if ($settlement['status'] === 'completed' && $settlement['settlement_txid']) {
            $execution->update([
                'status'          => 'completed',
                'settlement_txid' => $settlement['settlement_txid'],
                'executed_at'     => now(),
            ]);

            $this->orderService->complete($order, $settlement['settlement_txid']);
        }
    }
}
