<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\ApprovalRequest;
use App\Models\PermissionChange;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M10: Governance summary endpoint tests.
 *
 * AT-M10: governance summary returns all required integer keys.
 */
class GovernanceSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function adminUser(): User
    {
        return $this->makeAdmin();
    }

    public function test_governance_summary_requires_authentication(): void
    {
        $this->getJson('/api/v1/admin/governance/summary')->assertUnauthorized();
    }

    public function test_governance_summary_returns_all_required_keys(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/governance/summary');

        $response->assertOk()
            ->assertJsonStructure([
                'pending_approvals',
                'completed_approvals_today',
                'rejected_today',
                'emergency_overrides_last_30_days',
                'permission_changes_last_7_days',
            ]);
    }

    public function test_governance_summary_counts_are_integers(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/governance/summary');

        $response->assertOk();

        $data = $response->json();

        $this->assertIsInt($data['pending_approvals']);
        $this->assertIsInt($data['completed_approvals_today']);
        $this->assertIsInt($data['rejected_today']);
        $this->assertIsInt($data['emergency_overrides_last_30_days']);
        $this->assertIsInt($data['permission_changes_last_7_days']);
    }

    public function test_governance_summary_counts_pending_approvals(): void
    {
        $admin = $this->adminUser();
        $maker = User::factory()->create(['is_admin' => true]);

        // Create two pending approval requests with DIFFERENT operation types
        // (partial unique index prevents same type+maker in PENDING state)
        foreach (['LARGE_WITHDRAWAL', 'MANUAL_WALLET_ADJUSTMENT'] as $type) {
            ApprovalRequest::create([
                'id'               => (string) Str::uuid(),
                'operation_type'   => $type,
                'status'           => 'PENDING',
                'maker_id'         => $maker->id,
                'payload'          => ['amount' => '1000'],
                'requires_step_up' => false,
                'expires_at'       => Carbon::now()->addHours(24),
            ]);
        }

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/governance/summary');

        $response->assertOk();
        $this->assertGreaterThanOrEqual(2, $response->json('pending_approvals'));
    }

    public function test_governance_summary_counts_permission_changes_last_7_days(): void
    {
        $admin  = $this->adminUser();
        $target = User::factory()->create(['is_admin' => true]);

        // Create a permission change within last 7 days
        PermissionChange::create([
            'user_id'            => $target->id,
            'changed_by'         => $admin->id,
            'action'             => 'GRANTED',
            'permission_or_role' => 'view-audit-log',
            'reason'             => 'test',
        ]);

        // Create one older than 7 days (should not be counted)
        PermissionChange::create([
            'user_id'            => $target->id,
            'changed_by'         => $admin->id,
            'action'             => 'REVOKED',
            'permission_or_role' => 'view-audit-log',
            'reason'             => 'old',
            'created_at'         => Carbon::now()->subDays(10),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/governance/summary');

        $response->assertOk();
        $this->assertGreaterThanOrEqual(1, $response->json('permission_changes_last_7_days'));
    }

    public function test_governance_summary_counts_emergency_overrides(): void
    {
        $admin = $this->adminUser();
        $maker = User::factory()->create(['is_admin' => true]);

        // Create an emergency override using a valid operation_type
        ApprovalRequest::create([
            'id'                 => (string) Str::uuid(),
            'operation_type'     => 'TREASURY_TRANSFER',
            'status'             => 'APPROVED',
            'maker_id'           => $maker->id,
            'payload'            => ['reason' => 'break-glass'],
            'requires_step_up'   => false,
            'emergency_override' => true,
            'expires_at'         => Carbon::now()->addHours(1),
            'decided_at'         => Carbon::now(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/governance/summary');

        $response->assertOk();
        $this->assertGreaterThanOrEqual(1, $response->json('emergency_overrides_last_30_days'));
    }
}
