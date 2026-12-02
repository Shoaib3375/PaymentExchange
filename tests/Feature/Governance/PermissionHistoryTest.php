<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\PermissionChange;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M09a: Permission history API tests.
 */
class PermissionHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_permission_history_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/admin/permission-history');

        $response->assertUnauthorized();
    }

    public function test_permission_history_requires_view_permission_history_permission(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        // No permissions assigned — should be forbidden.
        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/v1/admin/permission-history');

        $response->assertForbidden();
    }

    public function test_permission_history_returns_paginated_list(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->givePermissionTo('view-permission-history');

        // Create some test records.
        PermissionChange::create([
            'user_id'            => $admin->id,
            'changed_by'         => $admin->id,
            'action'             => 'ROLE_ASSIGNED',
            'permission_or_role' => 'auditor',
        ]);
        PermissionChange::create([
            'user_id'            => $admin->id,
            'changed_by'         => $admin->id,
            'action'             => 'GRANTED',
            'permission_or_role' => 'view-ledger',
        ]);

        $this->actingAs($admin, 'sanctum');

        $response = $this->getJson('/api/v1/admin/permission-history');

        $response->assertOk()
                 ->assertJsonStructure([
                     'success',
                     'data' => ['data', 'current_page', 'per_page', 'total'],
                 ]);

        $this->assertTrue($response->json('success'));
        $this->assertGreaterThanOrEqual(2, $response->json('data.total'));
    }

    public function test_permission_history_filters_by_user_id(): void
    {
        $admin  = User::factory()->create(['is_admin' => true]);
        $user2  = User::factory()->create();
        $admin->givePermissionTo('view-permission-history');

        PermissionChange::create([
            'user_id'            => $admin->id,
            'changed_by'         => $admin->id,
            'action'             => 'ROLE_ASSIGNED',
            'permission_or_role' => 'auditor',
        ]);
        PermissionChange::create([
            'user_id'            => $user2->id,
            'changed_by'         => $admin->id,
            'action'             => 'ROLE_ASSIGNED',
            'permission_or_role' => 'support_operator',
        ]);

        $this->actingAs($admin, 'sanctum');

        $response = $this->getJson('/api/v1/admin/permission-history?user_id=' . $user2->id);

        $response->assertOk();
        $this->assertSame(1, $response->json('data.total'));
        $this->assertSame($user2->id, $response->json('data.data.0.user_id'));
    }
}
