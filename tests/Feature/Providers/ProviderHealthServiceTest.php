<?php

namespace Tests\Feature\Providers;

use App\Models\LiquidityProvider;
use App\Services\Providers\ProviderHealthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: ProviderHealthService tests.
 *
 * Tests:
 *   - Consecutive failures mark provider degraded, then circuit-open
 *   - Recovery via markSuccess() resets all counters
 *   - isHealthy() returns false for circuit-open providers
 *   - getState() returns correct state strings
 *
 */
#[Group('m06')]
class ProviderHealthServiceTest extends TestCase
{
    use DatabaseTransactions;

    private ProviderHealthService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ProviderHealthService::class);

        config([
            'providers.circuit_breaker.failure_threshold'   => 5,
            'providers.circuit_breaker.degraded_threshold'  => 2,
            'providers.circuit_breaker.open_seconds'        => 60,
        ]);

        Cache::flush();
    }

    /**
     * @test
     * Provider starts healthy — isHealthy() returns true.
     */
    public function test_fresh_provider_is_healthy(): void
    {
        $provider = $this->createProvider();

        $this->assertTrue($this->service->isHealthy($provider->identifier));
        $this->assertEquals('healthy', $this->service->getState($provider->identifier));
    }

    /**
     * @test
     * After degraded_threshold failures, provider transitions to degraded but stays routable.
     */
    public function test_consecutive_failures_mark_degraded(): void
    {
        $provider = $this->createProvider();

        // 2 failures = degraded_threshold
        $this->service->markFailure($provider->identifier);
        $this->service->markFailure($provider->identifier);

        $provider->refresh();
        $this->assertTrue($provider->degraded);
        $this->assertFalse($provider->circuit_open);
        $this->assertEquals('degraded', $this->service->getState($provider->identifier));

        // Still routable when degraded
        $this->assertTrue($this->service->isHealthy($provider->identifier));
    }

    /**
     * @test
     * After failure_threshold failures, circuit opens and provider is not healthy.
     */
    public function test_circuit_opens_at_failure_threshold(): void
    {
        $provider = $this->createProvider();

        for ($i = 0; $i < 5; $i++) {
            $this->service->markFailure($provider->identifier);
        }

        $provider->refresh();
        $this->assertTrue($provider->circuit_open);
        $this->assertFalse($this->service->isHealthy($provider->identifier));
        $this->assertEquals('circuit_open', $this->service->getState($provider->identifier));
    }

    /**
     * @test
     * markSuccess() resets all counters to healthy.
     */
    public function test_success_resets_to_healthy(): void
    {
        $provider = $this->createProvider();

        // Open the circuit
        for ($i = 0; $i < 5; $i++) {
            $this->service->markFailure($provider->identifier);
        }

        $this->assertFalse($this->service->isHealthy($provider->identifier));

        $this->service->markSuccess($provider->identifier);

        $provider->refresh();
        $this->assertFalse($provider->circuit_open);
        $this->assertFalse($provider->degraded);
        $this->assertEquals(0, $provider->consecutive_failures);
        $this->assertTrue($this->service->isHealthy($provider->identifier));
        $this->assertEquals('healthy', $this->service->getState($provider->identifier));
    }

    /**
     * @test
     * markSuccess() on a healthy provider is a no-op (does not throw or update unnecessarily).
     */
    public function test_success_on_healthy_provider_is_noop(): void
    {
        $provider = $this->createProvider();

        // Should not throw
        $this->service->markSuccess($provider->identifier);

        $provider->refresh();
        $this->assertEquals(0, $provider->consecutive_failures);
        $this->assertFalse($provider->circuit_open);
    }

    /**
     * @test
     * isHealthy() returns false for an unknown provider identifier.
     */
    public function test_unknown_provider_is_not_healthy(): void
    {
        $this->assertFalse($this->service->isHealthy('nonexistent-provider-xyz'));
    }

    /**
     * @test
     * Circuit auto-resets to half-open when open_until has elapsed.
     */
    public function test_expired_circuit_transitions_to_half_open(): void
    {
        $provider = $this->createProvider();

        // Manually set circuit_open with an expired window
        $provider->update([
            'circuit_open'       => true,
            'circuit_open_until' => now()->subSeconds(10), // already past
            'consecutive_failures' => 5,
        ]);

        Cache::flush();

        // State should report half_open since window elapsed
        $state = $this->service->getState($provider->identifier);
        $this->assertEquals('half_open', $state);
    }

    /**
     * @test
     * Cache is invalidated after markFailure so the next read reflects the new state.
     */
    public function test_cache_invalidated_after_failure(): void
    {
        $provider = $this->createProvider();

        // Warm up cache
        $this->service->isHealthy($provider->identifier);

        // Mark failure
        $this->service->markFailure($provider->identifier);
        $this->service->markFailure($provider->identifier);

        // State should reflect degraded (not stale healthy from cache)
        $this->assertEquals('degraded', $this->service->getState($provider->identifier));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function createProvider(): LiquidityProvider
    {
        return LiquidityProvider::factory()->create([
            'identifier'           => 'test-provider-' . uniqid(),
            'active'               => true,
            'circuit_open'         => false,
            'degraded'             => false,
            'consecutive_failures' => 0,
            'status'               => 'production',
        ]);
    }
}
