<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Prometheus\Facades\Prometheus;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class MetricsTest extends TestCase
{
    use BuildsPrivateSendRows;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_the_collector_is_absent_while_the_flag_is_off(): void
    {
        $this->assertStringNotContainsString('private_send', Prometheus::renderCollectors());
    }

    public function test_the_collector_exports_gauges_without_addresses_when_the_flag_is_on(): void
    {
        $this->enablePrivateSend();
        $quote = $this->makeQuoteRow();
        $transfer = $this->makeTransferRow($quote, ['state' => 'create_unknown'])->refresh();
        app(PrivateSendReconciliationService::class)->open($transfer, ReconciliationKind::CreateUnknown, 'critical', [], false);

        $out = Prometheus::renderCollectors();

        foreach (['private_send_transfers_by_state', 'private_send_open_cases', 'private_send_create_unknown', 'private_send_needs_review', 'private_send_active_quotes', 'private_send_poll_lag_seconds', 'private_send_breaker_open'] as $metric) {
            $this->assertStringContainsString($metric, $out, $metric);
        }
        $this->assertMatchesRegularExpression('/private_send_create_unknown(\{[^}]*\})? 1\b/', $out);
        $this->assertStringNotContainsString('TRecipientAddressForTestsOnly1a2b', $out);
    }

    public function test_the_dashboard_json_and_alert_yaml_parse(): void
    {
        $dash = json_decode((string) file_get_contents(base_path('.docker/monitoring/grafana/dashboards/private-send.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('paymentexchange-private-send', $dash['uid']);
        $this->assertNotEmpty($dash['panels']);
        foreach ($dash['panels'] as $panel) {
            $this->assertStringContainsString('app_private_send_', json_encode($panel['targets']), (string) $panel['title']);
        }

        $yaml = (string) file_get_contents(base_path('.docker/monitoring/grafana/provisioning/alerting/private-send.yml'));
        preg_match_all('/^\s+- uid: (\S+)$/m', $yaml, $m);
        $this->assertCount(4, $m[1]);
        $this->assertSame(array_unique($m[1]), $m[1]);
        $this->assertStringContainsString('apiVersion: 1', $yaml);
        if (class_exists(Yaml::class)) {
            $alerts = Yaml::parse($yaml);
            $this->assertCount(4, $alerts['groups'][0]['rules']);
        }
    }
}
