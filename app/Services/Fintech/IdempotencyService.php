<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Exceptions\Fintech\IdempotencyConflictException;
use App\Models\IdempotencyRequest;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * IdempotencyService — FE-M05 (shadow-only).
 *
 * Manages the lifecycle of idempotency-protected operations against the
 * idempotency_requests table. All writes are serialised through this class.
 *
 * Feature flag: config('fintech.idempotency.enabled', false).
 * While false the service is instantiated and callable but no route is
 * wired to IdempotencyMiddleware, so no live traffic reaches these paths.
 *
 * Config keys consumed:
 *   fintech.idempotency.ttl_days                 (default 7)
 *   fintech.idempotency.transient_backoff_seconds (default 60)
 *
 * No floats anywhere: amounts are never stored here. All comparisons on
 * time are Carbon-based integer-second arithmetic.
 */
final class IdempotencyService
{
    // ─────────────────────────────────────────────────────────────────────────
    // begin
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Begin (or resume) an idempotency-protected operation.
     *
     * Returns one of four statuses:
     *   'new'                — fresh insert; caller should proceed with the operation.
     *   'concurrent_duplicate' — another request with the same key is in-flight
     *                           OR the transient backoff has not elapsed; caller
     *                           should return 409 and ask the client to retry later.
     *   'completed'          — the operation already succeeded; caller should
     *                           return the stored response_snapshot.
     *   'replay'             — a TRANSIENT-failed record was reset to PROCESSING;
     *                           caller should proceed with the operation again.
     *
     * @param  int     $actorId
     * @param  string  $actorType
     * @param  string  $operationType
     * @param  string  $key            Client-supplied idempotency key.
     * @param  string  $fingerprint    SHA-256 hex of the canonical request payload.
     * @param  Carbon  $expiresAt      Absolute expiry for this record.
     * @return array{status: string, record: IdempotencyRequest}
     *
     * @throws IdempotencyConflictException  Fingerprint mismatch or permanent failure.
     */
    public function begin(
        int $actorId,
        string $actorType,
        string $operationType,
        string $key,
        string $fingerprint,
        Carbon $expiresAt,
    ): array {
        return DB::transaction(function () use (
            $actorId, $actorType, $operationType, $key, $fingerprint, $expiresAt,
        ): array {
            // ── 1. Attempt fresh INSERT via nested transaction (SAVEPOINT) ────
            // PostgreSQL marks the outer transaction aborted when a constraint
            // violation occurs; wrapping the INSERT in a nested transaction
            // (which Laravel translates to SAVEPOINT/RELEASE SAVEPOINT) lets
            // the outer transaction continue when we catch the exception.
            $insertedRecord = null;
            try {
                $insertedRecord = DB::transaction(function () use (
                    $actorId, $actorType, $operationType, $key, $fingerprint, $expiresAt,
                ): IdempotencyRequest {
                    return IdempotencyRequest::create([
                        'actor_id'            => $actorId,
                        'actor_type'          => $actorType,
                        'operation_type'      => $operationType,
                        'idempotency_key'     => $key,
                        'request_fingerprint' => $fingerprint,
                        'status'              => IdempotencyRequest::STATUS_PROCESSING,
                        'created_at'          => now(),
                        'expires_at'          => $expiresAt,
                    ]);
                });
            } catch (QueryException $e) {
                // Unique constraint violation → key already exists. Fall through.
                if (! $this->isUniqueViolation($e)) {
                    throw $e;
                }
            }

            if ($insertedRecord !== null) {
                $record = $insertedRecord;

                Log::debug('idempotency.begin.new', [
                    'id'             => $record->id,
                    'actor_id'       => $actorId,
                    'operation_type' => $operationType,
                    'key'            => $key,
                ]);

                return ['status' => 'new', 'record' => $record];
            }

            // ── 2. Conflict: SELECT existing row FOR UPDATE ───────────────────
            $existing = IdempotencyRequest::where('actor_id', $actorId)
                ->where('actor_type', $actorType)
                ->where('operation_type', $operationType)
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->firstOrFail();

            // ── 3. Fingerprint mismatch ───────────────────────────────────────
            if (! hash_equals($existing->request_fingerprint, $fingerprint)) {
                throw new IdempotencyConflictException($key, 'fingerprint mismatch', $existing->status);
            }

            // ── 4. PROCESSING (concurrent duplicate) ─────────────────────────
            if ($existing->status === IdempotencyRequest::STATUS_PROCESSING) {
                Log::info('idempotency.begin.concurrent_duplicate', [
                    'id'  => $existing->id,
                    'key' => $key,
                ]);

                return ['status' => 'concurrent_duplicate', 'record' => $existing];
            }

            // ── 5. COMPLETED (cached response available) ──────────────────────
            if ($existing->status === IdempotencyRequest::STATUS_COMPLETED) {
                Log::info('idempotency.begin.completed', [
                    'id'  => $existing->id,
                    'key' => $key,
                ]);

                return ['status' => 'completed', 'record' => $existing];
            }

            // ── 6 & 7. FAILED ─────────────────────────────────────────────────
            if ($existing->status === IdempotencyRequest::STATUS_FAILED) {
                if ($existing->error_type === IdempotencyRequest::ERROR_PERMANENT) {
                    throw new IdempotencyConflictException($key, 'permanent failure', 'FAILED');
                }

                // TRANSIENT: check backoff window.
                $backoffSeconds = (int) config('fintech.idempotency.transient_backoff_seconds', 60);
                $retryAfter     = $existing->created_at->addSeconds($backoffSeconds);

                if (now()->gte($retryAfter)) {
                    // Past backoff — reset to PROCESSING so the caller can retry.
                    $refreshed = $this->replay($existing);

                    Log::info('idempotency.begin.replay', [
                        'id'  => $refreshed->id,
                        'key' => $key,
                    ]);

                    return ['status' => 'replay', 'record' => $refreshed];
                }

                // Within backoff — tell the caller to wait.
                Log::info('idempotency.begin.transient_backoff', [
                    'id'          => $existing->id,
                    'key'         => $key,
                    'retry_after' => $retryAfter->toIso8601String(),
                ]);

                return ['status' => 'concurrent_duplicate', 'record' => $existing];
            }

            // ── 8. EXPIRED — treat as new ─────────────────────────────────────
            if ($existing->status === IdempotencyRequest::STATUS_EXPIRED) {
                $existing->delete();

                $record = IdempotencyRequest::create([
                    'actor_id'            => $actorId,
                    'actor_type'          => $actorType,
                    'operation_type'      => $operationType,
                    'idempotency_key'     => $key,
                    'request_fingerprint' => $fingerprint,
                    'status'              => IdempotencyRequest::STATUS_PROCESSING,
                    'created_at'          => now(),
                    'expires_at'          => $expiresAt,
                ]);

                Log::info('idempotency.begin.expired_replaced', [
                    'id'  => $record->id,
                    'key' => $key,
                ]);

                return ['status' => 'new', 'record' => $record];
            }

            // Should never be reached.
            Log::error('idempotency.begin.unknown_status', [
                'id'     => $existing->id,
                'status' => $existing->status,
                'key'    => $key,
            ]);

            return ['status' => 'concurrent_duplicate', 'record' => $existing];
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // complete
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Mark a PROCESSING record as COMPLETED and store the response.
     *
     * @param  int          $id               idempotency_requests.id
     * @param  string|null  $resultReference  Opaque resource reference (e.g. 'withdrawal:42').
     * @param  mixed        $responseSnapshot Response body; arrays are JSON-encoded.
     */
    public function complete(int $id, ?string $resultReference, mixed $responseSnapshot): void
    {
        $snapshot = is_array($responseSnapshot) ? $responseSnapshot : $responseSnapshot;

        IdempotencyRequest::where('id', $id)->update([
            'status'            => IdempotencyRequest::STATUS_COMPLETED,
            'result_reference'  => $resultReference,
            'response_snapshot' => $snapshot,
            'completed_at'      => now(),
        ]);

        Log::debug('idempotency.complete', ['id' => $id]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // fail
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Mark a PROCESSING record as FAILED.
     *
     * @param  int     $id         idempotency_requests.id
     * @param  string  $errorType  'TRANSIENT'|'PERMANENT'
     * @param  string  $reason     Human-readable failure reason.
     */
    public function fail(int $id, string $errorType, string $reason): void
    {
        IdempotencyRequest::where('id', $id)->update([
            'status'            => IdempotencyRequest::STATUS_FAILED,
            'error_type'        => $errorType,
            'response_snapshot' => ['reason' => $reason],
            'completed_at'      => now(),
        ]);

        Log::debug('idempotency.fail', ['id' => $id, 'error_type' => $errorType]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // replay
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Reset a FAILED (TRANSIENT) record to PROCESSING so the operation can be
     * retried. Must be called inside an existing transaction with the row locked.
     *
     * @param  IdempotencyRequest  $record  The locked record to reset.
     * @return IdempotencyRequest           The refreshed record.
     */
    public function replay(IdempotencyRequest $record): IdempotencyRequest
    {
        $record->update([
            'status'            => IdempotencyRequest::STATUS_PROCESSING,
            'result_reference'  => null,
            'response_snapshot' => null,
            'error_type'        => null,
            'completed_at'      => null,
        ]);

        return $record->refresh();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns true when the QueryException is a unique-constraint violation.
     * Covers PostgreSQL (23505) and MySQL (1062).
     */
    private function isUniqueViolation(QueryException $e): bool
    {
        $code = $e->errorInfo[0] ?? $e->getCode();

        // PostgreSQL SQLSTATE 23505, MySQL 1062.
        return $code === '23505' || (int) $code === 1062;
    }
}
