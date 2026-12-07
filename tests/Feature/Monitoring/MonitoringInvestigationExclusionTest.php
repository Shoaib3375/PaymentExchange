<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringAuditWriter;
use App\Domain\Monitoring\MonitoringCaseService;
use App\Domain\Monitoring\MonitoringEvaluator;
use App\Domain\Monitoring\RuleRegistry;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Investigation\InvestigationFixtures;
use Tests\TestCase;

/**
 * FE-M11 investigation API keeps excluding guest records. Guest-subject monitoring records stay out of it
 * (OWNER DECISION D-13 covers any future exposure). The investigation API reads no monitoring table.
 */
#[Group('monitoring')]
#[Group('guest-exchange-regression')]
class MonitoringInvestigationExclusionTest extends TestCase
{
    use InvestigationFixtures;
    use MonitoringFixtures;

    public function test_investigation_controllers_and_routes_do_not_touch_monitoring(): void
    {
        foreach (glob(app_path('Http/Controllers/Api/Internal/Investigation/*.php')) as $file) {
            $this->assertStringNotContainsStringIgnoringCase('monitoring', (string) file_get_contents($file), basename($file));
        }
        foreach (glob(app_path('Domain/Investigation/*.php')) as $file) {
            $this->assertStringNotContainsStringIgnoringCase('monitoring', (string) file_get_contents($file), basename($file));
        }
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'investigation')) {
                $this->assertStringNotContainsString('monitoring', $route->uri());
            }
        }
        // Monitoring routes live only under the admin prefix.
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'monitoring') && ! str_starts_with($route->uri(), 'horizon')) {
                $this->assertStringContainsString('v1/admin/monitoring', $route->uri());
            }
        }
    }

    public function test_guest_subject_monitoring_records_never_appear_in_investigation_responses(): void
    {
        Bus::fake();
        $this->bootInvestigation();
        $this->bootMonitoring(rules: ['MON-VEL-001' => ['max_orders' => 2, 'window_minutes' => 60, 'severity' => 'high']]);
        $audit = new MonitoringAuditWriter;
        $evaluator = new MonitoringEvaluator(app(RuleRegistry::class), new MonitoringCaseService($audit), $audit);

        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $guest = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 5]);
        $evaluator->evaluate($this->eventFor($guest));
        $this->assertSame(1, DB::table('monitoring_cases')->where('subject_id', $guest->uuid)->where('is_guest', true)->count());

        $this->assertSame(0, DB::table('financial_audit_entries')->count(), 'monitoring writes no FE-M03 row');
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'like', 'monitoring.%')->count(), 'no guest-subject outbox event');

        $h = $this->bearer($this->investigationToken());
        foreach (['ledger/journals', 'wallet-movements', 'wallet-holds', 'workflows', 'webhook-evidence', 'provider-records', 'reconciliation/runs', 'reconciliation/cases', 'audit-events', 'approval-events', 'permission-changes', 'outbox-events'] as $path) {
            $res = $this->getJson($this->base().$path, $h)->assertOk();
            $body = strtolower((string) $res->getContent());
            $this->assertStringNotContainsString('monitoring', $body, $path);
            $this->assertStringNotContainsString(strtolower($guest->uuid), $body, $path);
        }
    }

    public function test_guest_flag_is_stored_so_a_future_exposure_can_exclude_guests_at_the_query_level(): void
    {
        $this->assertContains('is_guest', Schema::getColumnListing('monitoring_cases'));
        $this->assertContains('is_guest', Schema::getColumnListing('monitoring_evaluations'));
    }
}
