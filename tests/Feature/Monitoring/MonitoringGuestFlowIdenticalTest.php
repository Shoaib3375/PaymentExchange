<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\RuleResult;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * Hard rule: turning monitoring on changes nothing a guest sees. Same status codes and bodies on the guest
 * quote / order / read endpoints with the flag off, on (rules firing and opening cases), and on with a rule
 * that throws. Guest Exchange code is not edited; monitoring only observes existing model events.
 */
#[Group('monitoring')]
#[Group('guest-exchange-regression')]
class MonitoringGuestFlowIdenticalTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        $this->liveProviders();
    }

    /** @return array{statuses: list<int>, bodies: list<mixed>} */
    private function runFlow(): array
    {
        $this->flushHeaders();
        $quote = $this->postJson('/api/v1/quotes', ['sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100', 'provider' => 'changenow']);
        $create = $this->guestCreate($quote->json('quote_id'));
        $id = $create->json('order_id');
        $this->flushHeaders();
        $read = $this->getJson("/api/v1/guest/orders/{$id}", ['X-Guest-Token' => $create->json('guest_token')]);

        return [
            'statuses' => [$quote->status(), $create->status(), $read->status()],
            'bodies' => [$this->mask($quote->json()), $this->mask($create->json()), $this->mask($read->json())],
        ];
    }

    private function mask(mixed $v): mixed
    {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = in_array($k, ['guest_token', 'token', 'seconds_until_expiry'], true) ? '<volatile>' : $this->mask($x);
            }

            return $out;
        }
        if (is_string($v)) {
            $v = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $v);
            $v = preg_replace('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})?/', '<ts>', (string) $v);
        }

        return $v;
    }

    private function monitoringOn(): void
    {
        config([
            'fintech.monitoring.enabled' => true,
            'fintech.monitoring.rules.MON-VEL-001.max_orders' => 2,
            'fintech.monitoring.rules.MON-VEL-001.window_minutes' => 60,
            'fintech.monitoring.rules.MON-VEL-001.severity' => 'high',
            'fintech.monitoring.rules.MON-ADDR-001.max_orders' => 1,
            'fintech.monitoring.jurisdiction.policy' => ['US' => 'review'],
        ]);
    }

    public function test_guest_responses_are_identical_with_monitoring_off_on_and_on_with_a_throwing_rule(): void
    {
        $this->assertFalse((bool) config('fintech.monitoring.enabled'), 'default is off');

        $off = $this->runFlow();
        $this->assertSame([201, 201, 200], $off['statuses']);
        $this->assertSame(['evaluations' => 0, 'cases' => 0, 'audit' => 0], $this->monitoringCounts(), 'flag off writes nothing');

        $this->monitoringOn();
        $tables = $this->countTables(self::NON_GUEST_TABLES);
        $on = $this->runFlow();
        $this->assertSame($off['statuses'], $on['statuses']);
        $this->assertEquals($off['bodies'], $on['bodies']);
        $this->assertGreaterThan(0, DB::table('monitoring_evaluations')->count(), 'monitoring did observe the order');
        $this->assertSame(1, DB::table('monitoring_cases')->count());
        $this->assertSame($tables, $this->countTables(self::NON_GUEST_TABLES), 'no wallet, ledger, approval or reconciliation row was touched');

        $boom = new class implements RiskRule
        {
            public function id(): string
            {
                return 'MON-TEST-BOOM';
            }

            public function version(): string
            {
                return '0';
            }

            public function family(): string
            {
                return 'test';
            }

            public function evaluate(MonitoringEvent $event): ?RuleResult
            {
                throw new RuntimeException('forced rule failure');
            }
        };
        $this->app->singleton(RuleRegistry::class, fn () => new RuleRegistry([$boom]));
        $thrown = $this->runFlow();
        $this->assertSame($off['statuses'], $thrown['statuses']);
        $this->assertEquals($off['bodies'], $thrown['bodies']);
    }

    public function test_even_a_failing_monitoring_pipeline_cannot_fail_a_guest_order(): void
    {
        $this->monitoringOn();
        // Resolving the registry throws: the queued job (sync here) fails after the order is committed.
        $this->app->singleton(RuleRegistry::class, fn () => throw new RuntimeException('monitoring unavailable'));

        $run = $this->runFlow();

        $this->assertSame([201, 201, 200], $run['statuses']);
        $this->assertSame(1, DB::table('orders')->whereNull('user_id')->count());
    }

    public function test_guest_orders_still_reach_the_provider_flow_untouched_by_a_flagged_order(): void
    {
        $this->monitoringOn();
        $first = $this->guestOrder();
        $second = $this->guestOrder();

        $this->assertSame('awaiting_deposit', $first['status']);
        $this->assertSame('awaiting_deposit', $second['status']);
        $this->assertSame(1, DB::table('monitoring_cases')->count(), 'the second order was flagged');
        $this->assertSame(['status' => 'awaiting_deposit'], array_intersect_key($second, ['status' => 1]), 'no extra state or field is exposed to the guest');
        $this->assertArrayNotHasKey('monitoring', $second);
        $this->assertStringNotContainsStringIgnoringCase('monitor', (string) json_encode($second));
    }

    /** @return array<string,int> */
    private function monitoringCounts(): array
    {
        return [
            'evaluations' => DB::table('monitoring_evaluations')->count(),
            'cases' => DB::table('monitoring_cases')->count(),
            'audit' => DB::table('monitoring_audit_entries')->count(),
        ];
    }
}
