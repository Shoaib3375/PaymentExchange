<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWebhookEvent;
use App\Models\BlockchainDeposit;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\TatumWebhookSubscription;
use App\Models\UnmatchedDeposit;
use App\Models\WebhookEvent;
use App\Services\Blockchain\BlockchainScannerManager;
use App\Services\OrderManualReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * TatumWebhookController — receives, validates, and processes Tatum address-transaction events.
 *
 * Route: POST /api/v1/webhooks/tatum/{network}
 *   {network} — our internal network identifier (btc, eth, trc20, bsc, etc.)
 *
 * Security:
 *   1. HMAC-SHA512 signature validation (X-Tatum-Signature header).
 *      Supports both hex and Base64 encoding via config('tatum.signature_format').
 *   2. Timestamp replay window check (same 300s window as VerifyProviderWebhook).
 *   3. Network identifier sanity check (must be in supported list).
 *   4. Deposit address must belong to a known order.
 *
 * FE-M06 changes:
 *   - Every delivery is now persisted to webhook_events (source='tatum') before
 *     dispatching ProcessWebhookEvent (instead of RecordBlockchainDeposit directly).
 *   - Added timestamp replay check.
 *   - Support both HMAC SHA-512 hex and Base64 schemes via config toggle.
 *   - Unmatched deposits (no order found) are stored in unmatched_deposits instead
 *     of silently ignored.
 *
 * Idempotency:
 *   The webhook_events unique constraint (provider_id, provider_event_id) with key
 *   txHash:networkIdentifier handles duplicate deliveries at the DB level.
 */
class TatumWebhookController extends Controller
{
    /** Networks we accept webhooks for. Lower-cased to match route parameter. */
    private const SUPPORTED_NETWORKS = ['btc', 'eth', 'trc20', 'trx', 'tron', 'bsc', 'bep20', 'matic', 'polygon', 'sol', 'solana'];

    public function receive(
        Request                $request,
        BlockchainScannerManager $manager,
        string                 $network,
    ): JsonResponse {
        $network = strtolower($network);
        $rawBody = $request->getContent();

        // ── 1. Signature validation ───────────────────────────────────────────
        if (! $this->verifySignature($request, $rawBody)) {
            Log::warning("[TatumWebhook] invalid signature for network={$network}", [
                'ip' => $request->ip(),
            ]);
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // ── 2. Timestamp replay check (same 300s window as VerifyProviderWebhook) ──
        if (! $this->verifyTimestamp($request)) {
            Log::warning("[TatumWebhook] timestamp outside replay window for network={$network}", [
                'ip' => $request->ip(),
            ]);
            return response()->json(['error' => 'webhook_replay_rejected'], 422);
        }

        // ── 3. Network sanity check ───────────────────────────────────────────
        if (! in_array($network, self::SUPPORTED_NETWORKS, true)) {
            Log::warning("[TatumWebhook] unsupported network={$network}");
            return response()->json(['message' => 'Unsupported network.'], 200); // 200 so Tatum doesn't retry
        }

        $payload = $request->json()->all();
        if (empty($payload)) {
            Log::warning("[TatumWebhook] empty payload for network={$network}");
            return response()->json(['message' => 'Empty payload.'], 200);
        }

        // Map route param to our internal identifier (e.g. "bep20" → "BSC")
        $networkIdentifier = $this->normalizeNetworkIdentifier($network);

        // ── 4. Normalize ──────────────────────────────────────────────────────
        $tx = $manager->normalizeWebhook($payload, $networkIdentifier);

        if (! $tx) {
            Log::info("[TatumWebhook] payload not a relevant incoming transfer, ignoring.", [
                'network' => $networkIdentifier,
                'type'    => $payload['type'] ?? 'unknown',
            ]);
            return response()->json(['message' => 'OK — not a relevant transfer.'], 200);
        }

        // ── 5. Skip failed transactions ───────────────────────────────────────
        if (! $tx->isSuccessful) {
            Log::info("[TatumWebhook] tx={$tx->txHash} is marked failed — ignoring.");
            return response()->json(['message' => 'OK — failed transaction ignored.'], 200);
        }

        // ── 6. Resolve Tatum provider row ─────────────────────────────────────
        // A liquidity_providers row with identifier='tatum' must exist.
        $tatumProvider = $this->resolveTatumProvider();

        // ── 7. Find the order by deposit address ──────────────────────────────
        $order = Order::where('deposit_address', $tx->toAddress)
            ->whereIn('status', ['awaiting_deposit', 'deposit_detected'])
            ->first();

        // If no order found — record in unmatched_deposits (FE-M06 step l)
        if (! $order) {
            Log::info("[TatumWebhook] no active order found for deposit_address={$tx->toAddress} — storing in unmatched_deposits.");
            UnmatchedDeposit::create([
                'deposit_address'    => $tx->toAddress,
                'tx_hash'            => $tx->txHash,
                'network_identifier' => $networkIdentifier,
                'received_amount'    => $tx->amount,
                'declared_amount'    => $tx->amount,
                'reason'             => 'no_matching_order',
                'raw_payload'        => $payload,
            ]);

            // Guest manual review (flag OFF by default): a deposit to a cancelled/failed guest order's
            // address opens a refund-review case for an operator. No automatic payout. Never fails the webhook.
            try {
                app(OrderManualReviewService::class)->recordLateDeposit(
                    (string) $tx->toAddress, (string) $tx->txHash, (string) $networkIdentifier, (string) $tx->amount, $tx->assetSymbol,
                );
            } catch (\Throwable $e) {
                Log::error('[TatumWebhook] late-deposit review case failed: ' . $e->getMessage());
            }

            return response()->json(['message' => 'OK — no matching order.'], 200);
        }

        // ── 8. Deduplication guard (pre-webhook_events) ───────────────────────
        $existingDeposit = BlockchainDeposit::where('tx_hash', $tx->txHash)
            ->where('network_identifier', $networkIdentifier)
            ->where('status', 'confirmed')
            ->exists();

        if ($existingDeposit && $order->isTerminal()) {
            Log::info("[TatumWebhook] tx={$tx->txHash} already confirmed and order is terminal — skipping.");
            return response()->json(['message' => 'OK — already processed.'], 200);
        }

        // ── 9. Persist to webhook_events (FE-M06 step d) ─────────────────────
        $providerEventId = $tx->txHash . ':' . $networkIdentifier;

        // Try to find or create an idempotent webhook_events row.
        // The unique(provider_id, provider_event_id) constraint prevents duplicates.
        $webhookEvent = null;
        try {
            $webhookEvent = WebhookEvent::firstOrCreate(
                [
                    'provider_id'       => $tatumProvider?->id,
                    'provider_event_id' => $providerEventId,
                ],
                [
                    'event_type'          => 'deposit.incoming',
                    'payload'             => $payload,
                    'raw_body'            => $rawBody,
                    'source'              => 'tatum',
                    'received_ip'         => $request->ip(),
                    'ip_address'          => $request->ip(),
                    'processing_status'   => 'RECEIVED',
                    'processing_attempts' => 0,
                    'status'              => 'received',
                    'order_id'            => $order->id,
                ],
            );
        } catch (\Illuminate\Database\QueryException $e) {
            // Duplicate key — another delivery already created this row
            Log::info("[TatumWebhook] duplicate delivery for tx={$tx->txHash} network={$networkIdentifier} — idempotent accept.");
            return response()->json(['status' => 'duplicate'], 200);
        }

        // If the event was found (not newly created), it is a duplicate delivery.
        if (! $webhookEvent->wasRecentlyCreated) {
            // Mark as DUPLICATE in the processing_status column
            $webhookEvent->update(['processing_status' => 'DUPLICATE']);
            Log::info("[TatumWebhook] duplicate delivery for tx={$tx->txHash} network={$networkIdentifier} — marking DUPLICATE.");
            return response()->json(['status' => 'duplicate'], 200);
        }

        // ── 10. Dispatch ProcessWebhookEvent (FE-M06 step d) ──────────────────
        ProcessWebhookEvent::dispatch($webhookEvent->id);

        // Update subscription last-polled timestamp (avoid redundant reconciliation)
        TatumWebhookSubscription::where('order_id', $order->id)
            ->where('network_identifier', $networkIdentifier)
            ->update(['last_polled_at' => now()]);

        Log::info("[TatumWebhook] persisted webhook_event #{$webhookEvent->id} and dispatched ProcessWebhookEvent for order #{$order->id} tx={$tx->txHash}");

        return response()->json(['message' => 'OK'], 200);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Verify the Tatum webhook signature.
     *
     * Supports two formats via config('tatum.signature_format'):
     *   'hex_sha512'    (default) — HMAC-SHA512 hex digest
     *   'base64_sha512'           — HMAC-SHA512 base64-encoded digest
     *
     * NEEDS_VERIFICATION: exact scheme must be confirmed against a real Tatum delivery.
     *
     * @see https://docs.tatum.io/docs/webhook-signatures
     */
    private function verifySignature(Request $request, string $rawBody): bool
    {
        $secret = config('tatum.webhook_secret');

        // If no secret is configured, skip validation only in local/testing.
        if (empty($secret)) {
            if (! app()->environment('local', 'testing')) {
                Log::error('[TatumWebhook] TATUM_WEBHOOK_SECRET is not set; rejecting unsigned webhook outside local/testing.');
                return false;
            }
            Log::warning('[TatumWebhook] signature validation skipped — TATUM_WEBHOOK_SECRET not configured.');
            return true;
        }

        $signature = $request->header('x-payload-hash')
            ?? $request->header('X-Tatum-Signature')
            ?? $request->header('x-signature')
            ?? '';

        if (empty($signature)) {
            return false;
        }

        $signatureFormat = config('tatum.signature_format', 'hex_sha512');

        $rawHmac = hash_hmac('sha512', $rawBody, $secret, true); // raw binary

        if ($signatureFormat === 'base64_sha512') {
            $expected = base64_encode($rawHmac);
            return hash_equals($expected, $signature);
        }

        // Default: hex
        $expected = bin2hex($rawHmac);
        return hash_equals($expected, strtolower($signature));
    }

    /**
     * Verify the webhook timestamp is within the configured tolerance (300s default).
     * Applies the same window as VerifyProviderWebhook.
     *
     * Header tried: X-Tatum-Signature-Timestamp, X-Timestamp.
     * Missing timestamp: reject in production, accept in local/testing (H5 rule).
     *
     * NEEDS_VERIFICATION: exact header name must be confirmed against Tatum documentation.
     */
    private function verifyTimestamp(Request $request): bool
    {
        $tolerance = (int) config('providers.webhook.timestamp_tolerance_seconds', 300);

        $tsHeader = $request->header('X-Tatum-Signature-Timestamp')
            ?? $request->header('X-Timestamp')
            ?? $request->header('X-Webhook-Timestamp');

        if (empty($tsHeader) || ! is_numeric($tsHeader)) {
            // No timestamp header — accept in dev/test, reject in production.
            Log::debug('[TatumWebhook] missing timestamp header');
            return app()->environment('local', 'testing');
        }

        $diff = abs(time() - (int) $tsHeader);

        return $diff <= $tolerance;
    }

    /**
     * Resolve the Tatum liquidity_providers row.
     * Creates one if it does not exist (see Q-TatumLiquidityProvider design decision).
     */
    private function resolveTatumProvider(): ?LiquidityProvider
    {
        return LiquidityProvider::where('identifier', 'tatum')
            ->where('active', true)
            ->first();
    }

    /**
     * Map route network param to our internal uppercase identifier.
     */
    private function normalizeNetworkIdentifier(string $routeParam): string
    {
        return match ($routeParam) {
            'eth'                  => 'ETH',
            'trc20', 'trx', 'tron' => 'TRON',
            'bsc', 'bep20'         => 'BSC',
            'btc'                  => 'BTC',
            'matic', 'polygon'     => 'POLYGON',
            'sol', 'solana'        => 'SOLANA',
            default                => strtoupper($routeParam),
        };
    }
}
