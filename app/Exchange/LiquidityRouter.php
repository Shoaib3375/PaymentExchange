<?php

namespace App\Exchange;

use App\Exceptions\ProviderException;
use App\Exceptions\ProviderExecutionAmbiguousException;
use App\Exceptions\ProviderFatalException;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ProviderQuote;
use App\Models\Quote;
use App\Services\OrderService;
use App\Services\Providers\ProviderHealthService;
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
    private readonly ProviderCapabilityRegistry $capabilityRegistry;
    private readonly ProviderHealthService      $healthService;

    public function __construct(
        private readonly ProviderAdapterFactory $adapterFactory,
        private readonly OrderService           $orderService,
        private readonly QuoteEngine            $quoteEngine,
        ?ProviderCapabilityRegistry             $capabilityRegistry = null,
        ?ProviderHealthService                  $healthService = null,
    ) {
        $this->capabilityRegistry = $capabilityRegistry ?? app(ProviderCapabilityRegistry::class);
        $this->healthService      = $healthService      ?? app(ProviderHealthService::class);
    }

    // ── Multi-provider quote fetching ─────────────────────────────────────────

    /**
     * Query all eligible providers concurrently via QuoteEngine, pick the best
     * quote, persist the routing decision on the Quote, and return the enriched
     * Quote.
     *
     * "Best" = highest customer_net_output (provider output after all fees).
     * Ties are broken by provider reliability (lower consecutive_failures wins).
     *
     * Returns $quote unchanged (with warning logged) if no provider is available.
     *
     * ── M5 upgrade note ───────────────────────────────────────────────────────
     * This method previously ran providers sequentially. It now delegates to
     * QuoteEngine which runs them concurrently using PHP Fibers with an
     * individual per-provider timeout, so one slow provider can never block
     * the response. The method signature is unchanged for backward compatibility.
     */
    public function fetchBestProviderQuote(Quote $quote, ?string $preferredProvider = null): Quote
    {
        $winner = $this->quoteEngine->getBestQuote($quote, $preferredProvider);

        if ($winner === null) {
            Log::warning('LiquidityRouter: QuoteEngine returned no valid quote — quote returned without enrichment.');
            return $quote;
        }

        $winnerProvider = LiquidityProvider::find($winner['provider_id']);

        if (! $winnerProvider) {
            Log::error("LiquidityRouter: winning provider id={$winner['provider_id']} not found in DB.");
            return $quote;
        }

        // Build the provider_quotes_snapshot keyed by identifier for the Quote
        // (backward-compatible with existing code that reads this JSON column).
        $snapshot = [];
        foreach ($winner['all_quotes'] ?? [] as $nq) {
            $snapshot[$nq['provider_identifier']] = [
                'provider_id'       => $nq['provider_id'],
                'buy_amount'        => (string) $nq['to_amount'],
                'provider_fee'      => (string) $nq['provider_fee'],
                'network_cost'      => (string) $nq['network_fee'],
                'rate'              => (string) $nq['rate'],
                'provider_quote_id' => $nq['provider_quote_id'],
                'name'              => $nq['provider_name'] ?? $nq['provider_identifier'],
                'logo_url'          => $nq['logo_url'] ?? null,
                'customer_output'   => (string) $nq['customer_output'],
                'rate_type'         => $nq['rate_type'] ?? 'floating',
                'eta_minutes'       => $nq['eta_minutes'] ?? null,
                'min_amount'        => $nq['min_amount'] ?? null,
                'max_amount'        => $nq['max_amount'] ?? null,
            ];
        }

        // Recompute effective rate from actual amounts (ground truth)
        $effectiveRate = bccomp((string) $quote->sell_amount, '0', 8) > 0
            ? bcdiv($winner['to_amount'], (string) $quote->sell_amount, 8)
            : $winner['rate'];

        $quote->update([
            'provider_id'                  => $winnerProvider->id,
            'provider_quote_id'            => $winner['provider_quote_id'],
            'provider_fee'                 => $winner['provider_fee'],
            'network_cost'                 => $winner['network_fee'],
            'platform_fee'                 => $winner['platform_fee'],
            'best_provider_raw_output'     => $winner['to_amount'],
            'customer_output'              => $winner['customer_output'],
            'buy_amount'                   => $winner['customer_output'],
            'rate'                         => $effectiveRate,
            'quote_source'                 => 'live',
            'providers_tried'              => array_keys($snapshot),
            'selected_provider_id'         => $winnerProvider->id,
            'selected_provider_identifier' => $winnerProvider->identifier,
            'provider_quotes_snapshot'     => $snapshot,
        ]);

        Log::info(sprintf(
            'LiquidityRouter: winner=[%s] customer_output=%s effective_rate=%s',
            $winnerProvider->identifier,
            $winner['customer_output'],
            $effectiveRate,
        ));

        return $quote->fresh();
    }

    /**
     * Legacy single-provider quote fetch. Still used by SandboxProvider path.
     * Preserved for backward compatibility — calls fetchBestProviderQuote.
     */
    public function fetchProviderQuote(Quote $quote, ?string $preferredProvider = null): Quote
    {
        return $this->fetchBestProviderQuote($quote, $preferredProvider);
    }

    /**
     * Get an estimated quote without persisting a Quote model.
     * Used for real-time receive amount preview as the user types an amount.
     *
     * Delegates to QuoteEngine::getEstimate() for concurrent provider fetching.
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
        $estimate = $this->quoteEngine->getEstimate($request);

        if ($estimate === null) {
            return null;
        }

        return [
            'sell_amount'      => $estimate['from_amount'],
            'estimated_amount' => $estimate['customer_output'],
            'rate'             => $estimate['rate'],
            'provider'         => $estimate['provider'],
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
            // FE-M06 INV-PROV-1 guard: block any retry while the execution outcome is
            // ambiguous ('unknown') or already under human review ('case_open').
            if (in_array($existing->intent_state ?? null, ['unknown', 'case_open'], true)) {
                if (($existing->intent_state ?? null) === 'unknown') {
                    // Only dispatch reconciliation for 'unknown'; a case_open execution
                    // is already under human review and must not be re-dispatched.
                    \App\Jobs\ReconcileProviderExecution::dispatch($existing->id);
                }

                throw new ProviderExecutionAmbiguousException(
                    $existing->provider->identifier ?? 'unknown',
                    $existing->client_reference ?? $existing->id,
                    $existing->intent_state === 'case_open' ? 'intent_state_case_open' : 'intent_state_unknown',
                );
            }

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

    // ── Provider status normalization (M10) ──────────────────────────────────

    /**
     * Translate a raw provider status string into our internal status vocabulary.
     *
     * Uses the public PROVIDER_STATUS_MAP constants on each adapter class.
     * Falls back to 'reconciliation_required' when the status is unknown —
     * never returns 'failed' for an unknown status (M10 safety rule).
     *
     * @param  string  $providerIdentifier  e.g. 'changenow', 'changelly', 'simpleswap'
     * @param  string  $rawStatus           Raw status string from the provider API
     * @return string  Internal status
     */
    public function normalizeProviderStatus(string $providerIdentifier, string $rawStatus): string
    {
        $map = match ($providerIdentifier) {
            'changenow'   => \App\Exchange\Providers\ChangeNowProvider::PROVIDER_STATUS_MAP,
            'changelly'   => \App\Exchange\Providers\ChangellyProvider::PROVIDER_STATUS_MAP,
            'simpleswap'  => \App\Exchange\Providers\SimpleSwapProvider::PROVIDER_STATUS_MAP,
            'fixedfloat'  => \App\Exchange\Providers\FixedFloatProvider::PROVIDER_STATUS_MAP,
            default       => [],
        };

        $normalized = $map[strtolower($rawStatus)] ?? null;

        if ($normalized === null) {
            Log::warning("LiquidityRouter: unknown provider status '{$rawStatus}' from [{$providerIdentifier}] — marking reconciliation_required.");
            return 'reconciliation_required';
        }

        return $normalized;
    }

    // ── Provider selection ────────────────────────────────────────────────────    //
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

        if (! empty($settlement['settlement_txid'])) {
            // Store the txid on the execution record first
            $execution->update([
                'status'          => 'settlement_pending',
                'settlement_txid' => $settlement['settlement_txid'],
                'executed_at'     => now(),
            ]);

            // M11: transition to settlement_pending which dispatches VerifyPayout
            // NEVER call orderService->complete() here directly —
            // only VerifyPayout can complete an order after payout verification.
            if ($order->canTransitionTo('settlement_pending')) {
                $this->orderService->markSettlementPending(
                    $order, 'system', null,
                    ['settlement_txid' => $settlement['settlement_txid']],
                );
            } elseif ($order->status === 'settlement_pending') {
                // Already there — just dispatch VerifyPayout to pick up the txid
                \App\Jobs\VerifyPayout::dispatch($order->id);
            }
        } elseif ($order->canTransitionTo('settlement_pending')) {
            // No txid yet — move to settlement_pending; SyncProviderStatuses
            // will poll for the txid and dispatch VerifyPayout when it arrives.
            $this->orderService->markSettlementPending($order, 'system', null);
        }
    }
}
