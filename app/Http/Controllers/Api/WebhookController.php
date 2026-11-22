<?php

namespace App\Http\Controllers\Api;

use App\Jobs\ProcessWebhookEvent;
use App\Models\LiquidityProvider;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * WebhookController — receives, persists, and queues provider webhook events.
 *
 * Security flow (10_security.md):
 *   1. VerifyProviderWebhook middleware verifies signature + timestamp.
 *   2. Raw body is captured before JSON parsing (in middleware).
 *   3. Event is persisted immediately (before processing).
 *   4. Processing is dispatched asynchronously to a queue job.
 *   5. HTTP 200 is returned immediately — the provider does not wait for processing.
 *
 * Idempotency:
 *   The (provider_id, provider_event_id) unique constraint in the database
 *   is the hard idempotency guard. Duplicate webhooks return 200 without
 *   creating a second record or dispatching a second job.
 *
 * Route: POST /v1/webhooks/providers/{provider}
 *   {provider} = provider identifier (e.g. "sandbox", "provider_a")
 *   This route is EXCLUDED from auth:sanctum and maintenance middleware.
 *   It is protected solely by the VerifyProviderWebhook middleware.
 */
class WebhookController
{
    /**
     * POST /v1/webhooks/providers/{provider}
     */
    public function receive(Request $request, string $provider): JsonResponse
    {
        /** @var LiquidityProvider $providerModel */
        $providerModel = $request->attributes->get('webhook_provider');
        $rawBody       = $request->attributes->get('webhook_raw_body', $request->getContent());

        // ── Parse payload ────────────────────────────────────────────────────
        $payload = $request->json()->all();

        if (empty($payload)) {
            Log::warning("Webhook [{$provider}]: empty or non-JSON body received.");
            return response()->json(['message' => 'Empty payload.'], 400);
        }

        // ── Extract event metadata ────────────────────────────────────────────
        // Provider event ID: try common field names
        $providerEventId = $payload['event_id']
            ?? $payload['id']
            ?? $payload['webhook_id']
            ?? null;

        if (empty($providerEventId)) {
            // Generate a synthetic ID from payload hash as fallback
            $providerEventId = hash('sha256', $rawBody);
            Log::warning("Webhook [{$provider}]: no event_id in payload — using payload hash.");
        }

        $eventType = $payload['event_type']
            ?? $payload['type']
            ?? $payload['event']
            ?? 'unknown';

        // ── Persist (idempotent via pre-check to avoid aborting PostgreSQL transaction) ──
        // Pre-check for duplicate before attempting insert, to avoid aborting the
        // PostgreSQL transaction on a unique constraint violation.
        $existing = WebhookEvent::where('provider_id', $providerModel->id)
            ->where('provider_event_id', (string) $providerEventId)
            ->exists();

        if ($existing) {
            Log::info("Webhook [{$provider}]: duplicate event_id '{$providerEventId}' — ignored.");
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $event = WebhookEvent::create([
            'provider_id'       => $providerModel->id,
            'provider_event_id' => (string) $providerEventId,
            'event_type'        => $eventType,
            'payload'           => $payload,
            'raw_body'          => $rawBody,
            'signature'         => $request->header('X-Signature')
                ?? $request->header('X-Webhook-Signature')
                ?? $request->header('X-Signature-256'),
            'status'            => 'received',
        ]);

        // ── Dispatch async processing ─────────────────────────────────────────
        ProcessWebhookEvent::dispatch($event->id);

        Log::info("Webhook [{$provider}]: event #{$event->id} ({$eventType}) queued for processing.");

        // Return 200 immediately — do not make the provider wait
        return response()->json(['received' => true]);
    }
}
