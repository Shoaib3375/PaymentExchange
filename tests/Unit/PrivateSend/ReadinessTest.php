<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Domain\PrivateSend\PrivateSendReadiness;
use App\Models\JurisdictionRule;
use App\Providers\PrivateSendServiceProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ReadinessTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_default_state_is_not_production_ready(): void
    {
        $readiness = new PrivateSendReadiness;

        $this->assertFalse($readiness->productionAllowed());
        $this->assertContains('screening_driver', $readiness->failingKeys());
        $this->assertContains('jurisdiction_rows', $readiness->failingKeys());
        $this->assertContains('compliance_attested', $readiness->failingKeys());
    }

    public function test_fully_configured_state_is_production_ready(): void
    {
        $this->makeReady();

        $this->assertTrue((new PrivateSendReadiness)->productionAllowed());
        $this->assertSame([], (new PrivateSendReadiness)->failingKeys());
    }

    public function test_each_missing_item_blocks(): void
    {
        foreach (['mode', 'driver', 'rows', 'data', 'hash', 'attest'] as $missing) {
            $this->makeReady($missing);
            $this->assertFalse((new PrivateSendReadiness)->productionAllowed(), $missing);
        }
    }

    public function test_provider_stays_inert_in_production_when_not_ready(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $provider = new PrivateSendServiceProvider($this->app);
        $provider->register();

        $this->assertTrue($provider->isInert());
    }

    public function test_provider_is_active_in_production_when_ready(): void
    {
        $this->makeReady();
        $this->app->detectEnvironment(fn () => 'production');
        $provider = new PrivateSendServiceProvider($this->app);
        $provider->register();

        $this->assertFalse($provider->isInert());
    }

    private function makeReady(?string $missing = null): void
    {
        JurisdictionRule::query()->where('product', 'private_send')->delete();
        config([
            'private_send.mode' => $missing === 'mode' ? 'mock' : 'live',
            'private_send.data_key' => $missing === 'data' ? '' : 'base64:'.base64_encode(str_repeat('k', 32)),
            'private_send.hash_key' => $missing === 'hash' ? '' : 'base64:'.base64_encode(str_repeat('h', 32)),
            'private_send.compliance_attested' => $missing !== 'attest',
        ]);
        if ($missing !== 'rows') {
            JurisdictionRule::create([
                'country_code' => 'US', 'customer_type' => '*', 'product' => 'private_send', 'asset_code' => '*',
                'allowed' => true, 'kyc_level_required' => 0, 'manual_review_required' => false, 'active' => true,
            ]);
        }
        $driver = $missing === 'driver' ? 'null' : 'test_vendor';
        $this->app->instance(SanctionsScreeningInterface::class, new class($driver) implements SanctionsScreeningInterface
        {
            public function __construct(private string $name) {}

            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                return new ScreeningResult(ScreeningResult::CLEAR, $this->name);
            }

            public function driver(): string
            {
                return $this->name;
            }
        });
    }
}
