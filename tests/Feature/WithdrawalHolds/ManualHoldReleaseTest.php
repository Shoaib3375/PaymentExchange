<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Maker-checker manual release of stranded withdrawal holds (owner decision 4).
 */
#[Group('withdrawal-holds')]
class ManualHoldReleaseTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private User $maker;

    private User $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->holdsOn();
        config(['fintech.audit.enabled' => true]);
        Permission::firstOrCreate(['name' => 'release-wallet-hold', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->maker = $this->makeAdmin();
        $this->checker = $this->makeAdmin();
        $this->maker->givePermissionTo('release-wallet-hold');
        $this->checker->givePermissionTo('release-wallet-hold');
        $this->defaultAdmin();
    }

    /** @return array{0:WithdrawRequest,1:Wallet} a hold-backed withdrawal whose withdrawal is then rejected (stranded hold) */
    private function stranded(): array
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);

        return [$w->fresh(), $wallet];
    }

    private function file(?User $as, int $holdId, int $withdrawalId, string $reference, string $reason = 'Stranded after reject, verified with finance'): TestResponse
    {
        $as === null ? $this->app['auth']->forgetGuards() : $this->actingAs($as, 'sanctum');

        return $this->postJson('/api/v1/admin/wallet-holds/release-requests', [
            'hold_id' => $holdId, 'withdrawal_id' => $withdrawalId, 'withdrawal_reference' => $reference, 'reason' => $reason,
        ]);
    }

    private function decide(User $as, string $id, string $verb = 'approve', string $reason = 'Verified and approved'): TestResponse
    {
        $this->actingAs($as, 'sanctum');

        return $this->postJson("/api/v1/admin/wallet-holds/release-requests/{$id}/{$verb}", ['reason' => $reason]);
    }

    public function test_full_happy_path_releases_the_hold_with_audit_and_restores_available(): void
    {
        [$w, $wallet] = $this->stranded();
        $hold = $this->holdOf($w);
        $this->assertBalances($wallet, '100', '60', '40', 'stranded');

        $filed = $this->file($this->maker, $hold->id, $w->id, $w->reference);
        $filed->assertStatus(201)->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.operation_type', 'MANUAL_HOLD_RELEASE');
        $id = $filed->json('data.id');
        $this->assertSame('RESERVED', $hold->fresh()->state, 'filing moves nothing');

        $this->decide($this->checker, $id)->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $this->assertSame('RELEASED', $hold->fresh()->state);
        $this->assertBalances($wallet, '100', '0', '100', 'released');
        $this->assertSame(1, $this->holdEvents('hold.released', $hold));
        $audit = DB::table('financial_audit_entries')->where('action', 'wallet_hold.manual_release')->where('entity_id', (string) $hold->id)->first();
        $this->assertNotNull($audit);
        $after = json_decode($audit->after_state, true);
        $this->assertSame($this->maker->id, $after['maker_id']);
        $this->assertSame($this->checker->id, $after['checker_id']);
        $this->assertSame($w->reference, $after['withdrawal_reference']);
        $this->assertSame('Stranded after reject, verified with finance', $after['maker_reason']);
        $this->assertSame(0, $this->debits($wallet), 'a release never debits');
    }

    public function test_missing_withdrawal_is_eligible(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $ref = $w->reference;
        DB::table('withdraw_requests')->where('id', $w->id)->delete();

        $id = $this->file($this->maker, $hold->id, $w->id, $ref)->assertStatus(201)->json('data.id');
        $this->decide($this->checker, $id)->assertOk();
        $this->assertSame('RELEASED', $hold->fresh()->state);
    }

    public function test_maker_cannot_approve_their_own_request_at_service_and_database_level(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');

        $this->decide($this->maker, $id)->assertStatus(422)->assertJsonPath('message', 'Checker cannot be the same as the maker.');
        $this->assertSame('RESERVED', $hold->fresh()->state);
        $this->assertSame('PENDING', ApprovalRequest::find($id)->status);

        // DB-level backstop (chk_maker_checker_differ), tried inside a savepoint.
        $threw = false;
        try {
            DB::transaction(fn () => DB::table('approval_requests')->where('id', $id)->update(['checker_id' => $this->maker->id]));
        } catch (QueryException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'DB constraint must refuse maker == checker');
    }

    public function test_missing_or_short_reason_is_refused(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);

        $this->file($this->maker, $hold->id, $w->id, $w->reference, '')->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->file($this->maker, $hold->id, $w->id, $w->reference, 'too short')->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->assertSame(0, ApprovalRequest::where('operation_type', 'MANUAL_HOLD_RELEASE')->count());
        $this->assertSame('RESERVED', $hold->fresh()->state);
    }

    public function test_wrong_withdrawal_reference_or_id_is_refused(): void
    {
        [$w] = $this->stranded();
        [$other] = $this->stranded();
        $hold = $this->holdOf($w);

        $this->file($this->maker, $hold->id, $w->id, 'WTH-WRONG')->assertStatus(422)->assertJsonPath('code', 'reference_mismatch');
        $this->file($this->maker, $hold->id, $other->id, $other->reference)->assertStatus(422)->assertJsonPath('code', 'reference_mismatch');
        $this->file($this->maker, 999999999, $w->id, $w->reference)->assertStatus(422)->assertJsonPath('code', 'hold_not_found');
        $this->assertSame(0, ApprovalRequest::where('operation_type', 'MANUAL_HOLD_RELEASE')->count());
    }

    public function test_a_hold_on_a_pending_withdrawal_must_be_released_by_rejecting_it(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');

        $this->file($this->maker, $this->holdOf($w)->id, $w->id, $w->reference)
            ->assertStatus(422)->assertJsonPath('code', 'reject_withdrawal_instead');
    }

    public function test_a_hold_on_an_approved_withdrawal_is_refused(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $this->approve($w)->assertOk();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'RESERVED', 'settled_amount' => '0']));
        $this->file($this->maker, $this->holdOf($w)->id, $w->id, $w->reference)
            ->assertStatus(422)->assertJsonPath('code', 'requires_finance_investigation');
    }

    public function test_an_inactive_hold_is_refused(): void
    {
        [$w] = $this->stranded();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'RELEASED']));
        $this->file($this->maker, $this->holdOf($w)->id, $w->id, $w->reference)->assertStatus(422)->assertJsonPath('code', 'hold_not_active');
    }

    public function test_double_execution_is_a_no_op_with_no_second_event(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');
        $this->decide($this->checker, $id)->assertOk();

        $secondChecker = $this->makeAdminWithRelease();
        $counts = $this->rowCounts();
        $this->decide($this->checker, $id)->assertStatus(422);
        $this->decide($secondChecker, $id)->assertStatus(422);
        $this->assertSame($counts['wallet_holds'], \App\Services\Fintech\HoldStore::wallet()->count());
        $this->assertSame($counts['outbox_events'], DB::table('outbox_events')->count());
        $this->assertSame($counts['financial_audit_entries'], DB::table('financial_audit_entries')->count());
        $this->assertSame(1, $this->holdEvents('hold.released', $hold));
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'wallet_hold.manual_release')->count());
    }

    public function test_state_changed_since_filing_is_rechecked_at_execution(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');
        // Withdrawal is "revived" to approved before the checker acts.
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);

        $this->decide($this->checker, $id)->assertStatus(422)->assertJsonPath('code', 'requires_finance_investigation');
        $this->assertSame('RESERVED', $hold->fresh()->state);
        $this->assertSame('PENDING', ApprovalRequest::find($id)->status, 'refused execution must not leave the request approved');
    }

    public function test_release_failure_rolls_back_the_approval(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');

        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'update "balance_holds"') && str_contains($q->sql, '"released_at"')) {
                throw new \RuntimeException('injected release failure');
            }
        });
        $this->decide($this->checker, $id)->assertStatus(500);

        $this->assertSame('RESERVED', $hold->fresh()->state);
        $request = ApprovalRequest::find($id);
        $this->assertSame('PENDING', $request->status);
        $this->assertNull($request->checker_id);
        $this->assertSame(0, DB::table('financial_audit_entries')->where('action', 'wallet_hold.manual_release')->count());
    }

    public function test_unauthorized_and_unauthenticated_callers_are_refused(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);

        $plainAdmin = $this->makeAdmin(); // admin role but no release-wallet-hold
        $this->file($plainAdmin, $hold->id, $w->id, $w->reference)->assertStatus(403);

        $customer = $this->makeUser();
        $this->file($customer, $hold->id, $w->id, $w->reference)->assertStatus(403);

        $this->file(null, $hold->id, $w->id, $w->reference)->assertStatus(401);

        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');
        $this->decide($plainAdmin, $id)->assertStatus(403);
        $this->decide($plainAdmin, $id, 'reject')->assertStatus(403);
        $this->assertSame('RESERVED', $hold->fresh()->state);
    }

    public function test_checker_can_reject_without_any_hold_change(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');

        $this->decide($this->checker, $id, 'reject', 'Not stranded after all')->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame('RESERVED', $hold->fresh()->state);
    }

    public function test_generic_approval_endpoints_refuse_the_manual_release_operation(): void
    {
        [$w] = $this->stranded();
        $hold = $this->holdOf($w);
        $id = $this->file($this->maker, $hold->id, $w->id, $w->reference)->assertStatus(201)->json('data.id');

        $this->actingAs($this->checker, 'sanctum');
        $this->postJson('/api/v1/admin/approval-requests', [
            'operation_type' => 'MANUAL_HOLD_RELEASE', 'payload' => ['hold_id' => $hold->id],
        ])->assertStatus(422)->assertJsonPath('code', 'use_dedicated_endpoint');
        $this->postJson("/api/v1/admin/approval-requests/{$id}/approve", ['reason' => 'sneaky generic approve'])
            ->assertStatus(422)->assertJsonPath('code', 'use_dedicated_endpoint');
        $this->postJson("/api/v1/admin/approval-requests/{$id}/emergency-override", ['reason' => 'sneaky override'])
            ->assertStatus(422)->assertJsonPath('code', 'use_dedicated_endpoint');
        $this->assertSame('PENDING', ApprovalRequest::find($id)->status);
        $this->assertSame('RESERVED', $hold->fresh()->state);
    }

    public function test_only_finance_admin_and_super_admin_are_seeded_with_the_permission(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class); // idempotent
        $holders = Role::whereHas('permissions', fn ($q) => $q->where('name', 'release-wallet-hold'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['finance_admin', 'super_admin'], $holders);
        $this->assertSame(1, Permission::where('name', 'release-wallet-hold')->where('guard_name', 'web')->count());
    }

    public function test_no_release_path_exists_that_bypasses_hold_service(): void
    {
        $src = (string) file_get_contents(app_path('Services/Fintech/ManualHoldReleaseService.php'));
        $this->assertStringContainsString('$this->holds->release(', $src);
        $this->assertDoesNotMatchRegularExpression('/DB::table\(\'balance_holds\'\)->.*update|WalletHold::create|DB::statement/s', $src);
    }

    private function makeAdminWithRelease(): User
    {
        $u = $this->makeAdmin();
        $u->givePermissionTo('release-wallet-hold');

        return $u;
    }
}
