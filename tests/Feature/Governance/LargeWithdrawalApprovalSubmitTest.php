<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\ApprovalRequest;
use App\Models\Currency;
use App\Models\User;
use App\Models\WithdrawRequest;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Submit-side validation for LARGE_WITHDRAWAL approval requests: withdrawal_id,
 * user_id and amount are mandatory and must match a pending withdraw_request.
 */
class LargeWithdrawalApprovalSubmitTest extends TestCase
{
    use RefreshDatabase;

    private User $maker;
    private User $owner;
    private WithdrawRequest $withdrawal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->maker = User::factory()->create(['is_admin' => true]);
        $this->maker->givePermissionTo('approve-maker-checker');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner    = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $currency       = Currency::factory()->create(['code' => 'USDT_SUB', 'type' => 'stablecoin', 'status' => 'active']);
        $this->withdrawal = $this->makeWithdrawal($currency, 'WD-SUBMIT-1', 'pending');
    }

    private function makeWithdrawal(Currency $currency, string $ref, string $status): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference'          => $ref,
            'user_id'            => $this->owner->id,
            'currency_id'        => $currency->id,
            'amount'             => '5000.00000000',
            'fee_amount'         => '0',
            'net_amount'         => '5000.00000000',
            'withdrawal_address' => 'TSubmitTestAddress00000000000' . substr(md5($ref), 0, 4),
            'status'             => $status,
        ]);
    }

    private function valid(array $override = []): array
    {
        return array_merge([
            'withdrawal_id'        => $this->withdrawal->id,
            'user_id'              => $this->owner->id,
            'amount'               => '5000.00000000',
            'withdrawal_reference' => 'WD-SUBMIT-1',
        ], $override);
    }

    private function submit(array $payload)
    {
        $this->actingAs($this->maker, 'sanctum');

        return $this->postJson('/api/v1/admin/approval-requests', [
            'operation_type' => 'LARGE_WITHDRAWAL',
            'payload'        => $payload,
        ]);
    }

    public function test_valid_bound_payload_returns_201(): void
    {
        $this->submit($this->valid())->assertCreated();
        $this->assertSame(1, ApprovalRequest::where('operation_type', 'LARGE_WITHDRAWAL')->count());
    }

    public function test_valid_payload_without_reference_and_with_equivalent_amount_returns_201(): void
    {
        $payload = $this->valid(['amount' => '5000']);
        unset($payload['withdrawal_reference']);

        $this->submit($payload)->assertCreated();
    }

    public function test_each_missing_field_returns_422_with_code(): void
    {
        foreach (['withdrawal_id', 'user_id', 'amount'] as $field) {
            $payload = $this->valid();
            unset($payload[$field]);

            $this->submit($payload)
                ->assertStatus(422)
                ->assertJsonPath('code', "{$field}_required");
        }

        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_wrong_owner_returns_422(): void
    {
        $other = User::factory()->create();

        $this->submit($this->valid(['user_id' => $other->id]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'withdrawal_owner_mismatch');
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_amount_mismatch_returns_422(): void
    {
        $this->submit($this->valid(['amount' => '4999.99999999']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'amount_mismatch');
    }

    public function test_non_numeric_amount_returns_422(): void
    {
        foreach (['abc', '1e3', '-5', '0', '5000.123456789', '5,000'] as $bad) {
            $this->submit($this->valid(['amount' => $bad]))
                ->assertStatus(422)
                ->assertJsonPath('code', 'amount_invalid');
        }
    }

    public function test_float_amount_returns_422(): void
    {
        $this->submit($this->valid(['amount' => 5000.5]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'amount_invalid');
    }

    public function test_unknown_withdrawal_returns_422(): void
    {
        $this->submit($this->valid(['withdrawal_id' => 99999999]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'withdrawal_not_found');
    }

    public function test_non_pending_withdrawal_returns_422(): void
    {
        foreach (['approved', 'rejected', 'processing', 'completed'] as $status) {
            $this->withdrawal->forceFill(['status' => $status])->save();

            $this->submit($this->valid())
                ->assertStatus(422)
                ->assertJsonPath('code', 'withdrawal_not_pending');
        }
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_mismatched_reference_returns_422(): void
    {
        $this->submit($this->valid(['withdrawal_reference' => 'WD-OTHER']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'withdrawal_reference_mismatch');
    }

    public function test_other_operation_types_are_not_subject_to_binding(): void
    {
        $this->actingAs($this->maker, 'sanctum');

        $this->postJson('/api/v1/admin/approval-requests', [
            'operation_type' => 'MANUAL_WALLET_ADJUSTMENT',
            'payload'        => ['reference' => 'ADJ-1'],
        ])->assertCreated();
    }
}
