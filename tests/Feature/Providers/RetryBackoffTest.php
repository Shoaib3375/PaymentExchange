<?php

namespace Tests\Feature\Providers;

use App\Services\Providers\RetryPolicy;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: Retry and backoff policy tests.
 *
 * Tests:
 *   - 429 is handled for idempotent operations
 *   - Non-idempotent writes are not auto-retried (maxAttempts = 1)
 *   - Exponential backoff with jitter stays within configured bounds
 *   - 429 is not counted as a health failure
 *
 */
#[Group('m06')]
class RetryBackoffTest extends TestCase
{
    private RetryPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new RetryPolicy();
    }

    /**
     * @test
     * Non-idempotent operations return maxAttempts = 1 (never retried).
     */
    public function test_non_idempotent_operations_have_max_one_attempt(): void
    {
        $nonIdempotent = [
            'createExecution',
            'cancelExecution',
            'createTransaction',
            'requestCancellation',
            'lockQuote',
        ];

        foreach ($nonIdempotent as $operation) {
            $this->assertSame(
                1,
                $this->policy->maxAttempts($operation),
                "{$operation} must have maxAttempts = 1",
            );

            $this->assertFalse(
                $this->policy->isIdempotent($operation),
                "{$operation} must not be idempotent",
            );
        }
    }

    /**
     * @test
     * Idempotent operations return maxAttempts from config (default 3).
     */
    public function test_idempotent_operations_allow_multiple_attempts(): void
    {
        config(['providers.http.retry_max_attempts' => 3]);

        $idempotent = [
            'getCurrencies',
            'getPairs',
            'getQuote',
            'getExecutionStatus',
            'getDepositInstructions',
            'getSettlementStatus',
            'findByClientReference',
        ];

        foreach ($idempotent as $operation) {
            $this->assertSame(
                3,
                $this->policy->maxAttempts($operation),
                "{$operation} should allow up to 3 attempts",
            );

            $this->assertTrue(
                $this->policy->isIdempotent($operation),
                "{$operation} must be idempotent",
            );
        }
    }

    /**
     * @test
     * 429 is retried for idempotent operations, not for non-idempotent.
     */
    public function test_429_handling_respects_idempotency(): void
    {
        $this->assertTrue($this->policy->shouldRetryOn429('getExecutionStatus'));
        $this->assertTrue($this->policy->shouldRetryOn429('getQuote'));
        $this->assertFalse($this->policy->shouldRetryOn429('createExecution'));
        $this->assertFalse($this->policy->shouldRetryOn429('cancelExecution'));
    }

    /**
     * @test
     * 429 is NOT counted as a provider health failure.
     */
    public function test_429_is_not_a_health_failure(): void
    {
        $this->assertFalse($this->policy->countsAsHealthFailure(429));
    }

    /**
     * @test
     * 5xx responses are counted as health failures.
     */
    public function test_5xx_counts_as_health_failure(): void
    {
        $this->assertTrue($this->policy->countsAsHealthFailure(500));
        $this->assertTrue($this->policy->countsAsHealthFailure(503));
    }

    /**
     * @test
     * Backoff with attempt=0 stays within [0, base] range.
     */
    public function test_backoff_attempt_zero_within_base_range(): void
    {
        config([
            'providers.http.retry_base_ms' => 1000,
            'providers.http.retry_cap_ms'  => 30000,
        ]);

        for ($i = 0; $i < 20; $i++) {
            $ms = $this->policy->backoffMs(0);
            $this->assertGreaterThanOrEqual(0, $ms);
            $this->assertLessThanOrEqual(1000, $ms);
        }
    }

    /**
     * @test
     * Backoff with higher attempts grows but stays within cap.
     */
    public function test_backoff_stays_within_cap(): void
    {
        config([
            'providers.http.retry_base_ms' => 1000,
            'providers.http.retry_cap_ms'  => 30000,
        ]);

        for ($attempt = 0; $attempt <= 10; $attempt++) {
            $ms = $this->policy->backoffMs($attempt);
            $this->assertGreaterThanOrEqual(0, $ms);
            $this->assertLessThanOrEqual(30000, $ms);
        }
    }

    /**
     * @test
     * Retry-After header value is used when present.
     */
    public function test_rate_limit_backoff_uses_retry_after_header(): void
    {
        config(['providers.http.rate_limit_backoff_seconds' => 60]);

        $backoff = $this->policy->rateLimitBackoffSeconds(10);

        $this->assertSame(10, $backoff);
    }

    /**
     * @test
     * Falls back to default when Retry-After is null.
     */
    public function test_rate_limit_backoff_uses_default_when_no_header(): void
    {
        config(['providers.http.rate_limit_backoff_seconds' => 60]);

        $backoff = $this->policy->rateLimitBackoffSeconds(null);

        $this->assertSame(60, $backoff);
    }

    /**
     * @test
     * Retry-After is capped at the response timeout cap.
     */
    public function test_rate_limit_backoff_capped_at_cap_seconds(): void
    {
        config([
            'providers.http.retry_cap_ms'              => 30000,  // 30s cap
            'providers.http.rate_limit_backoff_seconds' => 60,
        ]);

        // 1000 seconds >> cap of 30 seconds
        $backoff = $this->policy->rateLimitBackoffSeconds(1000);

        $this->assertLessThanOrEqual(30, $backoff);
    }
}
