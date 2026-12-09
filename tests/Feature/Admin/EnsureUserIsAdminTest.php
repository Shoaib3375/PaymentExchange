<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Investigation\InvestigationServiceIdentity;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Characterization of the 'admin' route middleware (EnsureUserIsAdmin).
 *
 * Uses the real middleware on a real admin route with no extra permission gate
 * (GET /api/v1/admin/governance/summary) and calls the middleware directly.
 * Only the 'super_admin' (underscore) case depends on the uncommitted middleware change.
 */
class EnsureUserIsAdminTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/governance/summary';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function userWithRole(?string $role, bool $isAdmin = false): User
    {
        $user = User::factory()->create(['status' => 'active', 'is_admin' => $isAdmin]);
        if ($role !== null) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->assignRole($role);
        }

        return $user;
    }

    private function callMiddleware(?User $user): Response
    {
        $request = Request::create('/x', 'GET');
        $request->setUserResolver(fn () => $user);

        return (new EnsureUserIsAdmin)->handle($request, fn () => response()->json(['ok' => true]));
    }

    public function test_unauthenticated_request_gets_401_from_the_route(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_middleware_alone_returns_403_json_when_no_user(): void
    {
        $response = $this->callMiddleware(null);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Forbidden. Admin access required.', json_decode($response->getContent(), true)['message']);
    }

    public function test_ordinary_user_without_roles_is_forbidden(): void
    {
        $user = $this->userWithRole(null);

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertForbidden();
        $this->assertSame(403, $this->callMiddleware($user)->getStatusCode());
    }

    public function test_is_admin_flag_is_allowed(): void
    {
        $user = $this->userWithRole(null, true);

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();
        $this->assertSame(200, $this->callMiddleware($user)->getStatusCode());
    }

    public function test_admin_role_is_allowed(): void
    {
        $user = $this->userWithRole('admin');

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();
    }

    public function test_legacy_hyphenated_super_admin_role_is_allowed(): void
    {
        $user = $this->userWithRole('super-admin');

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();
    }

    /** Depends on the uncommitted change adding 'super_admin' to the middleware role list. */
    public function test_underscore_super_admin_role_is_allowed(): void
    {
        $user = $this->userWithRole('super_admin');

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();
        $this->assertSame(200, $this->callMiddleware($user)->getStatusCode());
    }

    public static function governanceRoles(): array
    {
        return [
            'auditor' => ['auditor'],
            'support_operator' => ['support_operator'],
            'finance_admin' => ['finance_admin'],
            'treasury_operator' => ['treasury_operator'],
            'compliance_officer' => ['compliance_officer'],
            'reconciliation_operator' => ['reconciliation_operator'],
            'withdrawal_approver' => ['withdrawal_approver'],
            'service_account' => ['service_account'],
        ];
    }

    #[DataProvider('governanceRoles')]
    public function test_governance_role_alone_does_not_pass(string $role): void
    {
        $user = $this->userWithRole($role);

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertForbidden();
        $this->assertSame(403, $this->callMiddleware($user)->getStatusCode());
    }

    public function test_investigation_service_identity_does_not_pass(): void
    {
        $user = InvestigationServiceIdentity::ensure();

        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertForbidden();
        $this->assertSame(403, $this->callMiddleware($user)->getStatusCode());
    }

    public function test_removing_the_role_revokes_access(): void
    {
        $user = $this->userWithRole('admin');
        $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();

        $user->removeRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame(403, $this->callMiddleware($user->fresh())->getStatusCode());
    }
}
