<?php

namespace App\Jobs\Blockchain;

use App\Jobs\RecordBlockchainDeposit;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\TatumWebhookSubscription;
use App\Services\Blockchain\BlockchainScannerManager;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ReconcileBlockchainDeposits — periodic recovery sweep for missed webhooks.
 *
 * Runs every 10 minutes. Three scopes:
 *
 *   1. STUCK AWAITING_DEPOSIT — orders older than 10 min with no BlockchainDeposit.
 *      Pulls transaction history and re-dispatches RecordBlockchainDeposit.
 *
 *   2. STUCK DEPOSIT_DETECTED — orders stuck for more than 15 min.
 *      Re-polls to refresh confirmation count.
 *
 *   3. REORG GUARD — deposits confirmed in the last 2 hours where confirmations
 *      may have dropped (chain reorganisation). If confirmed → not confirmed:
 *        a. Update BlockchainDeposit status back to 'confirming'
 *        b. If order is in deposit_confirmed, transition back to deposit_detected
 *        c. Re-dispatch RecordBlockchainDeposit to reprocess
 */
class ReconcileBlockchainDeposits implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 180;

    private const BATCH_SIZE             = 30;
    private const STUCK_AWAITING_MINUTES = 10;
    private const STUCK_DETECTED_MINUTES = 15;
    private const MIN_REPOLL_MINUTES     = 8;

    public function handle(BlockchainScannerManager $manager, OrderService $orderService): void
    {
        $recovered = 0;
        $reorgs    = 0;

        $recovered += $this->reconcileStuckAwaiting($manager);
        $recovered += $this->reconcileStuckDetected($manager);
        $reorgs    += $this->handleReorgs($manager, $orderService);

        Log::info("[ReconcileBlockchainDeposits] done. recovered={$recovered} reorgs_handled={$reorgs}");
    }

    // ── Scope 1: stuck awaiting_deposit ──────────────────────────────────────

    private function reconcileStuckAwaiting(BlockchainScannerManager $manager): int
    {
        $cutoff = now()->subMinutes(self::STUCK_AWAITING_MINUTES);

        $orders = Order::where('status', 'awaiting_deposit')
            ->whereNotNull('deposit_address')
            ->where('created_at', '<', $cutoff)
            ->whereDoesntHave('blockchainDeposits')
            ->with(['sellNetwork', 'sellCurrency'])
            ->limit(self::BATCH_SIZE)
            ->get();

        if ($orders->isEmpty()) {
            return 0;
        }

        Log::info("[ReconcileBlockchainDeposits] {$orders->count()} stuck awaiting_deposit order(s).");

        $count = 0;
        foreach ($orders as $order) {
            try {
                $sub = TatumWebhookSubscription::where('order_id', $order->id)->first();
                if ($sub?->last_polled_at?->diffInMinutes(now()) < self::MIN_REPOLL_MINUTES) {
                    continue;
                }

                $txns = $manager->pollTransactionHistory($order, 20);
                foreach ($txns as $tx) {
                    if (strtolower($tx->toAddress) !== strtolower($order->deposit_address)) {
                        continue;
                    }
                    Log::info("[ReconcileBlockchainDeposits] recovered tx {$tx->txHash} for order #{$order->id}");
                    RecordBlockchainDeposit::dispatch(
                        $order->id,
                        $tx->txHash,
                        $tx->amount,
                        $tx->confirmations,
                        $tx->network,
                        $tx->assetSymbol,
                        $tx->rawData,
                    );
                    $count++;
                }
                usleep(500_000);
            } catch (\Throwable $e) {
                Log::error("[ReconcileBlockchainDeposits] stuck awaiting order #{$order->id}: {$e->getMessage()}");
            }
        }

        return $count;
    }

    // ── Scope 2: stuck deposit_detected ──────────────────────────────────────

    private function reconcileStuckDetected(BlockchainScannerManager $manager): int
    {
        $cutoff = now()->subMinutes(self::STUCK_DETECTED_MINUTES);

        $orders = Order::where('status', 'deposit_detected')
            ->whereNotNull('deposit_address')
            ->whereNotNull('deposit_txid')
            ->where('deposit_detected_at', '<', $cutoff)
            ->with(['sellNetwork', 'sellCurrency'])
            ->limit(self::BATCH_SIZE)
            ->get();

        if ($orders->isEmpty()) {
            return 0;
        }

        Log::info("[ReconcileBlockchainDeposits] {$orders->count()} stuck deposit_detected order(s).");

        $count = 0;
        foreach ($orders as $order) {
            try {
                $sub = TatumWebhookSubscription::where('order_id', $order->id)->first();
                if ($sub?->last_polled_at?->diffInMinutes(now()) < self::MIN_REPOLL_MINUTES) {
                    continue;
                }

                $txns = $manager->pollTransactionHistory($order, 10);
                foreach ($txns as $tx) {
                    if (strtolower($tx->txHash) !== strtolower($order->deposit_txid)) {
                        continue;
                    }
                    Log::info("[ReconcileBlockchainDeposits] refreshing confs for order #{$order->id} tx={$tx->txHash} confs={$tx->confirmations}");
                    RecordBlockchainDeposit::dispatch(
                        $order->id,
                        $tx->txHash,
                        $tx->amount,
                        $tx->confirmations,
                        $tx->network,
                        $tx->assetSymbol,
                        $tx->rawData,
                    );
                    $count++;
                }
                usleep(500_000);
            } catch (\Throwable $e) {
                Log::error("[ReconcileBlockchainDeposits] stuck detected order #{$order->id}: {$e->getMessage()}");
            }
        }

        return $count;
    }

    // ── Scope 3: reorg handling ───────────────────────────────────────────────

    /**
     * Detects chain reorganisations for recently-confirmed deposits.
     *
     * If a deposit that was "confirmed" now shows fewer confirmations than
     * required, we actively reverse the order state:
     *   1. Update BlockchainDeposit.status → 'confirming'
     *   2. If order is in deposit_confirmed → back to deposit_detected
     *   3. Re-dispatch RecordBlockchainDeposit to reprocess when confs return
     */
    private function handleReorgs(BlockchainScannerManager $manager, OrderService $orderService): int
    {
        $recent = BlockchainDeposit::where('status', 'confirmed')
            ->where('confirmed_at', '>', now()->subHours(2))
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', Order::TERMINAL_STATUSES))
            ->with(['order.sellNetwork', 'order.sellCurrency'])
            ->limit(20)
            ->get();

        if ($recent->isEmpty()) {
            return 0;
        }

        $reorgs = 0;

        foreach ($recent as $deposit) {
            try {
                $order = $deposit->order;
                if (! $order || empty($order->deposit_address)) {
                    continue;
                }

                $txns = $manager->pollTransactionHistory($order, 5);
                $matchedTx = null;

                foreach ($txns as $tx) {
                    if (strtolower($tx->txHash) === strtolower($deposit->tx_hash)) {
                        $matchedTx = $tx;
                        break;
                    }
                }

                // If we can't find the tx at all, it may have been orphaned — log critical
                if ($matchedTx === null) {
                    Log::critical(
                        "[ReconcileBlockchainDeposits] REORG: tx={$deposit->tx_hash} not found " .
                        "for order #{$order->id} — possible deep reorg or orphaned tx.",
                        ['order_id' => $order->id, 'tx_hash' => $deposit->tx_hash]
                    );
                    $reorgs++;
                    continue;
                }

                if ($matchedTx->confirmations >= $deposit->required_confirmations) {
                    // Still confirmed — no reorg
                    continue;
                }

                // ── Reorg detected — reverse the deposit and order state ──────
                Log::critical(
                    "[ReconcileBlockchainDeposits] REORG DETECTED: order #{$order->id} " .
                    "tx={$deposit->tx_hash} confirmations dropped to {$matchedTx->confirmations} " .
                    "(required={$deposit->required_confirmations}). Reversing state.",
                    ['order_id' => $order->id, 'tx_hash' => $deposit->tx_hash]
                );

                // 1. Downgrade BlockchainDeposit to 'confirming'
                $deposit->update([
                    'status'        => 'confirming',
                    'confirmations' => $matchedTx->confirmations,
                    'confirmed_at'  => null,
                ]);

                // 2. Reverse order state if needed
                if ($order->status === 'deposit_confirmed' && $order->canTransitionTo('deposit_detected')) {
                    $orderService->markDepositDetected(
                        $order,
                        $deposit->tx_hash,
                        'system',
                        null,
                        ['reason' => 'chain_reorg', 'confirmations' => $matchedTx->confirmations]
                    );
                    Log::warning("[ReconcileBlockchainDeposits] order #{$order->id} rolled back deposit_confirmed → deposit_detected due to reorg.");
                }

                // 3. Re-dispatch RecordBlockchainDeposit — will re-confirm when confs return
                RecordBlockchainDeposit::dispatch(
                    $order->id,
                    $matchedTx->txHash,
                    $matchedTx->amount,
                    $matchedTx->confirmations,
                    $matchedTx->network,
                    $matchedTx->assetSymbol,
                    $matchedTx->rawData,
                );

                $reorgs++;
                usleep(500_000);
            } catch (\Throwable $e) {
                Log::error("[ReconcileBlockchainDeposits] reorg check error: {$e->getMessage()}");
            }
        }

        return $reorgs;
    }
}
