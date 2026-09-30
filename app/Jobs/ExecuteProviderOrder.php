<?php

namespace App\Jobs;

use App\Exchange\ProviderAdapterFactory;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Step 2 of the provider flow (runs after deposit_confirmed).
 *
 * Notifies the provider that the deposit has been received and the
 * conversion should be executed. For providers like ChangeNOW the
 * execution happens automatically once they detect the deposit —
 * we just poll status and sync our order state.
 *
 * Flow:
 *   1. Find the ProviderExecution row created by ProvisionDepositAddress
 *   2. Poll getExecutionStatus() — if executed/completed, update Order
 *   3. Dispatch a follow-up SyncExecutionStatus job every 30s until terminal
 */
class ExecuteProviderOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 5;
    public int $backoff = 30;

    public function __construct(
        private readonly int $orderId,
    ) {}

    public function handle(ProviderAdapterFactory $factory, OrderService $orderService): void
    {
        $order = Order::find($this->orderId);

        if (! $order) {
            return;
        }

        // Already terminal — nothing to do
        if ($order->isTerminal()) {
            return;
        }

        $execution = ProviderExecution::where('order_id', $order->id)->first();

        if (! $execution) {
            Log::warning("ExecuteProviderOrder: no ProviderExecution for order #{$order->id}");
            return;
        }

        $provider = LiquidityProvider::find($execution->provider_id);
        if (! $provider || ! $provider->isRoutable()) {
            return;
        }

        try {
            $adapter = $factory->makeForProvider($provider);
            $status  = $adapter->getExecutionStatus($execution->provider_execution_id);
            $provider->recordSuccess();

            $cnStatus = $status['status'];

            // Update ProviderExecution status
            if ($execution->status !== $cnStatus) {
                $execution->update(['status' => $cnStatus]);
            }

            // Drive the Order state machine based on provider status
            match ($cnStatus) {
                'pending', 'settlement_pending' => $this->handlePending($order, $cnStatus, $orderService, $status),
                'executed', 'completed'         => $this->handleExecuted($order, $execution, $adapter, $orderService, $status),
                'failed', 'cancelled'           => $this->handleFailed($order, $orderService, $cnStatus),
                default                         => null,
            };

        } catch (\Throwable $e) {
            $provider->recordFailure();
            Log::error("ExecuteProviderOrder: error for order #{$order->id} — {$e->getMessage()}");
            throw $e;
        }
    }

    private function handlePending(Order $order, string $cnStatus, OrderService $orderService, array $status): void
    {
        // Move to provider_execution_pending if not already past it
        if ($order->canTransitionTo('provider_execution_pending')) {
            $orderService->transition($order, 'provider_execution_pending', 'system', null,
                'Provider received deposit — executing conversion.', $status);
        }

        if ($cnStatus === 'settlement_pending' && $order->canTransitionTo('settlement_pending')) {
            $orderService->markSettlementPending($order);
        }

        // Re-queue to poll again in 30s
        static::dispatch($this->orderId)->delay(now()->addSeconds(30));
    }

    private function handleExecuted(
        Order $order, ProviderExecution $execution,
        $adapter, OrderService $orderService, array $status
    ): void {
        if ($order->canTransitionTo('provider_executed')) {
            $orderService->markProviderExecuted($order, 'system', null, $status);
        }

        // Try to get settlement status / txid
        try {
            $settlement = $adapter->getSettlementStatus($execution->provider_execution_id);

            if (! empty($settlement['settlement_txid'])) {
                // Store the txid on the execution record
                $execution->update([
                    'status'          => 'settlement_pending',
                    'settlement_txid' => $settlement['settlement_txid'],
                    'executed_at'     => now(),
                ]);

                // M11: transition to settlement_pending which auto-dispatches VerifyPayout
                // DO NOT call orderService->complete() here — payout must be verified first.
                if ($order->canTransitionTo('settlement_pending')) {
                    $orderService->markSettlementPending(
                        $order, 'system', null,
                        ['settlement_txid' => $settlement['settlement_txid']],
                    );
                }
                return;
            }
        } catch (\Throwable) {}

        // Settlement txid not yet available — move to settlement_pending and poll
        if ($order->canTransitionTo('settlement_pending')) {
            $orderService->markSettlementPending($order);
        }
        static::dispatch($this->orderId)->delay(now()->addSeconds(30));
    }

    private function handleFailed(Order $order, OrderService $orderService, string $cnStatus): void
    {
        if ($order->canTransitionTo('failed')) {
            $orderService->fail($order, "Provider reported status: {$cnStatus}", 'system', null);
        }
    }
}
