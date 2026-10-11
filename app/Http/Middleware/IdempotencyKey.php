<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * IdempotencyKey — M14 HTTP-layer duplicate request protection.
 *
 * Reads the X-Idempotency-Key header (or idempotency_key body field).
 * Behaviour:
 *   - First request: stores the response in cache keyed by user+key; passes through.
 *   - Duplicate request (key already processed): returns the cached response as-is (200/201).
 *   - In-flight request (processing lock held): returns 409 Conflict.
 *   - No key provided: passes through (the request is not idempotent-protected).
 *
 * Cache TTL: 24 hours (configurable via config('exchange.idempotency_ttl_seconds')).
 *
 * Only applies to mutating endpoints (POST). Registered selectively in routes/api.php.
 *
 * Security: keyed by user_id + idempotency_key so different users cannot
 * interfere with each other's idempotency state.
 */
class IdempotencyKey
{
    private const LOCK_TTL_SECONDS = 30;
    private const LOCK_PREFIX      = 'idempotency:lock:';
    private const RESPONSE_PREFIX  = 'idempotency:response:';

    public function handle(Request $request, Closure $next): Response
    {
        // Only apply to mutating methods
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = $this->extractKey($request);

        if ($key === null) {
            return $next($request); // No idempotency key — pass through
        }

        $userId    = (string) $request->user()->id; // always set — middleware only on auth routes
        $cacheKey  = self::RESPONSE_PREFIX . $userId . ':' . hash('sha256', $key);
        $lockKey   = self::LOCK_PREFIX    . $userId . ':' . hash('sha256', $key);

        // ── Check for cached response (already processed) ─────────────────────
        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            Cache::increment('metrics:idempotency:replays');
            return response()->json(
                $cached['body'],
                $cached['status'],
                array_merge($cached['headers'] ?? [], ['X-Idempotency-Replayed' => 'true']),
            );
        }

        // ── Check for in-flight lock (atomic add — prevents race condition) ─────
        // Cache::add() uses SET NX under Redis, so only one concurrent request
        // can acquire the lock. A plain has()+put() sequence is not atomic.
        if (! Cache::add($lockKey, true, self::LOCK_TTL_SECONDS)) {
            Cache::increment('metrics:idempotency:conflicts');
            return response()->json([
                'code'    => 'IDEMPOTENCY_IN_FLIGHT',
                'message' => 'A request with this idempotency key is currently being processed. Please wait and retry.',
            ], 409, ['Retry-After' => self::LOCK_TTL_SECONDS]);
        }

        try {
            $response = $next($request);
        } finally {
            Cache::forget($lockKey);
        }

        // ── Cache the response for successful/created outcomes ────────────────
        // Only 2xx responses are cached. 4xx/5xx failures are NOT cached so
        // clients can retry after a failure without hitting a stale error.
        // This means idempotency protects duplicate successes, not duplicate failures.
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            $ttl = (int) config('exchange.idempotency_ttl_seconds', 86400); // 24h default

            $responseData = json_decode($response->getContent(), true);

            Cache::put($cacheKey, [
                'body'    => $responseData,
                'status'  => $status,
                'headers' => [],
            ], $ttl);
        }

        return $response;
    }

    private function extractKey(Request $request): ?string
    {
        // Check header first
        $key = $request->header('X-Idempotency-Key');

        if ($key !== null && $key !== '') {
            return trim($key);
        }

        // Fall back to body field
        $bodyKey = $request->input('idempotency_key');

        if ($bodyKey !== null && $bodyKey !== '') {
            return trim((string) $bodyKey);
        }

        return null;
    }
}
