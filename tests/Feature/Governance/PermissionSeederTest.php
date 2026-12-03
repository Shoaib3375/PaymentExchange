<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * FE-M09a: Integration tests for the RolesAndPermissionsSeeder.
 *
 * Verifies that all required roles and permissions are created, that role-
 * to-permission assignments match the specification, and that the seeder is
 * idempotent (safe to run twice).
 */
class PermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_all_required_roles_are_created(): void
    {
        $expected = [
            'super_admin',
            'finance_admin',
            'treasury_operator',
            'compliance_officer',
            'reconciliation_operator',
            'withdrawal_approver',
            'auditor',
            'support_operator',
            'service_account',
        ];

        foreach ($expected as $role) {
            $this->assertDatabaseHas('roles', ['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_all_required_permissions_are_created(): void
    {
        $expected = [
            // Financial
            'view-ledger', 'post-ledger-entry', 'reverse-ledger-entry',
            'view-wallet', 'freeze-wallet', 'adjust-wallet-balance',
            'approve-withdrawal', 'reject-withdrawal', 'view-audit-log',
            'view-reconciliation', 'resolve-reconciliation-case',
            'view-webhooks', 'replay-webhooks', 'view-provider-logs',
            // Governance
            'approve-maker-checker', 'view-maker-checker', 'emergency-override',
            'manage-roles', 'manage-permissions', 'view-permission-history',
            // Config
            'manage-fee-config', 'manage-rate-config', 'manage-asset-config',
            'manage-withdrawal-limits', 'manage-provider-config',
        ];

        foreach ($expected as $perm) {
            $this->assertDatabaseHas('permissions', ['name' => $perm, 'guard_name' => 'web']);
        }
    }

    public function test_auditor_has_only_view_permissions(): void
    {
        $auditor = Role::findByName('auditor', 'web');
        $permissions = $auditor->permissions->pluck('name')->toArray();

        $this->assertNotEmpty($permissions);

        foreach ($permissions as $perm) {
            $this->assertStringStartsWith('view-', $perm, "Auditor has non-view permission: {$perm}");
        }
    }

    public function test_auditor_has_no_write_permissions(): void
    {
        $auditor = Role::findByName('auditor', 'web');
        $permissions = $auditor->permissions->pluck('name')->toArray();

        $forbidden = [
            'post-ledger-entry', 'reverse-ledger-entry', 'freeze-wallet',
            'adjust-wallet-balance', 'approve-withdrawal', 'reject-withdrawal',
            'resolve-reconciliation-case', 'replay-webhooks', 'approve-maker-checker',
            'emergency-override', 'manage-roles', 'manage-permissions',
            'manage-fee-config', 'manage-rate-config', 'manage-asset-config',
            'manage-withdrawal-limits', 'manage-provider-config',
        ];

        foreach ($forbidden as $f) {
            $this->assertNotContains($f, $permissions, "Auditor must NOT have permission: {$f}");
        }
    }

    public function test_super_admin_has_all_permissions(): void
    {
        $superAdmin = Role::findByName('super_admin', 'web');
        $allPerms   = Permission::where('guard_name', 'web')->pluck('name')->toArray();
        $rolePerms  = $superAdmin->permissions->pluck('name')->toArray();

        foreach ($allPerms as $perm) {
            $this->assertContains($perm, $rolePerms, "super_admin missing permission: {$perm}");
        }
    }

    public function test_service_account_has_only_read_permissions(): void
    {
        $sa = Role::findByName('service_account', 'web');
        $permissions = $sa->permissions->pluck('name')->toArray();

        $this->assertEqualsCanonicalizing(['view-ledger', 'view-wallet'], $permissions);
    }

    public function test_seeder_is_idempotent(): void
    {
        // Run the seeder a second time — should not throw or duplicate rows.
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertDatabaseCount('roles', Role::where('guard_name', 'web')->count());
        $this->assertSame(
            9,
            Role::where('guard_name', 'web')
                ->whereIn('name', [
                    'super_admin', 'finance_admin', 'treasury_operator', 'compliance_officer',
                    'reconciliation_operator', 'withdrawal_approver', 'auditor', 'support_operator', 'service_account',
                ])
                ->count(),
            'Seeder is not idempotent — duplicate roles detected',
        );
    }

    public function test_finance_admin_cannot_manage_provider_config(): void
    {
        $fa = Role::findByName('finance_admin', 'web');
        $permissions = $fa->permissions->pluck('name')->toArray();

        $this->assertNotContains('manage-provider-config', $permissions);
    }

    public function test_support_operator_cannot_approve_withdrawals(): void
    {
        $so = Role::findByName('support_operator', 'web');
        $permissions = $so->permissions->pluck('name')->toArray();

        $this->assertNotContains('approve-withdrawal', $permissions);
        $this->assertNotContains('reject-withdrawal', $permissions);
    }
}
