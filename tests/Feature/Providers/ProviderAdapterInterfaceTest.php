<?php

namespace Tests\Feature\Providers;

use App\Contracts\LiquidityProviderInterface;
use App\DTOs\ProviderResponse;
use App\Exchange\ProviderAdapterFactory;
use App\Exceptions\ProviderLookupNotSupportedException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: ProviderAdapterInterface implementation tests.
 *
 * Asserts that all five adapters implement the new M06 interface methods
 * and that the sandbox always supports client reference lookup.
 *
 */
#[Group('m06')]
class ProviderAdapterInterfaceTest extends TestCase
{
    /**
     * @test
     * All five adapters implement the LiquidityProviderInterface including
     * the two new M06 methods: supportsClientReferenceLookup() and
     * findExecutionByClientReference().
     */
    public function test_all_adapters_implement_the_interface(): void
    {
        $providers = [
            'changenow'  => \App\Exchange\Providers\ChangeNowProvider::class,
            'changelly'  => \App\Exchange\Providers\ChangellyProvider::class,
            'simpleswap' => \App\Exchange\Providers\SimpleSwapProvider::class,
            'fixedfloat' => \App\Exchange\Providers\FixedFloatProvider::class,
            'sandbox'    => \App\Exchange\Providers\SandboxProvider::class,
        ];

        foreach ($providers as $identifier => $class) {
            $adapter = new $class();

            $this->assertInstanceOf(
                LiquidityProviderInterface::class,
                $adapter,
                "{$class} must implement LiquidityProviderInterface",
            );

            $this->assertTrue(
                method_exists($adapter, 'supportsClientReferenceLookup'),
                "{$class} must have supportsClientReferenceLookup()",
            );

            $this->assertTrue(
                method_exists($adapter, 'findExecutionByClientReference'),
                "{$class} must have findExecutionByClientReference()",
            );
        }
    }

    /**
     * @test
     * supportsClientReferenceLookup() is callable and returns a boolean.
     */
    public function test_all_adapters_supports_client_reference_lookup_is_callable(): void
    {
        $adapters = [
            new \App\Exchange\Providers\ChangeNowProvider(),
            new \App\Exchange\Providers\ChangellyProvider(),
            new \App\Exchange\Providers\SimpleSwapProvider(),
            new \App\Exchange\Providers\FixedFloatProvider(),
        ];

        foreach ($adapters as $adapter) {
            $result = $adapter->supportsClientReferenceLookup();

            $this->assertIsBool(
                $result,
                get_class($adapter) . '::supportsClientReferenceLookup() must return bool',
            );
        }
    }

    /**
     * @test
     * SandboxProvider always supports client reference lookup.
     */
    public function test_sandbox_supports_client_reference_lookup(): void
    {
        $sandbox = new \App\Exchange\Providers\SandboxProvider();

        $this->assertTrue($sandbox->supportsClientReferenceLookup());
    }

    /**
     * @test
     * With default config (no env vars set), all four real adapters return false
     * from supportsClientReferenceLookup().
     */
    public function test_production_adapters_default_to_no_lookup_support(): void
    {
        // Ensure capability flags default to false
        config([
            'providers.changenow.capabilities.lookup_by_client_reference'  => false,
            'providers.changelly.capabilities.lookup_by_client_reference'   => false,
            'providers.simpleswap.capabilities.lookup_by_client_reference'  => false,
            'providers.fixedfloat.capabilities.lookup_by_client_reference'  => false,
        ]);

        $adapters = [
            'changenow'  => new \App\Exchange\Providers\ChangeNowProvider(),
            'changelly'  => new \App\Exchange\Providers\ChangellyProvider(),
            'simpleswap' => new \App\Exchange\Providers\SimpleSwapProvider(),
            'fixedfloat' => new \App\Exchange\Providers\FixedFloatProvider(),
        ];

        foreach ($adapters as $identifier => $adapter) {
            $this->assertFalse(
                $adapter->supportsClientReferenceLookup(),
                "{$identifier} must return false by default",
            );
        }
    }

    /**
     * @test
     * findExecutionByClientReference() throws ProviderLookupNotSupportedException
     * when supportsClientReferenceLookup() returns false.
     */
    public function test_unsupported_adapters_throw_on_find_by_reference(): void
    {
        config([
            'providers.changenow.capabilities.lookup_by_client_reference' => false,
        ]);

        $adapter = new \App\Exchange\Providers\ChangeNowProvider();

        $this->expectException(ProviderLookupNotSupportedException::class);

        $adapter->findExecutionByClientReference('test-uuid-1234');
    }

    /**
     * @test
     * SandboxProvider findExecutionByClientReference() returns a ProviderResponse
     * without making network calls.
     */
    public function test_sandbox_find_by_reference_returns_provider_response(): void
    {
        config(['providers.sandbox.enabled' => true]);

        $sandbox = new \App\Exchange\Providers\SandboxProvider();

        $response = $sandbox->findExecutionByClientReference('abc12345-some-uuid');

        $this->assertInstanceOf(ProviderResponse::class, $response);
        $this->assertTrue($response->success);
        $this->assertEquals('found', $response->data['status']);
        $this->assertEquals('sandbox', $response->provider);
    }

    /**
     * @test
     * SandboxProvider returns not_found for references ending in '-NOT-FOUND'.
     */
    public function test_sandbox_returns_not_found_for_sentinel_reference(): void
    {
        config(['providers.sandbox.enabled' => true]);

        $sandbox = new \App\Exchange\Providers\SandboxProvider();

        $response = $sandbox->findExecutionByClientReference('some-reference-NOT-FOUND');

        $this->assertInstanceOf(ProviderResponse::class, $response);
        $this->assertFalse($response->success);
        $this->assertEquals('not_found', $response->data['status']);
    }

    /**
     * @test
     * ProviderResponse::notSupported() factory produces a correctly structured response.
     */
    public function test_provider_response_not_supported_factory(): void
    {
        $response = ProviderResponse::notSupported('changenow', 'createQuote');

        $this->assertFalse($response->success);
        $this->assertEquals('not_supported', $response->data['reason']);
        $this->assertTrue($response->isNotSupported());
        $this->assertEquals('changenow', $response->provider);
        $this->assertEquals('createQuote', $response->operation);
    }
}
