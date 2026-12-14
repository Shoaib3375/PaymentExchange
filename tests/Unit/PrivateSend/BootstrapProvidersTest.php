<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ComplianceServiceProvider;
use App\Providers\MonitoringServiceProvider;
use App\Providers\PrivateSendServiceProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class BootstrapProvidersTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_flag_false_returns_exactly_the_base_providers(): void
    {
        config(['private_send.enabled' => false, 'fintech.reconciliation.enabled' => false]);

        $providers = require base_path('bootstrap/providers.php');

        $this->assertSame([
            AppServiceProvider::class,
            AuditServiceProvider::class,
            MonitoringServiceProvider::class,
            ComplianceServiceProvider::class,
        ], $providers);
    }

    public function test_flag_true_adds_only_the_private_send_provider(): void
    {
        config(['private_send.enabled' => true, 'fintech.reconciliation.enabled' => false]);

        $providers = require base_path('bootstrap/providers.php');

        $this->assertCount(5, $providers);
        $this->assertSame(PrivateSendServiceProvider::class, $providers[4]);
    }
}
