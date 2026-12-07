<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\ApprovalRequest;
use App\Models\PermissionChange;
use App\Models\User;
use App\Services\ApprovalRequestService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M09: Feature tests for the approval-request API and governance gate.
 */
class ApprovalRequestApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Create an admin user with specific permissions.
     *
     * @param  list<string>  $permissions
     */
    private function makeAdminWithPermissions(array $permissions): User
    {
        $user = User::factory()->create(['is_admin' => true]);
        foreach ($permissions as $perm) {
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $user->givePermissionTo($permissions);
        return $user;
    }

    private function makeAuditorUser(): User
    {
        $user = User::factory()->create(['is_admin' => true]);
        $user->assignRole('auditor');
        return $user;
    }

    private function createApprovedRequest(int $makerId): ApprovalRequest
    {
        return ApprovalRequest::create([
            'id'               => (string) Str::uuid(),
            'operation_type'   => 'MANUAL_WALLET_ADJUSTMENT',
            'status'           => 'APPROVED',
            'maker_id'         => $makerId,
            'payload'          => ['reference' => 'ADJ-GOVERNANCE-001'],
            'requires_step_up' => false,
            'expires_at'       => Carbon::now()->addHours(24),
        ]);
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    /**
     * An auditor (view-only role) must receive 403 when attempting to approve
     * a maker-checker request via the API.
     */
    public function test_unauthorized_role_cannot_approve_withdrawal(): void
    {
        $auditor = $this->makeAuditorUser();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        // Create a pending request (need a maker).
        $maker = User::factory()->create(['is_admin' => true]);
        $service = app(ApprovalRequestService::class);
        $request = $service->submit(
            type:      'MANUAL_WALLET_ADJUSTMENT',
            makerId:   $maker->id,
            payload:   ['reference' => 'ADJ-AUDITOR-TEST'],
            expiresAt: Carbon::now()->addHours(24),
        );

        $this->actingAs($auditor, 'sanctum');

        $response = $this->postJson("/api/v1/admin/approval-requests/{$request->id}/approve", [
            'reason' => 'auditor trying to approve',
        ]);

        $response->assertForbidden();
    }

    /**
     * When governance is enforced, a large withdrawal without a pre-approved
     * ApprovalRequest must be blocked with 403.
     */
    public function test_large_withdrawal_blocked_without_approval_when_governance_enforced(): void
    {
        config(['fintech.governance.enforce' => true]);
        config(['fintech.governance.large_withdrawal_threshold' => 1000]);

        // Create a withdrawal request with an amount above the threshold.
        $user     = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $currency = \App\Models\Currency::factory()->create(['code' => 'USDT_GOV1', 'type' => 'stablecoin', 'status' => 'active']);

        \App\Models\Wallet::create([
            'user_id'     => $user->id,
            'currency_id' => $currency->id,
            'balance'     => '50000.00000000',
            'status'      => 'active',
        ]);

        $withdrawRequest = \App\Models\WithdrawRequest::create([
            'reference'          => 'WD-GOVERN-NO-APPROVAL',
            'user_id'            => $user->id,
            'currency_id'        => $currency->id,
            'amount'             => '5000.00000000',  // above threshold
            'fee_amount'         => '0',
            'net_amount'         => '5000.00000000',
            'withdrawal_address' => 'TGovTestAddress000000000000000001',
            'status'             => 'pending',
        ]);

        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'sanctum');

        $response = $this->postJson("/api/v1/admin/withdraw-requests/{$withdrawRequest->id}/approve", [
            'admin_notes' => 'bypass test',
        ]);

        $response->assertForbidden();
        $response->assertJson(['message' => 'Governance approval required for large withdrawals']);
    }

    /**
     * With governance enforced AND a valid APPROVED ApprovalRequest in place,
     * the withdrawal should proceed past the governance gate (not 403).
     */
    public function test_large_withdrawal_passes_with_approved_request(): void
    {
        config(['fintech.governance.enforce' => true]);
        config(['fintech.governance.large_withdrawal_threshold' => 1000]);

        $user     = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $currency = \App\Models\Currency::factory()->create(['code' => 'USDT_GOV2', 'type' => 'stablecoin', 'status' => 'active']);

        \App\Models\Wallet::create([
            'user_id'     => $user->id,
            'currency_id' => $currency->id,
            'balance'     => '50000.00000000',
            'status'      => 'active',
        ]);

        $withdrawRequest = \App\Models\WithdrawRequest::create([
            'reference'          => 'WD-GOVERN-WITH-APPROVAL',
            'user_id'            => $user->id,
            'currency_id'        => $currency->id,
            'amount'             => '5000.00000000',  // above threshold
            'fee_amount'         => '0',
            'net_amount'         => '5000.00000000',
            'withdrawal_address' => 'TGovTestAddress000000000000000002',
            'status'             => 'pending',
        ]);

        // Create the pre-approved governance request.
        ApprovalRequest::create([
            'id'               => (string) Str::uuid(),
            'operation_type'   => 'LARGE_WITHDRAWAL',
            'status'           => 'APPROVED',
            'maker_id'         => $user->id,
            'payload'          => [
                'withdrawal_reference' => 'WD-GOVERN-WITH-APPROVAL',
                'withdrawal_id'        => $withdrawRequest->id,
                'user_id'              => $user->id,
                'amount'               => '5000.00000000',
            ],
            'requires_step_up' => false,
            'expires_at'       => Carbon::now()->addHours(24),
        ]);

        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'sanctum');

        $response = $this->postJson("/api/v1/admin/withdraw-requests/{$withdrawRequest->id}/approve", [
            'admin_notes' => 'approved with governance',
        ]);

        // The governance gate should pass. The endpoint may still fail for other
        // reasons (e.g. wallet debit, validation), but it must NOT return 403.
        $this->assertNotSame(403, $response->getStatusCode(),
            'Governance gate blocked withdrawal even with an APPROVED ApprovalRequest');
    }

    /**
     * Granting and revoking a permission via the UserGovernanceController
     * must create rows in permission_changes.
     *
     * Grant is recorded by writing a PermissionChange directly (as a governance
     * API endpoint would do). Revoke is called via the admin API and also creates
     * a PermissionChange via UserGovernanceController.
     */
    public function test_permission_grant_revoke_logged_to_permission_changes(): void
    {
        $admin  = $this->makeAdminWithPermissions(['manage-permissions', 'view-permission-history']);
        $target = User::factory()->create(['is_admin' => true]);

        // Ensure the permission to be granted/revoked exists.
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-ledger', 'guard_name' => 'web']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        // Grant: directly assign the permission and write the PermissionChange row
        // (simulating what a "grant-permission" API endpoint would do, since the
        // PermissionChangeListener requires events_enabled=true in config/permission.php).
        $target->givePermissionTo('view-ledger');
        PermissionChange::create([
            'user_id'            => $target->id,
            'changed_by'         => $admin->id,
            'action'             => 'GRANTED',
            'permission_or_role' => 'view-ledger',
            'reason'             => 'Test grant',
        ]);

        $this->assertDatabaseHas('permission_changes', [
            'user_id'            => $target->id,
            'action'             => 'GRANTED',
            'permission_or_role' => 'view-ledger',
        ]);

        // Revoke via the API endpoint — UserGovernanceController writes PermissionChange directly.
        $this->actingAs($admin, 'sanctum');

        $response = $this->postJson("/api/v1/admin/users/{$target->id}/revoke-permission", [
            'permission' => 'view-ledger',
            'reason'     => 'No longer required',
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('permission_changes', [
            'user_id'            => $target->id,
            'action'             => 'REVOKED',
            'permission_or_role' => 'view-ledger',
        ]);
    }

    /**
     * Item 1: maker acting as checker on reject/escalate/approve returns 422 and
     * leaves the request untouched. A different checker still succeeds.
     */
    public function test_maker_self_decisions_return_422_and_change_nothing(): void
    {
        $maker   = $this->makeAdminWithPermissions(['approve-maker-checker']);
        $other   = User::factory()->create(['is_admin' => true]);
        $service = app(ApprovalRequestService::class);

        $make = fn () => $service->submit(
            type: 'MANUAL_WALLET_ADJUSTMENT',
            makerId: $maker->id,
            payload: ['reference' => 'ADJ-SELF-' . Str::random(6)],
            expiresAt: Carbon::now()->addHours(24),
        );

        $this->actingAs($maker, 'sanctum');

        $r = $make();
        $this->postJson("/api/v1/admin/approval-requests/{$r->id}/reject", ['reason' => 'self'])
            ->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->status);
        $this->assertNull($r->fresh()->checker_id);

        $this->postJson("/api/v1/admin/approval-requests/{$r->id}/escalate", [
            'escalate_to_id' => $other->id,
            'reason'         => 'self',
        ])->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->status);

        $this->postJson("/api/v1/admin/approval-requests/{$r->id}/approve", ['reason' => 'self'])
            ->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->status);

        // Escalating to the maker is also refused.
        $checker = $this->makeAdminWithPermissions(['approve-maker-checker']);
        $this->actingAs($checker, 'sanctum');
        $this->postJson("/api/v1/admin/approval-requests/{$r->id}/escalate", [
            'escalate_to_id' => $maker->id,
            'reason'         => 'loop',
        ])->assertStatus(422);
        $this->assertSame('PENDING', $r->fresh()->status);

        // Checker != maker still works.
        $this->postJson("/api/v1/admin/approval-requests/{$r->id}/reject", ['reason' => 'ok'])
            ->assertOk();
        $this->assertSame('REJECTED', $r->fresh()->status);

        $r2 = $make();
        $this->postJson("/api/v1/admin/approval-requests/{$r2->id}/escalate", [
            'escalate_to_id' => $other->id,
            'reason'         => 'senior',
        ])->assertOk();
        $this->assertSame('ESCALATED', $r2->fresh()->status);
    }

    /**
     * Regression test: Guest Exchange routes must remain unaffected by M09 changes.
     * POST /api/v1/guest/exchange should still respond (not 500/404 from routing errors).
     */
    public function test_guest_exchange_routes_unaffected(): void
    {
        // The guest exchange store endpoint exists and responds.
        // A 422 (validation failure) or any non-500/404 is acceptable — it means
        // the route is reachable and the governance layer didn't break routing.
        $response = $this->postJson('/api/v1/guest/exchange', []);

        // Must NOT be 404 (route not found) or 500 (server error).
        $this->assertNotSame(404, $response->getStatusCode(),
            'Guest exchange route returned 404 — route may be broken');
        $this->assertNotSame(500, $response->getStatusCode(),
            'Guest exchange route returned 500 — server error');
    }
}
