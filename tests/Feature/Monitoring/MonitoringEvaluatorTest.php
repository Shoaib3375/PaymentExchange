<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringAuditWriter;
use App\Domain\Monitoring\MonitoringCaseService;
use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvaluator;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\RuleResult;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('monitoring')]
class MonitoringEvaluatorTest extends TestCase
{
    use MonitoringFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // Observers would run the job inline (sync queue) while fixtures are created. These tests call the
        // evaluator directly, so the observer dispatch is faked here and covered in MonitoringIngestionTest.
        Bus::fake();
        $this->bootMonitoring(rules: [
            'MON-VEL-001' => ['max_orders' => 2, 'window_minutes' => 60, 'severity' => 'high'],
        ]);
    }

    private function evaluator(?RuleRegistry $registry = null): MonitoringEvaluator
    {
        return new MonitoringEvaluator($registry ?? app(RuleRegistry::class), new MonitoringCaseService($audit = new MonitoringAuditWriter), $audit);
    }

    public function test_triggered_high_rule_records_evaluation_audit_and_one_open_case(): void
    {
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);

        $written = $this->evaluator()->evaluate($this->eventFor($order));

        $this->assertCount(1, $written);
        $this->assertSame('MON-VEL-001', $written[0]->ruleId);
        $this->assertSame(1, DB::table('monitoring_evaluations')->where('subject_id', $order->uuid)->count());
        $case = DB::table('monitoring_cases')->where('subject_id', $order->uuid)->first();
        $this->assertSame('open', $case->status);
        $this->assertSame('high', $case->highest_severity);
        $this->assertTrue((bool) $case->is_guest);
        $this->assertSame(['evaluation.recorded', 'case.opened'], DB::table('monitoring_audit_entries')->orderBy('id')->pluck('action')->all());
    }

    public function test_medium_result_does_not_open_a_case_below_the_placeholder_threshold(): void
    {
        config(['fintech.monitoring.rules.MON-VEL-001.severity' => 'medium']);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $this->evaluator()->evaluate($this->eventFor($order));

        $this->assertSame(1, DB::table('monitoring_evaluations')->count());
        $this->assertSame(0, DB::table('monitoring_cases')->count());
    }

    public function test_reevaluating_the_same_subject_and_window_creates_no_duplicates(): void
    {
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $event = $this->eventFor($order);

        $this->evaluator()->evaluate($event);
        $afterFirst = $this->monitoringRowCounts();
        $second = $this->evaluator()->evaluate($event);
        $third = $this->evaluator()->evaluate($event);

        $this->assertSame([], $second);
        $this->assertSame([], $third);
        $this->assertSame($afterFirst, $this->monitoringRowCounts());
        $this->assertSame(1, DB::table('monitoring_cases')->where('subject_id', $order->uuid)->count());
    }

    public function test_a_later_triggered_result_joins_the_existing_open_case(): void
    {
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $this->evaluator()->evaluate($this->eventFor($order));

        config(['fintech.monitoring.rules.MON-ADDR-001.max_orders' => 1, 'fintech.monitoring.rules.MON-ADDR-001.severity' => 'low']);
        $this->evaluator()->evaluate($this->eventFor($order));

        $this->assertSame(1, DB::table('monitoring_cases')->count());
        $case = DB::table('monitoring_cases')->first();
        $this->assertEqualsCanonicalizing(['MON-VEL-001', 'MON-ADDR-001'], json_decode($case->rule_ids, true));
        $this->assertContains('case.joined', DB::table('monitoring_audit_entries')->pluck('action')->all());
    }

    public function test_a_throwing_rule_is_isolated_logged_and_counted_and_other_rules_still_run(): void
    {
        Cache::forget(MonitoringEvaluator::FAILURE_COUNTER);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);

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
        $registry = new RuleRegistry([$boom, ...array_values(app(RuleRegistry::class)->all())]);

        $written = $this->evaluator($registry)->evaluate($this->eventFor($order));

        $this->assertCount(1, $written, 'the healthy rule still produced its result');
        $this->assertSame(1, Cache::get(MonitoringEvaluator::FAILURE_COUNTER));
    }

    public function test_flag_off_evaluates_and_writes_nothing(): void
    {
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        config(['fintech.monitoring.enabled' => false]);

        $this->assertSame([], $this->evaluator()->evaluate($this->eventFor($order)));
        $this->assertSame(['evaluations' => 0, 'cases' => 0, 'audit' => 0], $this->monitoringRowCounts());
    }

    public function test_non_shadow_mode_is_treated_as_shadow_and_warns(): void
    {
        $logs = [];
        Log::listen(function ($e) use (&$logs) {
            $logs[] = $e->message;
        });
        config(['fintech.monitoring.mode' => 'enforce']);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);

        $before = $this->checksums(['orders']);
        $this->evaluator()->evaluate($this->eventFor($order));

        $this->assertContains('monitoring.mode.unsupported_treated_as_shadow', $logs);
        $this->assertSame('shadow', MonitoringConfig::mode());
        $this->assertSame($before, $this->checksums(['orders']), 'there is no enforcement path');
    }

    public function test_evaluation_never_changes_orders_wallets_ledger_holds_or_calls_providers(): void
    {
        Http::preventStrayRequests();
        config([
            'fintech.monitoring.rules.MON-ADDR-001.max_orders' => 1,
            'fintech.monitoring.rules.MON-PLIM-001.threshold_pct' => '1',
            'fintech.monitoring.rules.MON-STALL-001.sla_minutes' => 1,
            'fintech.monitoring.jurisdiction.policy' => ['ZZ' => 'deny'],
        ]);
        $this->providerLimit('1000');
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5, 'created_from_country' => 'ZZ', 'manual_review_reason' => 'NO_DEPOSIT_ADDRESS']);
        DB::table('orders')->where('id', $order->id)->update(['manual_review_at' => now()->subHour()]);

        $before = $this->checksums($this->protectedTables());
        $written = $this->evaluator()->evaluate($this->eventFor($order->fresh()));

        $this->assertNotEmpty($written);
        $this->assertGreaterThan(0, DB::table('monitoring_cases')->count());
        $this->assertSame($before, $this->checksums($this->protectedTables()));
        Http::assertNothingSent();
    }

    public function test_static_scan_monitoring_classes_reference_no_money_moving_or_provider_code(): void
    {
        $forbidden = [
            'HoldService', 'WalletHold', 'BalanceHold', 'LedgerPostingService', 'JournalDraft', 'App\\Domain\\Ledger',
            'ApprovalRequest', 'MakerChecker', 'StepUp', 'Kyc', 'OrderManualReviewService', 'GuestLimitService',
            'App\\Exchange\\Providers', 'ProviderAdapter', 'Http::', 'GuzzleHttp', 'Illuminate\\Support\\Facades\\Http',
            'WithdrawRequest', 'FinancialAuditWriter', 'financial_audit_entries', 'OrderService', 'WalletService',
            'Guest', 'guest_exchanges',
        ];
        $files = array_merge(
            glob(base_path('app/Domain/Monitoring/*.php')) ?: [],
            glob(base_path('app/Domain/Monitoring/*/*.php')) ?: [],
            [base_path('app/Providers/MonitoringServiceProvider.php'), base_path('app/Http/Controllers/Admin/MonitoringController.php')],
            glob(base_path('app/Console/Commands/Fintech/Monitoring*.php')) ?: [],
        );
        $this->assertGreaterThan(20, count($files));
        foreach ($files as $file) {
            $code = $this->strip((string) file_get_contents($file));
            foreach ($forbidden as $needle) {
                // 'isGuest' / 'is_guest' are flags, not references to guest code.
                $probe = str_replace(['isGuest', 'is_guest', 'guestOnly', 'guest_orders'], '', $code);
                $this->assertStringNotContainsString($needle, $probe, basename($file)." references {$needle}");
            }
            // Query-builder access may only touch monitoring_* tables.
            preg_match_all("/DB::table\('([a-z_]+)'\)/", $code, $m);
            foreach ($m[1] as $table) {
                $this->assertStringStartsWith('monitoring_', $table, basename($file).' touches '.$table);
            }
            // No Eloquent or builder write verbs outside the case service (which writes monitoring_cases only).
            $this->assertDoesNotMatchRegularExpression('/->(save|delete|forceDelete|insert|upsert|truncate|decrement)\(/', $code, basename($file));
            if (basename($file) !== 'MonitoringCaseService.php') {
                $this->assertDoesNotMatchRegularExpression('/->(update|create)\(|::create\(/', $code, basename($file));
            }
        }
    }

    public function test_orders_and_models_are_only_read_by_monitoring_code(): void
    {
        foreach (array_merge(glob(base_path('app/Domain/Monitoring/*.php')), glob(base_path('app/Domain/Monitoring/Rules/*.php'))) as $file) {
            $code = $this->strip((string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/Order::(create|query\(\)->update|query\(\)->delete)|DB::table\(\'orders\'\)->(update|insert|delete)/', $code, basename($file));
        }
    }

    private function strip(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($t) ? $t[1] : $t;
        }

        return $code;
    }
}
