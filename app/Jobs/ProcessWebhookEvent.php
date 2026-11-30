<?php

namespace App\Jobs;

use App\Exchange\LiquidityRouter;
use App\Jobs\RecordBlockchainDeposit;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\UnmatchedDeposit;
use App\Models\WebhookEvent;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes a persisted webhook event idempotently.
 *
 * Rules (10_security.md / 18_agent_instructions.md):
 *   - Never make a financial decision solely from an unverified webhook.
 *     Signature verification happened in VerifyProviderWebhook middleware.
 *   - Process idempotently: check status before acting.
 *   - Do NOT automatically retry non-idempotent financial operations.
 *   - All state changes go through OrderService (which uses row-level locks).
 *
 * Event type routing:
 *   execution.completed  → OrderService::markProviderExecuted + settlement
 *   execution.failed     → OrderService::fail
 *   deposit.detected     → OrderService::markDepositDetected
 *   deposit.confirmed    → OrderService::markDepositConfirmed
 *   settlement.completed → OrderService::complete
 *   settlement.failed    → OrderService::fail
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 30; // seconds between retries

    public function __construct(
        private readonly int $webhookEventId,
    ) {}

    public function handle(OrderService $orderService, LiquidityRouter $router): void
    {
        $event = WebhookEvent::find($this->webhookEventId);

        if (! $event) {
            Log::warning("ProcessWebhookEvent: event #{$this->webhookEventId} not found.");
            return;
        }

        // ── Idempotency guard ────────────────────────────────────────────────
        if ($event->isProcessed()) {
            Log::info("ProcessWebhookEvent: event #{$event->id} already processed — skipping.");
            return;
        }

        $event->markProcessing();

        try {
            $this->processEvent($event, $orderService, $router);
        } catch (Throwable $e) {
            $event->markFailed($e->getMessage());
            Log::error("ProcessWebhookEvent: event #{$event->id} failed: {$e->getMessage()}", [
                'event_type' => $event->event_type,
                'provider'   => $event->provider?->identifier,
            ]);
            throw $e; // allow queue to retry
        }
    }

    // ── Event dispatch ────────────────────────────────────────────────────────

    private function processEvent(
        WebhookEvent $event,
        OrderService $orderService,
        LiquidityRouter $router,
    ): void {
        $payload = $event->payload;

        match (true) {
            str_starts_with($event->event_type, 'execution.')   => $this->handleExecution($event, $payload, $orderService, $router),
            str_starts_with($event->event_type, 'deposit.')     => $this->handleDeposit($event, $payload, $orderService),
            str_starts_with($event->event_type, 'settlement.')  => $this->handleSettlement($event, $payload, $orderService),
            $event->event_type === 'transaction.hold'           => $this->handleTransactionHold($event, $payload, $orderService),
            default => $event->markIgnored("Unhandled event type: {$event->event_type}"),
        };
    }

    // ── Execution events ──────────────────────────────────────────────────────

    private function handleExecution(
        WebhookEvent $event,
        array $payload,
        OrderService $orderService,
        LiquidityRouter $router,
    ): void {
        $providerExecutionId = $payload['execution_id'] ?? $payload['id'] ?? null;

        if (! $providerExecutionId) {
            $event->markIgnored('Missing execution_id in payload.');
            return;
        }

        $execution = ProviderExecution::where('provider_execution_id', $providerExecutionId)->first();

        if (! $execution) {
            $event->markIgnored("No execution found for provider_execution_id: {$providerExecutionId}");
            return;
        }

        $order = $execution->order;
        $event->update(['order_id' => $order->id]);

        match ($event->event_type) {
            'execution.completed' => DB::transaction(function () use ($event, $execution, $order, $orderService) {
                $execution->update([
                    'status'               => 'executed',
                    'executed_sell_amount' => $event->payload['sell_amount'] ?? null,
                    'executed_buy_amount'  => $event->payload['buy_amount'] ?? null,
                    'executed_at'          => now(),
                ]);
                if ($order->canTransitionTo('provider_executed')) {
                    $orderService->markProviderExecuted($order, 'provider', $event->provider_id, $event->payload);
                }
                $event->markProcessed($order->id);
            }),

            'execution.hold' => DB::transaction(function () use ($event, $order, $orderService) {
                // Provider placed transaction on hold (AML/KYC) — M6 new state
                if ($order->canTransitionTo('provider_hold')) {
                    $orderService->markProviderHold(
                        $order,
                        $event->payload['provider_status'] ?? 'hold',
                        'provider',
                        $event->provider_id,
                        $event->payload,
                    );
                }
                $event->markProcessed($order->id);
            }),

            'execution.failed' => DB::transaction(function () use ($event, $order, $orderService) {
                if ($order->canTransitionTo('failed')) {
                    $orderService->fail($order, 'Provider reported execution failed.', 'provider', $event->provider_id, $event->payload);
                }
                $event->markProcessed($order->id);
            }),

            default => $event->markIgnored("Unhandled execution event type: {$event->event_type}"),
        };
    }

    // ── Deposit events ────────────────────────────────────────────────────────

    /**
     * Handle deposit.detected, deposit.confirmed, and deposit.incoming webhook events.
     *
     * FE-M06 changes:
     *   - Guest orders (user_id = NULL) follow the same path as registered users.
     *   - Missing amount is NOT defaulted to sell_amount — stored in unmatched_deposits.
     *   - Asset/network gate is added behind config('fintech.webhooks.verify_onchain') flag.
     *   - For the Tatum path (source='tatum'), RecordBlockchainDeposit is dispatched
     *     with the data from the WebhookEvent payload.
     *
     * M9 pipeline: delegates to RecordBlockchainDeposit which:
     *   1. Creates/updates the BlockchainDeposit record.
     *   2. Validates the received amount against the expected amount.
     *   3. Enforces the per-network confirmation threshold.
     *   4. Flags amount_mismatch when the amount is outside tolerance.
     */
    private function handleDeposit(
        WebhookEvent $event,
        array $payload,
        OrderService $orderService,
    ): void {
        // Resolve order by deposit address or provider_execution_id
        $order = $this->resolveOrderFromPayload($payload);

        if (! $order) {
            // No order found — store in unmatched_deposits (FE-M06 step l)
            $depositAddress = $payload['deposit_address']
                ?? $payload['address']
                ?? $payload['toAddress']
                ?? '';
            UnmatchedDeposit::create([
                'deposit_address'    => $depositAddress,
                'tx_hash'            => $payload['txid'] ?? $payload['tx_hash'] ?? $payload['hash'] ?? null,
                'network_identifier' => strtoupper($payload['network'] ?? $payload['network_identifier'] ?? ''),
                'received_amount'    => isset($payload['amount']) ? (string) $payload['amount'] : null,
                'declared_amount'    => isset($payload['amount']) ? (string) $payload['amount'] : null,
                'reason'             => 'no_matching_order',
                'raw_payload'        => $payload,
            ]);
            $event->markIgnored('Cannot resolve order from deposit payload — stored in unmatched_deposits.');
            return;
        }

        // If the order is in a terminal state, record as late deposit
        if ($order->isTerminal()) {
            UnmatchedDeposit::create([
                'order_id'           => $order->id,
                'deposit_address'    => $order->deposit_address ?? '',
                'tx_hash'            => $payload['txid'] ?? $payload['tx_hash'] ?? $payload['hash'] ?? null,
                'network_identifier' => strtoupper($payload['network'] ?? $payload['network_identifier'] ?? ''),
                'received_amount'    => isset($payload['amount']) ? (string) $payload['amount'] : null,
                'declared_amount'    => isset($payload['amount']) ? (string) $payload['amount'] : null,
                'reason'             => 'late_deposit',
                'raw_payload'        => $payload,
            ]);
            $event->markIgnored("Late deposit to terminal order #{$order->id} — stored in unmatched_deposits.");
            return;
        }

        $event->update(['order_id' => $order->id]);

        // Extract the on-chain transaction data from the webhook payload.
        // Different providers use different field names — try the common ones.
        $txHash     = $payload['txid']
            ?? $payload['tx_hash']
            ?? $payload['transaction_id']
            ?? $payload['hash']
            ?? null;

        // FE-M06: do NOT default missing amount to sell_amount.
        // A missing amount is unknown — store in unmatched_deposits.
        $receivedAmount = $payload['amount']
            ?? $payload['received_amount']
            ?? $payload['deposit_amount']
            ?? null;

        // Null confirmations are treated as 'unverified' (not 1) per FE-M06.
        // Pass null through to RecordBlockchainDeposit which handles it.
        $confirmationsRaw = $payload['confirmations'] ?? null;
        $confirmations    = ($confirmationsRaw !== null) ? (int) $confirmationsRaw : null;

        // Network/currency from payload or fall back to order's sell asset
        $networkIdentifier = strtoupper(
            $payload['network'] ?? $payload['network_identifier'] ?? $order->sellNetwork?->identifier ?? ''
        );
        $currencyCode = strtoupper(
            $payload['currency'] ?? $payload['currency_code'] ?? $order->sellCurrency?->code ?? ''
        );

        // If no tx_hash, we can still mark deposit_detected without a full record
        if (empty($txHash)) {
            DB::transaction(function () use ($event, $order, $orderService) {
                if ($order->canTransitionTo('deposit_detected')) {
                    $orderService->markDepositDetected($order, 'WEBHOOK_NO_TXID', 'provider', $event->provider_id);
                }
                $event->markProcessed($order->id);
            });
            return;
        }

        // FE-M06: missing amount is NOT defaulted — store in unmatched_deposits.
        if ($receivedAmount === null) {
            UnmatchedDeposit::create([
                'order_id'           => $order->id,
                'deposit_address'    => $order->deposit_address ?? '',
                'tx_hash'            => $txHash,
                'network_identifier' => $networkIdentifier,
                'received_amount'    => null,
                'declared_amount'    => null,
                'reason'             => 'missing_amount',
                'raw_payload'        => $payload,
            ]);
            $event->markIgnored("Missing amount in deposit payload for order #{$order->id} — stored in unmatched_deposits.");
            return;
        }

        // Dispatch RecordBlockchainDeposit to handle the full M9 pipeline:
        // amount validation + confirmation threshold + state machine driving.
        RecordBlockchainDeposit::dispatch(
            orderId:           $order->id,
            txHash:            $txHash,
            receivedAmount:    (string) $receivedAmount,
            confirmations:     $confirmations,
            networkIdentifier: $networkIdentifier,
            currencyCode:      $currencyCode,
            rawData:           $payload,
        );

        $event->markProcessed($order->id);
    }

    // ── Settlement events ─────────────────────────────────────────────────────

    private function handleSettlement(
        WebhookEvent $event,
        array $payload,
        OrderService $orderService,
    ): void {
        $providerExecutionId = $payload['execution_id'] ?? $payload['id'] ?? null;
        $execution = $providerExecutionId
            ? ProviderExecution::where('provider_execution_id', $providerExecutionId)->first()
            : null;

        if (! $execution) {
            $event->markIgnored('Cannot resolve execution for settlement event.');
            return;
        }

        $order = $execution->order;
        $event->update(['order_id' => $order->id]);

        match ($event->event_type) {
            'settlement.completed' => DB::transaction(function () use ($event, $execution, $order, $payload, $orderService) {
                $txid = $payload['txid'] ?? $payload['settlement_txid'] ?? null;

                if ($txid) {
                    $execution->update(['status' => 'settlement_pending', 'settlement_txid' => $txid]);
                }

                // M11: transition to settlement_pending (dispatches VerifyPayout automatically)
                // DO NOT call complete() here — payout must be verified on-chain first.
                if ($order->canTransitionTo('settlement_pending')) {
                    $orderService->markSettlementPending(
                        $order, 'provider', $event->provider_id,
                        array_merge($payload, ['settlement_txid' => $txid]),
                    );
                } elseif ($order->status === 'settlement_pending' && $txid) {
                    // Already in settlement_pending but now have a txid — kick off verification
                    \App\Jobs\VerifyPayout::dispatch($order->id);
                }

                $event->markProcessed($order->id);
            }),

            'settlement.failed' => DB::transaction(function () use ($event, $order, $orderService) {
                if ($order->canTransitionTo('failed')) {
                    $orderService->fail($order, 'Provider reported settlement failed.', 'provider', $event->provider_id, $event->payload);
                }
                $event->markProcessed($order->id);
            }),

            default => $event->markIgnored("Unhandled settlement event type: {$event->event_type}"),
        };
    }

    // ── Transaction hold (provider AML/KYC) ──────────────────────────────────

    /**
     * Handle a generic transaction.hold event from any provider.
     * Some providers send this as a top-level event rather than an execution sub-type.
     */
    private function handleTransactionHold(
        WebhookEvent $event,
        array $payload,
        OrderService $orderService,
    ): void {
        $order = $this->resolveOrderFromPayload($payload);

        if (! $order) {
            $event->markIgnored('Cannot resolve order from transaction.hold payload.');
            return;
        }

        $event->update(['order_id' => $order->id]);

        DB::transaction(function () use ($event, $order, $payload, $orderService) {
            if ($order->canTransitionTo('provider_hold')) {
                $orderService->markProviderHold(
                    $order,
                    $payload['provider_status'] ?? 'hold',
                    'provider',
                    $event->provider_id,
                    $payload,
                );
            }
            $event->markProcessed($order->id);
        });
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function resolveOrderFromPayload(array $payload): ?Order
    {
        // Try deposit address first
        if (! empty($payload['deposit_address'])) {
            $order = Order::where('deposit_address', $payload['deposit_address'])->first();
            if ($order) return $order;
        }

        // Try order UUID
        if (! empty($payload['order_id'])) {
            $order = Order::where('uuid', $payload['order_id'])->first();
            if ($order) return $order;
        }

        // Try provider execution id
        if (! empty($payload['execution_id'])) {
            $execution = ProviderExecution::where('provider_execution_id', $payload['execution_id'])->first();
            if ($execution) return $execution->order;
        }

        return null;
    }
}
