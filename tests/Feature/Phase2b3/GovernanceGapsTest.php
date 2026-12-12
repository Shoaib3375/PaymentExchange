<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Exceptions\Fintech\HoldRepairException;
use App\Exceptions\Fintech\ManualHoldReleaseException;
use App\Http\Controllers\Api\Admin\WithdrawRequestController;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\ManualHoldReleaseService;
use App\Services\Fintech\RepairWithdrawalHold;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Phase 2B-3 Part B: governance gaps. Every behavior change is active ONLY while
 * fintech.governance.enforce is true; with enforce false (the default, set explicitly below) the
 * characterization tests prove today's behavior. Enforce-on tests turn audit on so the AUDIT_REQUIRED
 * gate (required_for_activation=true) is satisfied, exactly as an activation would have to.
 */
#[Group('phase2b3-governance')]
class GovernanceGapsTest extends TestCase
{
    use Phase2b3Fixtures;

    private User $owner;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultAdmin();
        config(['fintech.governance.enforce' => false, 'fintech.audit.required_for_activation' => true]);
        $currency = $this->makeSellCurrency();
        [$this->owner, $this->wallet] = $this->userWithWallet($currency, '100.00000000');
    }

    private function enforce(): void
    {
        config(['fintech.governance.enforce' => true, 'fintech.audit.enabled' => true]);
    }

    private function pending(string $amount = '10.00000000', ?User $owner = null): WithdrawRequest
    {
        return $this->legacyWithdrawal($owner ?? $this->owner, $this->wallet->currency, $amount);
    }

    private function approvedW(string $amount = '10.00000000'): WithdrawRequest
    {
        return $this->legacyWithdrawal($this->owner, $this->wallet->currency, $amount, 'approved');
    }

    /** @return array<string,array{0:string,1:string,2:string}> route => [method, permission, kind] */
    public static function governedRoutes(): array
    {
        return [
            'approve' => ['approve', 'approve-withdrawal', 'pending'],
            'reject' => ['reject', 'reject-withdrawal', 'pending'],
            'mark-processing' => ['mark-processing', 'approve-withdrawal', 'approved'],
            'complete' => ['complete', 'approve-withdrawal', 'approved'],
            'adjust' => ['adjust', 'adjust-wallet-balance', 'wallet'],
            'freeze' => ['freeze', 'freeze-wallet', 'wallet'],
            'unfreeze' => ['unfreeze', 'freeze-wallet', 'wallet'],
        ];
    }

    private function callRoute(string $route, string $kind, User $as): TestResponse
    {
        $this->actingAs($as, 'sanctum');
        if ($kind === 'wallet') {
            $body = $route === 'adjust' ? ['amount' => '1', 'note' => 'gov'] : [];

            return $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/{$route}", $body);
        }
        $w = $kind === 'pending' ? $this->pending() : $this->approvedW();

        return $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/{$route}", ['admin_notes' => 'gov', 'transaction_hash' => 'tx-gov']);
    }

    // ── Characterization: enforce off is unchanged ───────────────────────────

    #[DataProvider('governedRoutes')]
    public function test_enforce_off_an_admin_without_any_permission_keeps_access(string $route, string $permission, string $kind): void
    {
        $this->callRoute($route, $kind, $this->bareAdmin())->assertOk();
    }

    public function test_enforce_off_bulk_has_no_size_cap_and_no_permission_check(): void
    {
        $w = $this->pending();
        $res = $this->bulk(array_fill(0, 150, $w->id), 'approve', $this->bareAdmin())->assertOk();
        $this->assertSame(150, $res->json('counts.requested'));
        $this->assertSame(1, $res->json('counts.approved'));
    }

    public function test_enforce_off_self_actions_keep_todays_behavior(): void
    {
        [$admin, $adminWallet] = $this->adminWithWallet('50.00000000');
        $own = $this->legacyWithdrawal($admin, $this->wallet->currency, '10.00000000', 'approved');

        $this->reject($own, $admin)->assertOk(); // refund +10 (today: allowed for the owner)
        $this->actingAs($admin, 'sanctum');
        $this->postJson("/api/v1/admin/wallets/{$adminWallet->id}/adjust", ['amount' => '1'])->assertOk(); // +1 on own wallet
        $this->assertSame('61.00000000', (string) $adminWallet->fresh()->balance);
    }

    public function test_enforce_off_emergency_override_has_no_pending_precondition(): void
    {
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $svc = app(ApprovalRequestService::class);
        $a = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, ['wallet_id' => (string) $this->wallet->id], now()->addDay());
        $svc->approve((string) $a->id, $checker->id, 'ok');

        $this->actingAs($checker, 'sanctum');
        $this->postJson("/api/v1/admin/approval-requests/{$a->id}/emergency-override", ['reason' => 'incident'])->assertOk();
    }

    // ── Authorization under enforce ──────────────────────────────────────────

    #[DataProvider('governedRoutes')]
    public function test_enforce_on_requires_the_specific_permission(string $route, string $permission, string $kind): void
    {
        $this->enforce();
        $bare = $this->bareAdmin();
        $before = $this->moneyState();

        $this->callRoute($route, $kind, $bare)->assertStatus(403)
            ->assertJsonPath('code', 'PERMISSION_REQUIRED')->assertJsonPath('permission', $permission);
        $after = $this->moneyState();
        // The fixture row created by callRoute is the only difference.
        unset($before['withdraw_requests'], $after['withdraw_requests'], $before['financial_audit_entries'], $after['financial_audit_entries']);
        $this->assertSame($before, $after, 'a refused call writes nothing');

        $allowed = $this->grant($this->bareAdmin(), $permission);
        if ($route === 'adjust') {
            ApprovalRequest::create([
                'id' => (string) Str::uuid(), 'operation_type' => 'MANUAL_WALLET_ADJUSTMENT', 'status' => 'APPROVED',
                'maker_id' => $this->makeAdmin()->id, 'checker_id' => $this->makeAdmin()->id, 'decided_at' => now(),
                'payload' => ['wallet_id' => (string) $this->wallet->id], 'requires_step_up' => false, 'expires_at' => now()->addDay(),
            ]);
        }
        $this->callRoute($route, $kind, $allowed)->assertOk();
    }

    public function test_enforce_on_bulk_permission_depends_on_the_action(): void
    {
        $this->enforce();
        $rejecter = $this->grant($this->bareAdmin(), 'reject-withdrawal');
        $w = $this->pending();

        $this->bulk([$w->id], 'approve', $rejecter)->assertStatus(403)->assertJsonPath('permission', 'approve-withdrawal');
        $this->assertSame('pending', $w->fresh()->status);
        $this->bulk([$w->id], 'reject', $rejecter)->assertOk()->assertJsonPath('results.0.code', 'REJECTED');
    }

    // ── Bulk cap ─────────────────────────────────────────────────────────────

    public function test_enforce_on_bulk_cap_refuses_before_any_item_runs(): void
    {
        $this->enforce();
        $w = $this->pending();
        $before = $this->moneyState();

        $this->bulk(array_fill(0, 101, $w->id), 'approve')->assertStatus(422)
            ->assertJsonPath('code', 'BULK_LIMIT_EXCEEDED')->assertJsonValidationErrors('withdrawal_ids');
        $this->assertSame($before, $this->moneyState());

        $this->bulk(array_fill(0, 100, $w->id), 'approve')->assertOk()->assertJsonPath('counts.approved', 1);
    }

    public function test_enforce_on_bulk_cap_is_configurable_and_mixed_failures_stay_per_item(): void
    {
        $this->enforce();
        config(['fintech.governance.bulk_max_items' => 3]);
        $ok = $this->pending('10.00000000');
        $tooBig = $this->pending('500.00000000');
        $done = $this->legacyWithdrawal($this->owner, $this->wallet->currency, '10.00000000', 'completed');

        $this->bulk([$ok->id, $tooBig->id, $done->id, $ok->id], 'approve')->assertStatus(422)->assertJsonPath('code', 'BULK_LIMIT_EXCEEDED');
        $this->assertSame('pending', $ok->fresh()->status);

        $res = $this->bulk([$ok->id, $tooBig->id, $done->id], 'approve')->assertOk()->assertJsonPath('partial_failure', true);
        $codes = array_column($res->json('results'), 'code', 'id');
        $this->assertSame('APPROVED', $codes[$ok->id]);
        $this->assertSame('INSUFFICIENT_FUNDS', $codes[$tooBig->id]);
        $this->assertSame('NOT_PENDING', $codes[$done->id]);
        $this->assertSame('90.00000000', (string) $this->wallet->fresh()->balance);
    }

    // ── Self-action under enforce ────────────────────────────────────────────

    /** @return array{0:User,1:Wallet} an admin who also owns a funded wallet in the test currency */
    private function adminWithWallet(string $balance = '100.00000000'): array
    {
        $admin = $this->makeAdmin();
        $wallet = Wallet::create(['user_id' => $admin->id, 'currency_id' => $this->wallet->currency_id, 'balance' => $balance, 'status' => 'active']);

        return [$admin, $wallet];
    }

    public function test_enforce_on_self_approval_is_denied_single_and_bulk(): void
    {
        $this->enforce();
        [$admin] = $this->adminWithWallet();
        $own = $this->legacyWithdrawal($admin, $this->wallet->currency, '10.00000000');

        $this->approve($own, $admin)->assertStatus(403);
        $this->bulk([$own->id], 'approve', $admin)->assertStatus(422)->assertJsonPath('results.0.code', 'SELF_APPROVAL_DENIED');
        $this->assertSame('pending', $own->fresh()->status);
    }

    public function test_enforce_on_self_reject_that_refunds_is_denied_single_and_bulk(): void
    {
        $this->enforce();
        [$admin, $adminWallet] = $this->adminWithWallet();
        $own = $this->legacyWithdrawal($admin, $this->wallet->currency, '10.00000000', 'approved');
        $before = $this->moneyState();

        $this->reject($own, $admin)->assertStatus(403)->assertJsonPath('code', 'SELF_ACTION_DENIED');
        $this->bulk([$own->id], 'reject', $admin)->assertStatus(422)->assertJsonPath('results.0.code', 'SELF_ACTION_DENIED');
        $this->assertSame($before, $this->moneyState(), 'no refund');
        $this->assertSame('100.00000000', (string) $adminWallet->fresh()->balance);

        $this->reject($own)->assertOk(); // another admin may
    }

    public function test_enforce_on_self_reject_that_releases_a_hold_is_denied_but_a_legacy_pending_self_reject_is_allowed(): void
    {
        $this->enforce();
        $this->holdsOn();
        [$admin] = $this->adminWithWallet();
        $held = $this->submitOk($admin, $this->wallet->currency, '30.00000000');

        $this->reject($held, $admin)->assertStatus(403)->assertJsonPath('code', 'SELF_ACTION_DENIED');
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($held)->state);

        $legacy = $this->legacyWithdrawal($admin, $this->wallet->currency, '5.00000000');
        $this->reject($legacy, $admin)->assertOk(); // moves no money
    }

    public function test_enforce_on_self_adjust_is_denied(): void
    {
        $this->enforce();
        [$admin, $adminWallet] = $this->adminWithWallet();
        $this->actingAs($admin, 'sanctum');

        $this->postJson("/api/v1/admin/wallets/{$adminWallet->id}/adjust", ['amount' => '5'])->assertStatus(403)->assertJsonPath('code', 'SELF_ACTION_DENIED');
        $this->assertSame('100.00000000', (string) $adminWallet->fresh()->balance);
    }

    public function test_enforce_on_self_manual_release_is_denied_for_maker_and_checker(): void
    {
        $this->auditOn();
        $this->holdsOn();
        [$admin] = $this->adminWithWallet();
        $this->grant($admin, 'release-wallet-hold');
        $other = $this->grant($this->makeAdmin(), 'release-wallet-hold');
        $w = $this->submitOk($admin, $this->wallet->currency, '30.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);
        $hold = $this->holdOf($w);
        $svc = app(ManualHoldReleaseService::class);

        // Enforce off: the owner may still file (today's behavior).
        $filedByOther = $svc->submit($other->id, $hold->id, $w->id, $w->reference, 'Stranded after reject, checked');

        $this->enforce();
        try {
            $svc->submit($admin->id, $hold->id, $w->id, $w->reference, 'Stranded after reject, checked');
            $this->fail('maker == owner must be refused');
        } catch (ManualHoldReleaseException $e) {
            $this->assertSame('self_action_denied', $e->errorCode);
        }
        try {
            $svc->approveAndExecute((string) $filedByOther->id, $admin->id, 'Approving my own release');
            $this->fail('checker == owner must be refused');
        } catch (ManualHoldReleaseException $e) {
            $this->assertSame('self_action_denied', $e->errorCode);
        }
        $this->assertSame(WalletHold::STATE_RESERVED, $hold->fresh()->state);
        $this->assertSame('PENDING', ApprovalRequest::find($filedByOther->id)->status);
    }

    // ── Repair: self, ownership (bindWallet), large-withdrawal under enforce ─

    /** @return array{0:WithdrawRequest,1:User,2:User} approved withdrawal with an active hold, plus maker and checker */
    private function repairable(string $amount = '30.00000000', ?User $owner = null): array
    {
        $this->auditOn(); // holds on + required_for_activation=true needs audit on
        $this->holdsOn();
        config(['fintech.wallet.withdrawal_holds.repair_enabled' => true]);
        $w = $this->submitOk($owner ?? $this->owner, $this->wallet->currency, $amount);
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);
        $maker = $this->grant($this->makeAdmin(), 'repair-wallet-hold');
        $checker = $this->grant($this->makeAdmin(), 'repair-wallet-hold');

        return [$w->fresh(), $maker, $checker];
    }

    private function repairCode(callable $fn): string
    {
        try {
            $fn();
        } catch (HoldRepairException $e) {
            return $e->errorCode;
        }

        return 'NONE';
    }

    public function test_repair_branch_a_applies_bind_wallet_only_under_enforce(): void
    {
        [$w, $maker, $checker] = $this->repairable();
        // Foreign ledger history for this withdrawal on ANOTHER wallet (not a 'withdrawal' debit, so the plan stays A).
        [, $foreign] = $this->userWithWallet($this->wallet->currency, '0.00000000');
        DB::table('wallet_transactions')->insert([
            'wallet_id' => $foreign->id, 'type' => 'adjustment', 'amount' => '0.00000001', 'balance_after' => '0.00000001',
            'reference_type' => 'withdraw_request', 'reference_id' => $w->id, 'note' => 'foreign', 'created_at' => now(),
        ]);
        $svc = app(RepairWithdrawalHold::class);
        $this->assertSame('A', $svc->plan($w->id)['decision']);

        $this->enforce();
        $req = $svc->submit($maker->id, $w->id, $w->reference, 'Approved but hold still active');
        $before = $this->moneyState();
        $this->assertSame('ownership_denied', $this->repairCode(fn () => $svc->approveAndExecute((string) $req->id, $checker->id, 'checked')));
        $this->assertSame($before, $this->moneyState());

        config(['fintech.governance.enforce' => false]);
        $done = $svc->approveAndExecute((string) $req->id, $checker->id, 'checked');
        $this->assertSame('SETTLED_WITH_DEBIT', $done['result']['outcome'], 'enforce off: unchanged');
    }

    public function test_repair_large_withdrawal_needs_the_bound_approval_under_enforce(): void
    {
        config(['fintech.governance.large_withdrawal_threshold' => 20]);
        [$w, $maker, $checker] = $this->repairable('30.00000000');
        $svc = app(RepairWithdrawalHold::class);
        $this->enforce();
        $req = $svc->submit($maker->id, $w->id, $w->reference, 'Approved but hold still active');

        $before = $this->moneyState();
        $this->assertSame('governance_denied', $this->repairCode(fn () => $svc->approveAndExecute((string) $req->id, $checker->id, 'checked')));
        $this->assertSame($before, $this->moneyState());

        $this->largeApproval($w);
        $done = $svc->approveAndExecute((string) $req->id, $checker->id, 'checked');
        $this->assertSame('SETTLED_WITH_DEBIT', $done['result']['outcome']);
        $this->assertSame(1, $this->debits($this->wallet));
    }

    public function test_repair_by_the_withdrawal_owner_is_denied_under_enforce(): void
    {
        [$admin] = $this->adminWithWallet('100.00000000');
        [$w, $maker] = $this->repairable('30.00000000', $admin);
        $this->grant($admin, 'repair-wallet-hold');
        $svc = app(RepairWithdrawalHold::class);

        $this->enforce();
        $this->assertSame('self_action_denied', $this->repairCode(fn () => $svc->submit($admin->id, $w->id, $w->reference, 'Repairing my own withdrawal')));
        $req = $svc->submit($maker->id, $w->id, $w->reference, 'Approved but hold still active');
        $this->assertSame('self_action_denied', $this->repairCode(fn () => $svc->approveAndExecute((string) $req->id, $admin->id, 'my own')));
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($w)->state);
    }

    // ── Large-withdrawal gate covers bulk ────────────────────────────────────

    public function test_enforce_on_bulk_large_withdrawal_requires_the_bound_approval(): void
    {
        $this->enforce();
        config(['fintech.governance.large_withdrawal_threshold' => 20]);
        $large = $this->pending('30.00000000');

        $this->bulk([$large->id], 'approve')->assertStatus(422)->assertJsonPath('results.0.code', 'GOVERNANCE_DENIED');
        $this->assertSame('pending', $large->fresh()->status);

        $this->largeApproval($large);
        $this->bulk([$large->id], 'approve')->assertOk()->assertJsonPath('results.0.code', 'APPROVED');
    }

    // ── Pending-status re-check under the row lock (stale instance) ──────────

    /** Calls the controller with a STALE model instance (loaded before the row changed). */
    private function stale(string $method, WithdrawRequest $stale, array $body = [])
    {
        $request = Request::create('/x', 'POST', $body + ['admin_notes' => 'stale', 'transaction_hash' => 'tx-stale']);
        $request->setUserResolver(fn () => $this->defaultAdmin());
        $this->actingAs($this->defaultAdmin());

        return app(WithdrawRequestController::class)->{$method}($stale, $request);
    }

    public function test_stale_instances_are_rechecked_under_the_lock_and_move_no_money(): void
    {
        // approve: loaded pending, rejected meanwhile
        $a = $this->pending();
        $staleA = WithdrawRequest::find($a->id);
        DB::table('withdraw_requests')->where('id', $a->id)->update(['status' => 'rejected']);
        $before = $this->moneyState();
        $this->assertThrows(fn () => $this->stale('approve', $staleA), ValidationException::class);
        $this->assertSame($before, $this->moneyState(), 'approve: no debit');

        // reject: loaded approved (refund path), completed meanwhile
        $r = $this->approvedW();
        $staleR = WithdrawRequest::find($r->id);
        DB::table('withdraw_requests')->where('id', $r->id)->update(['status' => 'completed']);
        $before = $this->moneyState();
        $this->assertThrows(fn () => $this->stale('reject', $staleR), ValidationException::class);
        $this->assertSame($before, $this->moneyState(), 'reject: no refund');

        // mark-processing / complete: loaded approved, rejected meanwhile
        $p = $this->approvedW();
        $staleP = WithdrawRequest::find($p->id);
        DB::table('withdraw_requests')->where('id', $p->id)->update(['status' => 'rejected']);
        $this->assertThrows(fn () => $this->stale('markProcessing', $staleP), ValidationException::class);
        $this->assertThrows(fn () => $this->stale('complete', $staleP), ValidationException::class);
        $this->assertSame('rejected', $p->fresh()->status);
    }

    public function test_stale_bulk_items_are_rechecked_under_the_lock(): void
    {
        $a = $this->pending();
        $this->approve($a)->assertOk();
        $balance = (string) $this->wallet->fresh()->balance;

        // The bulk loads by id inside its own transaction, so an item approved meanwhile is idempotent.
        $this->bulk([$a->id], 'approve')->assertOk()->assertJsonPath('results.0.code', 'ALREADY_APPROVED');
        $this->assertSame($balance, (string) $this->wallet->fresh()->balance);
    }

    public function test_stale_manual_release_and_repair_are_rechecked_under_the_lock(): void
    {
        $this->auditOn();
        $this->holdsOn();
        $maker = $this->grant($this->makeAdmin(), 'release-wallet-hold', 'repair-wallet-hold');
        $checker = $this->grant($this->makeAdmin(), 'release-wallet-hold', 'repair-wallet-hold');
        $w = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);
        $release = app(ManualHoldReleaseService::class);
        $req = $release->submit($maker->id, $this->holdOf($w)->id, $w->id, $w->reference, 'Stranded after reject, checked');
        // The withdrawal became pending again meanwhile (stale submission): execution re-checks and refuses.
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'pending']);
        try {
            $release->approveAndExecute((string) $req->id, $checker->id, 'checked');
            $this->fail('expected refusal');
        } catch (ManualHoldReleaseException $e) {
            $this->assertSame('reject_withdrawal_instead', $e->errorCode);
        }
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($w)->state);

        config(['fintech.wallet.withdrawal_holds.repair_enabled' => true]);
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);
        $repair = app(RepairWithdrawalHold::class);
        $rreq = $repair->submit($maker->id, $w->id, $w->reference, 'Approved but hold still active');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'pending']); // changed after filing
        $done = $repair->approveAndExecute((string) $rreq->id, $checker->id, 'checked');
        $this->assertSame('NOTHING_TO_DO', $done['result']['outcome']);
        $this->assertSame(0, $this->debits($this->wallet));
    }

    public function test_every_governed_permission_is_seeded_and_granted_to_a_role(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (['approve-withdrawal', 'reject-withdrawal', 'adjust-wallet-balance', 'freeze-wallet'] as $permission) {
            $roles = Role::whereHas('permissions', fn ($q) => $q->where('name', $permission))->pluck('name')->all();
            $this->assertNotEmpty($roles, "{$permission} must be granted to at least one seeded role");
        }
    }

    public function test_enforce_on_emergency_override_requires_a_pending_request(): void
    {
        $this->enforce();
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $svc = app(ApprovalRequestService::class);
        $a = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, ['wallet_id' => (string) $this->wallet->id], now()->addDay());
        $svc->reject((string) $a->id, $checker->id, 'no');

        $this->actingAs($checker, 'sanctum');
        $this->postJson("/api/v1/admin/approval-requests/{$a->id}/emergency-override", ['reason' => 'incident'])->assertStatus(422);
        $this->assertSame('REJECTED', ApprovalRequest::find($a->id)->status);
    }
}
