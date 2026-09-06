<?php

namespace App\Jobs;

use App\Exchange\LiquidityRouter;
use App\Models\Order;
use App\Models\ProviderExecution;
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

    private function handleDeposit(
        WebhookEvent $event,
        array $payload,
        OrderService $orderService,
    ): void {
        // Resolve order by deposit address or provider_execution_id
        $order = $this->resolveOrderFromPayload($payload);

        if (! $order) {
            $event->markIgnored('Cannot resolve order from deposit payload.');
            return;
        }

        $event->update(['order_id' => $order->id]);

        match ($event->event_type) {
            'deposit.detected' => DB::transaction(function () use ($event, $order, $payload, $orderService) {
                $txid = $payload['txid'] ?? $payload['transaction_id'] ?? 'UNKNOWN';
                if ($order->canTransitionTo('deposit_detected')) {
                    $orderService->markDepositDetected($order, $txid, 'provider', $event->provider_id);
                }
                $event->markProcessed($order->id);
            }),

            'deposit.confirmed' => DB::transaction(function () use ($event, $order, $payload, $orderService) {
                $confirmations = (int) ($payload['confirmations'] ?? 1);
                if ($order->canTransitionTo('deposit_confirmed')) {
                    $orderService->markDepositConfirmed($order, $confirmations, 'provider', $event->provider_id);
                }
                $event->markProcessed($order->id);
            }),

            default => $event->markIgnored("Unhandled deposit event type: {$event->event_type}"),
        };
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
                $txid = $payload['txid'] ?? $payload['settlement_txid'] ?? 'UNKNOWN';
                $execution->update(['status' => 'completed', 'settlement_txid' => $txid]);
                if ($order->canTransitionTo('completed')) {
                    $orderService->complete($order, $txid, 'provider', $event->provider_id);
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
