<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Centralized wallet-ownership policy (WithdrawalApprovalPolicy) and its use in
 * WithdrawRequestController::approve.
 */
class WithdrawalApprovalPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    private Currency $usdt;

    private Currency $btc;

    private Wallet $wallet;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['status' => 'active']);
        $this->other = User::factory()->create(['status' => 'active']);
        $this->usdt = Currency::factory()->create(['code' => 'USDT_POL', 'type' => 'stablecoin', 'status' => 'active']);
        $this->btc = Currency::factory()->create(['code' => 'BTC_POL', 'type' => 'crypto', 'status' => 'active']);
        $this->wallet = Wallet::create(['user_id' => $this->owner->id, 'currency_id' => $this->usdt->id, 'balance' => '1000.00000000', 'status' => 'active']);
    }

    private function withdrawal(?User $user = null, ?Currency $currency = null): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference' => 'WD-POL-'.++$this->seq, 'user_id' => ($user ?? $this->owner)->id,
            'currency_id' => ($currency ?? $this->usdt)->id, 'amount' => '100.00000000', 'fee_amount' => '0', 'net_amount' => '100.00000000',
            'withdrawal_address' => 'TPolicyAddr000000000000000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'status' => 'pending',
        ]);
    }

    private function check(?WithdrawRequest $w, ?Wallet $wallet, mixed $approvalUserId = null): bool
    {
        return Gate::forUser($this->owner)->allows('bindWallet', [$w, $wallet, $approvalUserId]);
    }

    public function test_matching_wallet_is_allowed(): void
    {
        $this->assertTrue($this->check($this->withdrawal(), $this->wallet));
        $this->assertTrue($this->check($this->withdrawal(), $this->wallet, (string) $this->owner->id));
    }

    public function test_wallet_of_a_different_user_is_denied(): void
    {
        $foreign = Wallet::create(['user_id' => $this->other->id, 'currency_id' => $this->usdt->id, 'balance' => '1000.00000000', 'status' => 'active']);
        $this->assertFalse($this->check($this->withdrawal(), $foreign));
    }

    public function test_currency_mismatch_is_denied(): void
    {
        $btcWallet = Wallet::create(['user_id' => $this->owner->id, 'currency_id' => $this->btc->id, 'balance' => '1.00000000', 'status' => 'active']);
        $this->assertFalse($this->check($this->withdrawal(), $btcWallet));
    }

    public function test_null_and_unsaved_inputs_are_denied(): void
    {
        $this->assertFalse($this->check(null, $this->wallet));
        $this->assertFalse($this->check($this->withdrawal(), null));
        $this->assertFalse($this->check($this->withdrawal(), new Wallet(['user_id' => $this->owner->id, 'currency_id' => $this->usdt->id])));
        $w = $this->withdrawal();
        $w->user_id = 0;
        $this->assertFalse($this->check($w, $this->wallet));
    }

    public function test_approval_payload_user_mismatch_is_denied(): void
    {
        $this->assertFalse($this->check($this->withdrawal(), $this->wallet, (string) $this->other->id));
    }

    public function test_ledger_history_pointing_at_another_wallet_is_denied(): void
    {
        $w = $this->withdrawal();
        $foreign = Wallet::create(['user_id' => $this->other->id, 'currency_id' => $this->usdt->id, 'balance' => '1000.00000000', 'status' => 'active']);
        $this->recordHistory($foreign, $w);
        $this->assertFalse($this->check($w, $this->wallet));
    }

    public function test_controller_returns_403_with_no_debit_or_status_change_on_forced_mismatch(): void
    {
        $w = $this->withdrawal();
        $foreign = Wallet::create(['user_id' => $this->other->id, 'currency_id' => $this->usdt->id, 'balance' => '1000.00000000', 'status' => 'active']);
        $this->recordHistory($foreign, $w);

        $this->actingAs($this->makeAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", [])->assertStatus(403);

        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '1000', 8));
        $this->assertSame(0, DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->count());
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'withdrawal.approved')->count());
    }

    public function test_controller_approves_valid_withdrawal_as_before(): void
    {
        $w = $this->withdrawal();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", [])->assertOk();
        $this->assertSame('approved', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $this->wallet->fresh()->balance, '900', 8));
    }

    private function recordHistory(Wallet $wallet, WithdrawRequest $w): void
    {
        DB::table('wallet_transactions')->insert([
            'wallet_id' => $wallet->id, 'type' => 'adjustment', 'amount' => '1.00000000', 'balance_after' => '1000.00000000',
            'reference_type' => 'withdraw_request', 'reference_id' => $w->id, 'created_at' => now(),
        ]);
    }
}
