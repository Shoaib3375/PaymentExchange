<?php

namespace App\Jobs;

use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RecordBlockchainDeposit — M9 blockchain deposit monitoring job.
 *
 * Responsibilities:
 *   1. Create or update a BlockchainDeposit row for the incoming transaction.
 *   2. Validate the received amount against the expected amount (M9 spec §9.4/9.5).
 *   3. Update the confirmation count.
 *   4. If amount is within tolerance AND confirmations have reached the
 *      required threshold → drive the Order state machine forward.
 *   5. If amount is outside tolerance → mark Order as 'amount_mismatch' (not failed).
 *
 * Called from:
 *   - ProcessWebhookEvent (deposit.detected / deposit.confirmed events)
 *   - Future blockchain scanner/listener (M11+)
 *
 * Design rules (M9 spec):
 *   - Never auto-complete a swap solely because BTC arrived.
 *   - Do not mark FAILED when amount differs — mark amount_mismatch.
 *   - Do not mark COMPLETED when provider says 'finished' — M10 handles that.
 *   - Track exact on-chain amount; never assume it equals the expected amount.
 *   - Idempotent: safe to call multiple times for the same tx_hash.
 */
class RecordBlockchainDeposit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 15;

    public function __construct(
        private readonly int    $orderId,
        private readonly string $txHash,
        private readonly string $receivedAmount,
        private readonly int    $confirmations,
        private readonly string $networkIdentifier,
        private readonly string $currencyCode,
        private readonly array  $rawData = [],
    ) {}

    public function handle(OrderService $orderService): void
    {
        $order = Order::find($this->orderId);

        if (! $order) {
            Log::warning("RecordBlockchainDeposit: order #{$this->orderId} not found.");
            return;
        }

        // Skip if order is already in a terminal state
        if ($order->isTerminal()) {
            Log::info("RecordBlockchainDeposit: order #{$order->id} is terminal ({$order->status}) — skipping.");
            return;
        }

        // ── 1. Determine required confirmation threshold ───────────────────────
        $requiredConfirmations = $this->requiredConfirmations($this->networkIdentifier);

        // ── 2. Calculate expected amount and difference ───────────────────────
        $expectedAmount = (string) $order->sell_amount;
        $difference     = bcsub($this->receivedAmount, $expectedAmount, 8);

        // ── 3. Upsert BlockchainDeposit row (idempotent) ─────────────────────
        $deposit = DB::transaction(function () use (
            $order, $expectedAmount, $difference, $requiredConfirmations,
        ): BlockchainDeposit {
            /** @var BlockchainDeposit $deposit */
            $deposit = BlockchainDeposit::firstOrNew([
                'tx_hash'            => $this->txHash,
                'network_identifier' => $this->networkIdentifier,
            ]);

            $newStatus = $this->resolveDepositStatus(
                $deposit,
                $expectedAmount,
                $requiredConfirmations,
            );

            $deposit->fill([
                'order_id'               => $order->id,
                'currency_code'          => $this->currencyCode,
                'deposit_address'        => $order->deposit_address ?? '',
                'received_amount'        => $this->receivedAmount,
                'expected_amount'        => $expectedAmount,
                'amount_difference'      => $difference,
                'confirmations'          => $this->confirmations,
                'required_confirmations' => $requiredConfirmations,
                'status'                 => $newStatus,
                'raw_data'               => $this->rawData,
                'from_address'           => $this->rawData['fromAddress'] ?? $this->rawData['from_address'] ?? null,
                'block_number'           => isset($this->rawData['blockNumber'])
                    ? (int) $this->rawData['blockNumber']
                    : (isset($this->rawData['block_number']) ? (int) $this->rawData['block_number'] : null),
                'detected_at'            => $deposit->detected_at ?? now(),
                'confirmed_at'           => ($newStatus === 'confirmed') ? now() : $deposit->confirmed_at,
            ]);

            $deposit->save();

            return $deposit;
        });

        Log::info(sprintf(
            'RecordBlockchainDeposit: order #%d tx=%s received=%s expected=%s confirmations=%d/%d status=%s',
            $order->id,
            $this->txHash,
            $this->receivedAmount,
            $expectedAmount,
            $this->confirmations,
            $requiredConfirmations,
            $deposit->status,
        ));

        // ── 4. Drive the Order state machine ──────────────────────────────────
        $this->driveOrderStateMachine($order, $deposit, $orderService);
    }

    // ── State machine driving ─────────────────────────────────────────────────

    private function driveOrderStateMachine(
        Order $order,
        BlockchainDeposit $deposit,
        OrderService $orderService,
    ): void {
        // ── Amount mismatch handling ──────────────────────────────────────────
        if ($deposit->isMismatch()) {
            // Only transition to amount_mismatch if we haven't already
            if ($order->canTransitionTo('amount_mismatch')) {
                $orderService->markAmountMismatch(
                    $order,
                    $this->txHash,
                    $this->receivedAmount,
                    (string) $order->sell_amount,
                );
                Log::warning(sprintf(
                    'RecordBlockchainDeposit: order #%d amount mismatch — received %s, expected %s.',
                    $order->id,
                    $this->receivedAmount,
                    $order->sell_amount,
                ));
            }
            // Do NOT proceed to confirmation — let reconciliation handle it
            return;
        }

        // ── Deposit detected (0 confirmations or below threshold) ─────────────
        if (! $deposit->hasEnoughConfirmations()) {
            if ($order->canTransitionTo('deposit_detected')) {
                $orderService->markDepositDetected(
                    $order,
                    $this->txHash,
                    'system',
                    null,
                );
            }
            // Re-queue ourselves to check again when more confirmations arrive.
            // In practice this is also driven by webhook events, but as a
            // safety net we poll every 30s until confirmed.
            static::dispatch(
                $this->orderId,
                $this->txHash,
                $this->receivedAmount,
                $this->confirmations,
                $this->networkIdentifier,
                $this->currencyCode,
                $this->rawData,
            )->delay(now()->addSeconds(30));
            return;
        }

        // ── Deposit confirmed (threshold reached, amount within tolerance) ─────
        if ($order->canTransitionTo('deposit_detected')) {
            $orderService->markDepositDetected(
                $order,
                $this->txHash,
                'system',
                null,
            );
            // Re-read the order after the transition
            $order = $order->fresh();
        }

        if ($order->canTransitionTo('deposit_confirmed')) {
            // markDepositConfirmed auto-dispatches ExecuteProviderOrder
            $orderService->markDepositConfirmed(
                $order,
                $this->confirmations,
                'system',
                null,
            );
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Determine the appropriate BlockchainDeposit status based on:
     *   - amount comparison (within tolerance / over / under)
     *   - confirmation count vs threshold
     */
    private function resolveDepositStatus(
        BlockchainDeposit $existing,
        string $expectedAmount,
        int $requiredConfirmations,
    ): string {
        // If already in a terminal deposit status, don't downgrade
        if ($existing->exists && $existing->isTerminal() && $existing->isConfirmed()) {
            return 'confirmed';
        }

        $tolerancePercent = (string) config('exchange.deposit_amount_tolerance.tolerance_percent', '0.01');
        $tolerance        = bcmul(
            $expectedAmount,
            bcdiv($tolerancePercent, '100', 10),
            8,
        );

        $diff    = bcsub($this->receivedAmount, $expectedAmount, 8);
        $absDiff = str_starts_with($diff, '-') ? ltrim($diff, '-') : $diff;

        $withinTolerance = bccomp($absDiff, $tolerance, 8) <= 0;

        if (! $withinTolerance) {
            $isOver = bccomp($this->receivedAmount, $expectedAmount, 8) > 0;
            $allowOverpayment = (bool) config('exchange.deposit_amount_tolerance.allow_overpayment', false);

            if ($isOver && $allowOverpayment) {
                // Overpayment within policy — treat as confirming/confirmed
            } elseif ($isOver) {
                return 'overpaid';
            } else {
                return 'underpaid';
            }
        }

        // Amount OK — determine by confirmation count
        if ($this->confirmations === 0) {
            return 'detected';
        }

        if ($this->confirmations < $requiredConfirmations) {
            return 'confirming';
        }

        return 'confirmed';
    }

    /**
     * Look up the required confirmation count for a given network.
     * Falls back to 'default' when the network is not explicitly configured.
     */
    private function requiredConfirmations(string $networkIdentifier): int
    {
        $thresholds = config('exchange.confirmation_thresholds', []);
        $key        = strtoupper($networkIdentifier);

        return (int) ($thresholds[$key] ?? $thresholds['default'] ?? 1);
    }
}
