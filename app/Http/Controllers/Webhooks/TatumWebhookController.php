<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\RecordBlockchainDeposit;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\TatumWebhookSubscription;
use App\Services\Blockchain\BlockchainScannerManager;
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
 *   1. HMAC-SHA256 signature validation (X-Tatum-Signature header).
 *   2. Network identifier sanity check (must be in supported list).
 *   3. Deposit address must belong to a known awaiting_deposit order.
 *
 * Idempotency:
 *   Duplicate webhooks for the same tx_hash + network are silently accepted (200)
 *   because RecordBlockchainDeposit upserts by (tx_hash, network_identifier).
 *   We additionally check BlockchainDeposit for an existing "confirmed" record
 *   and skip dispatching if the order is already terminal.
 *
 * Design rules (matching existing WebhookController pattern):
 *   - Return 200 immediately — never block on processing.
 *   - Never reject with 4xx unless signature is invalid (Tatum would retry forever).
 *   - All state changes happen in the queued RecordBlockchainDeposit job.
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

        // ── 1. Signature validation ───────────────────────────────────────────
        if (! $this->verifySignature($request)) {
            Log::warning("[TatumWebhook] invalid signature for network={$network}", [
                'ip' => $request->ip(),
            ]);
            // Return 401 — Tatum will retry with the correct signature or alert.
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // ── 2. Network sanity check ───────────────────────────────────────────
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

        // ── 3. Normalize ──────────────────────────────────────────────────────
        $tx = $manager->normalizeWebhook($payload, $networkIdentifier);

        if (! $tx) {
            Log::info("[TatumWebhook] payload not a relevant incoming transfer, ignoring.", [
                'network' => $networkIdentifier,
                'type'    => $payload['type'] ?? 'unknown',
            ]);
            return response()->json(['message' => 'OK — not a relevant transfer.'], 200);
        }

        Log::info("[TatumWebhook] received tx={$tx->txHash} amount={$tx->amount} {$tx->assetSymbol} on {$tx->network} to={$tx->toAddress}");

        // ── 4. Find the order by deposit address ──────────────────────────────
        $order = Order::where('deposit_address', $tx->toAddress)
            ->whereIn('status', ['awaiting_deposit', 'deposit_detected'])
            ->first();

        if (! $order) {
            // Could be a subscription for a now-completed order, or wrong address
            Log::info("[TatumWebhook] no active order found for deposit_address={$tx->toAddress} — ignoring.");
            return response()->json(['message' => 'OK — no matching order.'], 200);
        }

        // ── 5. Skip failed transactions ───────────────────────────────────────
        if (! $tx->isSuccessful) {
            Log::info("[TatumWebhook] tx={$tx->txHash} is marked failed — ignoring.");
            return response()->json(['message' => 'OK — failed transaction ignored.'], 200);
        }

        // ── 6. Deduplication guard ────────────────────────────────────────────
        $existingDeposit = BlockchainDeposit::where('tx_hash', $tx->txHash)
            ->where('network_identifier', $networkIdentifier)
            ->where('status', 'confirmed')
            ->exists();

        if ($existingDeposit && $order->isTerminal()) {
            Log::info("[TatumWebhook] tx={$tx->txHash} already confirmed and order is terminal — skipping.");
            return response()->json(['message' => 'OK — already processed.'], 200);
        }

        // ── 7. Dispatch RecordBlockchainDeposit ───────────────────────────────
        RecordBlockchainDeposit::dispatch(
            $order->id,
            $tx->txHash,
            $tx->amount,
            $tx->confirmations,
            $tx->network,
            $tx->assetSymbol,
            $tx->rawData,
        );

        // Update subscription last-polled timestamp (avoid redundant reconciliation)
        TatumWebhookSubscription::where('order_id', $order->id)
            ->where('network_identifier', $networkIdentifier)
            ->update(['last_polled_at' => now()]);

        Log::info("[TatumWebhook] dispatched RecordBlockchainDeposit for order #{$order->id} tx={$tx->txHash}");

        return response()->json(['message' => 'OK'], 200);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Verify the X-Tatum-Signature HMAC-SHA256 header.
     *
     * Tatum signs the raw request body with the webhook HMAC secret.
     * @see https://docs.tatum.io/docs/webhook-signatures
     */
    private function verifySignature(Request $request): bool
    {
        $secret = config('tatum.webhook_secret');

        // If no secret is configured, skip validation (dev/testnet only)
        if (empty($secret)) {
            // FE-M00.1 H5: unsigned is accepted only when APP_ENV is exactly local or testing.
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

        $rawBody = $request->getContent();
        $expected = hash_hmac('sha512', $rawBody, $secret);

        return hash_equals($expected, strtolower($signature));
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
