<?php

namespace App\Services\Blockchain;

use App\Contracts\Blockchain\BlockchainScannerInterface;
use App\Contracts\Blockchain\NormalizedTransaction;
use App\Models\Order;
use App\Models\TatumWebhookSubscription;
use Illuminate\Support\Facades\Log;

/**
 * BlockchainScannerManager — orchestrates scanner operations across networks.
 *
 * Responsibilities:
 *   - Resolve which scanner to use for a given network identifier.
 *   - Subscribe a deposit address and persist the TatumWebhookSubscription record.
 *   - Cancel subscriptions for terminal orders.
 *   - Provide a single entry point for jobs (ScanPendingBlockchainDeposits,
 *     ReconcileBlockchainDeposits) to interact with the scanner abstraction.
 *
 * Supported networks (first release): BTC, ETH, TRC20, BSC.
 * Adding a new network requires only adding it to the CHAIN_MAP in TatumBlockchainScanner
 * — no changes needed here.
 */
class BlockchainScannerManager
{
    public function __construct(
        private readonly BlockchainScannerInterface $scanner,
    ) {}

    // ── Subscription management ───────────────────────────────────────────────

    /**
     * Subscribe an order's deposit address to Tatum webhook notifications.
     *
     * Creates a TatumWebhookSubscription row (idempotent — skips if active).
     * Returns the subscription record.
     */
    public function subscribeOrderAddress(Order $order): ?TatumWebhookSubscription
    {
        if (empty($order->deposit_address)) {
            Log::warning("[BlockchainScannerManager] order #{$order->id} has no deposit_address — cannot subscribe.");
            return null;
        }

        $networkIdentifier = $this->resolveNetworkIdentifier($order);
        if (! $networkIdentifier) {
            Log::warning("[BlockchainScannerManager] order #{$order->id} has no resolvable sell network — skipping subscription.");
            return null;
        }

        // Idempotency: if already active, return existing record
        $existing = TatumWebhookSubscription::where('order_id', $order->id)
            ->where('network_identifier', $networkIdentifier)
            ->first();

        if ($existing && $existing->isActive()) {
            return $existing;
        }

        // Upsert the subscription record
        $sub = TatumWebhookSubscription::firstOrCreate(
            ['order_id' => $order->id, 'network_identifier' => $networkIdentifier],
            [
                'deposit_address' => $order->deposit_address,
                'status'          => TatumWebhookSubscription::STATUS_PENDING,
                'failure_count'   => 0,
            ],
        );

        // Skip networks Tatum doesn't support yet (returns null from subscribeAddress)
        $webhookUrl = $this->webhookUrl($networkIdentifier);
        $tatumId    = $this->scanner->subscribeAddress(
            $order->deposit_address,
            $networkIdentifier,
            $webhookUrl,
        );

        if ($tatumId) {
            $sub->markActive($tatumId);
            Log::info("[BlockchainScannerManager] subscribed order #{$order->id} address {$order->deposit_address} on {$networkIdentifier} (sub={$tatumId})");
        } else {
            $sub->markFailed('Tatum subscribeAddress returned null');
            Log::warning("[BlockchainScannerManager] subscription failed for order #{$order->id} on {$networkIdentifier} — will retry");
        }

        return $sub;
    }

    /**
     * Cancel the Tatum subscription for an order (call when order reaches terminal state).
     */
    public function cancelOrderSubscription(Order $order): void
    {
        $subs = TatumWebhookSubscription::where('order_id', $order->id)
            ->where('status', TatumWebhookSubscription::STATUS_ACTIVE)
            ->get();

        foreach ($subs as $sub) {
            if ($sub->tatum_subscription_id) {
                $ok = $this->scanner->unsubscribeAddress(
                    $sub->tatum_subscription_id,
                    $sub->network_identifier,
                );
                if ($ok) {
                    $sub->markCancelled();
                }
            } else {
                $sub->markCancelled();
            }
        }
    }

    /**
     * Poll transaction history for an order's deposit address.
     *
     * Used for:
     *   (a) Initial bootstrap — before subscription is active
     *   (b) Periodic reconciliation — catch any missed webhooks
     *
     * Returns normalized transactions, empty array on error.
     *
     * @return NormalizedTransaction[]
     */
    public function pollTransactionHistory(Order $order, int $limit = 20): array
    {
        if (empty($order->deposit_address)) {
            return [];
        }

        $networkIdentifier = $this->resolveNetworkIdentifier($order);
        if (! $networkIdentifier) {
            return [];
        }

        $txns = $this->scanner->getIncomingTransactions(
            $order->deposit_address,
            $networkIdentifier,
            $limit,
        );

        // Touch the poll timestamp on any active subscription for this order
        TatumWebhookSubscription::where('order_id', $order->id)
            ->where('network_identifier', $networkIdentifier)
            ->update(['last_polled_at' => now()]);

        return $txns;
    }

    /**
     * Normalize a raw Tatum webhook payload for a given network.
     */
    public function normalizeWebhook(array $payload, string $networkIdentifier): ?NormalizedTransaction
    {
        return $this->scanner->normalizeWebhookPayload($payload, $networkIdentifier);
    }

    /**
     * Return the underlying scanner (useful for testing / admin introspection).
     */
    public function scanner(): BlockchainScannerInterface
    {
        return $this->scanner;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Resolve the network identifier for the sell side of an order.
     *
     * Priority:
     *   1. Order's sell_network relationship (orders.sell_network_id → networks.identifier)
     *   2. Fallback: infer from sell currency code (e.g. "USDT-TRC20" → "TRC20")
     */
    private function resolveNetworkIdentifier(Order $order): ?string
    {
        // Load the sell network if not already loaded
        if ($order->relationLoaded('sellNetwork') && $order->sellNetwork) {
            return strtoupper($order->sellNetwork->identifier);
        }

        $order->loadMissing('sellNetwork');
        if ($order->sellNetwork) {
            return strtoupper($order->sellNetwork->identifier);
        }

        // Fallback: infer from sell currency code
        $order->loadMissing('sellCurrency');
        $code = $order->sellCurrency?->code ?? '';

        return $this->inferNetworkFromCode($code);
    }

    /**
     * Infer a network identifier from a currency code like "USDT-TRC20".
     */
    private function inferNetworkFromCode(string $code): ?string
    {
        $code = strtoupper($code);

        // Explicit suffixes
        $suffixMap = [
            'TRC20' => 'TRC20',
            'ERC20' => 'ETH',
            'BEP20' => 'BSC',
        ];
        foreach ($suffixMap as $suffix => $network) {
            if (str_ends_with($code, '-' . $suffix) || str_ends_with($code, $suffix)) {
                return $network;
            }
        }

        // Native assets
        $nativeMap = [
            'BTC'  => 'BTC',
            'ETH'  => 'ETH',
            'TRX'  => 'TRC20',
            'BNB'  => 'BSC',
            'MATIC' => 'MATIC',
            'SOL'  => 'SOL',
        ];
        return $nativeMap[$code] ?? null;
    }

    /**
     * Build the Tatum webhook delivery URL for a given network.
     * Route: POST /api/v1/webhooks/tatum/{network}
     */
    private function webhookUrl(string $networkIdentifier): string
    {
        $base = rtrim(config('app.url', 'http://localhost:8000'), '/');
        return "{$base}/api/v1/webhooks/tatum/" . strtolower($networkIdentifier);
    }
}
