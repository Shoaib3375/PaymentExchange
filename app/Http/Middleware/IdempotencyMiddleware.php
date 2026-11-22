<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\Fintech\IdempotencyConflictException;
use App\Models\IdempotencyRequest;
use App\Services\Fintech\IdempotencyService;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * IdempotencyMiddleware — FE-M05 (shadow-only).
 *
 * Database-backed idempotency layer for financial operations.
 * Reads the Idempotency-Key header; passes through if the header is absent
 * (idempotency protection is opt-in per route).
 *
 * Behaviour:
 *   Header absent        → pass through (not an idempotent-protected call).
 *   status=new/replay    → pass to controller; call complete() or fail() after.
 *   status=completed     → return stored response_snapshot as HTTP 200 without
 *                          hitting the controller.
 *   status=concurrent    → return HTTP 409 (retry after a moment).
 *   conflict exception   → return HTTP 422 (fingerprint mismatch / permanent failure).
 *
 * Feature flag: config('fintech.idempotency.enabled', false).
 * While false the alias 'fintech.idempotency' is registered in bootstrap/app.php
 * but no route applies it, so this middleware is never executed in production.
 *
 * PROTECTED MODULE: Guest Exchange is unaffected (no route in GuestExchange
 * controllers will use this middleware).
 *
 * Registration: alias 'fintech.idempotency' (see bootstrap/app.php).
 * NOT added to any route group or specific route in routes/api.php or routes/web.php.
 */
class IdempotencyMiddleware
{
    private const HEADER_KEY = 'Idempotency-Key';

    public function __construct(private readonly IdempotencyService $service) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER_KEY);

        // ── Pass through when no key is provided ──────────────────────────────
        if ($key === null || $key === '') {
            return $next($request);
        }

        $key = trim($key);

        // ── Actor resolution ──────────────────────────────────────────────────
        /** @var \App\Models\User $user */
        $user      = Auth::user();
        $actorId   = (int) $user->id;
        $actorType = $user::class;

        // ── Fingerprint ───────────────────────────────────────────────────────
        $fingerprint = hash('sha256', (string) json_encode([
            'method' => $request->method(),
            'path'   => $request->path(),
            'body'   => $request->all(),
        ]));

        // ── Operation type (default: HTTP method + path segment) ──────────────
        $operationType = $request->route()?->getName()
            ?? ($request->method() . ':' . $request->path());

        // ── TTL ───────────────────────────────────────────────────────────────
        $ttlDays  = (int) config('fintech.idempotency.ttl_days', 7);
        $expiresAt = Carbon::now()->addDays($ttlDays);

        // ── begin() ───────────────────────────────────────────────────────────
        try {
            $result = $this->service->begin(
                $actorId,
                $actorType,
                $operationType,
                $key,
                $fingerprint,
                $expiresAt,
            );
        } catch (IdempotencyConflictException $e) {
            Log::warning('idempotency.middleware.conflict', [
                'key'    => $key,
                'reason' => $e->reason,
            ]);

            return response()->json([
                'code'    => 'IDEMPOTENCY_CONFLICT',
                'message' => $e->getMessage(),
            ], 422);
        }

        /** @var IdempotencyRequest $record */
        $record = $result['record'];
        $status = $result['status'];

        // ── Completed: return stored snapshot without hitting the controller ──
        if ($status === 'completed') {
            Log::info('idempotency.middleware.replay', ['id' => $record->id, 'key' => $key]);

            return response()->json(
                $record->response_snapshot,
                200,
                ['X-Idempotency-Replayed' => 'true'],
            );
        }

        // ── Concurrent duplicate: tell the client to retry ────────────────────
        if ($status === 'concurrent_duplicate') {
            return response()->json([
                'code'    => 'IDEMPOTENCY_CONCURRENT',
                'message' => 'Concurrent duplicate request — retry after a moment.',
            ], 409);
        }

        // ── New or replay: pass to controller and persist outcome ─────────────
        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (\Throwable $e) {
            // Any unhandled exception is a transient failure unless we know better.
            $this->service->fail($record->id, IdempotencyRequest::ERROR_TRANSIENT, $e->getMessage());
            throw $e;
        }

        $httpStatus = $response->getStatusCode();

        if ($httpStatus >= 200 && $httpStatus < 300) {
            $body = json_decode((string) $response->getContent(), true);
            $this->service->complete($record->id, null, $body);
        } else {
            // 4xx/5xx: treat client errors as permanent, server errors as transient.
            $errorType = $httpStatus >= 500
                ? IdempotencyRequest::ERROR_TRANSIENT
                : IdempotencyRequest::ERROR_PERMANENT;

            $body   = json_decode((string) $response->getContent(), true);
            $reason = is_array($body) ? ($body['message'] ?? (string) $httpStatus) : (string) $httpStatus;

            $this->service->fail($record->id, $errorType, $reason);
        }

        return $response;
    }
}
