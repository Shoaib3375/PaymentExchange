<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\Rules\SanctionsScreeningRule;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Models\Currency;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Each rule fires at its (test-only) threshold and not below it. All thresholds in production config are
 * null or PLACEHOLDER: the rules are inert there. Every result carries an explanation and evidence refs.
 */
#[Group('monitoring')]
class MonitoringRulesTest extends TestCase
{
    use MonitoringFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMonitoring();
    }

    public function test_all_rules_are_inert_with_shipped_defaults(): void
    {
        $order = $this->makeGuestOrder('awaiting_deposit', ['created_from_country' => 'XX']);
        $this->providerLimit('1000');
        $this->setIp($order, '203.0.113.9');
        foreach (app(RuleRegistry::class)->all() as $id => $rule) {
            $this->assertNull($rule->evaluate($this->eventFor($order)), "{$id} must be inert with default config");
        }
    }

    public function test_plim_fires_at_percentage_of_provider_limit_and_not_below(): void
    {
        $this->providerLimit('1000');
        $order = $this->makeGuestOrder(); // 100 USDT = 100 USD, 10% of 1000
        config(['fintech.monitoring.rules.MON-PLIM-001.threshold_pct' => '10']);
        $r = $this->rule('MON-PLIM-001')->evaluate($this->eventFor($order));
        $this->assertTrue($r->triggered);
        $this->assertSame('100', $r->actual);
        $this->assertNotSame('', $r->explanation);
        $this->assertContains($order->uuid, array_column($r->evidence, 'ref'));

        config(['fintech.monitoring.rules.MON-PLIM-001.threshold_pct' => '10.1']);
        $this->assertFalse($this->rule('MON-PLIM-001')->evaluate($this->eventFor($order))->triggered);
    }

    public function test_plim_unnormalized_amount_is_not_compared_and_severity_is_bumped_capped_at_high(): void
    {
        $this->providerLimit('1000');
        $btc = Currency::factory()->create(['code' => 'BTC', 'type' => 'crypto', 'conversion_rate' => '0.00002', 'rate_to_base' => '0.00002']);
        $order = $this->makeGuestOrder('awaiting_deposit', ['sell_currency_id' => $btc->id, 'sell_amount' => '5.000000']);
        config(['fintech.monitoring.rules.MON-PLIM-001.threshold_pct' => '1', 'fintech.monitoring.rules.MON-PLIM-001.severity' => 'medium']);
        $r = $this->rule('MON-PLIM-001')->evaluate($this->eventFor($order));
        $this->assertFalse($r->triggered, 'raw units must never be compared with a USD limit');
        $this->assertTrue($r->unnormalized);
        $this->assertSame('high', $r->severity);
        $this->assertStringContainsString('unnormalized_amount', json_encode($r->evidence));

        config(['fintech.monitoring.rules.MON-PLIM-001.severity' => 'high']);
        $this->assertSame('high', $this->rule('MON-PLIM-001')->evaluate($this->eventFor($order))->severity, 'cap at high');
    }

    public function test_velocity_fires_at_n_orders_in_window_and_not_below(): void
    {
        config(['fintech.monitoring.rules.MON-VEL-001.max_orders' => 3, 'fintech.monitoring.rules.MON-VEL-001.window_minutes' => 60]);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 600]);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $second = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $this->assertFalse($this->rule('MON-VEL-001')->evaluate($this->eventFor($second))->triggered, 'the old order is outside the window');
        $third = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $r = $this->rule('MON-VEL-001')->evaluate($this->eventFor($third));
        $this->assertTrue($r->triggered);
        $this->assertNotEmpty($r->evidence);
    }

    public function test_address_reuse_fires_above_n_guest_orders_only(): void
    {
        config(['fintech.monitoring.rules.MON-ADDR-001.max_orders' => 2]);
        $one = $this->makeGuestOrder();
        $this->makeGuestOrder();
        $this->assertFalse($this->rule('MON-ADDR-001')->evaluate($this->eventFor($one))->triggered, 'exactly N is not "more than N"');
        $this->makeGuestOrder();
        $r = $this->rule('MON-ADDR-001')->evaluate($this->eventFor($one));
        $this->assertTrue($r->triggered);
        $this->assertSame('3', $r->actual);
    }

    public function test_cancellations_fire_per_ipv4_bucket_and_ipv6_is_unavailable(): void
    {
        config(['fintech.monitoring.rules.MON-CANCEL-001.max_cancelled' => 2, 'fintech.monitoring.rules.MON-CANCEL-001.window_minutes' => 120]);
        $orders = [];
        foreach (['198.51.100.7', '198.51.100.200', '198.51.100.31'] as $ip) {
            $o = $this->makeGuestOrder('cancelled', ['minutes_old' => 10]);
            $this->setIp($o, $ip);
            $orders[] = $o->fresh();
        }
        $other = $this->makeGuestOrder('cancelled', ['minutes_old' => 10]);
        $this->setIp($other, '198.51.101.1');

        $this->assertTrue($this->rule('MON-CANCEL-001')->evaluate($this->eventFor($orders[0]))->triggered);
        $this->assertFalse($this->rule('MON-CANCEL-001')->evaluate($this->eventFor($other->fresh()))->triggered, 'a different /24 bucket');

        $v6 = $this->makeGuestOrder('cancelled');
        $this->setIp($v6, '2001:db8::1');
        $this->assertNull($this->rule('MON-CANCEL-001')->evaluate($this->eventFor($v6->fresh())), 'IPv6 signal is unavailable');
    }

    public function test_manual_review_stall_fires_after_sla_only_for_open_orders(): void
    {
        config(['fintech.monitoring.rules.MON-STALL-001.sla_minutes' => 60]);
        $old = $this->makeGuestOrder('awaiting_deposit', ['manual_review_reason' => 'NO_DEPOSIT_ADDRESS']);
        \DB::table('orders')->where('id', $old->id)->update(['manual_review_at' => now()->subMinutes(120)]);
        $fresh = $this->makeGuestOrder('awaiting_deposit', ['manual_review_reason' => 'NO_DEPOSIT_ADDRESS']);
        \DB::table('orders')->where('id', $fresh->id)->update(['manual_review_at' => now()->subMinutes(10)]);
        $done = $this->makeGuestOrder('completed', ['manual_review_reason' => 'NO_DEPOSIT_ADDRESS']);
        \DB::table('orders')->where('id', $done->id)->update(['manual_review_at' => now()->subMinutes(500)]);
        $none = $this->makeGuestOrder();

        $this->assertTrue($this->rule('MON-STALL-001')->evaluate($this->eventFor($old->fresh()))->triggered);
        $this->assertFalse($this->rule('MON-STALL-001')->evaluate($this->eventFor($fresh->fresh()))->triggered);
        $this->assertNull($this->rule('MON-STALL-001')->evaluate($this->eventFor($done->fresh())));
        $this->assertNull($this->rule('MON-STALL-001')->evaluate($this->eventFor($none)), 'not flagged for manual review');
    }

    public function test_jurisdiction_empty_policy_never_triggers_and_populated_test_policy_flags_only(): void
    {
        $order = $this->makeGuestOrder('awaiting_deposit', ['created_from_country' => 'ZZ']);
        $this->assertNull($this->rule('MON-JUR-001')->evaluate($this->eventFor($order)));

        config(['fintech.monitoring.jurisdiction.policy' => ['ZZ' => 'review', 'YY' => 'deny', 'WW' => 'allow']]);
        $r = $this->rule('MON-JUR-001')->evaluate($this->eventFor($order));
        $this->assertTrue($r->triggered);
        $this->assertSame('medium', $r->severity);

        $deny = $this->makeGuestOrder('awaiting_deposit', ['created_from_country' => 'YY']);
        $this->assertSame('high', $this->rule('MON-JUR-001')->evaluate($this->eventFor($deny))->severity);
        $allow = $this->makeGuestOrder('awaiting_deposit', ['created_from_country' => 'WW']);
        $this->assertFalse($this->rule('MON-JUR-001')->evaluate($this->eventFor($allow))->triggered);
        $unknown = $this->makeGuestOrder('awaiting_deposit', ['created_from_country' => 'QQ']);
        $this->assertNull($this->rule('MON-JUR-001')->evaluate($this->eventFor($unknown)));
        $this->assertSame($order->status, $order->fresh()->status, 'a flag never changes the order');
    }

    public function test_null_sanctions_driver_never_triggers_and_makes_no_http_call(): void
    {
        Http::preventStrayRequests();
        $this->assertInstanceOf(NullSanctionsScreening::class, app(SanctionsScreeningInterface::class));
        $order = $this->makeGuestOrder();
        $this->assertNull($this->rule('MON-SCR-001')->evaluate($this->eventFor($order)));
        $this->assertSame('not_screened', app(SanctionsScreeningInterface::class)->screen(new ScreeningSubject('x', 'h', 'USDT', null, null))->status);
    }

    public function test_screening_hit_and_error_are_flagged_clear_is_not(): void
    {
        $order = $this->makeGuestOrder();
        foreach ([
            [ScreeningResult::HIT, true, 'high'],
            [ScreeningResult::ERROR, true, 'low'],
            [ScreeningResult::CLEAR, false, null],
        ] as [$status, $triggered, $severity]) {
            $fake = new class($status) implements SanctionsScreeningInterface
            {
                public function __construct(private string $status) {}

                public function screen(ScreeningSubject $subject): ScreeningResult
                {
                    return new ScreeningResult($this->status, 'fake_test_driver', 'test-list-v0');
                }

                public function driver(): string
                {
                    return 'fake_test_driver';
                }
            };
            $r = (new SanctionsScreeningRule($fake))->evaluate($this->eventFor($order));
            $this->assertSame($triggered, $r->triggered, $status);
            if ($severity !== null) {
                $this->assertSame($severity, $r->severity, $status);
            }
            $this->assertNotEmpty($r->evidence);
        }
    }
}
