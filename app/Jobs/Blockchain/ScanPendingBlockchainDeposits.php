<?php

namespace App\Jobs\Blockchain;

use App\Jobs\RecordBlockchainDeposit;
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
 * ScanPendingBlockchainDeposits — scheduled every 2 minutes.
 *
 * Two responsibilities per run:
 *
 *   1. SUBSCRIBE — Find awaiting_deposit orders that have a deposit_address but
 *      no active Tatum subscription yet. Subscribe them and do an immediate
 *      transaction-history poll as a bootstrap check.
 *
 *   2. BOOTSTRAP POLL — For orders that are subscribed but received no webhook
 *      yet and haven't been polled in the last 5 minutes, do a history poll.
 *      This closes the gap between subscription creation and the first webhook.
 *
 * This job does NOT replace the webhook flow — it is the safety net.
 * Once a subscription is active, Tatum pushes deposit.detected events in
 * real-time. This job handles the edge cases:
 *   - deposit arrived before subscription was created
 *   - subscription creation failed (will retry here)
 *   - Tatum delivery failure (ReconcileBlockchainDeposits handles deeper recovery)
 *
 * Design rules:
 *   - One job failure must not block other orders (try/catch per order).
 *   - Rate-limit awareness: batch subscriptions, small sleep between API calls.
 *   - Never mark an order failed here — only dispatch RecordBlockchainDeposit.
 */
class ScanPendingBlockchainDeposits implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 120;

    /** How many orders to process per run (prevents timeout on large backlogs). */
    private const BATCH_SIZE = 50;

    /** Bootstrap poll if subscription is active and not polled within this many minutes. */
    private const BOOTSTRAP_POLL_MINUTES = 5;

    public function handle(BlockchainScannerManager $manager): void
    {
        $orders = Order::where('status', 'awaiting_deposit')
            ->whereNotNull('deposit_address')
            ->with(['sellNetwork', 'sellCurrency'])
            ->orderBy('created_at')
            ->limit(self::BATCH_SIZE)
            ->get();

        if ($orders->isEmpty()) {
            Log::debug('[ScanPendingBlockchainDeposits] no awaiting_deposit orders with deposit_address.');
            return;
        }

        Log::info("[ScanPendingBlockchainDeposits] processing {$orders->count()} order(s).");

        $subscribed = 0;
        $polled     = 0;
        $errors     = 0;

        foreach ($orders as $order) {
            try {
                $result = $this->processOrder($order, $manager);
                if ($result === 'subscribed') $subscribed++;
                if ($result === 'polled')     $polled++;
            } catch (\Throwable $e) {
                $errors++;
                Log::error("[ScanPendingBlockchainDeposits] order #{$order->id} error: {$e->getMessage()}");
            }

            // Small sleep to respect Tatum free-tier rate limit (3 RPS)
            usleep(400_000); // 400ms → ~2.5 calls/sec
        }

        Log::info("[ScanPendingBlockchainDeposits] done. subscribed={$subscribed} polled={$polled} errors={$errors}");
    }

    private function processOrder(Order $order, BlockchainScannerManager $manager): string
    {
        $existing = TatumWebhookSubscription::where('order_id', $order->id)
            ->whereIn('status', [
                TatumWebhookSubscription::STATUS_ACTIVE,
                TatumWebhookSubscription::STATUS_PENDING,
            ])
            ->first();

        // ── Case 1: No subscription at all — create one + bootstrap poll ──────
        if (! $existing) {
            $sub = $manager->subscribeOrderAddress($order);

            // Always do a bootstrap poll regardless of subscription success
            // (deposit may already be on-chain)
            $this->dispatchFoundTransactions($order, $manager);
            return 'subscribed';
        }

        // ── Case 2: Subscription failed previously — retry ───────────────────
        if ($existing->status === TatumWebhookSubscription::STATUS_FAILED) {
            // Only retry if failure count < 10 (avoid hammering Tatum)
            if ($existing->failure_count < 10) {
                $manager->subscribeOrderAddress($order);
            }
            $this->dispatchFoundTransactions($order, $manager);
            return 'subscribed';
        }

        // ── Case 3: Active subscription — bootstrap poll if stale ────────────
        if ($existing->status === TatumWebhookSubscription::STATUS_ACTIVE) {
            $stale = $existing->last_polled_at === null
                || $existing->last_polled_at->diffInMinutes(now()) >= self::BOOTSTRAP_POLL_MINUTES;

            if ($stale) {
                $this->dispatchFoundTransactions($order, $manager);
                return 'polled';
            }
        }

        return 'skipped';
    }

    /**
     * Poll transaction history and dispatch RecordBlockchainDeposit for each
     * incoming transaction found.
     */
    private function dispatchFoundTransactions(Order $order, BlockchainScannerManager $manager): void
    {
        $txns = $manager->pollTransactionHistory($order);

        foreach ($txns as $tx) {
            // Only dispatch for transactions targeting this order's deposit address
            if (strtolower($tx->toAddress) !== strtolower($order->deposit_address)) {
                continue;
            }

            Log::info("[ScanPendingBlockchainDeposits] found tx for order #{$order->id}: {$tx->txHash} amount={$tx->amount}");

            RecordBlockchainDeposit::dispatch(
                $order->id,
                $tx->txHash,
                $tx->amount,
                $tx->confirmations,
                $tx->networkIdentifier,
                $tx->currencyCode,
                $tx->rawData,
            );
        }
    }
}
