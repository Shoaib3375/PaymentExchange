<?php

namespace App\Jobs;

use App\Exchange\ProviderAdapterFactory;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Services\OrderService;
use App\Services\PayoutVerificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * VerifyPayout — M11 payout on-chain verification job.
 *
 * Triggered when an order enters settlement_pending and a settlement_txid
 * is available on the ProviderExecution record.
 *
 * Flow:
 *   1. Fetch payout details from provider via getSettlementStatus().
 *   2. Call PayoutVerificationService::verify().
 *   3. If verified → markPayoutVerified() → complete() the order.
 *   4. If pending confirmations → re-queue after 30s (keep polling).
 *   5. If failed (mismatch) → reconciliation_required + ReconciliationCase.
 *   6. If missing txid after timeout → reconciliation_required.
 *
 * Design rules (M11 spec):
 *   - NEVER call OrderService::complete() directly — only after payout_verified.
 *   - Provider API unavailable ≠ payout failed — keep polling.
 *   - Idempotent: if order is already in payout_pending/verified/completed,
 *     the job is a no-op for the state machine.
 *   - Max attempts: 20 (covers ~10 minutes of 30s polling for BTC).
 *   - After max attempts, if still unverified → reconciliation_required.
 */
class VerifyPayout implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 20;
    public int $backoff = 30;   // seconds between retries

    public function __construct(
        private readonly int $orderId,
    ) {}

    public function handle(
        ProviderAdapterFactory $adapterFactory,
        PayoutVerificationService $verifier,
        OrderService $orderService,
    ): void {
        $order = Order::find($this->orderId);

        if (! $order) {
            Log::warning("VerifyPayout: order #{$this->orderId} not found.");
            return;
        }

        // Skip if already in a terminal or post-verification state
        if ($order->isTerminal() || $order->isPayoutVerified() || in_array($order->status, ['completed'], true)) {
            Log::debug("VerifyPayout: order #{$order->id} is already in status={$order->status} — skipping.");
            return;
        }

        // Only process orders that are in settlement_pending or payout_pending
        if (! in_array($order->status, ['settlement_pending', 'payout_pending'], true)) {
            Log::info("VerifyPayout: order #{$order->id} is in status={$order->status} — not eligible for payout verification.");
            return;
        }

        // ── Fetch payout details from provider ────────────────────────────────
        $execution = ProviderExecution::where('order_id', $order->id)->first();

        if (! $execution) {
            Log::warning("VerifyPayout: order #{$order->id} has no ProviderExecution.");
            $this->handleMissing($order, 'No ProviderExecution record found.', $orderService);
            return;
        }

        $payoutData = $this->fetchPayoutData($execution, $adapterFactory);

        if ($payoutData === null) {
            // Provider API unavailable — retry later (don't flag reconciliation yet)
            Log::warning("VerifyPayout: could not fetch payout data for order #{$order->id} — will retry.");
            $this->releaseOrFail($order, $orderService);
            return;
        }

        // ── Run verification ──────────────────────────────────────────────────
        $result = $verifier->verify($order, $payoutData);

        if ($result->isVerified()) {
            $this->handleVerified($order, $result, $orderService);
            return;
        }

        if ($result->isPendingConfirmations()) {
            $this->handlePendingConfirmations($order, $result, $orderService);
            return;
        }

        // Failed or missing — needs reconciliation
        $this->handleFailed($order, $result, $orderService);
    }

    // ── Outcome handlers ──────────────────────────────────────────────────────

    private function handleVerified(
        Order $order,
        $result,
        OrderService $orderService,
    ): void {
        $txid = $result->payout?->tx_hash ?? $order->settlement_txid ?? '';

        Log::info("VerifyPayout: order #{$order->id} payout VERIFIED tx={$txid}");

        DB::transaction(function () use ($order, $txid, $orderService) {
            // settlement_pending → payout_pending (if not already there)
            if ($order->canTransitionTo('payout_pending')) {
                $order = $orderService->markPayoutPending($order, $txid);
            }

            // payout_pending → payout_verified
            if ($order->canTransitionTo('payout_verified')) {
                $order = $orderService->markPayoutVerified($order, $txid);
            }

            // payout_verified → completed
            if ($order->canTransitionTo('completed')) {
                $orderService->complete($order, $txid);
            }
        });
    }

    private function handlePendingConfirmations(
        Order $order,
        $result,
        OrderService $orderService,
    ): void {
        $current  = $result->confirmations;
        $required = $result->requiredConfirmations;
        $txid     = $result->payout?->tx_hash ?? '';

        Log::info("VerifyPayout: order #{$order->id} payout confirmation waiting {$current}/{$required}");

        // Transition to payout_pending so the admin dashboard can see it
        if ($order->canTransitionTo('payout_pending')) {
            $orderService->markPayoutPending($order, $txid, metadata: [
                'confirmations'          => $current,
                'required_confirmations' => $required,
            ]);
        }

        // Re-queue to poll again
        static::dispatch($this->orderId)->delay(now()->addSeconds(30));
    }

    private function handleFailed(
        Order $order,
        $result,
        OrderService $orderService,
    ): void {
        $reason = $result->reason ?? 'Payout verification failed.';

        Log::error("VerifyPayout: order #{$order->id} payout FAILED — {$reason}");

        DB::transaction(function () use ($order, $reason, $result, $orderService) {
            if ($order->canTransitionTo('reconciliation_required')) {
                $orderService->markReconciliationRequired(
                    $order,
                    "Payout verification failed: {$reason}",
                    metadata: [
                        'payout_status' => $result->payout?->status,
                        'tx_hash'       => $result->payout?->tx_hash,
                        'reason'        => $reason,
                    ],
                );
            }

            // Open a reconciliation case
            $caseType = $result->isMissing()
                ? ReconciliationCase::TYPE_PAYOUT_MISSING
                : $this->toCaseType($result->payout?->status ?? '');

            ReconciliationCase::openOrCreate($order->id, $caseType, [
                'provider_identifier'     => $order->quote?->selected_provider_identifier,
                'provider_transaction_id' => $order->provider_execution_id,
                'severity'                => 'high',
                'expected_state'          => 'payout_verified',
                'actual_state'            => $order->status,
                'description'             => "Payout verification failed for order {$order->uuid}: {$reason}",
                'metadata'                => [
                    'tx_hash'       => $result->payout?->tx_hash,
                    'payout_status' => $result->payout?->status,
                    'reason'        => $reason,
                ],
            ]);
        });
    }

    private function handleMissing(
        Order $order,
        string $reason,
        OrderService $orderService,
    ): void {
        if ($this->attempts() >= $this->tries) {
            // Max retries exhausted — flag for reconciliation
            $this->handleFailed(
                $order,
                \App\Services\PayoutVerificationResult::missing($reason),
                $orderService,
            );
            return;
        }

        // Retry later
        static::dispatch($this->orderId)->delay(now()->addSeconds(30));
    }

    // ── Provider data fetching ────────────────────────────────────────────────

    /**
     * Fetch payout details from the provider's getSettlementStatus() response.
     * Returns null when the provider API is unavailable (transient error).
     */
    private function fetchPayoutData(
        ProviderExecution $execution,
        ProviderAdapterFactory $adapterFactory,
    ): ?array {
        $provider = LiquidityProvider::find($execution->provider_id);

        if (! $provider) {
            return null;
        }

        try {
            $adapter    = $adapterFactory->makeForProvider($provider);
            $settlement = $adapter->getSettlementStatus($execution->provider_execution_id);
            $provider->recordSuccess();

            // Normalize the settlement response into our payoutData shape
            $raw  = $settlement['raw'] ?? [];
            $txid = $settlement['settlement_txid'] ?? $execution->settlement_txid ?? null;

            // Providers vary in what they return — try common field names
            return [
                'tx_hash'            => $txid,
                'payout_address'     => $raw['payoutAddress'] ?? $raw['addressTo'] ?? $raw['address_to'] ?? null,
                'currency_code'      => $raw['currencyTo'] ?? $raw['tickerTo']     ?? $raw['currency_to'] ?? null,
                'network_identifier' => $raw['networkTo']   ?? $raw['networkTo']   ?? $raw['network_to']  ?? null,
                'received_amount'    => isset($raw['amountTo'])
                    ? (string) $raw['amountTo']
                    : (isset($raw['amount_to']) ? (string) $raw['amount_to'] : null),
                'confirmations'      => (int) ($raw['confirmations'] ?? 1),
                'raw'                => $raw,
            ];
        } catch (\App\Exceptions\ProviderException $e) {
            $provider->recordFailure();
            Log::warning("VerifyPayout: [{$provider->identifier}] settlement status failed — {$e->getMessage()}");
            return null;
        } catch (\Throwable $e) {
            Log::error("VerifyPayout: unexpected error fetching settlement — {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Re-queue or give up after max attempts.
     */
    private function releaseOrFail(Order $order, OrderService $orderService): void
    {
        if ($this->attempts() >= $this->tries) {
            $this->handleFailed(
                $order,
                \App\Services\PayoutVerificationResult::missing('Max retries exhausted — provider API unavailable.'),
                $orderService,
            );
            return;
        }

        // Release back to queue — will retry via backoff
        $this->release(30);
    }

    /**
     * Map a BlockchainPayout status to a ReconciliationCase type.
     */
    private function toCaseType(string $payoutStatus): string
    {
        return match ($payoutStatus) {
            'mismatch'   => ReconciliationCase::TYPE_PAYOUT_ADDRESS_MISMATCH,
            'amount_low' => ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH,
            'failed'     => ReconciliationCase::TYPE_PAYOUT_MISSING,
            default      => ReconciliationCase::TYPE_PAYOUT_MISSING,
        };
    }
}
