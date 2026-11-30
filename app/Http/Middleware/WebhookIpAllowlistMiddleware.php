<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * WebhookIpAllowlistMiddleware — rejects webhook deliveries from IPs not in
 * a per-provider allowlist.
 *
 * Config key: webhook_security.providers.<provider>.allowed_ips (array)
 *   OR:        providers.ip_allowlist.providers.<provider> (array)
 *
 * Both config paths are checked; webhook_security takes precedence.
 *
 * Usage:
 *   ->middleware('webhook.ip_allowlist:tatum')
 *   ->middleware('webhook.ip_allowlist:changenow')
 *
 * Behaviour:
 *   - If the allowlist for the provider is empty: pass through (disabled).
 *   - If the request IP is in the list (CIDR notation supported): pass through.
 *   - Otherwise: return 403 {error: 'ip_not_allowed'}.
 *
 * FE-M06 Section B — step 5.
 */
class WebhookIpAllowlistMiddleware
{
    public function handle(Request $request, Closure $next, string $provider = ''): Response
    {
        $allowedIps = $this->resolveAllowlist($provider);

        // Empty list = feature disabled for this provider
        if (empty($allowedIps)) {
            return $next($request);
        }

        $clientIp = $request->ip() ?? '';

        if (IpUtils::checkIp($clientIp, $allowedIps)) {
            return $next($request);
        }

        return response()->json(['error' => 'ip_not_allowed'], 403);
    }

    /**
     * Resolve the IP allowlist for the given provider identifier.
     *
     * Checks webhook_security.providers.<provider>.allowed_ips first,
     * then falls back to providers.ip_allowlist.providers.<provider>.
     */
    private function resolveAllowlist(string $provider): array
    {
        if (empty($provider)) {
            return [];
        }

        // Primary config path: config/webhook_security.php
        $primary = config("webhook_security.providers.{$provider}.allowed_ips", null);
        if (is_array($primary)) {
            return $primary;
        }

        // Fallback config path: config/providers.php ip_allowlist section
        $fallback = config("providers.ip_allowlist.providers.{$provider}", null);
        if (is_array($fallback)) {
            return $fallback;
        }

        return [];
    }
}
