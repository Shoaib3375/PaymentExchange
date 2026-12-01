<?php

namespace App\Services\Providers;

/**
 * RetryPolicy — classifies provider operations as idempotent or non-idempotent.
 *
 * FE-M06: Section 3.2 — Retry Policy.
 *
 * Rules:
 *   - Non-idempotent writes (createExecution, cancelExecution) are NEVER auto-retried.
 *   - Idempotent reads (getQuote, getExecutionStatus, etc.) can be retried up to max_attempts.
 *   - The RetryPolicy is consulted by ProviderHttpClient before each retry attempt.
 *   - The list of non-idempotent operations is explicit; anything not on the list
 *     is treated as idempotent (safe to retry).
 */
class RetryPolicy
{
    /**
     * Operations that are non-idempotent and must NEVER be auto-retried.
     * A retry on these operations risks creating duplicate provider-side executions.
     */
    private const NON_IDEMPOTENT_OPERATIONS = [
        'createExecution',
        'cancelExecution',
        'createTransaction',    // M06 adapter interface alias
        'requestCancellation',  // M06 adapter interface alias
        'lockQuote',            // Locking a quote twice creates duplicate locks
    ];

    /**
     * Whether an operation is safe to retry automatically.
     *
     * @param  string  $operation  Operation name as used in ProviderResponse.operation
     */
    public function isIdempotent(string $operation): bool
    {
        return ! in_array($operation, self::NON_IDEMPOTENT_OPERATIONS, true);
    }

    /**
     * Maximum number of attempts (including the first) for an operation.
     *
     * Non-idempotent operations always return 1 — the first attempt is authoritative.
     * Idempotent operations use the configured max (default 3).
     */
    public function maxAttempts(string $operation): int
    {
        if (! $this->isIdempotent($operation)) {
            return 1;
        }

        return (int) config('providers.http.retry_max_attempts', 3);
    }

    /**
     * Calculate the sleep duration in milliseconds for a retry attempt.
     *
     * Uses full-jitter exponential backoff (AWS whitepaper standard):
     *   sleep = random(0, min(cap, base * 2^attempt))
     *
     * @param  int  $attempt   0-indexed retry count (0 = first retry after first failure)
     * @return int             Milliseconds to sleep before the next attempt
     */
    public function backoffMs(int $attempt): int
    {
        $base = (int) config('providers.http.retry_base_ms', 1000);
        $cap  = (int) config('providers.http.retry_cap_ms', 30000);

        // Full-jitter exponential backoff: random(0, min(cap, base * 2^attempt))
        $exponential = min($cap, $base * (2 ** $attempt));

        return mt_rand(0, (int) $exponential);
    }

    /**
     * Whether a 429 Too Many Requests response should be retried.
     *
     * 429s are ALWAYS treated as transient for idempotent operations.
     * For non-idempotent operations, a 429 that arrived before the
     * provider accepted the request is a clean failure (safe to surface).
     *
     * This method does not distinguish whether bytes were sent — that
     * distinction is handled by ProviderExecutionGuard for create operations.
     */
    public function shouldRetryOn429(string $operation): bool
    {
        return $this->isIdempotent($operation);
    }

    /**
     * Whether a 5xx server error should increment the consecutive_failures counter.
     *
     * 429 is NOT a health failure — rate limiting is not an indicator of
     * provider degradation. All other 4xx/5xx are counted.
     */
    public function countsAsHealthFailure(int $httpStatus): bool
    {
        return $httpStatus !== 429;
    }

    /**
     * Backoff seconds to use for a 429 response.
     *
     * Reads the Retry-After header value when provided; falls back to the
     * configured rate limit backoff.
     *
     * @param  int|null  $retryAfterSeconds  Value from the Retry-After header, or null.
     * @return int                           Seconds to wait.
     */
    public function rateLimitBackoffSeconds(?int $retryAfterSeconds): int
    {
        $cap = (int) config('providers.http.retry_cap_ms', 30000) / 1000;

        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            return min($retryAfterSeconds, $cap);
        }

        return (int) config('providers.http.rate_limit_backoff_seconds', 60);
    }
}
