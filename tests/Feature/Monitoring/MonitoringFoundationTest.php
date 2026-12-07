<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringAuditWriter;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Config defaults, null sanctions driver, commands, append-only audit table, constraints.
 */
#[Group('monitoring')]
class MonitoringFoundationTest extends TestCase
{
    use MonitoringFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    // ── config defaults ──────────────────────────────────────────────────────

    public function test_shipped_defaults_are_off_shadow_null_driver_empty_policy_and_null_thresholds(): void
    {
        $cfg = config('fintech.monitoring');
        $this->assertFalse($cfg['enabled']);
        $this->assertSame('shadow', $cfg['mode']);
        $this->assertSame('monitoring', $cfg['queue']);
        $this->assertSame('null', $cfg['sanctions']['provider']);
        $this->assertSame([], $cfg['jurisdiction']['policy']);
        $this->assertSame(['MON-PLIM-001', 'MON-VEL-001', 'MON-ADDR-001', 'MON-CANCEL-001', 'MON-STALL-001', 'MON-JUR-001', 'MON-SCR-001'], array_keys($cfg['rules']));
        foreach ($cfg['rules'] as $id => $rule) {
            $this->assertTrue($rule['enabled'], "{$id} is on when monitoring is enabled");
            foreach ($rule as $key => $value) {
                if (in_array($key, ['threshold_pct', 'max_orders', 'window_minutes', 'max_cancelled', 'sla_minutes'], true)) {
                    $this->assertNull($value, "{$id}.{$key} is a PLACEHOLDER and must ship null (inert)");
                }
            }
        }
        $this->assertSame([null, null, null, null], array_values($cfg['cases']['sla_hours']));
        $this->assertSame([null, null, null], array_values($cfg['retention_days']));
    }

    public function test_unsupported_sanctions_driver_falls_back_to_null_and_warns(): void
    {
        $logs = [];
        Log::listen(function ($e) use (&$logs) {
            $logs[] = $e->message;
        });
        config(['fintech.monitoring.sanctions.provider' => 'some_vendor']);
        $this->app->forgetInstance(SanctionsScreeningInterface::class);

        $this->assertInstanceOf(NullSanctionsScreening::class, app(SanctionsScreeningInterface::class));
        $this->assertContains('monitoring.sanctions.driver_unsupported_using_null', $logs);
    }

    // ── commands ─────────────────────────────────────────────────────────────

    public function test_self_check_reports_flag_registry_null_driver_empty_policy_and_queue(): void
    {
        $this->artisan('fintech:monitoring-self-check')
            ->expectsOutputToContain('flag fintech.monitoring.enabled = false')
            ->expectsOutputToContain('rule registry: 7 rule(s)')
            ->expectsOutputToContain('NOT SCREENED')
            ->expectsOutputToContain('jurisdiction policy is EMPTY')
            ->expectsOutputToContain('queue connection = sync, queue name = monitoring')
            ->expectsOutputToContain("threshold 'threshold_pct' is null")
            ->expectsOutputToContain('tables: present')
            ->assertExitCode(0);
    }

    public function test_self_check_fails_when_the_registry_is_empty(): void
    {
        $this->app->singleton(RuleRegistry::class, fn () => new RuleRegistry([]));
        $this->artisan('fintech:monitoring-self-check')->expectsOutputToContain('FAIL')->assertExitCode(1);
    }

    public function test_report_is_read_only_and_works_with_the_flag_off(): void
    {
        $this->bootMonitoring(enabled: false);
        $this->makeGuestOrder();
        DB::table('monitoring_cases')->insert([
            'id' => (string) Str::uuid(), 'subject_type' => 'order', 'subject_id' => 'x', 'is_guest' => true,
            'highest_severity' => 'high', 'status' => 'open', 'opened_at' => now(),
        ]);
        $before = $this->checksums(['orders', 'monitoring_cases', 'monitoring_evaluations', 'monitoring_audit_entries']);

        $this->artisan('fintech:monitoring-report')->expectsOutputToContain('Open monitoring cases: 1')->assertExitCode(0);

        $this->assertSame($before, $this->checksums(['orders', 'monitoring_cases', 'monitoring_evaluations', 'monitoring_audit_entries']));
    }

    // ── schema and append-only audit ─────────────────────────────────────────

    public function test_tables_have_no_pii_style_columns(): void
    {
        $deny = '/(email|name|(^|_)ip($|_)|raw|document|token|phone|national|passport|birth|source_ip)|^address$|_address$/i';
        foreach (['monitoring_evaluations', 'monitoring_cases', 'monitoring_audit_entries'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression($deny, $column, "{$table}.{$column}");
            }
        }
    }

    public function test_audit_table_rejects_update_delete_and_truncate_and_chains_hashes(): void
    {
        $writer = new MonitoringAuditWriter;
        $a = $writer->write('case.opened', 'monitoring_case', 'c1', null, 'system', null, ['s' => 'open'], null, 'corr-1');
        $b = $writer->write('case.status_changed', 'monitoring_case', 'c1', 7, 'admin', ['s' => 'open'], ['s' => 'investigating'], 'because');
        $c = $writer->write('case.escalated', 'monitoring_case', 'c1', 7, 'admin', ['s' => 'investigating'], ['s' => 'escalated'], 'up');

        $rows = DB::table('monitoring_audit_entries')->whereIn('id', [$a, $b, $c])->orderBy('id')->get();
        $this->assertSame($rows[0]->entry_hash, $rows[1]->prev_hash);
        $this->assertSame($rows[1]->entry_hash, $rows[2]->prev_hash);
        $this->assertSame($rows[0]->sequence + 1, $rows[1]->sequence);
        $this->assertSame(64, strlen($rows[0]->entry_hash));
        $this->assertSame(str_repeat('0', 64), DB::table('monitoring_audit_entries')->where('stream_id', $rows[0]->stream_id)->orderBy('sequence')->value('prev_hash'));
        $this->assertSame(64, strlen((string) $rows[0]->ruleset_hash));

        foreach ([
            'UPDATE monitoring_audit_entries SET reason = \'x\' WHERE id = '.$a,
            'DELETE FROM monitoring_audit_entries WHERE id = '.$a,
            'TRUNCATE monitoring_audit_entries',
        ] as $sql) {
            try {
                DB::transaction(fn () => DB::unprepared($sql));
                $this->fail("Statement should be rejected: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
        $this->assertSame(3, DB::table('monitoring_audit_entries')->whereIn('id', [$a, $b, $c])->count());
    }

    public function test_evaluation_unique_key_and_one_open_case_per_subject(): void
    {
        $row = fn (array $o = []) => array_merge([
            'id' => (string) Str::uuid(), 'subject_type' => 'order', 'subject_id' => 'S1', 'is_guest' => true, 'rule_id' => 'MON-VEL-001',
            'rule_version' => '1', 'severity' => 'low', 'triggered' => true, 'explanation' => 'e', 'window_key' => 'w1', 'evaluated_at' => now(),
        ], $o);
        $this->assertSame(1, DB::table('monitoring_evaluations')->insertOrIgnore($row()));
        $this->assertSame(0, DB::table('monitoring_evaluations')->insertOrIgnore($row()), 'same subject, rule, version and window');
        $this->assertSame(1, DB::table('monitoring_evaluations')->insertOrIgnore($row(['window_key' => 'w2'])));

        $case = fn (string $status) => [
            'id' => (string) Str::uuid(), 'subject_type' => 'order', 'subject_id' => 'S1', 'is_guest' => true,
            'highest_severity' => 'high', 'status' => $status, 'opened_at' => now(),
        ];
        $this->assertSame(1, DB::table('monitoring_cases')->insertOrIgnore($case('open')));
        $this->assertSame(0, DB::table('monitoring_cases')->insertOrIgnore($case('investigating')), 'one open case per subject');
        DB::table('monitoring_cases')->where('subject_id', 'S1')->update(['status' => 'dismissed', 'decision' => 'dismissed', 'decision_reason' => 'r']);
        $this->assertSame(1, DB::table('monitoring_cases')->insertOrIgnore($case('open')), 'a closed case frees the subject');

        foreach ([['status' => 'bogus'], ['highest_severity' => 'extreme']] as $bad) {
            try {
                DB::transaction(fn () => DB::table('monitoring_cases')->insert(array_merge($case('open'), ['subject_id' => 'S2'], $bad)));
                $this->fail('CHECK constraint should reject '.json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_migration_down_refuses_while_rows_exist_and_changes_nothing(): void
    {
        (new MonitoringAuditWriter)->write('case.opened', 'monitoring_case', 'c-down');
        DB::table('monitoring_cases')->insert([
            'id' => (string) Str::uuid(), 'subject_type' => 'order', 'subject_id' => 'D1', 'is_guest' => false,
            'highest_severity' => 'low', 'status' => 'open', 'opened_at' => now(),
        ]);
        $audit = DB::table('monitoring_audit_entries')->count();
        $cases = DB::table('monitoring_cases')->count();

        foreach (['2027_03_01_000001_create_monitoring_evaluations_and_cases_tables', '2027_03_01_000002_create_monitoring_audit_entries_table'] as $name) {
            $migration = require database_path("migrations/{$name}.php");
            try {
                $migration->down();
                $this->fail("down() of {$name} must refuse while rows exist");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('no data was changed', $e->getMessage());
            }
        }

        $this->assertSame($audit, DB::table('monitoring_audit_entries')->count());
        $this->assertSame($cases, DB::table('monitoring_cases')->count());
        $this->assertTrue(Schema::hasTable('monitoring_cases') && Schema::hasTable('monitoring_audit_entries') && Schema::hasTable('monitoring_evaluations'));
    }

    public function test_audit_writer_leaves_financial_audit_entries_alone(): void
    {
        config(['fintech.audit.enabled' => true]);
        $before = DB::table('financial_audit_entries')->count();

        (new MonitoringAuditWriter)->write('case.opened', 'monitoring_case', 'c9');

        $this->assertSame($before, DB::table('financial_audit_entries')->count());
    }
}
