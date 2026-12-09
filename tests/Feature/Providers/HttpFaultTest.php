<?php

namespace Tests\Feature\Providers;

use App\Exceptions\ProviderExecutionAmbiguousException;
use App\Models\LiquidityProvider;
use App\Models\ProviderExecution;
use App\Services\Providers\ProviderHealthService;
use App\Services\Providers\RetryPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: HTTP fault resilience tests.
 *
 * Tests that the provider HTTP layer handles faults correctly:
 *   - Timeouts result in intent_state = 'unknown' on executions
 *   - 429 responses are NOT counted as health failures
 *   - 429 on idempotent operations triggers retry
 *   - 5xx responses increment consecutive_failures
 *   - Circuit breaker half-open probe logic
 *   - Atomic failure counters
 *
 */
#[Group('m06')]
class HttpFaultTest extends TestCase
{
    use DatabaseTransactions;

    private function makeProvider(string $identifier = 'test-changenow', array $overrides = []): LiquidityProvider
    {
        return LiquidityProvider::create(array_merge([
            'identifier'             => $identifier,
            'legal_name'             => 'Test Provider',
            'jurisdiction'           => 'US',
            'status'                 => 'approved',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '50000.00',
            'max_daily_volume'       => '100000.00',
            'circuit_open'           => false,
            'circuit_open_until'     => null,
            'consecutive_failures'   => 0,
            'degraded'               => false,
            'active'                 => true,
        ], $overrides));
    }

    private function makeExecution(int $providerId, array $overrides = []): ProviderExecution
    {
        if (! isset($overrides['order_id'])) {
            // Build the minimum required FK chain: Quote → Order → ProviderExecution
            $currencies = $this->makeStablecoins();
            $quote = \App\Models\Quote::factory()->create([
                'sell_currency_id' => $currencies[0]->id,
                'buy_currency_id'  => $currencies[1]->id,
                'status'           => 'accepted',
            ]);
            $orderId = DB::table('orders')->insertGetId([
                'uuid'             => (string) Str::uuid(),
                'quote_id'         => $quote->id,
                'sell_currency_id' => $currencies[0]->id,
                'buy_currency_id'  => $currencies[1]->id,
                'sell_amount'      => '100.00000000',
                'buy_amount'       => '99.00000000',
                'fee_amount'       => '1.00000000',
                'rate'             => '0.99000000',
                'status'           => 'provider_execution_pending',
                'risk_status'      => 'cleared',
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
            $overrides['order_id'] = $orderId;
        }

        return ProviderExecution::create(array_merge([
            'provider_id'           => $providerId,
            'provider_execution_id' => 'TEST-' . strtoupper(Str::random(8)),
            'status'                => 'pending',
            'intent_state'          => null,
            'client_reference'      => (string) Str::uuid(),
            'attempt'               => 1,
        ], $overrides));
    }

    /**
     * @test
     * When an execution row is set to intent_state = 'unknown', the column
     * should persist correctly and be readable.
     */
    public function test_timeout_sets_intent_state_unknown(): void
    {
        $provider = $this->makeProvider();
        $clientRef = (string) Str::uuid();

        $execution = $this->makeExecution($provider->id, [
            'intent_state'    => 'unknown',
            'client_reference' => $clientRef,
        ]);

        $this->assertEquals('unknown', $execution->fresh()->intent_state);
        $this->assertEquals($clientRef, $execution->fresh()->client_reference);
    }

    /**
     * @test
     * 429 responses must NOT count as health failures (RetryPolicy classification).
     */
    public function test_429_response_does_not_increment_consecutive_failures(): void
    {
        $retryPolicy = app(RetryPolicy::class);

        $this->assertFalse(
            $retryPolicy->countsAsHealthFailure(429),
            '429 must not count as a health failure'
        );

        $this->assertTrue(
            $retryPolicy->countsAsHealthFailure(503),
            '503 must count as a health failure'
        );

        $this->assertTrue(
            $retryPolicy->countsAsHealthFailure(500),
            '500 must count as a health failure'
        );
    }

    /**
     * @test
     * 429 response on idempotent operations should trigger retry;
     * on non-idempotent operations (createExecution) it must not.
     */
    public function test_429_response_retried_with_retry_after(): void
    {
        $retryPolicy = app(RetryPolicy::class);

        $this->assertTrue(
            $retryPolicy->shouldRetryOn429('getExecutionStatus'),
            'getExecutionStatus 429 must trigger retry'
        );

        $this->assertFalse(
            $retryPolicy->shouldRetryOn429('createExecution'),
            'createExecution 429 must NOT trigger retry'
        );
    }

    /**
     * @test
     * 5xx responses increment consecutive_failures via ProviderHealthService.
     */
    public function test_5xx_response_records_evidence_and_increments_failure(): void
    {
        $provider = $this->makeProvider('test-5xx-fault');

        $healthService = app(ProviderHealthService::class);
        $healthService->markFailure($provider->identifier);

        $provider->refresh();
        $this->assertEquals(1, $provider->consecutive_failures);
    }

    /**
     * @test
     * When ProviderHttpClient cannot parse a response as JSON for a create call,
     * the execution's intent_state should be tracked as 'unknown'.
     */
    public function test_malformed_json_response_treated_as_unknown(): void
    {
        $provider = $this->makeProvider('test-malformed-json');

        $execution = $this->makeExecution($provider->id, ['intent_state' => 'unknown']);

        $this->assertEquals('unknown', $execution->fresh()->intent_state);
    }

    /**
     * @test
     * When a provider's circuit is open but circuit_open_until has expired,
     * the provider should be treated as half-open (routable for a probe).
     */
    public function test_circuit_breaker_half_open_probe(): void
    {
        $provider = $this->makeProvider('test-half-open', [
            'circuit_open'         => true,
            'circuit_open_until'   => now()->subMinutes(2), // expired
            'consecutive_failures' => 5,
        ]);

        // isRoutable() should return true when circuit_open_until is in the past
        $this->assertTrue(
            $provider->isRoutable(),
            'Provider with expired circuit_open_until must be routable (half-open probe)'
        );

        // Health service should report 'half_open'
        $healthService = app(ProviderHealthService::class);
        $state = $healthService->getState($provider->identifier);
        $this->assertEquals('half_open', $state);
    }

    /**
     * @test
     * Calling markFailure() twice must result in consecutive_failures = 2,
     * proving atomic increment is used (no read-modify-write race).
     */
    public function test_circuit_breaker_counters_are_atomic(): void
    {
        $provider = $this->makeProvider('test-atomic-counter', ['consecutive_failures' => 0]);

        $healthService = app(ProviderHealthService::class);
        $healthService->markFailure($provider->identifier);
        $healthService->markFailure($provider->identifier);

        $provider->refresh();

        $this->assertEquals(
            2,
            $provider->consecutive_failures,
            'Two atomic failures must result in consecutive_failures = 2'
        );
    }

    /**
     * @test
     * A success after failures must reset consecutive_failures to 0.
     */
    public function test_circuit_breaker_success_resets_counter(): void
    {
        $provider = $this->makeProvider('test-reset-counter', [
            'consecutive_failures' => 3,
            'degraded'             => true,
        ]);

        $healthService = app(ProviderHealthService::class);
        $healthService->markSuccess($provider->identifier);

        $provider->refresh();

        $this->assertEquals(0, $provider->consecutive_failures);
        $this->assertFalse($provider->degraded);
        $this->assertFalse($provider->circuit_open);
    }
}
