<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringAuditWriter;
use App\Domain\Monitoring\MonitoringCaseService;
use App\Domain\Monitoring\MonitoringEvaluator;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\RuleResult;
use App\Domain\Monitoring\Rules\SanctionsScreeningRule;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Domain\Monitoring\SubjectHasher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * No names, emails, id numbers, documents, raw wallet addresses or raw IPs in evaluations, cases, audit,
 * outbox rows, API responses or logs. Fixtures plant every kind of PII on the order.
 */
#[Group('monitoring')]
class MonitoringPrivacyTest extends TestCase
{
    use MonitoringFixtures;

    private const RAW_IP = '203.0.113.77';

    public function test_no_pii_reaches_any_monitoring_table_api_response_outbox_row_or_log(): void
    {
        Bus::fake();
        $logs = [];
        Log::listen(function ($e) use (&$logs) {
            $logs[] = $e->message.' '.json_encode($e->context);
        });
        $this->bootMonitoring(rules: [
            'MON-VEL-001' => ['max_orders' => 2, 'window_minutes' => 60, 'severity' => 'high'],
            'MON-ADDR-001' => ['max_orders' => 1],
            'MON-PLIM-001' => ['threshold_pct' => '1', 'severity' => 'medium'],
            'MON-STALL-001' => ['sla_minutes' => 1],
            'MON-CANCEL-001' => ['max_cancelled' => 1, 'window_minutes' => 600],
        ]);
        config(['fintech.monitoring.jurisdiction.policy' => ['ZZ' => 'deny']]);
        $this->providerLimit('1000');

        $fake = new class implements SanctionsScreeningInterface
        {
            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                return new ScreeningResult(ScreeningResult::HIT, 'fake_test_driver', 'list-v0', 'ref-1');
            }

            public function driver(): string
            {
                return 'fake_test_driver';
            }
        };
        $registry = new RuleRegistry([...array_values(app(RuleRegistry::class)->all()), new SanctionsScreeningRule($fake)]);
        $audit = new MonitoringAuditWriter;
        $evaluator = new MonitoringEvaluator($registry, new MonitoringCaseService($audit), $audit);

        $orders = [];
        foreach ([1, 2, 3] as $i) {
            $o = $this->makeGuestOrder($i === 3 ? 'cancelled' : 'awaiting_deposit', ['minutes_old' => 5, 'created_from_country' => 'ZZ', 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS']);
            DB::table('orders')->where('id', $o->id)->update(['created_from_ip' => self::RAW_IP, 'manual_review_at' => now()->subHour()]);
            $orders[] = $o->fresh();
        }
        foreach ($orders as $o) {
            $evaluator->evaluate($this->eventFor($o));
        }
        $this->assertGreaterThan(3, DB::table('monitoring_evaluations')->count());
        $this->assertGreaterThan(0, DB::table('monitoring_cases')->count());

        // A non-guest subject so an outbox row exists as well.
        $user = $this->makeUser();
        $nonGuest = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5], $user->id);
        $service = new MonitoringCaseService($audit);
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        $case = $service->openOrJoin($this->eventFor($nonGuest), [
            new RuleResult('MON-VEL-001', '1', 'high', true, 'e', 'a', [['kind' => 'order', 'ref' => $nonGuest->uuid, 'note_code' => 'n']], 'x'),
        ]);
        $service->transition($case, 'escalated', $admin->id, 'review');

        $dump = json_encode([
            DB::table('monitoring_evaluations')->get(),
            DB::table('monitoring_cases')->get(),
            DB::table('monitoring_audit_entries')->get(),
            DB::table('outbox_events')->where('event_type', 'like', 'monitoring.%')->get(),
        ]);
        $api = json_encode([
            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/monitoring/evaluations?per_page=100')->json(),
            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/monitoring/cases?per_page=100')->json(),
            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/monitoring/cases/'.$case->id)->json(),
            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/monitoring/dashboard')->json(),
        ]);

        $needles = [
            self::PII_EMAIL, 'pii-guest', self::PII_DESTINATION, self::PII_REFUND, self::PII_DEPOSIT, self::RAW_IP, '203.0.113',
            $user->email, 'national', '@',
        ];
        foreach (['tables' => $dump, 'api' => $api, 'logs' => implode("\n", $logs)] as $where => $haystack) {
            foreach ($needles as $needle) {
                if ($needle === '') {
                    continue;
                }
                $this->assertStringNotContainsString($needle, $haystack, "PII '{$needle}' found in {$where}");
            }
        }
        // The pseudonymous hashes are there instead.
        $this->assertStringContainsString(SubjectHasher::address(self::PII_DESTINATION, 'TRC20'), $dump);
        $this->assertStringContainsString(SubjectHasher::ipBucket(self::RAW_IP), $dump);
    }

    public function test_hashes_are_keyed_one_way_normalized_and_bucketed(): void
    {
        $this->assertSame(SubjectHasher::address('0xAbC0000000000000000000000000000000000001', 'eth'), SubjectHasher::address('0xabc0000000000000000000000000000000000001', 'ETH'));
        $this->assertNotSame(SubjectHasher::address('TAbc', 'TRC20'), SubjectHasher::address('Tabc', 'TRC20'), 'case-sensitive formats stay case-sensitive');
        $this->assertNotSame(SubjectHasher::address('TAbc', 'TRC20'), SubjectHasher::address('TAbc', 'ERC20'), 'network is part of the hash');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', SubjectHasher::address('TAbc', 'TRC20'));
        $this->assertNotSame(hash('sha256', "TAbc\0TRC20"), SubjectHasher::address('TAbc', 'TRC20'), 'keyed, not a plain sha256');

        $this->assertSame(SubjectHasher::ipBucket('198.51.100.1'), SubjectHasher::ipBucket('198.51.100.250'), 'IPv4 /24');
        $this->assertNotSame(SubjectHasher::ipBucket('198.51.100.1'), SubjectHasher::ipBucket('198.51.101.1'));
        $this->assertSame(SubjectHasher::ipBucket('2001:db8:1:1::1'), SubjectHasher::ipBucket('2001:db8:1:ffff::9'), 'IPv6 /48');
        $this->assertNull(SubjectHasher::ipBucket('not an ip'));
        $this->assertNull(SubjectHasher::address('  ', 'TRC20'));

        config(['fintech.monitoring.hash_key' => 'another-key']);
        $this->assertNotSame(SubjectHasher::address('TAbc', 'TRC20'), hash_hmac('sha256', "TAbc\0TRC20", 'x'));
    }
}
