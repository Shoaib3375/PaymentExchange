<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\Fintech\HoldService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 2B-3 Part D activation-gate tests.
 *
 *   D1  canary allow-list fintech.wallet.withdrawal_holds.canary_wallet_ids (empty = no restriction).
 *   D3  emergency stop: withdrawal flag off stops new reservations at once while existing holds stay
 *       approvable/rejectable; master switch off with active holds refuses with 409 HOLD_SERVICE_DISABLED
 *       and writes nothing; the documented stop / verify / drain / resume sequence end to end.
 *   D2  the structured log lines the new Grafana dashboard and alert rules match.
 *
 * Flags are set explicitly per test through config(); nothing is enabled by default.
 */
#[Group('phase2b3-gates')]
class ActivationGatesTest extends TestCase
{
    use Phase2b3Fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->defaultAdmin();
    }

    // ── D1 canary allow-list ─────────────────────────────────────────────────

    public function test_canary_list_restricts_reservation_to_the_listed_wallets(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$canaryUser, $canaryWallet] = $this->userWithWallet($currency, '100.00000000');
        [$otherUser, $otherWallet] = $this->userWithWallet($currency, '100.00000000');
        config(['fintech.wallet.withdrawal_holds.canary_wallet_ids' => [(int) $canaryWallet->id]]);

        $res = $this->submitWithdrawal($canaryUser, $currency, '30.00000000')->assertStatus(201);
        $this->assertTrue($res->json('hold_reserved'));
        $canaryW = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->assertNotNull($canaryW->funds_reserved_at);
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($canaryW)->state);

        $res = $this->submitWithdrawal($otherUser, $currency, '30.00000000')->assertStatus(201);
        $this->assertArrayNotHasKey('hold_reserved', $res->json(), 'non-canary wallet: legacy response shape');
        $otherW = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->assertNull($otherW->funds_reserved_at, 'non-canary wallet: legacy path (no marker)');
        $this->assertNull($this->holdOf($otherW), 'non-canary wallet: no hold');
        $this->assertBalances($otherWallet, '100', '0', '100', 'non-canary after submit');
        $this->assertBalances($canaryWallet, '100', '30', '70', 'canary after submit');

        // Both still finish through their own workflow.
        $this->approve($canaryW)->assertOk();
        $this->approve($otherW)->assertOk();
        $this->assertSame(WalletHold::STATE_SETTLED, $this->holdOf($canaryW)->state);
        $this->assertSame('70.00000000', (string) $canaryWallet->fresh()->balance);
        $this->assertSame('70.00000000', (string) $otherWallet->fresh()->balance);
        $this->assertSame(1, $this->debits($canaryWallet));
        $this->assertSame(1, $this->debits($otherWallet));
    }

    public function test_canary_list_accepts_the_env_style_comma_string(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$a, $wa] = $this->userWithWallet($currency, '10.00000000');
        [$b] = $this->userWithWallet($currency, '10.00000000');
        config(['fintech.wallet.withdrawal_holds.canary_wallet_ids' => ' 999999999 , '.$wa->id.' ,x']);

        $this->assertNotNull($this->holdOf($this->submitOk($a, $currency, '5.00000000')));
        $this->assertNull($this->holdOf($this->submitOk($b, $currency, '5.00000000')));
    }

    public function test_empty_canary_list_means_no_restriction(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$a] = $this->userWithWallet($currency, '10.00000000');
        [$b] = $this->userWithWallet($currency, '10.00000000');
        config(['fintech.wallet.withdrawal_holds.canary_wallet_ids' => []]);

        $this->assertNotNull($this->holdOf($this->submitOk($a, $currency, '5.00000000')));
        $this->assertNotNull($this->holdOf($this->submitOk($b, $currency, '5.00000000')));
    }

    public function test_canary_list_has_no_effect_while_the_flags_are_off(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$a, $wa] = $this->userWithWallet($currency, '10.00000000');
        config(['fintech.wallet.withdrawal_holds.canary_wallet_ids' => [(int) $wa->id]]);
        $before = DB::table('balance_holds')->count();

        $res = $this->submitWithdrawal($a, $currency, '5.00000000')->assertStatus(201);

        $this->assertArrayNotHasKey('hold_reserved', $res->json());
        $this->assertSame($before, DB::table('balance_holds')->count());
    }

    // ── D3 emergency stop ────────────────────────────────────────────────────

    public function test_withdrawal_flag_off_stops_new_reservations_while_existing_holds_stay_approvable_and_rejectable(): void
    {
        $this->auditOn();
        config(['fintech.audit.required_for_activation' => true]);
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $toApprove = $this->submitOk($user, $currency, '20.00000000');
        $toReject = $this->submitOk($user, $currency, '30.00000000');

        // STOP step 1: fintech.wallet.withdrawal_holds.enabled=false (master switch stays on).
        config(['fintech.wallet.withdrawal_holds.enabled' => false]);

        $res = $this->submitWithdrawal($user, $currency, '10.00000000')->assertStatus(201);
        $this->assertArrayNotHasKey('hold_reserved', $res->json());
        $new = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->assertNull($this->holdOf($new), 'no new reservation after the stop');
        $this->assertNull($new->funds_reserved_at);
        $this->assertBalances($wallet, '100', '50', '50', 'existing holds intact');

        $this->approve($toApprove)->assertOk();
        $this->reject($toReject)->assertOk();

        $this->assertSame(WalletHold::STATE_SETTLED, $this->holdOf($toApprove)->state);
        $this->assertSame(WalletHold::STATE_RELEASED, $this->holdOf($toReject)->state);
        $this->assertSame(1, $this->debits($wallet), 'one debit (the approved hold-backed withdrawal)');
        $this->assertBalances($wallet, '80', '0', '80', 'after drain');
        $this->artisan('fintech:withdrawal-holds-rollback-check')->assertExitCode(0);
    }

    public function test_master_switch_off_with_active_holds_refuses_with_409_hold_service_disabled_and_writes_nothing(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $held = $this->submitOk($user, $currency, '40.00000000');
        $other = $this->submitOk($user, $currency, '10.00000000');

        $this->holdsOff();
        $before = $this->moneyState();

        foreach (['approve', 'reject'] as $action) {
            $res = $this->adminCall($action, $held)->assertStatus(409);
            $this->assertSame('HOLD_SERVICE_DISABLED', $res->json('code'), $action);
        }
        $bulk = $this->bulk([$held->id, $other->id], 'approve')->assertStatus(422); // existing bulk shape: nothing succeeded
        foreach ($bulk->json('results') as $item) {
            $this->assertSame('HOLD_SERVICE_DISABLED', $item['code'], 'bulk item '.$item['id']);
        }

        $this->assertSame($before, $this->moneyState(), 'no write of any kind');
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($held)->state);
        $this->assertSame('100.00000000', (string) $wallet->fresh()->balance);
    }

    public function test_documented_stop_verify_drain_resume_sequence_end_to_end(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $pending = $this->submitOk($user, $currency, '25.00000000');

        // 1. STOP new reservations.
        config(['fintech.wallet.withdrawal_holds.enabled' => false]);
        // 2. VERIFY: status shows the active hold; rollback-check refuses (exit 1) while it exists.
        $this->artisan('fintech:withdrawal-holds-status')
            ->expectsOutputToContain('holds_enabled=true withdrawal_holds.enabled=false')
            ->expectsOutputToContain('active_withdrawal_holds=1')
            ->assertExitCode(0);
        $this->artisan('fintech:withdrawal-holds-rollback-check')
            ->expectsOutputToContain('withdrawal_id='.$pending->id)
            ->assertExitCode(1);
        // 3. DRAIN (master switch still on): reject releases the hold exactly once.
        $this->reject($pending)->assertOk();
        $this->assertSame(WalletHold::STATE_RELEASED, $this->holdOf($pending)->state);
        $this->assertSame(1, WalletHold::reference('withdraw_request', (string) $pending->id)->count(), 'one hold attempt, released once');
        // 4. VERIFY again: exit 0 is the hard precondition for the master switch. Review R2 (decision A):
        // with the master switch on and audit off the gate is DISABLED (test default) and the check fails;
        // the drain verification needs audit on (runbook section 4).
        $auditBefore = (bool) config('fintech.audit.enabled');
        config(['fintech.audit.enabled' => false]);
        $this->artisan('fintech:withdrawal-holds-rollback-check')
            ->expectsOutputToContain('AUDIT_REQUIRED gate: DISABLED')
            ->assertExitCode(1);
        config(['fintech.audit.enabled' => true]);
        $this->artisan('fintech:withdrawal-holds-rollback-check')->assertExitCode(0);
        config(['fintech.audit.enabled' => $auditBefore]);
        // 5. Master switch off: safe now, nothing reserved, no stranded funds.
        $this->holdsOff();
        $this->artisan('fintech:withdrawal-holds-status')->expectsOutputToContain('active_withdrawal_holds=0')->assertExitCode(0);
        $this->assertSame('100.00000000', (string) $wallet->fresh()->balance);
        // 6. RESUME: both flags back on, a new submit reserves again.
        $this->holdsOn();
        $resumed = $this->submitOk($user, $currency, '5.00000000');
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($resumed)->state);
        $this->assertBalances($wallet, '100', '5', '95', 'after resume');
    }

    // ── D2 monitoring log lines ──────────────────────────────────────────────

    public function test_monitoring_log_lines_are_emitted_for_the_dashboard_and_alerts(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        Log::spy();

        $w = $this->submitOk($user, $currency, '10.00000000');
        $this->reject($w)->assertOk();
        $stranded = $this->submitOk($user, $currency, '5.00000000');

        $this->holdsOff();
        $this->approve($stranded)->assertStatus(409);
        $this->artisan('fintech:withdrawal-holds-rollback-check')->assertExitCode(1);
        $this->artisan('fintech:withdrawal-holds-status')->assertExitCode(0);

        $holdId = (int) $this->holdOf($w)->id;
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []) => $m === 'fintech.hold.lifecycle event=reserved' && $c['hold_id'] === $holdId)->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []) => $m === 'fintech.hold.lifecycle event=released' && $c['hold_id'] === $holdId)->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => $m === 'fintech.hold.service_disabled action=approve')->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => $m === 'fintech.check.outcome command=fintech:withdrawal-holds-rollback-check outcome=FAILED')->once();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => $m === 'fintech.holds.active_while_disabled count=1')->twice();
    }

    public function test_a_rolled_back_hold_transition_logs_no_lifecycle_line(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        Log::spy();

        try {
            DB::transaction(function () use ($user, $wallet, $currency): void {
                app(HoldService::class)->reserve(
                    (int) $wallet->id, (int) $user->id, (int) $currency->id, '10.00000000',
                    WalletHold::PURPOSE_WITHDRAWAL, 'withdraw_request', '999999001', null, (int) $user->id,
                );
                throw new RuntimeException('simulated failure after the hold write');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, WalletHold::reference('withdraw_request', '999999001')->count(), 'rolled back');
        Log::shouldNotHaveReceived('info', fn (string $m) => str_starts_with($m, 'fintech.hold.lifecycle'));
    }

    public function test_passed_check_writes_one_outcome_line(): void
    {
        $this->holdsOff();
        Log::spy();

        $this->artisan('fintech:withdrawal-holds-rollback-check')->assertExitCode(0);

        Log::shouldHaveReceived('info')->withArgs(fn (string $m) => $m === 'fintech.check.outcome command=fintech:withdrawal-holds-rollback-check outcome=PASSED')->once();
    }

    /** Guard: emergency-stop and canary code never turn any flag on. */
    public function test_nothing_in_this_group_changes_the_default_flags(): void
    {
        $defaults = require base_path('config/fintech.php');
        $this->assertFalse((bool) $defaults['wallet']['holds_enabled']);
        $this->assertFalse((bool) $defaults['wallet']['withdrawal_holds']['enabled']);
        $this->assertFalse((bool) $defaults['governance']['enforce']);
        $this->assertFalse((bool) $defaults['ledger']['authoritative']);
        $this->assertSame([], $defaults['wallet']['withdrawal_holds']['canary_wallet_ids']);
    }
}
