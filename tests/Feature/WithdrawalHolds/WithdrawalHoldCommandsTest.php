<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\Wallet;
use App\Models\WalletHold;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Reconciliation and operations commands for withdrawal holds. Each defect (a)-(g) is injected
 * directly in the database; the commands must detect it, exit non-zero where specified, and NEVER
 * change data (fingerprint before == after).
 */
#[Group('withdrawal-holds')]
class WithdrawalHoldCommandsTest extends TestCase
{
    use WithdrawalHoldFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->holdsOn();
        $this->defaultAdmin();
    }

    /** @return array{0:int,1:string} exit code and output of the integrity check, asserting it changed no data */
    private function integrity(): array
    {
        $before = $this->dataFingerprint();
        $code = Artisan::call('fintech:wallet-integrity-check');
        $out = Artisan::output();
        $this->assertSame($before, $this->dataFingerprint(), 'integrity check must never modify data');

        return [$code, $out];
    }

    private function backed(string $balance = '100.00000000', string $amount = '60.00000000'): array
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, $balance);
        $w = $this->submitOk($user, $currency, $amount);

        return [$w, $wallet, $currency, $user];
    }

    public function test_clean_state_passes_the_integrity_check(): void
    {
        [$w] = $this->backed();
        [$code, $out] = $this->integrity();
        $this->assertSame(0, $code, $out);
        $this->approve($w)->assertOk();
        [$code, $out] = $this->integrity();
        $this->assertSame(0, $code, $out);
    }

    public function test_defect_a_active_hold_on_an_approved_withdrawal_is_detected(): void
    {
        [$w] = $this->backed();
        $this->approve($w)->assertOk();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'RESERVED', 'settled_amount' => '0']));
        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(a) active hold on an approved withdrawal', $out);
        $this->assertStringContainsString("withdrawal_id={$w->id}", $out);
    }

    public function test_defect_a_double_debit_is_detected(): void
    {
        [$w, $wallet] = $this->backed();
        $this->approve($w)->assertOk();
        DB::table('wallet_transactions')->insert([
            'wallet_id' => $wallet->id, 'type' => 'withdrawal', 'amount' => '-60.00000000', 'balance_after' => '-20.00000000',
            'reference_type' => 'withdraw_request', 'reference_id' => $w->id, 'created_at' => now(),
        ]);

        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(a) withdrawal debited more than once', $out);
    }

    public function test_defect_b_settled_hold_without_a_debit_is_detected(): void
    {
        [$w] = $this->backed();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'SETTLED', 'settled_amount' => '60.000000000000000000']));
        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(b) settled hold without a debit', $out);
    }

    public function test_defect_c_debit_without_hold_consumption_is_detected(): void
    {
        [$w] = $this->backed();
        $this->approve($w)->assertOk();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'RELEASED']));
        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(c) debit without hold consumption', $out);
    }

    public function test_defect_d_active_hold_on_a_rejected_withdrawal_is_detected(): void
    {
        [$w] = $this->backed();
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);

        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(d) active hold on a terminal non-approved withdrawal', $out);
    }

    public function test_defect_e_hold_without_a_withdrawal_is_detected(): void
    {
        [$w] = $this->backed();
        DB::table('withdraw_requests')->where('id', $w->id)->delete();

        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(e) hold without a withdrawal', $out);
    }

    public function test_defect_f_duplicate_holds_for_one_withdrawal_are_detected(): void
    {
        [$w, , , $user] = $this->backed();
        $other = $this->makeSellCurrency();
        $otherWallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $other->id, 'balance' => '100.00000000', 'status' => 'active']);
        $dup = $this->holdOf($w)->replicate();
        $dup->wallet_id = $otherWallet->id;
        $dup->asset_id = $other->id;
        $dup->save();

        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('(f) more than one hold for a withdrawal', $out);
    }

    public function test_defect_g_negative_available_is_detected(): void
    {
        [$w, $wallet] = $this->backed();
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '30.00000000']);

        [$code, $out] = $this->integrity();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('INV-HOLD-1 VIOLATED', $out);
    }

    public function test_orphan_command_detects_each_defect_and_never_corrects(): void
    {
        $holds = ['reserved' => WalletHold::STATE_RESERVED];
        [$approved] = $this->backed();
        $this->approve($approved)->assertOk();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($approved)->id)->update(['state' => $holds['reserved'], 'settled_amount' => '0']));
        [$rejected] = $this->backed();
        DB::table('withdraw_requests')->where('id', $rejected->id)->update(['status' => 'rejected']);

        [$gone] = $this->backed();
        DB::table('withdraw_requests')->where('id', $gone->id)->delete();

        [$fine] = $this->backed();
        [$dup, , , $dupUser] = $this->backed();
        $other = $this->makeSellCurrency();
        $otherWallet = Wallet::create(['user_id' => $dupUser->id, 'currency_id' => $other->id, 'balance' => '100.00000000', 'status' => 'active']);
        $copy = $this->holdOf($dup)->replicate();
        $copy->wallet_id = $otherWallet->id;
        $copy->asset_id = $other->id;
        $copy->save();

        $before = $this->dataFingerprint();
        // Phase 2B-2 (fix 4, OD-B2-6): suspects make the check FAILED (exit 1); it used to exit 0 always.
        $this->assertSame(1, Artisan::call('fintech:detect-orphan-holds'));
        $out = Artisan::output();
        $this->assertSame($before, $this->dataFingerprint(), 'orphan detection must never modify data');
        // approved-with-active, rejected-with-active, missing withdrawal, duplicate (2 holds on same withdrawal active & fine) = at least 4
        $this->assertMatchesRegularExpression('/Found (\d+) suspect holds/', $out);
        preg_match('/Found (\d+) suspect holds/', $out, $m);
        $this->assertGreaterThanOrEqual(4, (int) $m[1], $out);
        $this->assertSame('RESERVED', $this->holdOf($fine)->state);
    }

    public function test_status_command_reports_two_populations_without_pii(): void
    {
        $currency = $this->makeSellCurrency();
        [$userA] = $this->userWithWallet($currency, '1000.00000000');
        [$userB] = $this->userWithWallet($currency, '1000.00000000');
        $backed = $this->submitOk($userA, $currency, '10.00000000');
        $this->holdsOff();
        $legacy1 = $this->legacyWithdrawal($userB, $currency, '10.00000000');
        $legacy2 = $this->legacyWithdrawal($userB, $currency, '10.00000000', 'approved');

        $before = $this->dataFingerprint();
        $this->assertSame(0, Artisan::call('fintech:withdrawal-holds-status'));
        $out = Artisan::output();
        $this->assertSame($before, $this->dataFingerprint());

        $this->assertMatchesRegularExpression('/hold_backed\s*\|\s*1\s*\|/', $out);
        $this->assertMatchesRegularExpression('/legacy\s*\|\s*1\s*\|\s*1\s*\|/', $out);
        $this->assertStringContainsString('active_withdrawal_holds=1', $out);
        $this->assertStringContainsString('orphan_active_holds=0', $out);
        $this->assertStringContainsString('hold_backed_without_hold=0', $out);
        foreach ([$userA->email, $userB->email, $userA->name, $backed->withdrawal_address, $legacy1->withdrawal_address, $legacy2->withdrawal_address] as $pii) {
            $this->assertStringNotContainsString((string) $pii, $out);
        }
    }

    public function test_rollback_check_exits_1_while_active_holds_exist_and_lists_resolutions(): void
    {
        [$pending] = $this->backed();
        [$stranded] = $this->backed();
        DB::table('withdraw_requests')->where('id', $stranded->id)->update(['status' => 'rejected']);

        $before = $this->dataFingerprint();
        $this->assertSame(1, Artisan::call('fintech:withdrawal-holds-rollback-check'));
        $out = Artisan::output();
        $this->assertSame($before, $this->dataFingerprint());
        $this->assertStringContainsString("withdrawal_id={$pending->id}", $out);
        $this->assertStringContainsString('approve OR reject', $out);
        $this->assertStringContainsString("withdrawal_id={$stranded->id}", $out);
        $this->assertStringContainsString('maker-checker manual release', $out);

        $this->reject($pending)->assertOk();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($stranded)->id)->update(['state' => 'RELEASED']));
        // Phase 2B-3 review R2 (decision A): holds on + audit off is gate DISABLED here (test default
        // required_for_activation=false) and fails the check; the drain passes only with audit on.
        // Audit is set explicitly so an audit-on env run sees the same.
        config(['fintech.audit.enabled' => false]);
        $this->assertSame(1, Artisan::call('fintech:withdrawal-holds-rollback-check'));
        $this->assertStringContainsString('AUDIT_REQUIRED gate: DISABLED', Artisan::output());
        config(['fintech.audit.enabled' => true]);
        $this->assertSame(0, Artisan::call('fintech:withdrawal-holds-rollback-check'));
    }

    public function test_expiry_monitor_alerts_once_per_hold_and_takes_no_financial_action(): void
    {
        Cache::flush();
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 120, 'fintech.wallet.withdrawal_holds.expiry_warn_minutes' => 30]);
        [$near, $nearWallet] = $this->backed();
        [$late, $lateWallet] = $this->backed();
        [$healthy] = $this->backed();
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($near)->id)->update(['expires_at' => now()->addMinutes(10)]));
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('id', $this->holdOf($late)->id)->update(['expires_at' => now()->subMinutes(5)]));
        $alerts = fn () => DB::table('outbox_events')->where('event_type', 'withdrawal_hold.expiry_alert')->count();
        $holdsBefore = \App\Services\Fintech\HoldStore::wallet()->orderBy('id')->get()->toJson();
        $walletsBefore = DB::table('wallets')->orderBy('id')->get()->toJson();

        $this->assertSame(0, Artisan::call('fintech:withdrawal-holds-expiry-monitor'));
        $out = Artisan::output();
        $this->assertStringContainsString("ALERT approaching_expiry hold_id={$this->holdOf($near)->id}", $out);
        $this->assertStringContainsString("ALERT expired_on_pending_withdrawal hold_id={$this->holdOf($late)->id}", $out);
        $this->assertStringNotContainsString("hold_id={$this->holdOf($healthy)->id}", $out);
        $this->assertSame(2, $alerts());

        // De-duplicated: a second run emits nothing new.
        Artisan::call('fintech:withdrawal-holds-expiry-monitor');
        $this->assertSame(2, $alerts());

        // No financial action.
        $this->assertSame($holdsBefore, \App\Services\Fintech\HoldStore::wallet()->orderBy('id')->get()->toJson());
        $this->assertSame($walletsBefore, DB::table('wallets')->orderBy('id')->get()->toJson());

        // Payload is PII-free and the event type is registered.
        $payload = DB::table('outbox_events')->where('event_type', 'withdrawal_hold.expiry_alert')->value('payload');
        $this->assertStringNotContainsString('@', (string) $payload);
        $this->assertArrayHasKey('withdrawal_hold.expiry_alert', config('outbox_schemas'));
    }

    public function test_expired_pending_holds_are_reported_by_the_status_command(): void
    {
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 30]);
        [$w] = $this->backed();
        Carbon::setTestNow(now()->addMinutes(40));
        try {
            Artisan::call('fintech:withdrawal-holds-status');
            $this->assertStringContainsString("expired_holds_on_pending_withdrawals=1 ids={$w->id}", Artisan::output());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_commands_exist_and_the_expiry_monitor_is_not_scheduled(): void
    {
        $names = array_keys(Artisan::all());
        foreach (['fintech:withdrawal-holds-status', 'fintech:withdrawal-holds-rollback-check', 'fintech:withdrawal-holds-expiry-monitor'] as $cmd) {
            $this->assertContains($cmd, $names);
        }
        $this->assertStringNotContainsString('withdrawal-holds-expiry-monitor', (string) file_get_contents(base_path('routes/console.php')));
    }
}
