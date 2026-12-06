<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\ApprovalRequest;
use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 1b D4: in-lock re-checks and idempotency of WithdrawRequestController::approve.
 * The stale-snapshot cases simulate "another request changed the row after route binding but
 * before the lock" by mutating the row right after the model is retrieved for route binding.
 */
class WithdrawalApprovalRecheckTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Wallet $wallet;

    private Currency $currency;

    private int $seq = 0;

    /** @var null|callable(int):void */
    private $afterBind = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['fintech.governance.large_withdrawal_threshold' => 1000]);

        $this->user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $this->currency = Currency::factory()->create(['code' => 'USDT_RCK', 'type' => 'stablecoin', 'status' => 'active']);
        $this->wallet = Wallet::create([
            'user_id' => $this->user->id, 'currency_id' => $this->currency->id,
            'balance' => '50000.00000000', 'status' => 'active',
        ]);

        // Fires when route binding loads the withdrawal; runs the scenario hook once.
        WithdrawRequest::retrieved(function (WithdrawRequest $w) {
            if ($this->afterBind !== null) {
                $hook = $this->afterBind;
                $this->afterBind = null;
                $hook($w->id);
            }
        });
    }

    private function withdrawal(string $amount = '5000.00000000'): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference' => 'WD-RCK-'.++$this->seq, 'user_id' => $this->user->id,
            'currency_id' => $this->currency->id, 'amount' => $amount, 'fee_amount' => '0', 'net_amount' => $amount,
            'withdrawal_address' => 'TRecheckAddr0000000000000000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'status' => 'pending',
        ]);
    }

    private function approval(WithdrawRequest $w, array $override = []): ApprovalRequest
    {
        $maker = User::factory()->create(['is_admin' => true]);

        return ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'APPROVED',
            'maker_id' => $maker->id,
            'payload' => $override + ['withdrawal_id' => $w->id, 'user_id' => $this->user->id, 'amount' => '5000'],
            'requires_step_up' => false, 'expires_at' => Carbon::now()->addHours(24),
        ]);
    }

    private function approve(WithdrawRequest $w)
    {
        $this->actingAs($this->makeAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", ['admin_notes' => 'recheck']);
    }

    private function debits(): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->where('type', 'withdrawal')->count();
    }

    private function outbox(WithdrawRequest $w): int
    {
        return DB::table('outbox_events')->where('event_type', 'withdrawal.approved')->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count();
    }

    private function audits(WithdrawRequest $w): int
    {
        return DB::table('activity_log')->where('subject_type', WithdrawRequest::class)->where('subject_id', $w->id)->count();
    }

    private function assertNoSideEffects(string $expectedBalance = '50000'): void
    {
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, $expectedBalance, 8));
        $this->assertSame(0, $this->debits());
    }

    public function test_repeat_approve_is_idempotent_with_no_second_effect(): void
    {
        $w = $this->withdrawal();
        $this->approve($w)->assertOk()->assertJsonMissing(['already_approved' => true]);
        $audits = $this->audits($w);

        $this->approve($w)->assertOk()->assertJsonPath('already_approved', true)
            ->assertJsonPath('withdrawal.status', 'approved');

        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '45000', 8));
        $this->assertSame(1, $this->debits());
        $this->assertSame(1, $this->outbox($w));
        $this->assertSame($audits, $this->audits($w), 'repeat approve wrote an audit record');
    }

    public function test_approving_rejected_or_completed_withdrawal_is_an_error_without_side_effects(): void
    {
        foreach (['rejected', 'completed'] as $status) {
            $w = $this->withdrawal();
            $w->update(['status' => $status]);
            $audits = $this->audits($w);

            $this->approve($w)->assertStatus(422);
            $this->assertNoSideEffects();
            $this->assertSame($status, $w->fresh()->status);
            $this->assertSame(0, $this->outbox($w));
            $this->assertSame($audits, $this->audits($w));
        }
    }

    public function test_status_is_rechecked_after_lock_when_row_changed_after_binding(): void
    {
        $w = $this->withdrawal();
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['status' => 'rejected']);

        $this->approve($w)->assertStatus(422);
        $this->assertNoSideEffects();
        $this->assertSame('rejected', $w->fresh()->status);
    }

    public function test_row_approved_after_binding_returns_idempotent_success_without_second_debit(): void
    {
        $w = $this->withdrawal();
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['status' => 'approved']);

        $this->approve($w)->assertOk()->assertJsonPath('already_approved', true);
        $this->assertNoSideEffects();
    }

    public function test_enforced_gate_uses_locked_amount_not_the_stale_bound_amount(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('5000.00000000');
        $this->approval($w); // approved for 5000
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['amount' => '9000.00000000']);

        $this->approve($w)->assertForbidden();
        $this->assertNoSideEffects();
        $this->assertSame('pending', $w->fresh()->status);
    }

    public function test_enforced_gate_uses_locked_owner_not_the_stale_bound_owner(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal();
        $this->approval($w);
        $other = User::factory()->create(['status' => 'active']);
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['user_id' => $other->id]);

        $this->approve($w)->assertForbidden();
        $this->assertNoSideEffects();
        $this->assertSame('pending', $w->fresh()->status);
    }

    public function test_enforced_gate_requires_approval_of_amount_raised_into_threshold_after_binding(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('500.00000000'); // below threshold when bound
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['amount' => '5000.00000000']);

        $this->approve($w)->assertForbidden();
        $this->assertNoSideEffects();
    }

    public function test_bound_approval_cannot_be_reused_for_a_second_withdrawal(): void
    {
        config(['fintech.governance.enforce' => true]);
        $first = $this->withdrawal();
        $second = $this->withdrawal();
        $this->approval($first);

        $this->approve($first)->assertOk();
        $this->approve($second)->assertForbidden();

        $this->assertSame('pending', $second->fresh()->status);
        $this->assertSame(1, $this->debits());
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '45000', 8));
    }

    public function test_repeat_approve_with_enforce_on_is_idempotent(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal();
        $this->approval($w);

        $this->approve($w)->assertOk();
        $this->approve($w)->assertOk()->assertJsonPath('already_approved', true);
        $this->assertSame(1, $this->debits());
        $this->assertSame(1, $this->outbox($w));
    }

    public function test_non_positive_amount_is_refused_under_lock(): void
    {
        $w = $this->withdrawal();
        $this->afterBind = fn (int $id) => DB::table('withdraw_requests')->where('id', $id)->update(['amount' => '0.00000000']);

        $this->approve($w)->assertStatus(422);
        $this->assertNoSideEffects();
        $this->assertSame('pending', $w->fresh()->status);
    }

    public function test_enforce_off_debits_the_locked_amount_and_stays_otherwise_unchanged(): void
    {
        config(['fintech.governance.enforce' => false]);
        $w = $this->withdrawal('5000.00000000');

        $this->approve($w)->assertOk();
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '45000', 8));
        $this->assertSame(1, $this->debits());
    }
}
