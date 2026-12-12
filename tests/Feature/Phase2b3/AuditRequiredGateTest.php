<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Exceptions\Fintech\AuditRequiredException;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Fintech\HoldService;
use App\Support\Fintech\AuditActivationGate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-3 (O6) AUDIT_REQUIRED gate. fintech.audit.required_for_activation is set to TRUE explicitly here
 * (the production default; tests/TestCase.php sets false for the older suites). Audit stays off unless a
 * test turns it on, so the gate's refusal is exercised.
 */
#[Group('phase2b3-audit')]
class AuditRequiredGateTest extends TestCase
{
    use Phase2b3Fixtures;

    private User $owner;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultAdmin();
        config(['fintech.audit.required_for_activation' => true, 'fintech.audit.enabled' => false]);
        $currency = $this->makeSellCurrency();
        [$this->owner, $this->wallet] = $this->userWithWallet($currency, '100.00000000');
    }

    public function test_all_activation_flags_off_means_the_gate_never_applies(): void
    {
        $this->holdsOff();
        config(['fintech.governance.enforce' => false]);
        $this->assertFalse(AuditActivationGate::violated());

        $w = $this->submitOk($this->owner, $this->wallet->currency, '40.00000000');
        $this->approve($w)->assertOk();
        $this->assertSame('NOT_APPLICABLE', AuditActivationGate::checkLine()['outcome']);
    }

    public function test_hold_backed_submit_refuses_with_audit_required_and_writes_nothing(): void
    {
        $this->holdsOn();
        $before = $this->moneyState();

        $this->submitWithdrawal($this->owner, $this->wallet->currency, '40.00000000')
            ->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_hold_service_refuses_every_write_before_touching_the_database(): void
    {
        $this->holdsOn();
        $before = $this->moneyState();

        $this->expectException(AuditRequiredException::class);
        try {
            app(HoldService::class)->reserve((int) $this->wallet->id, (int) $this->owner->id, (int) $this->wallet->currency_id, '1', 'WITHDRAWAL', 'withdraw_request', '999999', null, 0);
        } finally {
            $this->assertSame($before, $this->moneyState());
        }
    }

    public function test_governance_enforce_with_audit_off_refuses_the_admin_money_routes(): void
    {
        config(['fintech.governance.enforce' => true]);
        $w = $this->legacyWithdrawal($this->owner, $this->wallet->currency, '40.00000000');
        $before = $this->moneyState();

        $this->approve($w)->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->reject($w)->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->bulk([$w->id], 'approve')->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/adjust", ['amount' => '5'])->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/freeze")->assertStatus(503)->assertJsonPath('code', 'AUDIT_REQUIRED');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_with_audit_on_the_gate_is_satisfied(): void
    {
        $this->holdsOn();
        config(['fintech.governance.enforce' => true, 'fintech.audit.enabled' => true]);
        $this->assertFalse(AuditActivationGate::violated());
        $this->assertSame('PASSED', AuditActivationGate::checkLine()['outcome']);

        $this->submitWithdrawal($this->owner, $this->wallet->currency, '40.00000000')->assertStatus(201)->assertJsonPath('hold_reserved', true);
    }

    public function test_critical_line_is_logged_once_per_process(): void
    {
        $this->holdsOn();
        AuditActivationGate::resetLogState();
        Log::spy();

        foreach ([1, 2, 3] as $_) {
            try {
                AuditActivationGate::assertSatisfied('hold_service');
            } catch (AuditRequiredException) {
            }
        }

        Log::shouldHaveReceived('critical')->once()->withArgs(fn ($message) => str_starts_with((string) $message, 'fintech.audit.required_refused path=hold_service'));
    }

    public function test_readiness_commands_report_the_gate_as_failed_with_exit_1(): void
    {
        $this->holdsOn();

        $exit = Artisan::call('fintech:withdrawal-holds-rollback-check');
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('AUDIT_REQUIRED gate: FAILED', $out);
        $this->assertStringContainsString('OUTCOME: FAILED', $out);

        $exit = Artisan::call('fintech:wallet-integrity-check');
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('AUDIT_REQUIRED gate: FAILED', $out);

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 1]);
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('AUDIT_REQUIRED gate: FAILED', $out);

        $this->assertSame(0, Artisan::call('fintech:withdrawal-holds-status'), 'status keeps exit 0 (not an outcome command)');
        $this->assertStringContainsString('AUDIT_REQUIRED gate: FAILED', Artisan::output());
    }

    public function test_readiness_commands_report_not_applicable_and_keep_their_exit_with_all_flags_off(): void
    {
        $this->holdsOff();

        $exit = Artisan::call('fintech:withdrawal-holds-rollback-check');
        $out = Artisan::output();
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('AUDIT_REQUIRED gate: NOT_APPLICABLE', $out);
        $this->assertStringContainsString('OUTCOME: PASSED', $out);

        $this->assertSame(3, Artisan::call('fintech:wallet-integrity-check'), 'still SKIPPED (holds off) exactly as before');
    }

    public function test_enforce_does_not_read_or_set_the_reservation_flags(): void
    {
        $this->holdsOff();
        config(['fintech.governance.enforce' => true, 'fintech.audit.enabled' => true]);
        $w = $this->submitOk($this->owner, $this->wallet->currency, '40.00000000');

        $this->assertFalse((bool) config('fintech.wallet.holds_enabled'));
        $this->assertFalse((bool) config('fintech.wallet.withdrawal_holds.enabled'));
        $this->assertNull($w->fresh()->funds_reserved_at, 'enforce alone never reserves');
        $this->assertSame(0, DB::table('balance_holds')->where('reference_key', (string) $w->id)->count());
    }
}
