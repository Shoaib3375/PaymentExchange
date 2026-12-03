<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\PermissionChange;
use App\Models\User;
use Database\Seeders\GovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Phase 1 hardening: Spatie events are enabled and PermissionChangeListener
 * records rows end-to-end through the normal Spatie API.
 */
class PermissionChangeListenerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GovernanceSeeder::class);
        PermissionChange::query()->delete();
    }

    public function test_events_are_enabled_by_default_config(): void
    {
        $this->assertTrue((bool) config('permission.events_enabled'));
    }

    public function test_role_and_permission_changes_are_recorded_with_actor(): void
    {
        $actor  = User::factory()->create(['is_admin' => true]);
        $target = User::factory()->create(['is_admin' => true]);
        Permission::firstOrCreate(['name' => 'view-ledger', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($actor);

        $target->assignRole('auditor');
        $target->givePermissionTo('view-ledger');
        $target->revokePermissionTo('view-ledger');
        $target->removeRole('auditor');

        foreach ([
            ['ROLE_ASSIGNED', 'auditor'],
            ['GRANTED', 'view-ledger'],
            ['REVOKED', 'view-ledger'],
            ['ROLE_REMOVED', 'auditor'],
        ] as [$action, $name]) {
            $this->assertDatabaseHas('permission_changes', [
                'user_id'            => $target->id,
                'changed_by'         => $actor->id,
                'action'             => $action,
                'permission_or_role' => $name,
            ]);
        }
        $this->assertSame(4, PermissionChange::where('user_id', $target->id)->count());
    }

    public function test_changes_without_authenticated_user_record_null_actor(): void
    {
        $target = User::factory()->create(['is_admin' => true]);
        Permission::firstOrCreate(['name' => 'view-ledger', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $target->assignRole('auditor');
        $target->givePermissionTo('view-ledger');

        $this->assertDatabaseHas('permission_changes', [
            'user_id'            => $target->id,
            'changed_by'         => null,
            'action'             => 'ROLE_ASSIGNED',
            'permission_or_role' => 'auditor',
        ]);
        $this->assertDatabaseHas('permission_changes', [
            'user_id'            => $target->id,
            'changed_by'         => null,
            'action'             => 'GRANTED',
            'permission_or_role' => 'view-ledger',
        ]);
    }

    public function test_role_level_permission_changes_do_not_write_user_history(): void
    {
        $role = Role::findByName('auditor', 'web');
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'view-ledger', 'guard_name' => 'web']));

        $this->assertSame(0, PermissionChange::count());
    }

    public function test_governance_seeder_is_idempotent_and_writes_no_user_history(): void
    {
        $permissions = Permission::count();
        $roles       = Role::count();

        $this->seed(GovernanceSeeder::class);
        $this->seed(GovernanceSeeder::class);

        $this->assertSame($permissions, Permission::count());
        $this->assertSame($roles, Role::count());
        $this->assertSame(0, PermissionChange::count());
    }
}
