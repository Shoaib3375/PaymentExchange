<?php

namespace Tests\Unit;

use App\Exchange\ProviderAdapterFactory;
use App\Exchange\Providers\ChangeNowProvider;
use App\Exchange\Providers\SandboxProvider;
use App\Models\LiquidityProvider;
use InvalidArgumentException;
use Tests\TestCase;

class ProviderAdapterFactoryTest extends TestCase
{
    private ProviderAdapterFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = app(ProviderAdapterFactory::class);
    }

    public function test_make_returns_sandbox_provider(): void
    {
        $adapter = $this->factory->make('sandbox');
        $this->assertInstanceOf(SandboxProvider::class, $adapter);
    }

    public function test_make_returns_changenow_provider(): void
    {
        $adapter = $this->factory->make('changenow');
        $this->assertInstanceOf(ChangeNowProvider::class, $adapter);
    }

    public function test_make_throws_for_unknown_identifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No adapter registered');

        $this->factory->make('unknown_provider_xyz');
    }

    public function test_make_for_provider_requires_approved_status(): void
    {
        $provider = LiquidityProvider::create([
            'identifier'             => 'sandbox',
            'legal_name'             => 'Test',
            'status'                 => 'candidate', // not approved
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '1000',
            'max_daily_volume'       => '5000',
            'active'                 => false,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not in an approved status');

        $this->factory->makeForProvider($provider);
    }

    public function test_make_for_provider_succeeds_for_production_status(): void
    {
        $provider = LiquidityProvider::create([
            'identifier'             => 'sandbox',
            'legal_name'             => 'Test',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '1000',
            'max_daily_volume'       => '5000',
            'active'                 => true,
        ]);

        $adapter = $this->factory->makeForProvider($provider);
        $this->assertInstanceOf(SandboxProvider::class, $adapter);
    }

    public function test_registered_identifiers_includes_both_providers(): void
    {
        $identifiers = $this->factory->registeredIdentifiers();

        $this->assertContains('sandbox', $identifiers);
        $this->assertContains('changenow', $identifiers);
    }
}
