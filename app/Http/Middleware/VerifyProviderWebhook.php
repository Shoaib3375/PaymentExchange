<?php

namespace App\Http\Middleware;

use App\Models\LiquidityProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Verifies provider webhook authenticity before the controller runs.
 *
 * Per 10_security.md webhook security checklist:
 *   1. IP allowlist check (enabled=false by default; records received_ip when disabled).
 *   2. Verify HMAC signature using per-provider header and algorithm config.
 *   3. Verify timestamp is within tolerance window (replay protection).
 *   4. Event ID uniqueness is enforced at the DB level (unique constraint).
 *
 * FE-M06 changes:
 *   - Per-provider webhook_header config key (default X-Signature).
 *   - Dispatches to hmac_sha256 or rsa_sha256 path based on webhook_algo config key.
 *   - IP allowlist check (enabled=false by default; store received_ip on request attributes).
 *   - Stores received_ip and signature_algo on request attributes for controllers.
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

        // ── IP allowlist check (FE-M06) ──────────────────────────────────────
        $receivedIp = $request->ip();
        $request->attributes->set('webhook_received_ip', $receivedIp);

        $allowlistEnabled = (bool) config('providers.ip_allowlist.enabled', false);

        if ($allowlistEnabled) {
            $providerCidrs = config("providers.ip_allowlist.providers.{$providerIdentifier}", []);
            if (! empty($providerCidrs) && ! $this->ipIsAllowed($receivedIp, $providerCidrs)) {
                Log::warning("Webhook: IP {$receivedIp} not in allowlist for provider '{$providerIdentifier}'");
                return response()->json(['message' => 'Webhook IP not allowed.'], 401);
            }
        }

        // ── Signature verification ───────────────────────────────────────────
        $isSandbox = $provider->identifier === 'sandbox'
            && (bool) config('providers.sandbox.enabled', false)
            && app()->environment('local', 'testing');

        $webhookSecret = $this->resolveWebhookSecret($providerIdentifier);
        $webhookAlgo   = $this->resolveWebhookAlgo($providerIdentifier);

        // Store algo on request attributes for controller use
        $request->attributes->set('webhook_signature_algo', $webhookAlgo);

        if (! $isSandbox || $webhookSecret !== '') {
            if (! $this->verifySignature($request, $rawBody, $webhookSecret, $providerIdentifier, $webhookAlgo)) {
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
     * Verify signature using the configured algorithm for this provider.
     *
     * Supported algorithms:
     *   hmac_sha256 (default) — HMAC-SHA256
     *   rsa_sha256            — RSA-SHA256 (requires webhook_public_key config)
     */
    private function verifySignature(
        Request $request,
        string $rawBody,
        string $secret,
        string $providerIdentifier,
        string $algo,
    ): bool {
        if ($algo === 'rsa_sha256') {
            return $this->verifyRsaSha256($request, $rawBody, $providerIdentifier);
        }

        // Default: hmac_sha256
        return $this->verifyHmacSha256($request, $rawBody, $secret, $providerIdentifier);
    }

    /**
     * Verify HMAC-SHA256 signature.
     *
     * Reads the per-provider webhook_header config key (default X-Signature).
     * Also tries X-Webhook-Signature and X-Signature-256 as fallbacks for providers
     * that don't yet have an explicit config entry.
     */
    private function verifyHmacSha256(
        Request $request,
        string $rawBody,
        string $secret,
        string $providerIdentifier,
    ): bool {
        if (empty($secret)) {
            Log::error("Webhook: no secret configured for provider '{$providerIdentifier}' — rejecting.");
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        // Per-provider header first, then common fallbacks
        $primaryHeader = config("providers.{$providerIdentifier}.webhook_header", 'X-Signature');
        $candidates    = array_unique(array_filter([
            $request->header($primaryHeader),
            $request->header('X-Signature'),
            $request->header('X-Webhook-Signature'),
            $request->header('X-Signature-256'),
        ]));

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
     * Verify RSA-SHA256 signature.
     *
     * NEEDS_VERIFICATION: Changelly uses RSA for outbound requests; whether it uses
     * the same scheme for webhook deliveries must be confirmed from their documentation.
     * Uses webhook_public_key config key.
     */
    private function verifyRsaSha256(
        Request $request,
        string $rawBody,
        string $providerIdentifier,
    ): bool {
        $publicKeyPem = (string) config("providers.{$providerIdentifier}.webhook_public_key", '');

        if (empty($publicKeyPem)) {
            Log::error("Webhook: no RSA public key configured for provider '{$providerIdentifier}' — rejecting.");
            return false;
        }

        $primaryHeader = config("providers.{$providerIdentifier}.webhook_header", 'X-Signature');
        $signatureB64  = $request->header($primaryHeader)
            ?? $request->header('X-Signature')
            ?? '';

        if (empty($signatureB64)) {
            return false;
        }

        $signatureRaw = base64_decode($signatureB64, strict: true);
        if ($signatureRaw === false) {
            return false;
        }

        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            Log::error("Webhook: invalid RSA public key for provider '{$providerIdentifier}'");
            return false;
        }

        return openssl_verify($rawBody, $signatureRaw, $key, OPENSSL_ALGO_SHA256) === 1;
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
            Log::warning("Webhook: missing timestamp header for provider '{$providerIdentifier}'");
            return app()->environment('local', 'testing'); // pass in dev, fail in production
        }

        $diff = abs(time() - (int) $tsHeader);

        return $diff <= $tolerance;
    }

    /**
     * Resolve the webhook secret for a provider.
     */
    private function resolveWebhookSecret(string $providerIdentifier): string
    {
        return (string) config("providers.{$providerIdentifier}.webhook_secret", '');
    }

    /**
     * Resolve the webhook signing algorithm for a provider.
     * Reads per-provider webhook_algo config key; defaults to 'hmac_sha256'.
     */
    private function resolveWebhookAlgo(string $providerIdentifier): string
    {
        return (string) config("providers.{$providerIdentifier}.webhook_algo", 'hmac_sha256');
    }

    /**
     * Check if an IP address is in the allowed CIDR list.
     */
    private function ipIsAllowed(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (IpUtils::checkIp($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }
}
