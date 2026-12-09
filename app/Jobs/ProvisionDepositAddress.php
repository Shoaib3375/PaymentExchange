<?php

namespace App\Jobs;

use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Services\OrderManualReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Step 1 of the provider flow (runs immediately after order creation).
 *
 * Calls the provider to:
 *   1. Create a provider-side transaction record (createExecution)
 *      → returns a unique deposit address specific to THIS order.
 *   2. Persist the deposit address on the Order so the customer can
 *      see where to send funds immediately after creating the order.
 *
 * The actual trade execution (conversion) happens later, in
 * ExecuteProviderOrder, once the customer's deposit is confirmed.
 *
 * If no routable provider is configured, the order stays in
 * awaiting_deposit with deposit_address = null — the UI shows a
 * "generating…" state until a provider is activated or the address
 * is set manually by an admin.
 */
class ProvisionDepositAddress implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 10;

    public function __construct(
        private readonly int $orderId,
    ) {}

    public function handle(ProviderAdapterFactory $factory): void
    {
        $order = Order::with(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote'])
            ->find($this->orderId);

        if (! $order) {
            Log::warning("ProvisionDepositAddress: order #{$this->orderId} not found.");
            return;
        }

        // Already has an address — idempotency
        if (! empty($order->deposit_address)) {
            return;
        }

        // Only provision for live (provider-backed) orders
        $sellCurrency = $order->sellCurrency;
        if (! $sellCurrency || ($sellCurrency->source ?? 'classic') === 'classic') {
            Log::info("ProvisionDepositAddress: order #{$order->id} uses classic currency — skipping provider provisioning.");
            return;
        }

        // Fail-closed screening pause. Inert unless fintech.compliance.fail_closed.enabled and 'guest_order' is required.
        if (app(\App\Domain\Compliance\OrderScreeningPause::class)->holds($order)) {
            return;
        }

        // Find the provider: use the one selected at quote time (§25 — no silent switching).
        // Falls back to first routable provider only for legacy/sandbox orders (no quote).
        $selectedProviderId = $order->quote?->selected_provider_id;

        if ($selectedProviderId) {
            $provider = LiquidityProvider::find($selectedProviderId);
            if (! $provider || ! $provider->isRoutable()) {
                Log::warning("ProvisionDepositAddress: selected provider #{$selectedProviderId} unavailable for order #{$order->id} — manual review required.");
                $this->flagManualReview($order, OrderManualReviewService::REASON_PROVIDER_UNAVAILABLE);
                return;
            }
        } else {
            // Legacy / sandbox fallback
            $provider = LiquidityProvider::routable()->orderBy('id')->first();
        }

        if (! $provider) {
            Log::info("ProvisionDepositAddress: no routable provider — order #{$order->id} awaiting manual address.");
            $this->flagManualReview($order, OrderManualReviewService::REASON_PROVIDER_UNAVAILABLE);
            return;
        }

        try {
            $adapter = $factory->makeForProvider($provider);

            // Create a provider-side execution to get a deposit address
            $execution = $adapter->createExecution($order);

            $providerExecutionId = $execution['provider_execution_id'] ?? null;

            if (empty($providerExecutionId)) {
                Log::warning("ProvisionDepositAddress: provider returned no execution ID for order #{$order->id}");
                $this->flagManualReview($order, $this->noAddressReason($execution));
                return;
            }

            // Now get the deposit instructions (address) for this execution
            // We need to set the provider_execution_id on the order first so
            // getDepositInstructions can reference it
            $order->update([
                'provider_id'           => $provider->id,
                'provider_execution_id' => $providerExecutionId,
            ]);

            // Re-load with updated fields
            $order->refresh();
            $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

            $instructions = $adapter->getDepositInstructions($order);

            $depositAddress = $instructions['address'] ?? null;

            if (empty($depositAddress)) {
                Log::warning("ProvisionDepositAddress: provider returned empty deposit address for order #{$order->id}");
                $this->flagManualReview($order, $this->noAddressReason($execution + (array) $instructions));
                return;
            }

            // Save the deposit address — customer can now send funds
            $order->update([
                'deposit_address' => $depositAddress,
                'destination_memo' => $instructions['memo'] ?? $order->destination_memo,
            ]);

            // Persist the provider execution record
            \App\Models\ProviderExecution::firstOrCreate(
                ['provider_execution_id' => $providerExecutionId],
                [
                    'order_id'              => $order->id,
                    'provider_id'           => $provider->id,
                    'provider_execution_id' => $providerExecutionId,
                    'status'                => $execution['status'] ?? 'pending',
                    'raw_response'          => $execution['raw'] ?? null,
                ]
            );

            Log::info("ProvisionDepositAddress: order #{$order->id} provisioned — address={$depositAddress}");

        } catch (\App\Exceptions\ProviderFatalException $e) {
            // Fatal = invalid destination address, unsupported pair, bad credentials.
            // These won't fix themselves on retry — cancel the order immediately
            // and surface the reason to the user via the order status.
            Log::error("ProvisionDepositAddress: FATAL for order #{$order->id} — {$e->getMessage()}");

            try {
                app(\App\Services\OrderService::class)->fail(
                    order:    $order,
                    reason:   "Provider rejected order: {$e->getMessage()}",
                    actorType: 'system',
                );
            } catch (\Throwable) {
                // Already failed or cancelled — ignore
            }

            // Do NOT throw — prevents endless retries for a user error
            return;

        } catch (\Throwable $e) {
            Log::error("ProvisionDepositAddress: failed for order #{$order->id} — {$e->getMessage()}");
            throw $e; // allow retry for transient errors (network, 5xx)
        }
    }

    /** Queue gave up after the final retry (transient provider errors). Flag-gated, no-op when OFF. */
    public function failed(\Throwable $e): void
    {
        $order = Order::find($this->orderId);
        if ($order) {
            $this->flagManualReview($order, OrderManualReviewService::REASON_PROVIDER_UNAVAILABLE);
        }
    }

    /** Provider-neutral hint: an adapter may set verification_required on its response. */
    private function noAddressReason(array $response): string
    {
        return ! empty($response['verification_required'])
            ? OrderManualReviewService::REASON_PROVIDER_VERIFICATION_REQUIRED
            : OrderManualReviewService::REASON_NO_DEPOSIT_ADDRESS;
    }

    private function flagManualReview(Order $order, string $reason): void
    {
        try {
            app(OrderManualReviewService::class)->flag($order, $reason);
        } catch (\Throwable $e) {
            Log::error("ProvisionDepositAddress: could not flag order #{$order->id} for manual review: {$e->getMessage()}");
        }
    }
}
