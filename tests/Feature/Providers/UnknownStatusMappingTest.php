<?php

namespace Tests\Feature\Providers;

use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: Unknown provider status mapping tests.
 *
 * Tests that:
 *   1. Unknown provider status strings map to 'reconciliation_required' in every
 *      adapter (never 'failed', 'pending', or 'completed').
 *   2. SandboxProvider is refused in production environment via ProviderAdapterFactory.
 *
 */
#[Group('m06')]
class UnknownStatusMappingTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @test
     * For every real adapter, an unknown status string must normalize to
     * 'reconciliation_required' — never 'failed', 'pending', or 'completed'.
     */
    public function test_unknown_status_maps_to_reconciliation_required_in_every_adapter(): void
    {
        $providerIdentifiers = ['changenow', 'changelly', 'simpleswap', 'fixedfloat'];

        $router = app(LiquidityRouter::class);

        foreach ($providerIdentifiers as $identifier) {
            $result = $router->normalizeProviderStatus($identifier, 'some_unknown_status_xyz_m06');

            $this->assertEquals(
                'reconciliation_required',
                $result,
                "Unknown status for [{$identifier}] must map to 'reconciliation_required', got '{$result}'"
            );

            $this->assertNotEquals('failed',    $result, "{$identifier}: unknown must not map to 'failed'");
            $this->assertNotEquals('pending',   $result, "{$identifier}: unknown must not map to 'pending'");
            $this->assertNotEquals('completed', $result, "{$identifier}: unknown must not map to 'completed'");
        }
    }

    /**
     * @test
     * ProviderAdapterFactory must refuse the sandbox identifier when the
     * application environment is 'production'.
     */
    public function test_sandbox_adapter_refuses_in_production(): void
    {
        $factory = app(ProviderAdapterFactory::class);

        // Temporarily override APP_ENV to production
        $originalEnv = app()->environment();

        try {
            app()->detectEnvironment(fn () => 'production');

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/sandbox/i');

            $factory->make('sandbox');
        } finally {
            // Restore original environment
            app()->detectEnvironment(fn () => $originalEnv);
        }
    }

    /**
     * @test
     * In non-production environments, sandbox adapter is accessible.
     */
    public function test_sandbox_adapter_accessible_in_non_production(): void
    {
        $this->assertNotEquals('production', app()->environment());

        $factory = app(ProviderAdapterFactory::class);
        $adapter = $factory->make('sandbox');

        $this->assertInstanceOf(
            \App\Exchange\Providers\SandboxProvider::class,
            $adapter
        );
    }

    /**
     * @test
     * ChangeNOW's known status 'finished' maps to 'completed'.
     */
    public function test_known_changenow_status_maps_correctly(): void
    {
        $router = app(LiquidityRouter::class);

        $this->assertEquals('completed',          $router->normalizeProviderStatus('changenow', 'finished'));
        $this->assertEquals('pending',            $router->normalizeProviderStatus('changenow', 'waiting'));
        $this->assertEquals('failed',             $router->normalizeProviderStatus('changenow', 'failed'));
        $this->assertEquals('settlement_pending', $router->normalizeProviderStatus('changenow', 'sending'));
    }

    /**
     * @test
     * SimpleSwap's status 'sending' maps to 'settlement_pending'.
     */
    public function test_known_simpleswap_status_maps_correctly(): void
    {
        $router = app(LiquidityRouter::class);

        $this->assertEquals('settlement_pending', $router->normalizeProviderStatus('simpleswap', 'sending'));
        $this->assertEquals('completed',          $router->normalizeProviderStatus('simpleswap', 'finished'));
        $this->assertEquals('failed',             $router->normalizeProviderStatus('simpleswap', 'failed'));
    }

    /**
     * @test
     * Changelly's status 'hold' maps to 'provider_hold'.
     */
    public function test_known_changelly_status_maps_correctly(): void
    {
        $router = app(LiquidityRouter::class);

        $this->assertEquals('provider_hold', $router->normalizeProviderStatus('changelly', 'hold'));
        $this->assertEquals('completed',     $router->normalizeProviderStatus('changelly', 'finished'));
    }
}
