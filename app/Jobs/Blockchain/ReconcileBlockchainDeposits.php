<?php

namespace App\Jobs\Blockchain;

use App\Jobs\RecordBlockchainDeposit;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\TatumWebhookSubscription;
use App\Services\Blockchain\BlockchainScannerManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ReconcileBlockchainDeposits — periodic recovery sweep for missed webhooks.
 *
 * Runs every 10 minutes. Catches cases that ScanPendingBlockchainDeposits misses:
 *
 *   1. STUCK AWAITING_DEPOSIT — orders that have been awaiting_deposit for more
 *      than 10 minutes with an active Tatum subscription but no BlockchainDeposit
 *      record. Pulls full transaction history and re-dispatches RecordBlockchainDeposit.
 *
 *   2. STUCK DEPOSIT_DETECTED — orders stuck in deposit_detected for more than
 *      15 minutes (confirmations may have arrived but the webhook was missed).
 *      Re-polls to refresh the confirmation count.
 *
 *   3. BLOCKCHAIN REORG GUARD — confirms that deposits marked "confirmed" in
 *      BlockchainDeposit still have the required confirmation count. If a reorg
 *      reduced confirmations below threshold, logs a warning for manual review
 *      (we don't auto-reverse — too risky — but we alert).
 *
 * Design rules:
 *   - Idempotent: dispatching RecordBlockchainDeposit for the same tx_hash is safe
 *     (it upserts the BlockchainDeposit row and checks canTransitionTo()).
 *   - Only poll addresses not polled in the last 8 minutes to avoid duplicate
 *     API calls with ScanPendingBlockchainDeposits.
 *   - Batch size limits prevent timeout on large backlogs.
 */
class ReconcileBlockchainDeposits implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 180;

    private const BATCH_SIZE                 = 30;
    private const STUCK_AWAITING_MINUTES     = 10;
    private const STUCK_DETECTED_MINUTES     = 15;
    private const MIN_REPOLL_MINUTES         = 8;

    public function handle(BlockchainScannerManager $manager): void
    {
        $recovered = 0;
        $warnings  = 0;

        $recovered += $this->reconcileStuckAwaiting($manager);
        $recovered += $this->reconcileStuckDetected($manager);
        $warnings  += $this->checkReorgs($manager);

        Log::info("[ReconcileBlockchainDeposits] done. recovered={$recovered} reorg_warnings={$warnings}");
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

        Log::info("[ReconcileBlockchainDeposits] {$orders->count()} stuck awaiting_deposit order(s) to reconcile.");

        $count = 0;
        foreach ($orders as $order) {
            try {
                // Skip if we polled this address very recently
                $sub = TatumWebhookSubscription::where('order_id', $order->id)->first();
                if ($sub && $sub->last_polled_at && $sub->last_polled_at->diffInMinutes(now()) < self::MIN_REPOLL_MINUTES) {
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
                        $tx->networkIdentifier,
                        $tx->currencyCode,
                        $tx->rawData,
                    );
                    $count++;
                }

                usleep(500_000); // 500ms — gentler than ScanPendingBlockchainDeposits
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

        Log::info("[ReconcileBlockchainDeposits] {$orders->count()} stuck deposit_detected order(s) to re-poll.");

        $count = 0;
        foreach ($orders as $order) {
            try {
                $sub = TatumWebhookSubscription::where('order_id', $order->id)->first();
                if ($sub && $sub->last_polled_at && $sub->last_polled_at->diffInMinutes(now()) < self::MIN_REPOLL_MINUTES) {
                    continue;
                }

                $txns = $manager->pollTransactionHistory($order, 10);
                foreach ($txns as $tx) {
                    if (strtolower($tx->txHash) !== strtolower($order->deposit_txid)) {
                        continue;
                    }
                    Log::info("[ReconcileBlockchainDeposits] refreshing confirmations for order #{$order->id} tx={$tx->txHash} confs={$tx->confirmations}");
                    RecordBlockchainDeposit::dispatch(
                        $order->id,
                        $tx->txHash,
                        $tx->amount,
                        $tx->confirmations,
                        $tx->networkIdentifier,
                        $tx->currencyCode,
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

    // ── Scope 3: reorg guard ──────────────────────────────────────────────────

    private function checkReorgs(BlockchainScannerManager $manager): int
    {
        // Find blockchain_deposits marked "confirmed" in the last 2 hours
        // where the associated order is still being processed (not terminal).
        // We re-poll to see if confirmations dropped (chain reorg).
        $recent = BlockchainDeposit::where('status', 'confirmed')
            ->where('confirmed_at', '>', now()->subHours(2))
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', Order::TERMINAL_STATUSES))
            ->with(['order.sellNetwork', 'order.sellCurrency'])
            ->limit(20)
            ->get();

        if ($recent->isEmpty()) {
            return 0;
        }

        $warnings = 0;

        foreach ($recent as $deposit) {
            try {
                $order = $deposit->order;
                if (! $order || empty($order->deposit_address)) {
                    continue;
                }

                $txns = $manager->pollTransactionHistory($order, 5);

                foreach ($txns as $tx) {
                    if (strtolower($tx->txHash) !== strtolower($deposit->tx_hash)) {
                        continue;
                    }

                    if ($tx->confirmations < $deposit->required_confirmations) {
                        Log::critical(
                            "[ReconcileBlockchainDeposits] REORG DETECTED — order #{$order->id} " .
                            "tx={$deposit->tx_hash} confirmations dropped to {$tx->confirmations} " .
                            "(required={$deposit->required_confirmations}). Manual review required.",
                            ['order_id' => $order->id, 'tx_hash' => $deposit->tx_hash]
                        );
                        $warnings++;
                    }
                }

                usleep(500_000);
            } catch (\Throwable $e) {
                Log::error("[ReconcileBlockchainDeposits] reorg check error: {$e->getMessage()}");
            }
        }

        return $warnings;
    }
}
