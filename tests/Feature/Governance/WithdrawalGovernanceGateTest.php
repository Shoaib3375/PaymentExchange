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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 1 hardening: negative tests for the large-withdrawal governance gate in
 * WithdrawRequestController::approve (reference matching).
 */
class WithdrawalGovernanceGateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Wallet $wallet;
    private Currency $currency;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        config(['fintech.governance.large_withdrawal_threshold' => 1000]);

        $this->user     = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $this->currency = Currency::factory()->create(['code' => 'USDT_GATE', 'type' => 'stablecoin', 'status' => 'active']);
        $this->wallet   = Wallet::create([
            'user_id'     => $this->user->id,
            'currency_id' => $this->currency->id,
            'balance'     => '50000.00000000',
            'status'      => 'active',
        ]);
    }

    private function withdrawal(string $reference, string $amount = '5000.00000000'): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference'          => $reference,
            'user_id'            => $this->user->id,
            'currency_id'        => $this->currency->id,
            'amount'             => $amount,
            'fee_amount'         => '0',
            'net_amount'         => $amount,
            'withdrawal_address' => 'TGateTestAddress00000000000000' . str_pad((string) ++$this->seq, 3, '0', STR_PAD_LEFT),
            'status'             => 'pending',
        ]);
    }

    private function approval(array $payload, string $status = 'APPROVED'): ApprovalRequest
    {
        $maker = User::factory()->create(['is_admin' => true]);

        return ApprovalRequest::create([
            'id'               => (string) Str::uuid(),
            'operation_type'   => 'LARGE_WITHDRAWAL',
            'status'           => $status,
            'maker_id'         => $maker->id,
            'payload'          => $payload,
            'requires_step_up' => false,
            'expires_at'       => $status === 'EXPIRED' ? Carbon::now()->subHour() : Carbon::now()->addHours(24),
        ]);
    }

    private function callApprove(WithdrawRequest $w)
    {
        $this->actingAs($this->makeAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", ['admin_notes' => 'gate test']);
    }

    private function assertUntouched(WithdrawRequest $w): void
    {
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '50000', 8), 'wallet balance changed');
        $this->assertSame('pending', $w->fresh()->status);
    }

    public function test_a_no_approval_request_is_blocked(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('WD-GATE-A');

        $this->callApprove($w)->assertForbidden();
        $this->assertUntouched($w);
    }

    public function test_b_approval_for_a_different_withdrawal_does_not_satisfy_gate(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w     = $this->withdrawal('WD-GATE-B');
        $other = $this->withdrawal('WD-GATE-B-OTHER');
        $this->approval(['withdrawal_reference' => $other->reference]);

        $this->callApprove($w)->assertForbidden();
        $this->assertUntouched($w);
    }

    public function test_b_same_reference_but_wrong_id_user_or_amount_is_blocked(): void
    {
        config(['fintech.governance.enforce' => true]);

        $cases = [
            'wrong id'     => ['withdrawal_id' => 999999],
            'wrong user'   => ['user_id' => $this->user->id + 1000],
            'wrong amount' => ['amount' => '1000.00000000'],
            'bad amount'   => ['amount' => 'abc'],
        ];

        foreach ($cases as $label => $extra) {
            $w = $this->withdrawal('WD-GATE-BX-' . Str::slug($label));
            $this->approval(['withdrawal_reference' => $w->reference] + $extra);

            $this->callApprove($w)->assertForbidden();
            $this->assertUntouched($w);
        }
    }

    public function test_c_pending_rejected_expired_requests_do_not_satisfy_gate(): void
    {
        config(['fintech.governance.enforce' => true]);

        foreach (['PENDING', 'REJECTED', 'EXPIRED'] as $status) {
            $w = $this->withdrawal('WD-GATE-C-' . $status);
            $this->approval(['withdrawal_reference' => $w->reference], $status);

            $this->callApprove($w)->assertForbidden();
            $this->assertUntouched($w);
        }
    }

    public function test_d_correct_approved_request_proceeds(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('WD-GATE-D');
        $this->approval([
            'withdrawal_reference' => $w->reference,
            'withdrawal_id'        => $w->id,
            'user_id'              => $this->user->id,
            'amount'               => '5000',
        ]);

        $this->callApprove($w)->assertOk();
        $this->assertSame('approved', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '45000', 8));
    }

    public function test_d_reference_only_payload_no_longer_passes_when_enforced(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('WD-GATE-D2');
        $this->approval(['withdrawal_reference' => $w->reference]);

        $this->callApprove($w)->assertForbidden();
        $this->assertUntouched($w);
    }

    public function test_d_approval_missing_any_binding_field_is_blocked(): void
    {
        config(['fintech.governance.enforce' => true]);

        foreach (['withdrawal_id', 'user_id', 'amount'] as $missing) {
            $w       = $this->withdrawal('WD-GATE-MISS-' . $missing);
            $payload = [
                'withdrawal_reference' => $w->reference,
                'withdrawal_id'        => $w->id,
                'user_id'              => $this->user->id,
                'amount'               => '5000',
            ];
            unset($payload[$missing]);
            $this->approval($payload);

            $this->callApprove($w)->assertForbidden();
            $this->assertUntouched($w);
        }
    }

    public function test_d_fully_bound_approval_without_reference_proceeds(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('WD-GATE-D3');
        $this->approval(['withdrawal_id' => $w->id, 'user_id' => $this->user->id, 'amount' => '5000.00000000']);

        $this->callApprove($w)->assertOk();
        $this->assertSame('approved', $w->fresh()->status);
    }

    public function test_e_enforce_false_with_reference_only_approval_is_unchanged(): void
    {
        config(['fintech.governance.enforce' => false]);
        $w = $this->withdrawal('WD-GATE-E2');
        $this->approval(['withdrawal_reference' => $w->reference]);

        $this->callApprove($w)->assertOk();
        $this->assertSame('approved', $w->fresh()->status);
    }

    public function test_e_enforce_false_is_unchanged(): void
    {
        config(['fintech.governance.enforce' => false]);
        $w = $this->withdrawal('WD-GATE-E');

        $this->callApprove($w)->assertOk();
        $this->assertSame('approved', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '45000', 8));
    }

    public function test_below_threshold_needs_no_approval_when_enforced(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->withdrawal('WD-GATE-SMALL', '500.00000000');

        $this->callApprove($w)->assertOk();
    }
}
