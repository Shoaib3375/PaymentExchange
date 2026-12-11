<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\ApprovalRequest;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\WalletLedgerService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Flag ON (set explicitly per test): reservation at submit, settlement at approve, release at
 * reject, with the worked example from phase2-design.md asserted after every step.
 */
#[Group('withdrawal-holds')]
class WithdrawalHoldLifecycleTest extends TestCase
{
    use WithdrawalHoldFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->holdsOn();
        config(['fintech.audit.enabled' => true]);
        $this->defaultAdmin();
    }

    public function test_worked_example_numbers_asserted_after_every_step(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $admin = $this->makeAdmin();

        $this->assertBalances($wallet, '100', '0', '100', 'step 0 funded');

        // Step 1: submit W1 = 60
        $res = $this->submitWithdrawal($user, $currency, '60.00000000');
        $res->assertStatus(201)->assertJsonPath('hold_reserved', true);
        $w1 = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $hold = $this->holdOf($w1);
        $this->assertSame('RESERVED', $hold->state);
        $this->assertSame('withdraw_request', $hold->reference_type);
        $this->assertSame('WITHDRAWAL', $hold->purpose);
        $this->assertSame(0, bccomp((string) $hold->amount, '60', 8));
        $this->assertNotNull($w1->fresh()->funds_reserved_at);
        $this->assertBalances($wallet, '100', '60', '40', 'step 1 submit W1');

        // Step 2: W2 = 60 is rejected at submit (60 > available 40): no row, no hold, no outbox.
        $before = $this->rowCounts();
        $withdrawalsBefore = WithdrawRequest::count();
        $this->submitWithdrawal($user, $currency, '60.00000000')
            ->assertStatus(422)->assertJsonValidationErrors('amount')->assertJsonPath('errors.amount.0', 'Insufficient balance');
        $this->assertSame($withdrawalsBefore, WithdrawRequest::count());
        $this->assertSame($before['wallet_holds'], \App\Services\Fintech\HoldStore::wallet()->count());
        $this->assertSame($before['outbox_events'], DB::table('outbox_events')->count());
        $this->assertBalances($wallet, '100', '60', '40', 'step 2 overlapping submit refused');
        $this->assertSame(0, Artisan::call('fintech:wallet-integrity-check'));

        // Step 3a: approve W1 -> debit 60 AND settle in one transaction.
        $this->approve($w1, $admin)->assertOk();
        $this->assertSame('SETTLED', $hold->fresh()->state);
        $this->assertSame(0, bccomp((string) $hold->fresh()->settled_amount, '60', 8));
        $this->assertSame('approved', $w1->fresh()->status);
        $this->assertSame(1, $this->debits($wallet));
        $this->assertBalances($wallet, '40', '0', '40', 'step 3a approve W1');
        $this->assertSame(0, Artisan::call('fintech:wallet-integrity-check'));

        // Step 4: repeat approve is a pure no-op (row counts identical).
        $counts = $this->rowCounts();
        $this->approve($w1, $admin)->assertOk()->assertJsonPath('already_approved', true);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertBalances($wallet, '40', '0', '40', 'step 4 repeat approve');

        // Step 5: reject after approval keeps today's refund; the SETTLED hold is left alone.
        $this->reject($w1, $admin)->assertOk();
        $this->assertBalances($wallet, '100', '0', '100', 'step 5 reject after approve');
        $this->assertSame('SETTLED', $hold->fresh()->state);
        $this->assertSame(0, Artisan::call('fintech:wallet-integrity-check'));
    }

    public function test_reject_releases_without_debit_or_refund_and_is_idempotent(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $hold = $this->holdOf($w);
        $this->assertBalances($wallet, '100', '60', '40', 'submitted');

        $this->reject($w)->assertOk()->assertJsonPath('message', 'Withdrawal rejected successfully');
        $this->assertSame('rejected', $w->fresh()->status);
        $this->assertSame('RELEASED', $hold->fresh()->state);
        $this->assertNotNull($hold->fresh()->released_reason);
        $this->assertSame(0, $this->debits($wallet));
        $this->assertSame(0, DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->where('type', 'adjustment')->count(), 'no refund: nothing was debited');
        $this->assertBalances($wallet, '100', '0', '100', 'rejected');
        $this->assertSame(1, $this->holdEvents('hold.released', $hold));

        $counts = $this->rowCounts();
        $this->reject($w)->assertStatus(422); // existing contract for an already rejected withdrawal
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame(1, $this->holdEvents('hold.released', $hold));
    }

    public function test_hold_reserves_gross_amount_and_settle_consumes_exactly_it_with_a_fee(): void
    {
        $currency = $this->makeSellCurrency(['sell_fixed_charge' => '2.00000000', 'sell_percent_charge' => 1.0]);
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');

        $w = $this->submitOk($user, $currency, '60.00000000');
        $this->assertSame(0, bccomp((string) $w->fee_amount, '2.6', 8));
        $this->assertSame(0, bccomp((string) $w->net_amount, '57.4', 8));
        $hold = $this->holdOf($w);
        $this->assertSame(0, bccomp((string) $hold->amount, '60', 8), 'reserve = gross amount, not net and not amount+fee');
        $this->assertBalances($wallet, '100', '60', '40', 'with fee');

        $this->approve($w)->assertOk();
        $this->assertSame(0, bccomp((string) DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->where('type', 'withdrawal')->value('amount'), '-60', 8));
        $this->assertSame(0, bccomp((string) $hold->fresh()->settled_amount, '60', 8));
        $this->assertBalances($wallet, '40', '0', '40', 'approved with fee');
    }

    public function test_repeat_approve_produces_no_new_rows_anywhere(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '30.00000000');
        $admin = $this->makeAdmin();
        $this->approve($w, $admin)->assertOk();

        $before = $this->rowCounts();
        $holdSnapshot = $this->holdOf($w)->fresh()->toJson();
        for ($i = 0; $i < 3; $i++) {
            $this->approve($w, $admin)->assertOk()->assertJsonPath('already_approved', true);
        }
        $this->bulk([$w->id], 'approve', $admin)->assertOk()->assertJsonPath('results.0.status', 'already_approved');

        $this->assertSame($before, $this->rowCounts());
        $this->assertSame($holdSnapshot, $this->holdOf($w)->fresh()->toJson());
    }

    public function test_hold_amount_mismatch_blocks_approve_with_no_write(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['amount' => '50.000000000000000000']));
        $counts = $this->rowCounts();
        $this->approve($w)->assertStatus(409)->assertJsonPath('code', 'HOLD_AMOUNT_MISMATCH')->assertJsonPath('success', false);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
    }

    public function test_master_flag_off_with_an_active_hold_returns_409_for_approve_and_reject_and_writes_nothing(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $second = $this->submitOk($user, $currency, '10.00000000');

        $this->holdsOff(); // flag turned off mid-flight

        $counts = $this->rowCounts();
        $this->approve($w)->assertStatus(409)->assertJsonPath('code', 'HOLD_SERVICE_DISABLED');
        $this->reject($w)->assertStatus(409)->assertJsonPath('code', 'HOLD_SERVICE_DISABLED');
        $bulk = $this->bulk([$w->id, $second->id], 'approve');
        $bulk->assertStatus(422);
        $this->assertSame('HOLD_SERVICE_DISABLED', $bulk->json('results.0.code'));
        $this->assertSame('HOLD_SERVICE_DISABLED', $bulk->json('results.1.code'));
        $bulkReject = $this->bulk([$w->id], 'reject');
        $this->assertSame('HOLD_SERVICE_DISABLED', $bulkReject->json('results.0.code'));
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
    }

    public function test_only_the_withdrawal_flag_off_still_settles_and_releases_existing_holds(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $a = $this->submitOk($user, $currency, '30.00000000');
        $b = $this->submitOk($user, $currency, '20.00000000');

        $this->holdsOn(false); // rollback step 1: new submissions are legacy, holds still honoured

        $this->approve($a)->assertOk();
        $this->reject($b)->assertOk();
        $this->assertSame('SETTLED', $this->holdOf($a)->state);
        $this->assertSame('RELEASED', $this->holdOf($b)->state);
        $this->assertBalances($wallet, '70', '0', '70', 'drained');
        $legacy = $this->submitOk($user, $currency, '10.00000000');
        $this->assertNull($this->holdOf($legacy));
        $this->assertNull($legacy->fresh()->funds_reserved_at);
    }

    public function test_expired_hold_with_ttl_blocks_approve_and_pending_withdrawal_is_never_silently_approvable(): void
    {
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 30]);
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $hold = $this->holdOf($w);
        $this->assertNotNull($hold->expires_at);

        Carbon::setTestNow(now()->addMinutes(31));
        try {
            // Job has not run yet (EXPIRED_PENDING): approve is still blocked.
            $counts = $this->rowCounts();
            $this->approve($w)->assertStatus(409)->assertJsonPath('code', 'HOLD_EXPIRED');
            $this->assertSame($counts, $this->rowCounts());

            // Expire job runs.
            $this->assertSame(0, Artisan::call('fintech:expire-holds'));
            $this->assertSame('EXPIRED', $hold->fresh()->state);
            $this->assertBalances($wallet, '100', '0', '100', 'expired');

            $counts = $this->rowCounts();
            $this->approve($w)->assertStatus(409)->assertJsonPath('code', 'HOLD_EXPIRED');
            $this->assertSame($counts, $this->rowCounts());
            $this->assertSame('pending', $w->fresh()->status);
            $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));

            // Operator rejects: no release (already expired), no refund.
            $this->reject($w)->assertOk();
            $this->assertSame('rejected', $w->fresh()->status);
            $this->assertSame('EXPIRED', $hold->fresh()->state);
            $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reject_of_expired_pending_hold_releases_it_before_the_job_runs(): void
    {
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 30]);
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');

        Carbon::setTestNow(now()->addMinutes(45));
        try {
            $this->reject($w)->assertOk();
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame('RELEASED', $this->holdOf($w)->state);
        $this->assertBalances($wallet, '100', '0', '100', 'released');
    }

    public function test_ttl_null_means_nothing_expires(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $this->assertNull($this->holdOf($w)->expires_at);

        Carbon::setTestNow(now()->addYears(2));
        try {
            Artisan::call('fintech:expire-holds');
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->approve($w)->assertOk();
        $this->assertBalances($wallet, '40', '0', '40', 'approved');
    }

    public function test_missing_invalid_and_released_hold_states_fail_safe(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '1000.00000000');

        // MISSING: marker set but the hold row is gone.
        $missing = $this->submitOk($user, $currency, '10.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($missing)->id)->delete());
        $counts = $this->rowCounts();
        $this->approve($missing)->assertStatus(409)->assertJsonPath('code', 'HOLD_MISSING');
        $this->reject($missing)->assertStatus(409)->assertJsonPath('code', 'HOLD_MISSING');
        $this->assertSame($counts, $this->rowCounts());

        // SETTLED on a pending withdrawal: defect, both refuse.
        $settled = $this->submitOk($user, $currency, '10.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($settled)->id)->update(['state' => 'SETTLED', 'settled_amount' => '10.000000000000000000']));
        $counts = $this->rowCounts();
        $this->approve($settled)->assertStatus(409)->assertJsonPath('code', 'HOLD_STATE_INVALID');
        $this->reject($settled)->assertStatus(409)->assertJsonPath('code', 'HOLD_STATE_INVALID');
        $this->assertSame($counts, $this->rowCounts());

        // RELEASED on a pending withdrawal: approve blocked, reject proceeds normally.
        $released = $this->submitOk($user, $currency, '10.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($released)->id)->update(['state' => 'RELEASED']));
        $this->approve($released)->assertStatus(409)->assertJsonPath('code', 'HOLD_NOT_ACTIVE');
        $this->assertSame('pending', $released->fresh()->status);
        $this->reject($released)->assertOk();
        $this->assertSame('rejected', $released->fresh()->status);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));
    }

    public function test_pending_legacy_withdrawals_stay_legacy_after_activation_and_are_never_backfilled(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $legacyA = $this->legacyWithdrawal($user, $currency, '30.00000000');
        $legacyB = $this->legacyWithdrawal($user, $currency, '20.00000000');

        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count());
        $this->approve($legacyA)->assertOk();
        $this->reject($legacyB)->assertOk();

        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count(), 'no automatic backfill, ever');
        $this->assertNull($legacyA->fresh()->funds_reserved_at);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '70', 8));
    }

    public function test_multi_currency_wallets_are_isolated(): void
    {
        $usdt = $this->makeSellCurrency();
        $btc = $this->makeSellCurrency();
        [$user, $walletA] = $this->userWithWallet($usdt, '100.00000000');
        $walletB = Wallet::create(['user_id' => $user->id, 'currency_id' => $btc->id, 'balance' => '100.00000000', 'status' => 'active']);

        $this->submitOk($user, $usdt, '90.00000000');

        $this->assertBalances($walletA, '100', '90', '10', 'currency A');
        $this->assertBalances($walletB, '100', '0', '100', 'currency B untouched');
        $this->submitOk($user, $btc, '90.00000000');
        $this->submitWithdrawal($user, $usdt, '20.00000000')->assertStatus(422);
        $this->assertBalances($walletB, '100', '90', '10', 'currency B reserved');
    }

    public function test_wallet_resource_reports_reserved_funds_only_while_holds_are_on(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');

        $this->actingAs($user, 'sanctum');
        $row = $this->getJson('/api/v1/wallets')->assertOk()->json('data.0');
        $this->assertSame('40.00000000', $row['available_balance']);
        $this->assertSame('60.00000000', $row['reserved_balance']);
        $this->assertIsString($row['available_balance']);

        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'sanctum');
        $adminWallet = $this->getJson("/api/v1/admin/wallets/{$wallet->id}")->assertOk()->json('wallet');
        $this->assertSame('60.00000000', $adminWallet['reserved_balance']);

        $this->holdsOff();
        $this->actingAs($user, 'sanctum');
        $row = $this->getJson('/api/v1/wallets')->assertOk()->json('data.0');
        // Phase 2B-2 (O5, intended change): the standardized keys are always present; with holds off
        // nothing is reserved, so available == total == balance.
        $this->assertSame('0.00000000', $row['reserved_balance']);
        $this->assertSame($row['balance'], $row['available_balance']);
        $this->assertSame($row['balance'], $row['total_balance']);
    }

    public function test_reserve_failure_leaves_no_withdrawal_row_hold_or_outbox_event(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $before = ['w' => WithdrawRequest::count(), 'h' => \App\Services\Fintech\HoldStore::wallet()->count(), 'o' => DB::table('outbox_events')->where('event_type', 'withdrawal.submitted')->count()];

        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'insert into "balance_holds"')) {
                throw new \RuntimeException('injected reserve failure');
            }
        });
        $this->submitWithdrawal($user, $currency, '60.00000000')->assertStatus(500);

        $this->assertSame($before['w'], WithdrawRequest::count());
        $this->assertSame($before['h'], \App\Services\Fintech\HoldStore::wallet()->count());
        $this->assertSame($before['o'], DB::table('outbox_events')->where('event_type', 'withdrawal.submitted')->count());
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
    }

    public function test_withdrawal_insert_failure_leaves_no_hold(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $holds = \App\Services\Fintech\HoldStore::wallet()->count();

        // The marker update runs after the hold insert; failing it must roll the hold back.
        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'update "withdraw_requests"') && str_contains($q->sql, 'funds_reserved_at')) {
                throw new \RuntimeException('injected marker failure');
            }
        });
        $this->submitWithdrawal($user, $currency, '60.00000000')->assertStatus(500);

        $this->assertSame($holds, \App\Services\Fintech\HoldStore::wallet()->count());
        $this->assertSame(0, WithdrawRequest::where('user_id', $user->id)->count());
    }

    public function test_debit_failure_rolls_back_and_leaves_the_request_pending_with_an_active_hold(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $counts = $this->rowCounts();

        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'insert into "wallet_transactions"')) {
                throw new \RuntimeException('injected debit failure');
            }
        });
        $this->approve($w)->assertStatus(500);

        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        $this->assertSame($counts, $this->rowCounts());
    }

    public function test_settle_failure_after_the_debit_rolls_the_debit_back(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $counts = $this->rowCounts();

        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'update "balance_holds"') && str_contains($q->sql, '"settled_at"')) {
                throw new \RuntimeException('injected settle failure');
            }
        });
        $this->approve($w)->assertStatus(500);

        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->assertSame(0, $this->debits($wallet), 'debit must be undone with the failed settle');
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        $this->assertSame($counts, $this->rowCounts());
    }

    public function test_release_failure_rolls_back_the_reject(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        $counts = $this->rowCounts();

        DB::listen(function ($q) {
            if (str_starts_with(ltrim($q->sql), 'update "balance_holds"') && str_contains($q->sql, '"released_at"')) {
                throw new \RuntimeException('injected release failure');
            }
        });
        $this->reject($w)->assertStatus(500);

        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertBalances($wallet, '100', '60', '40', 'still reserved');
    }

    // ── Governance: enforce on/off must not be weakened ─────────────────────────────────────────

    public function test_governance_enforce_off_and_on_both_work_with_hold_backed_withdrawals(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['fintech.governance.large_withdrawal_threshold' => 1000]);
        $currency = $this->makeSellCurrency();

        foreach ([false, true] as $enforce) {
            config(['fintech.governance.enforce' => $enforce]);
            [$user, $wallet] = $this->userWithWallet($currency, '5000.00000000');
            $w = $this->submitOk($user, $currency, '100.00000000');
            $this->approve($w)->assertOk();
            $this->assertSame('SETTLED', $this->holdOf($w)->state, 'enforce='.json_encode($enforce));
            $this->assertBalances($wallet, '4900', '0', '4900', 'enforce '.json_encode($enforce));
        }
    }

    public function test_large_withdrawal_gate_still_blocks_a_hold_backed_withdrawal_without_an_approved_request(): void
    {
        config(['fintech.governance.enforce' => true, 'fintech.governance.large_withdrawal_threshold' => 1000]);
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '5000.00000000');
        $w = $this->submitOk($user, $currency, '2000.00000000');

        $counts = $this->rowCounts();
        $this->approve($w)->assertStatus(403);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('RESERVED', $this->holdOf($w)->state);

        ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'APPROVED',
            'maker_id' => $this->makeAdmin()->id,
            'payload' => ['withdrawal_id' => $w->id, 'user_id' => $w->user_id, 'amount' => '2000.00000000'],
            'requires_step_up' => false, 'expires_at' => Carbon::now()->addHours(24),
        ]);
        $this->approve($w)->assertOk();
        $this->assertSame('SETTLED', $this->holdOf($w)->state);
        $this->assertBalances($wallet, '3000', '0', '3000', 'approved large');
    }

    public function test_self_approval_is_still_denied_and_keeps_the_hold(): void
    {
        config(['fintech.governance.enforce' => true]);
        $currency = $this->makeSellCurrency();
        $admin = $this->makeAdmin();
        $wallet = Wallet::create(['user_id' => $admin->id, 'currency_id' => $currency->id, 'balance' => '100.00000000', 'status' => 'active']);
        $w = $this->submitOk($admin, $currency, '40.00000000');

        $counts = $this->rowCounts();
        $this->approve($w, $admin)->assertStatus(403)->assertJsonPath('message', 'Administrators cannot approve their own withdrawals');
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->assertBalances($wallet, '100', '40', '60', 'self approval denied');
    }

    public function test_ownership_policy_denial_keeps_the_hold_and_the_wallet(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '500.00000000');
        [, $otherWallet] = $this->userWithWallet($currency, '500.00000000');
        $w = $this->submitOk($user, $currency, '100.00000000');
        // Foreign ledger history for this withdrawal on a different wallet -> policy denial.
        app(WalletLedgerService::class)->debit($otherWallet, '1.00000000', 'withdrawal', 'withdraw_request', $w->id, 'foreign');

        $counts = $this->rowCounts();
        $this->approve($w)->assertStatus(403)->assertJsonPath('message', 'Wallet ownership verification failed for this withdrawal');
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('RESERVED', $this->holdOf($w)->state);
        $this->assertSame('pending', $w->fresh()->status);
    }

    // ── Bulk ─────────────────────────────────────────────────────────────────────────────────────

    public function test_bulk_approve_mixes_hold_backed_and_legacy_items_with_per_item_results(): void
    {
        $currency = $this->makeSellCurrency();
        [$u1, $w1] = $this->userWithWallet($currency, '1000.00000000');
        [$u2, $w2] = $this->userWithWallet($currency, '1000.00000000');
        [$u3, $w3] = $this->userWithWallet($currency, '1000.00000000');
        $backed = $this->submitOk($u1, $currency, '100.00000000');
        $legacy = $this->legacyWithdrawal($u2, $currency, '100.00000000');
        $expired = $this->submitOk($u3, $currency, '100.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($expired)->id)->update(['state' => 'EXPIRED']));
        $res = $this->bulk([$expired->id, $legacy->id, $backed->id], 'approve');

        $res->assertOk();
        $by = collect($res->json('results'))->keyBy('id');
        $this->assertSame('approved', $by[$backed->id]['status']);
        $this->assertSame('approved', $by[$legacy->id]['status']);
        $this->assertSame('HOLD_EXPIRED', $by[$expired->id]['code']);
        $this->assertSame(['requested' => 3, 'approved' => 2, 'already_approved' => 0, 'rejected' => 0, 'failed' => 1, 'skipped' => 0], $res->json('counts'));
        $this->assertTrue($res->json('partial_failure'));
        $this->assertSame('SETTLED', $this->holdOf($backed)->state);
        $this->assertNull($this->holdOf($legacy));
        $this->assertSame('pending', $expired->fresh()->status);
        $this->assertBalances($w1, '900', '0', '900', 'backed');
        $this->assertBalances($w2, '900', '0', '900', 'legacy');
        $this->assertBalances($w3, '1000', '0', '1000', 'expired untouched');
    }

    public function test_bulk_reject_releases_each_hold_exactly_once_and_isolates_failures(): void
    {
        $currency = $this->makeSellCurrency();
        [$u1, $w1] = $this->userWithWallet($currency, '1000.00000000');
        [$u2, $w2] = $this->userWithWallet($currency, '1000.00000000');
        [$u3] = $this->userWithWallet($currency, '1000.00000000');
        $a = $this->submitOk($u1, $currency, '100.00000000');
        $b = $this->submitOk($u2, $currency, '100.00000000');
        $bad = $this->submitOk($u3, $currency, '100.00000000');
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($bad)->id)->update(['state' => 'SETTLED', 'settled_amount' => '100.000000000000000000']));
        $holdA = $this->holdOf($a);
        $holdB = $this->holdOf($b);

        $res = $this->bulk([$a->id, $bad->id, $b->id], 'reject');

        $res->assertOk();
        $by = collect($res->json('results'))->keyBy('id');
        $this->assertSame('REJECTED', $by[$a->id]['code']);
        $this->assertSame('REJECTED', $by[$b->id]['code']);
        $this->assertSame('HOLD_STATE_INVALID', $by[$bad->id]['code']);
        $this->assertTrue($res->json('partial_failure'));
        $this->assertSame('RELEASED', $holdA->fresh()->state);
        $this->assertSame('RELEASED', $holdB->fresh()->state);
        $this->assertSame('pending', $bad->fresh()->status);
        $this->assertSame(1, $this->holdEvents('hold.released', $holdA));
        $this->assertSame(1, $this->holdEvents('hold.released', $holdB));
        $this->assertBalances($w1, '1000', '0', '1000', 'a');
        $this->assertBalances($w2, '1000', '0', '1000', 'b');

        // Repeat: ALREADY_REJECTED, no second release.
        $counts = $this->rowCounts();
        $again = $this->bulk([$a->id, $b->id], 'reject');
        $this->assertSame('ALREADY_REJECTED', $again->json('results.0.code'));
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame(1, $this->holdEvents('hold.released', $holdA));
    }

    public function test_one_hold_per_withdrawal_is_enforced_by_idempotent_reserve(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');

        $this->assertSame(1, WalletHold::reference('withdraw_request', (string) $w->id)->count());
        $this->assertSame(1, $this->holdEvents('hold.reserved', $this->holdOf($w)));
    }

    public function test_every_hold_transition_has_an_audit_entry_when_audit_is_enabled(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $a = $this->submitOk($user, $currency, '10.00000000');
        $b = $this->submitOk($user, $currency, '10.00000000');
        $this->approve($a)->assertOk();
        $this->reject($b)->assertOk();

        foreach ([[$a, ['hold.reserved', 'hold.settled']], [$b, ['hold.reserved', 'hold.released']]] as [$w, $actions]) {
            $holdId = (string) $this->holdOf($w)->id;
            foreach ($actions as $action) {
                $this->assertSame(1, DB::table('financial_audit_entries')->where('entity_type', 'wallet_hold')->where('entity_id', $holdId)->where('action', $action)->count(), "{$action} for hold {$holdId}");
            }
        }
    }
}
