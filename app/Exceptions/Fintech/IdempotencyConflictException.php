<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

/**
 * Thrown by IdempotencyService when a request arrives with the same
 * idempotency key but cannot be safely replayed.
 *
 * Two trigger conditions:
 *   1. Fingerprint mismatch — the new request's payload hash differs from the
 *      stored hash for the same key. This indicates the caller sent a different
 *      operation under a recycled key, which is a client programming error.
 *   2. Permanent failure — the previous attempt for this key failed with
 *      error_type=PERMANENT. The operation cannot be retried under the same key.
 *
 * FE-M05 (shadow — flag: fintech.idempotency.enabled).
 */
class IdempotencyConflictException extends \RuntimeException
{
    public function __construct(
        public readonly string $key,
        public readonly string $reason,
        public readonly string $existingStatus,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            "Idempotency conflict for key [{$key}]: {$reason} (existing status: {$existingStatus}).",
            $code,
            $previous,
        );
    }
}
