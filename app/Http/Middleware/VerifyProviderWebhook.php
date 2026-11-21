<?php

namespace App\Http\Middleware;

use App\Models\LiquidityProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies provider webhook authenticity before the controller runs.
 *
 * Per 10_security.md webhook security checklist:
 *   1. Verify HMAC signature using the provider's webhook_secret.
 *   2. Verify timestamp is within tolerance window (replay protection).
 *   3. Event ID uniqueness is enforced at the DB level (unique constraint).
 *
 * This middleware reads the raw body before it is consumed by the framework,
 * stores it on the request for use by the controller, and rejects requests
 * that fail signature or timestamp checks with 401/400.
 *
 * IMPORTANT: If the provider does not include a signature header, the request
 * is rejected unless PROVIDER_SANDBOX_ENABLED=true (dev mode only).
 */
class VerifyProviderWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $providerIdentifier = $request->route('provider');

        $provider = LiquidityProvider::where('identifier', $providerIdentifier)
            ->where('active', true)
            ->first();

        if (! $provider) {
            Log::warning("Webhook: unknown or inactive provider '{$providerIdentifier}'");
            return response()->json(['message' => 'Unknown provider.'], 404);
        }

        // Store the raw body on the request so the controller can persist it
        $rawBody = $request->getContent();
        $request->attributes->set('webhook_raw_body', $rawBody);
        $request->attributes->set('webhook_provider', $provider);

        // ── Signature verification ───────────────────────────────────────────
        // In development with sandbox, skip signature check if no secret configured.
        // FE-M00.1 H5: the unsigned sandbox path exists only when APP_ENV is exactly local or testing.
        $isSandbox = $provider->identifier === 'sandbox'
            && (bool) config('providers.sandbox.enabled', false)
            && app()->environment('local', 'testing');

        $webhookSecret = $this->resolveWebhookSecret($providerIdentifier);

        if (! $isSandbox || $webhookSecret !== '') {
            if (! $this->verifySignature($request, $rawBody, $webhookSecret, $providerIdentifier)) {
                Log::warning("Webhook: signature verification failed for provider '{$providerIdentifier}'");
                return response()->json(['message' => 'Webhook signature invalid.'], 401);
            }
        }

        // ── Timestamp replay protection ──────────────────────────────────────
        if (! $isSandbox) {
            if (! $this->verifyTimestamp($request, $providerIdentifier)) {
                Log::warning("Webhook: timestamp out of tolerance for provider '{$providerIdentifier}'");
                return response()->json(['message' => 'Webhook timestamp out of tolerance.'], 400);
            }
        }

        return $next($request);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Verify HMAC-SHA256 signature.
     *
     * Providers typically send:
     *   X-Signature: sha256=<hex>
     *   X-Webhook-Signature: <hex>
     *   X-Signature-256: <hex>
     *
     * The exact header and format is provider-specific. Adapters should
     * document their signature header; this implementation tries common patterns.
     */
    private function verifySignature(
        Request $request,
        string $rawBody,
        string $secret,
        string $providerIdentifier,
    ): bool {
        if (empty($secret)) {
            // No secret configured — cannot verify; reject for safety
            Log::error("Webhook: no secret configured for provider '{$providerIdentifier}' — rejecting.");
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        // Try common signature header formats
        $candidates = [
            $request->header('X-Signature'),
            $request->header('X-Webhook-Signature'),
            $request->header('X-Signature-256'),
        ];

        foreach ($candidates as $candidate) {
            if (empty($candidate)) {
                continue;
            }

            // Strip "sha256=" prefix if present
            if (str_starts_with($candidate, 'sha256=')) {
                $candidate = substr($candidate, strlen('sha256='));
            }

            if (hash_equals($expected, strtolower($candidate))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify the webhook timestamp is within the configured tolerance.
     * The timestamp may come from:
     *   X-Timestamp  (Unix epoch seconds)
     *   X-Webhook-Timestamp
     */
    private function verifyTimestamp(Request $request, string $providerIdentifier): bool
    {
        $tolerance = (int) config('providers.webhook.timestamp_tolerance_seconds', 300);

        $tsHeader = $request->header('X-Timestamp')
            ?? $request->header('X-Webhook-Timestamp');

        if (empty($tsHeader) || ! is_numeric($tsHeader)) {
            // No timestamp header — cannot verify; accept in non-production for
            // providers that don't send timestamps, reject for production providers.
            // Log a warning either way.
            Log::warning("Webhook: missing timestamp header for provider '{$providerIdentifier}'");
            return app()->environment('local', 'testing'); // pass in dev, fail in production
        }

        $diff = abs(time() - (int) $tsHeader);

        return $diff <= $tolerance;
    }

    /**
     * Resolve the webhook secret for a provider.
     * Currently reads from config; in production use a secrets manager.
     */
    private function resolveWebhookSecret(string $providerIdentifier): string
    {
        return (string) config("providers.{$providerIdentifier}.webhook_secret", '');
    }
}
