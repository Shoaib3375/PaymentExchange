<?php

namespace App\Jobs;

use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SyncProviderStatuses — M10 periodic provider status synchronization job.
 *
 * Polls all active (non-terminal, monitorable) orders against their respective
 * provider APIs and synchronizes the internal Order state machine.
 *
 * Design rules (M10 spec):
 *   - Run on a schedule (default every 60 seconds, see config/exchange.php).
 *   - Only poll orders in MONITORABLE_STATUSES (defined on Order model).
 *   - Provider API unavailable → reconciliation_required (NOT failed).
 *     The provider may still be processing — customer funds are not lost.
 *   - Provider returns unknown status → reconciliation_required.
 *   - Provider returns 'hold' → provider_hold (Changelly AML).
 *   - Provider returns 'finished' but we haven't verified payout → PAYOUT_PENDING
 *     (i.e. settlement_pending). M11 verifies the payout on-chain.
 *   - All transitions go through OrderService (row-level lock, OrderEvent audit).
 *   - Idempotent: skips orders already in the correct state.
 *   - One provider failure does not stop other orders from being polled.
 *
 * Registration:
 *   Add to app/Console/Kernel.php (or routes/console.php for Laravel 13):
 *     Schedule::job(SyncProviderStatuses::class)->everyMinute();
 */
class SyncProviderStatuses implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;   // Don't retry — will run again on next schedule tick
    public int $timeout = 120;

    public function handle(
        ProviderAdapterFactory $factory,
        LiquidityRouter $router,
        OrderService $orderService,
    ): void {
        $orders = Order::monitorable()
            ->with(['quote'])
            ->get();

        if ($orders->isEmpty()) {
            Log::debug('SyncProviderStatuses: no monitorable orders found.');
            return;
        }

        Log::info("SyncProviderStatuses: polling {$orders->count()} order(s).");

        $synced  = 0;
        $errors  = 0;
        $skipped = 0;

        foreach ($orders as $order) {
            try {
                $result = $this->syncOrder($order, $factory, $router, $orderService);

                if ($result === 'synced')  $synced++;
                if ($result === 'skipped') $skipped++;
            } catch (\Throwable $e) {
                $errors++;
                Log::error("SyncProviderStatuses: unexpected error for order #{$order->id} — {$e->getMessage()}");
            }
        }

        Log::info("SyncProviderStatuses: done. synced={$synced} skipped={$skipped} errors={$errors}");
    }

    // ── Per-order sync ────────────────────────────────────────────────────────

    /**
     * @return 'synced'|'skipped'
     */
    private function syncOrder(
        Order $order,
        ProviderAdapterFactory $factory,
        LiquidityRouter $router,
        OrderService $orderService,
    ): string {
        // Resolve the ProviderExecution record
        $execution = ProviderExecution::where('order_id', $order->id)->first();

        if (! $execution) {
            Log::debug("SyncProviderStatuses: order #{$order->id} has no ProviderExecution — skipping.");
            return 'skipped';
        }

        // Resolve the provider — use isMonitorable() NOT isRoutable()
        // M15: circuit-open providers must still have their existing
        // transactions monitored. isMonitorable() ignores circuit state.
        $provider = LiquidityProvider::find($execution->provider_id);

        if (! $provider || ! $provider->isMonitorable()) {
            Log::debug("SyncProviderStatuses: order #{$order->id} provider not monitorable — skipping.");
            return 'skipped';
        }

        // ── Query provider API ────────────────────────────────────────────────
        $rawStatus    = null;
        $rawResponse  = [];

        try {
            $adapter    = $factory->makeForProvider($provider);
            $statusData = $adapter->getExecutionStatus($execution->provider_execution_id);
            $rawStatus  = $statusData['raw']['status'] ?? $statusData['raw']['changellyStatus'] ?? null;
            $rawResponse = $statusData['raw'] ?? [];
            $provider->recordSuccess();

        } catch (ProviderFatalException $e) {
            // Unsupported pair, invalid transaction ID, etc. — not a transient issue
            $provider->recordFailure();
            Log::error("SyncProviderStatuses: [{$provider->identifier}] fatal for order #{$order->id} — {$e->getMessage()}");

            // Fatal provider error on an executing order → reconciliation
            $this->flagReconciliation(
                $order,
                "Provider [{$provider->identifier}] fatal error: {$e->getMessage()}",
                $orderService,
                ['provider_error' => $e->getMessage()],
            );
            return 'synced';

        } catch (ProviderException $e) {
            // Transient error (timeout, 5xx, 429)
            $provider->recordFailure();
            Log::warning("SyncProviderStatuses: [{$provider->identifier}] transient error for order #{$order->id} — {$e->getMessage()}");

            // M10 rule: provider API unavailable ≠ failed
            // Only flag reconciliation if provider has been failing for a while
            if ($provider->consecutive_failures >= (int) config('providers.circuit_breaker.failure_threshold', 5)) {
                $this->flagReconciliation(
                    $order,
                    "Provider [{$provider->identifier}] API unavailable ({$provider->consecutive_failures} consecutive failures).",
                    $orderService,
                    ['consecutive_failures' => $provider->consecutive_failures, 'last_error' => $e->getMessage()],
                );
            }
            return 'skipped';
        }

        // ── Normalize raw status to internal status ───────────────────────────
        // When rawStatus is null (adapter didn't expose raw_status key),
        // fall back to the already-normalized status from the adapter.
        $internalStatus = null;

        if ($rawStatus !== null) {
            $internalStatus = $router->normalizeProviderStatus(
                $provider->identifier,
                (string) $rawStatus,
            );
        } else {
            // Adapter already normalized — use its output directly
            $statusData     = $adapter->getExecutionStatus($execution->provider_execution_id);
            $internalStatus = $statusData['status'] ?? 'reconciliation_required';
        }

        // ── Apply the normalized status to the Order ──────────────────────────
        $this->applyStatus(
            $order,
            $execution,
            $provider,
            $adapter,
            $internalStatus,
            $rawResponse,
            $orderService,
        );

        return 'synced';
    }

    // ── Status application ────────────────────────────────────────────────────

    /**
     * Apply a normalized internal status to the Order state machine.
     * Handles all M10 cases including provider_hold and reconciliation_required.
     */
    private function applyStatus(
        Order $order,
        ProviderExecution $execution,
        LiquidityProvider $provider,
        $adapter,
        string $internalStatus,
        array $rawResponse,
        OrderService $orderService,
    ): void {
        // Update ProviderExecution status if changed
        $execStatus = $this->mapInternalToExecutionStatus($internalStatus);
        if ($execution->status !== $execStatus) {
            $execution->update(['status' => $execStatus, 'raw_response' => $rawResponse]);
        }

        switch ($internalStatus) {
            case 'pending':
                // Still waiting — ensure we're in provider_execution_pending
                if ($order->canTransitionTo('provider_execution_pending')) {
                    $orderService->transition(
                        $order, 'provider_execution_pending', 'system', null,
                        'Provider still processing — execution pending.',
                        $rawResponse,
                    );
                }
                break;

            case 'settlement_pending':
                if ($order->canTransitionTo('provider_executed')) {
                    $orderService->markProviderExecuted($order, 'system', null, $rawResponse);
                    $order = $order->fresh();
                }
                if ($order->canTransitionTo('settlement_pending')) {
                    $orderService->markSettlementPending($order, 'system', null, $rawResponse);
                }
                break;

            case 'completed':
                // M10 rule: don't mark COMPLETED solely from provider report.
                // Instead mark settlement_pending so M11 can verify payout on-chain.
                if ($order->canTransitionTo('provider_executed')) {
                    $orderService->markProviderExecuted($order, 'system', null, $rawResponse);
                    $order = $order->fresh();
                }
                if ($order->canTransitionTo('settlement_pending')) {
                    $orderService->markSettlementPending($order, 'system', null, array_merge(
                        $rawResponse,
                        ['note' => 'Provider reports completed — awaiting payout verification (M11).'],
                    ));
                }
                // Try to get the settlement txid for M11
                $this->tryRecordSettlementTxid($execution, $adapter, $provider);
                break;

            case 'provider_hold':
                if ($order->canTransitionTo('provider_hold')) {
                    $orderService->markProviderHold(
                        $order,
                        $rawResponse['status'] ?? 'hold',
                        'system', null,
                        $rawResponse,
                    );
                }
                break;

            case 'failed':
                if ($order->canTransitionTo('failed')) {
                    $orderService->fail(
                        $order,
                        "Provider [{$provider->identifier}] reported execution failed.",
                        'system', null,
                        $rawResponse,
                    );
                }
                break;

            case 'cancelled':
                if ($order->canTransitionTo('cancelled')) {
                    $orderService->cancel($order, 'system', 0, 'Provider reported transaction cancelled.');
                }
                break;

            case 'reconciliation_required':
                $this->flagReconciliation(
                    $order,
                    "Provider [{$provider->identifier}] returned unknown status.",
                    $orderService,
                    $rawResponse,
                );
                break;
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Flag an order for reconciliation only if it's not already there.
     * Never transitions a terminal or already-held order.
     */
    private function flagReconciliation(
        Order $order,
        string $reason,
        OrderService $orderService,
        array $metadata = [],
    ): void {
        if ($order->isTerminal() || $order->isReconciliationRequired()) {
            return;
        }

        if ($order->canTransitionTo('reconciliation_required')) {
            try {
                $orderService->markReconciliationRequired($order, $reason, 'system', null, $metadata);
            } catch (\Throwable $e) {
                Log::warning("SyncProviderStatuses: could not flag reconciliation for order #{$order->id} — {$e->getMessage()}");
            }
        }
    }

    /**
     * Try to record the settlement txid on the ProviderExecution for M11.
     * Non-fatal — if the provider doesn't have it yet, we'll get it next cycle.
     * If a txid is newly recorded, dispatch VerifyPayout.
     */
    private function tryRecordSettlementTxid(
        ProviderExecution $execution,
        $adapter,
        LiquidityProvider $provider,
    ): void {
        if (! empty($execution->settlement_txid)) {
            return; // Already have it
        }

        try {
            $settlement = $adapter->getSettlementStatus($execution->provider_execution_id);

            if (! empty($settlement['settlement_txid'])) {
                $execution->update([
                    'settlement_txid' => $settlement['settlement_txid'],
                    'executed_at'     => $execution->executed_at ?? now(),
                ]);
                Log::info("SyncProviderStatuses: recorded settlement txid for execution #{$execution->id}.");

                // M11: dispatch payout verification now that we have a txid
                \App\Jobs\VerifyPayout::dispatch($execution->order_id);
                Log::info("SyncProviderStatuses: dispatched VerifyPayout for order #{$execution->order_id}");
            }
        } catch (\Throwable $e) {
            Log::debug("SyncProviderStatuses: could not get settlement txid — {$e->getMessage()}");
        }
    }

    /**
     * Map an internal status string to the ProviderExecution status enum.
     */
    private function mapInternalToExecutionStatus(string $internalStatus): string
    {
        return match ($internalStatus) {
            'pending'                  => 'pending',
            'settlement_pending'       => 'settlement_pending',
            'completed'                => 'settlement_pending', // M10: not confirmed yet
            'provider_hold'            => 'pending',
            'failed'                   => 'failed',
            'cancelled'                => 'cancelled',
            'reconciliation_required'  => 'pending',
            default                    => 'pending',
        };
    }
}
