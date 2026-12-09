<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Domain\Compliance\ComplianceIntegrationRegistry;
use App\Domain\Compliance\Fraud\FraudSignalProviderInterface;
use App\Domain\Compliance\Fraud\FraudSignalResult;
use App\Domain\Compliance\Geo\GeoLocationProviderInterface;
use App\Domain\Compliance\Geo\GeoLocationResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('compliance-integrations')]
class ComplianceIntegrationsStatusTest extends TestCase
{
    public function test_every_default_is_null_empty_or_disabled(): void
    {
        $c = config('fintech.compliance');
        $this->assertFalse($c['fail_closed']['enabled']);
        $this->assertNull($c['fail_closed']['timeout_seconds']);
        $this->assertNull($c['sanctions']['list_source']);
        $this->assertSame([], $c['sanctions']['required_products']);
        $this->assertSame('null', $c['fraud']['provider']);
        $this->assertSame([], $c['fraud']['rule_toggles']);
        $this->assertSame([], $c['jurisdiction']['per_product_policy']);
        $this->assertSame('null', $c['jurisdiction']['geo_provider']);
        $this->assertFalse($c['privacy']['store_raw_ip']);
        $this->assertSame('country', $c['privacy']['geo_precision']);
        $this->assertNull($c['privacy']['ip_retention_days']);
        $this->assertSame([null, null, null, null, null], array_values($c['retention']['days']));
        $this->assertFalse($c['retention']['legal_hold']['enabled']);
        $this->assertSame([], $c['retention']['legal_hold']['refs']);
        $this->assertSame('HUMAN_PROCEDURE_DEFINED_BY_COUNSEL', $c['escalation']['external_reporting']);
    }

    public function test_null_drivers_make_no_outbound_call(): void
    {
        Http::preventStrayRequests();
        $fraud = app(FraudSignalProviderInterface::class)->assess('x', ['a' => 1]);
        $geo = app(GeoLocationProviderInterface::class)->locate('203.0.113.9');

        $this->assertSame(FraudSignalResult::NOT_ASSESSED, $fraud->status);
        $this->assertSame(GeoLocationResult::NOT_RESOLVED, $geo->status);
        $this->assertNull($geo->countryCode);
        Http::assertNothingSent();
    }

    public function test_unsupported_driver_values_still_bind_the_null_driver(): void
    {
        config(['fintech.compliance.fraud.provider' => 'some_vendor', 'fintech.compliance.jurisdiction.geo_provider' => 'some_vendor']);
        $this->app->forgetInstance(FraudSignalProviderInterface::class);
        $this->app->forgetInstance(GeoLocationProviderInterface::class);

        $this->assertSame('null', app(FraudSignalProviderInterface::class)->driver());
        $this->assertSame('null', app(GeoLocationProviderInterface::class)->driver());
    }

    public function test_registry_lists_every_integration_on_the_null_driver_with_pending_approval(): void
    {
        $rows = collect(app(ComplianceIntegrationRegistry::class)->status())->keyBy('key');

        $this->assertSame([
            'sanctions_screening', 'aml_monitoring', 'fraud_detection', 'jurisdiction_restrictions',
            'geolocation', 'suspicious_activity_escalation', 'ip_geolocation_privacy', 'retention',
        ], $rows->keys()->all());
        foreach ($rows as $row) {
            $this->assertTrue($row['is_null'], $row['key'].' is on the null driver by default');
            $this->assertContains('qualified compliance/legal approval', $row['pending_approval']);
        }
        $this->assertContains('applicable sanctions lists', $rows['sanctions_screening']['pending_approval']);
        $this->assertContains('provider selection', $rows['sanctions_screening']['pending_approval']);
        $this->assertContains('jurisdiction rules', $rows['jurisdiction_restrictions']['pending_approval']);
        $this->assertContains('retention periods', $rows['retention']['pending_approval']);
        $this->assertContains('thresholds', $rows['fraud_detection']['pending_approval']);
    }

    public function test_command_exits_1_while_a_required_integration_is_on_the_null_driver(): void
    {
        $this->assertSame(1, Artisan::call('fintech:compliance-integrations-status'));
        $out = Artisan::output();
        $this->assertStringContainsString('sanctions_screening', $out);
        $this->assertStringContainsString('qualified compliance/legal approval', $out);
        $this->assertStringContainsString('disabled (default)', $out);
    }

    public function test_command_exits_0_when_no_integration_is_readiness_required(): void
    {
        config(['fintech.compliance.readiness_required' => array_map(fn () => false, config('fintech.compliance.readiness_required'))]);
        $this->assertSame(0, Artisan::call('fintech:compliance-integrations-status'));
    }

    public function test_command_is_read_only(): void
    {
        $before = \DB::table('orders')->count() + \DB::table('order_events')->count() + \DB::table('monitoring_cases')->count();
        Artisan::call('fintech:compliance-integrations-status');
        $after = \DB::table('orders')->count() + \DB::table('order_events')->count() + \DB::table('monitoring_cases')->count();
        $this->assertSame($before, $after);
    }
}
