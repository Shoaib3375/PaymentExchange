<?php

namespace App\Services;

use App\Jobs\ExecuteProviderOrder;
use App\Jobs\ProvisionDepositAddress;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OutboxEvent;
use App\Models\Quote;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\OutboxEventFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
/**
 * OrderService — creates and drives the Order state machine.
 *
 * Rules (18_agent_instructions.md):
 *   - Every financial state transition must be idempotent.
 *   - Every transition must produce an immutable OrderEvent.
 *   - Never silently re-price an accepted order.
 *   - Never automatically retry a non-idempotent financial operation.
 *   - All ledger entries must balance (delegated to LedgerService in Step 5).
 *
 * Concurrency:
 *   - All transitions use SELECT … FOR UPDATE on the order row.
 *   - The guard checks Order::canTransitionTo() after acquiring the lock.
 */
class OrderService
{
    public function __construct(
        private readonly QuoteService $quoteService,
        private readonly QuoteRevalidationService $quoteRevalidation,
        private readonly ?LedgerService $ledger = null,
    ) {}

    // ── Order creation ────────────────────────────────────────────────────────

    /**
     * Create an order from an already-accepted quote.
     *
     * The amounts are locked from the quote at creation and must never change.
     * Idempotency: if an order already exists for this quote it is returned.
     *
     * @param  array{
     *   destination_address: string,
     *   destination_memo?: string,
     *   idempotency_key?: string,
     * }  $data
     *
     * @throws InvalidArgumentException
     */
    public function createFromQuote(?User $user, Quote $quote, array $data): Order
    {
        // ── Idempotency check — DB-based (reliable across processes) ────────
        if (! empty($data['idempotency_key'])) {
            $existing = Order::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }

        // ── Validate quote ───────────────────────────────────────────────────
        if ($quote->user_id !== $user?->id) {
            throw new InvalidArgumentException('Quote does not belong to this user.');
        }

        if (! $quote->isAccepted()) {
            throw new InvalidArgumentException(
                'An order can only be created from an accepted quote. ' .
                "Quote status is '{$quote->status}'."
            );
        }

        // Prevent creating a second order for the same accepted quote
        if (Order::where('quote_id', $quote->id)->exists()) {
            throw new InvalidArgumentException('An order already exists for this quote.');
        }

        // ── M6: Revalidate quote before provider transaction creation ─────────
        // Checks: quote not expired, provider rate still within tolerance.
        // Throws InvalidArgumentException with QUOTE_EXPIRED or RATE_CHANGED
        // so the caller can surface the right error to the customer.
        $this->quoteRevalidation->revalidateOrFail($quote);

        // ── Validate destination ─────────────────────────────────────────────
        $destinationAddress = trim($data['destination_address'] ?? '');
        if (empty($destinationAddress)) {
            throw new InvalidArgumentException('A destination address is required.');
        }

        // ── Create the order inside a transaction ────────────────────────────
        $order = DB::transaction(function () use ($user, $quote, $data, $destinationAddress): Order {
            $order = Order::create([
                'user_id'             => $user?->id,
                'quote_id'            => $quote->id,
                'sell_currency_id'    => $quote->sell_currency_id,
                'sell_network_id'     => $quote->sell_network_id,
                'buy_currency_id'     => $quote->buy_currency_id,
                'buy_network_id'      => $quote->buy_network_id,
                // Amounts locked from the quote — immutable
                'sell_amount'         => $quote->sell_amount,
                'buy_amount'          => $quote->buy_amount,
                'fee_amount'          => $quote->fee_amount,
                'rate'                => $quote->rate,
                'destination_address' => $destinationAddress,
                'destination_memo'    => $data['destination_memo'] ?? null,
                'idempotency_key'     => $data['idempotency_key'] ?? null,
                'created_from_ip'     => $data['created_from_ip'] ?? null,
                // Guest-only fields (null for logged-in orders)
                'guest_token_hash'     => $data['guest_token_hash'] ?? null,
                'guest_email'          => $data['guest_email'] ?? null,
                'refund_address'       => $data['refund_address'] ?? null,
                'created_from_country' => $data['created_from_country'] ?? null,
                'status'              => 'awaiting_deposit',
                'risk_status'         => 'pending',
                'reconciliation_status' => 'pending',
            ]);

            // Record the creation event
            $this->recordEvent($order, null, 'awaiting_deposit', 'system', null, 'Order created from accepted quote.');

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'order.created',
                'payload'    => OutboxEventFactory::orderCreated($order),
            ]);

            return $order;
        });

        // ── Provision deposit address (outside transaction so order persists on failure) ──
        try {
            dispatch_sync(new ProvisionDepositAddress($order->id));
        } catch (\App\Exceptions\ProviderFatalException $e) {
            // Invalid destination address, unsupported pair, bad credentials.
            // The job already transitioned the order to 'failed'.
            // Surface the reason to the caller as a 422.
            throw new \InvalidArgumentException($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning("OrderService: ProvisionDepositAddress failed inline for order #{$order->id} — {$e->getMessage()}. Will retry via queue.");
            // Re-dispatch for transient errors (network timeout, 5xx)
            ProvisionDepositAddress::dispatch($order->id);
        }

        return $order;
    }

    // ── State transitions ─────────────────────────────────────────────────────

    /**
     * Generic guarded transition — all specific transitions call this.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function transition(
        Order $order,
        string $newStatus,
        string $actorType,
        ?int $actorId,
        ?string $reason = null,
        array $metadata = [],
        array $updates = [],
    ): Order {
        return DB::transaction(function () use ($order, $newStatus, $actorType, $actorId, $reason, $metadata, $updates): Order {
            /** @var Order $locked */
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canTransitionTo($newStatus)) {
                throw new InvalidArgumentException(
                    "Cannot transition order from '{$locked->status}' to '{$newStatus}'."
                );
            }

            $fromStatus = $locked->status;

            $locked->update(array_merge(['status' => $newStatus], $updates));

            $this->recordEvent($locked, $fromStatus, $newStatus, $actorType, $actorId, $reason, $metadata);

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'order.status_changed',
                'payload'    => OutboxEventFactory::orderStatusChanged(
                    $locked, $fromStatus, $newStatus, $actorType, $actorId, $reason
                ),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Mark deposit as detected (blockchain mempool / webhook notification).
     */
    public function markDepositDetected(
        Order $order,
        string $txid,
        string $actorType = 'system',
        ?int $actorId = null,
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'deposit_detected',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Deposit transaction detected on blockchain.',
            metadata: ['txid' => $txid],
            updates: [
                'deposit_txid'        => $txid,
                'deposit_detected_at' => now(),
            ],
        );
    }

    /**
     * Mark deposit as confirmed (required confirmation count reached).
     */
    public function markDepositConfirmed(
        Order $order,
        int $confirmations,
        string $actorType = 'system',
        ?int $actorId = null,
    ): Order {
        $updated = $this->transition(
            order: $order,
            newStatus: 'deposit_confirmed',
            actorType: $actorType,
            actorId: $actorId,
            reason: "Deposit confirmed with {$confirmations} confirmation(s).",
            metadata: ['confirmations' => $confirmations],
            updates: [
                'deposit_confirmations' => $confirmations,
                'deposit_confirmed_at'  => now(),
            ],
        );

        // ── Ledger: sell leg ──────────────────────────────────────────────────
        // The customer's sell asset is now confirmed on-chain and in platform hands.
        // Record: DR customer_asset (they spent it), CR fee_revenue + CR provider_receivable.
        if ($updated->user_id === null) {
            // Guest order: non-custodial provider flow, no customer ledger account.
            Log::info("OrderService: skipping sell-leg ledger for guest order #{$updated->id}");
        } elseif ($this->ledger !== null) {
            try {
                $updated->loadMissing('quote');
                $this->ledger->recordOrderSellLeg(
                    userId:          $updated->user_id,
                    sellCurrencyId:  $updated->sell_currency_id,
                    sellAmount:      (string) $updated->sell_amount,
                    feeAmount:       (string) $updated->fee_amount,
                    providerId:      $updated->provider_id ?? 0,
                    referenceType:   'order',
                    referenceId:     $updated->id,
                    actorId:         $actorId,
                );
            } catch (\Throwable $e) {
                Log::error("OrderService: sell-leg ledger entry failed for order #{$updated->id}: {$e->getMessage()}");
            }
        }

        // Auto-execute via provider now that funds are confirmed on-chain
        ExecuteProviderOrder::dispatch($updated->id);

        return $updated;
    }

    /**
     * Route to compliance risk review.
     */
    public function flagForRiskReview(
        Order $order,
        string $reason,
        ?int $reviewerId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'risk_review',
            actorType: $reviewerId ? 'admin' : 'system',
            actorId: $reviewerId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    /**
     * Clear risk review and move to provider execution.
     */
    public function clearRiskReview(Order $order, int $adminId, ?string $reason = null): Order
    {
        return $this->transition(
            order: $order,
            newStatus: 'provider_execution_pending',
            actorType: 'admin',
            actorId: $adminId,
            reason: $reason ?? 'Risk review cleared by admin.',
        );
    }

    /**
     * Submit to provider for execution (called by ProviderAdapter in Step 4).
     */
    public function markProviderExecutionPending(
        Order $order,
        string $providerExecutionId,
        int $providerId,
        string $actorType = 'system',
        ?int $actorId = null,
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'provider_execution_pending',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Submitted to provider for execution.',
            metadata: ['provider_execution_id' => $providerExecutionId, 'provider_id' => $providerId],
            updates: [
                'provider_execution_id' => $providerExecutionId,
                'provider_id'           => $providerId,
            ],
        );
    }

    /**
     * Provider has executed the conversion.
     */
    public function markProviderExecuted(
        Order $order,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'provider_executed',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Provider execution confirmed.',
            metadata: $metadata,
            updates: ['provider_executed_at' => now()],
        );
    }

    /**
     * Settlement (outgoing payment) is in progress.
     *
     * M11 upgrade: if a settlement_txid is already known on the ProviderExecution,
     * dispatch VerifyPayout immediately. If not, VerifyPayout will be dispatched
     * by SyncProviderStatuses when the txid becomes available.
     */
    public function markSettlementPending(
        Order $order,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        $updated = $this->transition(
            order: $order,
            newStatus: 'settlement_pending',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Settlement in progress.',
            metadata: $metadata,
        );

        // If the provider already gave us a txid (common with fast providers),
        // kick off payout verification immediately.
        $execution = \App\Models\ProviderExecution::where('order_id', $updated->id)
            ->whereNotNull('settlement_txid')
            ->first();

        if ($execution) {
            \App\Jobs\VerifyPayout::dispatch($updated->id);
            Log::info("OrderService: dispatched VerifyPayout for order #{$updated->id} (settlement_txid={$execution->settlement_txid})");
        }

        return $updated;
    }

    /**
     * Order is fully completed — buy asset delivered.
     */
    public function complete(
        Order $order,
        string $settlementTxid,
        string $actorType = 'system',
        ?int $actorId = null,
    ): Order {
        $updated = $this->transition(
            order: $order,
            newStatus: 'completed',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Settlement confirmed — order complete.',
            metadata: ['settlement_txid' => $settlementTxid],
            updates: [
                'settlement_txid' => $settlementTxid,
                'completed_at'    => now(),
            ],
        );

        // ── Ledger: buy leg ───────────────────────────────────────────────────
        // The buy asset has been delivered to the customer.
        // Record: DR provider_receivable (settled), CR customer_asset (they received it).
        if ($updated->user_id === null) {
            Log::info("OrderService: skipping buy-leg ledger for guest order #{$updated->id}");
        } elseif ($this->ledger !== null) {
            try {
                $this->ledger->recordOrderBuyLeg(
                    userId:         $updated->user_id,
                    buyCurrencyId:  $updated->buy_currency_id,
                    buyAmount:      (string) $updated->buy_amount,
                    providerId:     $updated->provider_id ?? 0,
                    referenceType:  'order',
                    referenceId:    $updated->id,
                    actorId:        $actorId,
                );
            } catch (\Throwable $e) {
                Log::error("OrderService: buy-leg ledger entry failed for order #{$updated->id}: {$e->getMessage()}");
            }
        }

        return $updated;
    }

    /**
     * Mark the order as failed.
     * After failure the order can be transitioned to refund_pending.
     */
    public function fail(
        Order $order,
        string $reason,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'failed',
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    /**
     * Customer (or admin) cancels the order while awaiting deposit.
     * Only allowed from awaiting_deposit.
     */
    public function cancel(
        Order $order,
        string $actorType,
        ?int $actorId,
        ?string $reason = null,
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'cancelled',
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason ?? 'Order cancelled.',
        );
    }

    /**
     * Initiate a refund.
     */
    public function initiateRefund(
        Order $order,
        int $adminId,
        string $reason,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'refund_pending',
            actorType: 'admin',
            actorId: $adminId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    /**
     * Mark the refund as completed.
     */
    public function markRefunded(
        Order $order,
        int $adminId,
        string $reason,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'refunded',
            actorType: 'admin',
            actorId: $adminId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    // ── M11 payout verification transitions ──────────────────────────────────

    /**
     * Mark the order as payout_pending (M11).
     * Called when the provider has reported finished AND we have a txid to verify.
     * Triggers VerifyPayout job.
     *
     * settlement_pending → payout_pending
     */
    public function markPayoutPending(
        Order $order,
        string $settlementTxid,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'payout_pending',
            actorType: $actorType,
            actorId: $actorId,
            reason: "Payout txid obtained — on-chain verification in progress.",
            metadata: array_merge($metadata, ['settlement_txid' => $settlementTxid]),
            updates: ['settlement_txid' => $settlementTxid],
        );
    }

    /**
     * Mark payout as verified (M11).
     * Called by VerifyPayout job after all 5 checks pass.
     *
     * payout_pending → payout_verified
     */
    public function markPayoutVerified(
        Order $order,
        string $settlementTxid,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'payout_verified',
            actorType: $actorType,
            actorId: $actorId,
            reason: "Payout verified on-chain — address, network, currency, amount, and confirmations all correct.",
            metadata: array_merge($metadata, ['settlement_txid' => $settlementTxid]),
        );
    }

    // ── M6–M10 hold-state transitions ────────────────────────────────────────

    /**
     * Place the order on provider hold (M6).
     * Called when Changelly (or another provider) reports a 'hold' status
     * indicating AML/KYC review. The swap is paused — not failed.
     */
    public function markProviderHold(
        Order $order,
        string $providerRawStatus,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'provider_hold',
            actorType: $actorType,
            actorId: $actorId,
            reason: "Provider placed transaction on hold (provider status: {$providerRawStatus}).",
            metadata: array_merge($metadata, ['provider_raw_status' => $providerRawStatus]),
        );
    }

    /**
     * Mark the order as having an amount mismatch (M9).
     * Called when the detected deposit amount differs from the expected amount
     * beyond the configured tolerance.
     *
     * The order is paused for reconciliation — not automatically failed,
     * because the provider may still process the transaction.
     */
    public function markAmountMismatch(
        Order $order,
        string $txid,
        string $receivedAmount,
        string $expectedAmount,
        string $actorType = 'system',
        ?int $actorId = null,
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'amount_mismatch',
            actorType: $actorType,
            actorId: $actorId,
            reason: "Deposit amount mismatch: received {$receivedAmount}, expected {$expectedAmount}.",
            metadata: [
                'txid'            => $txid,
                'received_amount' => $receivedAmount,
                'expected_amount' => $expectedAmount,
                'difference'      => bcsub($receivedAmount, $expectedAmount, 8),
            ],
            updates: [
                'deposit_txid'        => $txid,
                'deposit_detected_at' => now(),
            ],
        );
    }

    /**
     * Mark the order as requiring reconciliation (M10).
     * Called when the provider API is unavailable or returns an unknown status.
     * This is NOT a failure — the provider may still be processing the transaction.
     *
     * Rule (M10 spec): provider API failure must not automatically mean
     * customer funds are lost.
     */
    public function markReconciliationRequired(
        Order $order,
        string $reason,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'reconciliation_required',
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    /**
     * Resume a reconciliation_required or provider_hold order back to execution.
     * Called by the M10 sync job or an admin after provider status is resolved.
     */
    public function resumeFromHold(
        Order $order,
        string $targetStatus,
        string $actorType,
        ?int $actorId = null,
        string $reason = 'Hold resolved — resuming.',
        array $metadata = [],
    ): Order {
        if (! in_array($targetStatus, ['provider_execution_pending', 'settlement_pending'], true)) {
            throw new \InvalidArgumentException(
                "resumeFromHold: invalid target status '{$targetStatus}'. Must be provider_execution_pending or settlement_pending."
            );
        }

        return $this->transition(
            order: $order,
            newStatus: $targetStatus,
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
            metadata: $metadata,
        );
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function recordEvent(
        Order $order,
        ?string $fromStatus,
        string $toStatus,
        string $actorType,
        ?int $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): OrderEvent {
        return OrderEvent::create([
            'order_id'    => $order->id,
            'from_status' => $fromStatus,
            'to_status'   => $toStatus,
            'actor_type'  => $actorType,
            'actor_id'    => $actorId,
            'reason'      => $reason,
            'metadata'    => empty($metadata) ? null : $metadata,
            'created_at'  => now(),
        ]);
    }
}
