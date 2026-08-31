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
 * LiquidityRouter — selects a provider, fetches a quote, and drives execution.
 *
 * Rules (08_liquidity_provider.md / 04_system_architecture.md):
 *   - Price must not be the only routing factor.
 *   - Never hard-code provider addresses.
 *   - Circuit breaker is checked before routing to a provider.
 *   - All provider calls are wrapped to update the circuit breaker.
 *   - Execution is idempotent: if a provider_execution_id already exists
 *     for this order, return it without calling the provider again.
 */
class LiquidityRouter
{
    public function __construct(
        private readonly ProviderAdapterFactory $adapterFactory,
        private readonly OrderService $orderService,
    ) {}

    // ── Quote enrichment ──────────────────────────────────────────────────────

    /**
     * Fetch a provider quote and store it alongside the platform Quote.
     * Called by QuoteService when a live provider is available.
     *
     * Returns the updated Quote with provider_id and provider_quote_id filled.
     */
    public function fetchProviderQuote(Quote $quote): Quote
    {
        $provider = $this->selectProvider();

        if (! $provider) {
            // No routable provider — return quote without provider enrichment
            // (Phase 1: platform pricing only is acceptable)
            return $quote;
        }

        $adapter = $this->adapterFactory->makeForProvider($provider);

        try {
            $result = $adapter->getQuote([
                'sell_asset'   => $quote->sellCurrency->code,
                'buy_asset'    => $quote->buyCurrency->code,
                'sell_amount'  => (string) $quote->sell_amount,
                'sell_network' => $quote->sellNetwork?->identifier ?? '',
                'buy_network'  => $quote->buyNetwork?->identifier ?? '',
            ]);

            $provider->recordSuccess();

            // Persist the provider quote snapshot for audit
            ProviderQuote::create([
                'quote_id'            => $quote->id,
                'provider_id'         => $provider->id,
                'provider_quote_id'   => $result['provider_quote_id'],
                'provider_buy_amount' => $result['buy_amount'],
                'provider_fee'        => $result['provider_fee'],
                'network_cost'        => $result['network_cost'],
                'rate'                => $result['rate'],
                'provider_expires_at' => $result['expires_at'],
                'raw_response'        => $result['raw'] ?? null,
            ]);

            // Update the platform Quote with provider reference
            $quote->update([
                'provider_id'       => $provider->id,
                'provider_quote_id' => $result['provider_quote_id'],
                'provider_fee'      => $result['provider_fee'],
                'network_cost'      => $result['network_cost'],
            ]);

            return $quote->fresh();

        } catch (ProviderException $e) {
            $provider->recordFailure();
            Log::warning("LiquidityRouter: provider quote failed [{$provider->identifier}]: {$e->getMessage()}");
            return $quote; // fall through without provider enrichment
        }
    }

    // ── Order execution ───────────────────────────────────────────────────────

    /**
     * Submit an order to the provider for execution.
     *
     * Idempotent: if a ProviderExecution row already exists for this order,
     * return it without calling the provider again.
     *
     * @throws ProviderException on recoverable errors
     * @throws ProviderFatalException on non-retryable errors
     * @throws InvalidArgumentException when no provider is available
     */
    public function executeOrder(Order $order): ProviderExecution
    {
        // ── Idempotency guard ────────────────────────────────────────────────
        $existing = ProviderExecution::where('order_id', $order->id)->first();
        if ($existing) {
            Log::info("LiquidityRouter: idempotent execution — returning existing execution [{$existing->provider_execution_id}]");
            return $existing;
        }

        // ── Select provider ──────────────────────────────────────────────────
        $provider = $this->selectProviderForOrder($order);

        if (! $provider) {
            throw new InvalidArgumentException('No routable provider available for this order.');
        }

        $adapter = $this->adapterFactory->makeForProvider($provider);

        // ── Fetch deposit instructions first (populate order.deposit_address) ─
        try {
            $depositInstructions = $adapter->getDepositInstructions($order);
            $provider->recordSuccess();

            if (! empty($depositInstructions['address'])) {
                $order->update(['deposit_address' => $depositInstructions['address']]);
            }
        } catch (ProviderException $e) {
            $provider->recordFailure();
            throw $e;
        }

        // ── Submit execution ─────────────────────────────────────────────────
        return DB::transaction(function () use ($order, $provider, $adapter): ProviderExecution {
            try {
                $result = $adapter->createExecution($order);
                $provider->recordSuccess();

            } catch (ProviderFatalException $e) {
                $provider->recordFailure();
                throw $e;
            } catch (ProviderException $e) {
                $provider->recordFailure();
                throw $e;
            }

            // Persist the execution record
            $execution = ProviderExecution::create([
                'order_id'              => $order->id,
                'provider_id'           => $provider->id,
                'provider_execution_id' => $result['provider_execution_id'],
                'status'                => $result['status'],
                'raw_response'          => $result['raw'] ?? null,
            ]);

            // Drive the order state machine
            $this->orderService->markProviderExecutionPending(
                $order,
                $result['provider_execution_id'],
                $provider->id,
            );

            return $execution;
        });
    }

    /**
     * Poll a provider execution status and synchronise the Order state machine.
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
            Log::warning("LiquidityRouter: execution status poll failed [{$provider->identifier}]: {$e->getMessage()}");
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
                    'Provider reported execution failed.',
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
     * Select the best available provider.
     * Phase 1: returns the first routable production provider, or null.
     * Phase 2+: implement scoring (price + reliability + exposure).
     */
    private function selectProvider(): ?LiquidityProvider
    {
        return LiquidityProvider::routable()->orderBy('id')->first();
    }

    /**
     * Select a provider for a specific order, respecting exposure limits.
     */
    private function selectProviderForOrder(Order $order): ?LiquidityProvider
    {
        $providers = LiquidityProvider::routable()->orderBy('id')->get();

        foreach ($providers as $provider) {
            // Check exposure limit
            $unsettled = ProviderExecution::where('provider_id', $provider->id)
                ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
                ->join('orders', 'orders.id', '=', 'provider_executions.order_id')
                ->sum('orders.sell_amount');

            $newTotal = bcadd((string) $unsettled, (string) $order->sell_amount, 2);

            if (bccomp($newTotal, (string) $provider->max_unsettled_exposure, 2) <= 0) {
                return $provider;
            }

            Log::info("LiquidityRouter: provider [{$provider->identifier}] at exposure limit — skipping.");
        }

        return null;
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
                'status'         => 'completed',
                'settlement_txid'=> $settlement['settlement_txid'],
                'executed_at'    => now(),
            ]);

            $this->orderService->complete(
                $order,
                $settlement['settlement_txid'],
            );
        }
    }
}
