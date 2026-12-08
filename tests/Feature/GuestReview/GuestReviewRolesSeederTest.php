<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

#[Group('guest-manual-review-roles')]
class GuestReviewRolesSeederTest extends TestCase
{
    use RefreshDatabase;

    private const PERMS = [
        'view-guest-manual-review', 'review-guest-manual-review', 'recommend-guest-refund',
        'escalate-guest-manual-review', 'decide-guest-compliance-hold', 'approve-guest-refund',
        'record-guest-refund', 'cancel-guest-manual-review-order', 'resolve-guest-manual-review',
    ];

    private const MATRIX = [
        'operations_reviewer' => [
            'view-guest-manual-review', 'review-guest-manual-review', 'recommend-guest-refund',
            'escalate-guest-manual-review', 'cancel-guest-manual-review-order', 'resolve-guest-manual-review',
        ],
        'finance_approver' => ['view-guest-manual-review', 'approve-guest-refund', 'record-guest-refund'],
        'compliance_officer' => ['view-guest-manual-review', 'decide-guest-compliance-hold'],
        'auditor' => ['view-guest-manual-review'],
    ];

    private function guestPerms(string $role): array
    {
        $p = Role::findByName($role, 'web')->permissions->pluck('name')->intersect(self::PERMS)->values()->all();
        sort($p);

        return $p;
    }

    public function test_new_roles_and_permissions_exist_and_matrix_matches(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (self::PERMS as $p) {
            $this->assertDatabaseHas('permissions', ['name' => $p, 'guard_name' => 'web']);
        }
        foreach (self::MATRIX as $role => $perms) {
            sort($perms);
            $this->assertSame($perms, $this->guestPerms($role), "matrix mismatch for {$role}");
        }
    }

    public function test_separation_of_duties_in_the_matrix(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertNotContains('approve-guest-refund', $this->guestPerms('compliance_officer'));
        $this->assertNotContains('record-guest-refund', $this->guestPerms('compliance_officer'));
        foreach (['review-guest-manual-review', 'recommend-guest-refund', 'escalate-guest-manual-review', 'decide-guest-compliance-hold', 'cancel-guest-manual-review-order', 'resolve-guest-manual-review'] as $p) {
            $this->assertNotContains($p, $this->guestPerms('finance_approver'));
        }
        foreach (['approve-guest-refund', 'record-guest-refund', 'decide-guest-compliance-hold'] as $p) {
            $this->assertNotContains($p, $this->guestPerms('operations_reviewer'));
        }
    }

    public function test_other_existing_roles_do_not_receive_guest_review_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (['finance_admin', 'treasury_operator', 'reconciliation_operator', 'withdrawal_approver', 'support_operator', 'service_account'] as $role) {
            $this->assertSame([], $this->guestPerms($role), "{$role} must not get guest review permissions");
        }
    }

    public function test_super_admin_receives_all_guest_review_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $expected = self::PERMS;
        sort($expected);
        $this->assertSame($expected, $this->guestPerms('super_admin'));
    }

    public function test_seeder_is_idempotent_for_new_roles_and_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $roles = Role::count();
        $perms = Permission::count();
        $matrix = array_map(fn ($r) => $this->guestPerms($r), array_keys(self::MATRIX));

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame($roles, Role::count());
        $this->assertSame($perms, Permission::count());
        $this->assertSame($matrix, array_map(fn ($r) => $this->guestPerms($r), array_keys(self::MATRIX)));
        $this->assertSame(1, Role::where('name', 'operations_reviewer')->count());
        $this->assertSame(1, Role::where('name', 'finance_approver')->count());
    }

    public function test_config_defaults_and_flag_stays_off(): void
    {
        $this->assertFalse((bool) config('fintech.guest.manual_review.enabled'));
        $this->assertSame(60, config('fintech.guest.manual_review.sla.initial_review_minutes'));
        $this->assertSame(1440, config('fintech.guest.manual_review.sla.resolution_minutes'));
        $this->assertTrue(config('fintech.guest.manual_review.sod.strict'));
        $this->assertSame(
            ['operations_reviewer' => 2, 'finance_approver' => 2, 'compliance_officer' => 1],
            config('fintech.guest.manual_review.readiness.min_per_role')
        );
    }
}
