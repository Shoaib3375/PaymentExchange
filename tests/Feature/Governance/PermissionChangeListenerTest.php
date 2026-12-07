<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\PermissionChange;
use App\Models\User;
use Database\Seeders\GovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Listeners\PermissionChangeListener;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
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

    /**
     * Guards against event auto-discovery being disabled or broken (e.g. via
     * ->withEvents(discover: false)): the listener must be registered exactly
     * once for each of the four Spatie events.
     */
    public function test_listener_is_auto_discovered_exactly_once_per_spatie_event(): void
    {
        $expected = [
            PermissionAttachedEvent::class => 'handlePermissionAttached',
            PermissionDetachedEvent::class => 'handlePermissionDetached',
            RoleAttachedEvent::class       => 'handleRoleAttached',
            RoleDetachedEvent::class       => 'handleRoleDetached',
        ];

        $dispatcher = app('events');

        foreach ($expected as $eventClass => $method) {
            $this->assertTrue($dispatcher->hasListeners($eventClass), "No listener registered for {$eventClass}");

            // Other listeners (e.g. RoleChangeAuditListener) may share these events, so
            // count only PermissionChangeListener registrations.
            $ours = array_filter(
                $dispatcher->getListeners($eventClass),
                static function ($closure) use ($method): bool {
                    $listener = (new \ReflectionFunction($closure))->getStaticVariables()['listener'] ?? null;

                    return $listener === PermissionChangeListener::class . '@' . $method;
                }
            );

            $this->assertCount(1, $ours, "PermissionChangeListener@{$method} must be registered exactly once for {$eventClass}");
        }
    }

    public function test_flag_off_writes_no_history_and_raises_no_error(): void
    {
        config(['permission.events_enabled' => false]);

        $actor  = User::factory()->create(['is_admin' => true]);
        $target = User::factory()->create(['is_admin' => true]);
        Permission::firstOrCreate(['name' => 'view-ledger', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($actor);

        $target->assignRole('auditor');
        $target->givePermissionTo('view-ledger');
        $target->revokePermissionTo('view-ledger');
        $target->removeRole('auditor');

        $this->assertSame(0, PermissionChange::count());
        $this->assertFalse($target->fresh()->hasRole('auditor'));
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
