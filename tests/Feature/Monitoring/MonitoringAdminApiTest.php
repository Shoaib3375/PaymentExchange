<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\Models\MonitoringCase;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Admin API: permissions (FE-M09 style), transition map incl. self-edges, idempotent same-status PATCH,
 * decision reason, audit/outbox side effects. Recording a decision never acts on an order.
 */
#[Group('monitoring')]
class MonitoringAdminApiTest extends TestCase
{
    use MonitoringFixtures;

    private const BASE = '/api/v1/admin/monitoring';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->bootMonitoring();
    }

    private function makeCase(string $status = 'open', bool $guest = true, string $severity = 'high'): string
    {
        $id = (string) Str::uuid();
        DB::table('monitoring_cases')->insert([
            'id' => $id, 'subject_type' => 'order', 'subject_id' => (string) Str::uuid(), 'is_guest' => $guest,
            'highest_severity' => $severity, 'status' => $status, 'rule_ids' => json_encode(['MON-VEL-001']),
            'evidence' => json_encode([['kind' => 'order', 'ref' => 'x', 'note_code' => 'n']]),
            'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function roleUser(string $role): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $u = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        $u->assignRole($role);

        return $u;
    }

    private function patchCase(User $u, string $id, array $body)
    {
        return $this->actingAs($u, 'sanctum')->patchJson(self::BASE."/cases/{$id}/status", $body);
    }

    // ── transition map ───────────────────────────────────────────────────────

    public function test_every_status_has_a_self_edge_and_terminals_only_have_it(): void
    {
        foreach (MonitoringCase::STATUS_TRANSITIONS as $from => $targets) {
            $this->assertContains($from, $targets, "{$from} needs a self-edge");
        }
        $this->assertSame(['resolved'], MonitoringCase::STATUS_TRANSITIONS['resolved']);
        $this->assertSame(['dismissed'], MonitoringCase::STATUS_TRANSITIONS['dismissed']);
        $this->assertEqualsCanonicalizing(
            ['open', 'investigating', 'escalated', 'awaiting_provider', 'resolved', 'dismissed'],
            array_keys(MonitoringCase::STATUS_TRANSITIONS)
        );
        foreach (MonitoringCase::STATUS_TRANSITIONS as $targets) {
            foreach ($targets as $t) {
                $this->assertArrayHasKey($t, MonitoringCase::STATUS_TRANSITIONS, 'every target is a known status');
            }
        }
    }

    public function test_valid_edges_are_applied_and_audited(): void
    {
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        $id = $this->makeCase('open');

        $this->patchCase($admin, $id, ['status' => 'investigating'])->assertOk()->assertJsonPath('status', 'investigating');
        $this->patchCase($admin, $id, ['status' => 'awaiting_provider'])->assertOk()->assertJsonPath('status', 'awaiting_provider');
        $this->patchCase($admin, $id, ['status' => 'ESCALATED'])->assertOk()->assertJsonPath('status', 'escalated');

        $this->assertSame(['case.status_changed', 'case.status_changed', 'case.escalated'], DB::table('monitoring_audit_entries')->orderBy('id')->pluck('action')->all());
    }

    public function test_invalid_edge_returns_422_with_allowed_list_and_changes_nothing(): void
    {
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        $id = $this->makeCase('resolved');
        DB::table('monitoring_cases')->where('id', $id)->update(['decision' => 'resolved', 'decision_reason' => 'done']);
        $audit = DB::table('monitoring_audit_entries')->count();

        $this->patchCase($admin, $id, ['status' => 'open'])->assertStatus(422)
            ->assertJsonPath('current_status', 'resolved')->assertJsonPath('allowed', ['resolved']);
        $this->patchCase($admin, $id, ['status' => 'nonsense'])->assertStatus(422);

        $this->assertSame('resolved', DB::table('monitoring_cases')->where('id', $id)->value('status'));
        $this->assertSame($audit, DB::table('monitoring_audit_entries')->count());
    }

    public function test_same_status_patch_is_idempotent_200_unchanged_with_no_audit_outbox_or_row_change(): void
    {
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        foreach (array_keys(MonitoringCase::STATUS_TRANSITIONS) as $status) {
            $id = $this->makeCase($status, guest: false);
            if (in_array($status, ['resolved', 'dismissed'], true)) {
                DB::table('monitoring_cases')->where('id', $id)->update(['decision' => $status, 'decision_reason' => 'r']);
            }
            $row = (array) DB::table('monitoring_cases')->where('id', $id)->first();
            $audit = DB::table('monitoring_audit_entries')->count();
            $outbox = DB::table('outbox_events')->where('event_type', 'like', 'monitoring.%')->count();

            $this->patchCase($admin, $id, ['status' => $status])->assertOk()->assertExactJson(['unchanged' => true, 'status' => $status]);
            $this->patchCase($admin, $id, ['status' => strtoupper($status), 'reason' => 'ignored'])->assertOk()->assertJsonPath('unchanged', true);

            $this->assertSame($row, (array) DB::table('monitoring_cases')->where('id', $id)->first());
            $this->assertSame($audit, DB::table('monitoring_audit_entries')->count());
            $this->assertSame($outbox, DB::table('outbox_events')->where('event_type', 'like', 'monitoring.%')->count());
        }
    }

    public function test_resolving_or_dismissing_requires_a_reason_and_records_the_decision_only(): void
    {
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        $order = $this->makeGuestOrder();
        $id = $this->makeCase('investigating');
        $orderBefore = (array) DB::table('orders')->where('id', $order->id)->first();

        $this->patchCase($admin, $id, ['status' => 'resolved'])->assertStatus(422)->assertJsonPath('errors.reason.0', 'A reason is required for this status.');
        $this->patchCase($admin, $id, ['status' => 'dismissed', 'reason' => '  '])->assertStatus(422);
        $this->assertSame('investigating', DB::table('monitoring_cases')->where('id', $id)->value('status'));

        $this->patchCase($admin, $id, ['status' => 'dismissed', 'reason' => 'false positive, reviewed'])->assertOk()
            ->assertJsonPath('decision', 'dismissed')->assertJsonPath('decided_by', $admin->id);
        $this->assertSame(['case.decision_recorded'], DB::table('monitoring_audit_entries')->pluck('action')->all());
        $this->assertSame($orderBefore, (array) DB::table('orders')->where('id', $order->id)->first(), 'a decision acts on nothing');
    }

    // ── permissions ──────────────────────────────────────────────────────────

    public function test_unauthenticated_requests_are_401(): void
    {
        $id = $this->makeCase();
        foreach (['evaluations', 'cases', "cases/{$id}", 'dashboard'] as $path) {
            $this->getJson(self::BASE.'/'.$path)->assertStatus(401);
        }
        $this->patchJson(self::BASE."/cases/{$id}/status", ['status' => 'investigating'])->assertStatus(401);
    }

    public function test_ordinary_admin_without_the_permission_gets_403_everywhere(): void
    {
        $admin = $this->makeAdmin(); // has the FE-M09a permissions, not the monitoring ones
        $id = $this->makeCase();
        foreach (['evaluations', 'cases', "cases/{$id}", 'dashboard'] as $path) {
            $this->actingAs($admin, 'sanctum')->getJson(self::BASE.'/'.$path)->assertStatus(403);
        }
        $this->patchCase($admin, $id, ['status' => 'investigating'])->assertStatus(403);
        $this->assertSame('open', DB::table('monitoring_cases')->where('id', $id)->value('status'));
    }

    public function test_non_admin_user_with_the_permission_is_still_rejected_by_the_admin_middleware(): void
    {
        $user = $this->makeUser();
        Permission::firstOrCreate(['name' => 'view-monitoring', 'guard_name' => 'web']);
        $user->givePermissionTo('view-monitoring');

        $this->actingAs($user, 'sanctum')->getJson(self::BASE.'/dashboard')->assertStatus(403);
    }

    public function test_view_only_permission_reads_but_cannot_patch(): void
    {
        $viewer = $this->adminWith(['view-monitoring']);
        $id = $this->makeCase();

        $this->actingAs($viewer, 'sanctum')->getJson(self::BASE.'/dashboard')->assertOk();
        $this->actingAs($viewer, 'sanctum')->getJson(self::BASE."/cases/{$id}")->assertOk()->assertJsonPath('id', $id);
        $this->patchCase($viewer, $id, ['status' => 'investigating'])->assertStatus(403);
    }

    public function test_seeded_roles_auditor_is_view_only_and_compliance_and_super_admin_can_resolve(): void
    {
        $id = $this->makeCase();

        $auditor = $this->roleUser('auditor');
        $this->actingAs($auditor, 'sanctum')->getJson(self::BASE.'/cases')->assertOk();
        $this->actingAs($auditor, 'sanctum')->getJson(self::BASE.'/evaluations')->assertOk();
        $this->patchCase($auditor, $id, ['status' => 'investigating'])->assertStatus(403);

        $compliance = $this->roleUser('compliance_officer');
        $this->patchCase($compliance, $id, ['status' => 'investigating'])->assertOk();

        $super = $this->roleUser('super_admin');
        $this->patchCase($super, $id, ['status' => 'escalated'])->assertOk();

        foreach (['finance_admin', 'support_operator', 'reconciliation_operator', 'withdrawal_approver', 'treasury_operator'] as $role) {
            $this->actingAs($this->roleUser($role), 'sanctum')->getJson(self::BASE.'/dashboard')->assertStatus(403);
        }
    }

    public function test_seeder_adds_the_permissions_idempotently_without_widening_other_roles(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(1, Permission::where('name', 'view-monitoring')->count());
        $this->assertSame(1, Permission::where('name', 'resolve-monitoring-case')->count());
        $holders = fn (string $perm) => Role::whereHas('permissions', fn ($q) => $q->where('name', $perm))->pluck('name')->sort()->values()->all();
        $this->assertSame(['auditor', 'compliance_officer', 'super_admin'], $holders('view-monitoring'));
        $this->assertSame(['compliance_officer', 'super_admin'], $holders('resolve-monitoring-case'));
    }

    // ── reads ────────────────────────────────────────────────────────────────

    public function test_dashboard_and_lists_return_counts_and_pii_free_rows(): void
    {
        $admin = $this->adminWith(['view-monitoring']);
        $this->makeCase('open', true, 'high');
        $this->makeCase('investigating', false, 'critical');

        $dash = $this->actingAs($admin, 'sanctum')->getJson(self::BASE.'/dashboard')->assertOk()
            ->assertJsonPath('mode', 'shadow')->assertJsonPath('sanctions_driver', 'null')
            ->assertJsonPath('cases_by_status.open', 1)->assertJsonPath('cases_by_severity.critical', 1)->json();
        $this->assertArrayHasKey('aging', $dash);

        $this->actingAs($admin, 'sanctum')->getJson(self::BASE.'/cases?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson(self::BASE.'/cases/not-a-uuid')->assertStatus(404);
        $this->actingAs($admin, 'sanctum')->getJson(self::BASE.'/cases/'.Str::uuid())->assertStatus(404);
    }

    // ── outbox (shadow) ──────────────────────────────────────────────────────

    public function test_escalation_emits_a_registered_outbox_event_for_non_guest_subjects_only(): void
    {
        $admin = $this->adminWith(['view-monitoring', 'resolve-monitoring-case']);
        $guest = $this->makeCase('open', true);
        $user = $this->makeCase('open', false);

        $this->patchCase($admin, $guest, ['status' => 'escalated'])->assertOk();
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'like', 'monitoring.%')->count(), 'no guest-subject outbox event');

        $this->patchCase($admin, $user, ['status' => 'escalated'])->assertOk();
        $row = DB::table('outbox_events')->where('event_type', 'monitoring.case.escalated')->first();
        $this->assertNotNull($row);
        $this->assertSame($user, $row->aggregate_id);
        $this->assertArrayHasKey('monitoring.case.escalated', config('outbox_schemas'));
        $this->assertArrayHasKey('monitoring.case.opened', config('outbox_schemas'));
    }
}
