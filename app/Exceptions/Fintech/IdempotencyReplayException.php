<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

/**
 * Thrown by IdempotencyService when a replay is attempted but the conditions
 * for replay are not satisfied.
 *
 * Example: a TRANSIENT-failed record is within its backoff window, so the
 * caller should wait before retrying rather than replaying immediately.
 *
 * FE-M05 (shadow — flag: fintech.idempotency.enabled).
 */
class IdempotencyReplayException extends \RuntimeException
{
    public function __construct(
        public readonly string $key,
        public readonly string $reason,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            "Idempotency replay not allowed for key [{$key}]: {$reason}.",
            $code,
            $previous,
        );
    }
}
