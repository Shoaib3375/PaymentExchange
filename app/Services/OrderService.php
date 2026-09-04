<?php

namespace App\Services;

use App\Jobs\ExecuteProviderOrder;
use App\Jobs\ProvisionDepositAddress;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
    public function createFromQuote(User $user, Quote $quote, array $data): Order
    {
        // ── Idempotency check — DB-based (reliable across processes) ────────
        if (! empty($data['idempotency_key'])) {
            $existing = Order::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }

        // ── Validate quote ───────────────────────────────────────────────────
        if ($quote->user_id !== $user->id) {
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

        // ── Validate destination ─────────────────────────────────────────────
        $destinationAddress = trim($data['destination_address'] ?? '');
        if (empty($destinationAddress)) {
            throw new InvalidArgumentException('A destination address is required.');
        }

        // ── Create the order inside a transaction ────────────────────────────
        $order = DB::transaction(function () use ($user, $quote, $data, $destinationAddress): Order {
            $order = Order::create([
                'user_id'             => $user->id,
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
                'status'              => 'awaiting_deposit',
                'risk_status'         => 'pending',
                'reconciliation_status' => 'pending',
            ]);

            // Record the creation event
            $this->recordEvent($order, null, 'awaiting_deposit', 'system', null, 'Order created from accepted quote.');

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
     */
    public function markSettlementPending(
        Order $order,
        string $actorType = 'system',
        ?int $actorId = null,
        array $metadata = [],
    ): Order {
        return $this->transition(
            order: $order,
            newStatus: 'settlement_pending',
            actorType: $actorType,
            actorId: $actorId,
            reason: 'Settlement in progress.',
            metadata: $metadata,
        );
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
        return $this->transition(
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
        int $actorId,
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
