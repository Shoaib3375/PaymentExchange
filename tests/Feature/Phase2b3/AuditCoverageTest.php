<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Exceptions\Fintech\AuditUnavailableException;
use App\Models\ApprovalRequest;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\RepairWithdrawalHold;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Phase 2B-3 Part A (O6): with fintech.audit.enabled=true every REQUIRED financial action writes exactly one
 * audit row in the same transaction as its financial effect, a repeated/idempotent call writes none, and an
 * audit write failure (real DB failure injected with a trigger) aborts the operation with no financial effect
 * and the stable code AUDIT_UNAVAILABLE (HTTP 503). Audit off: unchanged.
 *
 * Numbers: wallet 100.00; withdrawals 60.00 (hold-backed) or 40.00 (legacy).
 */
#[Group('phase2b3-audit')]
class AuditCoverageTest extends TestCase
{
    use Phase2b3Fixtures;

    private User $owner;

    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultAdmin();
        $this->auditOn();
        $currency = $this->makeSellCurrency();
        [$this->owner, $this->wallet] = $this->userWithWallet($currency, '100.00000000');
    }

    private function pii(): array
    {
        return [$this->owner->email, $this->owner->name];
    }

    private function adjust(string $amount, array $headers = []): TestResponse
    {
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/adjust", ['amount' => $amount, 'note' => 'owner '.$this->owner->email], $headers);
    }

    private function legacyPending(string $amount = '40.00000000'): WithdrawRequest
    {
        return $this->legacyWithdrawal($this->owner, $this->wallet->currency, $amount);
    }

    /** Approved legacy withdrawal of 40.00 (wallet 60.00 afterwards). */
    private function approvedLegacy(): WithdrawRequest
    {
        $w = $this->legacyPending();
        $this->approve($w)->assertOk();

        return $w->fresh();
    }

    private function assertUnavailable(TestResponse $res): void
    {
        $res->assertStatus(503)->assertJsonPath('code', 'AUDIT_UNAVAILABLE');
    }

    // ── Coverage: exactly one row per required action ───────────────────────

    public function test_admin_adjust_writes_one_adjusted_and_one_credited_row_with_correlation_id_and_no_pii(): void
    {
        $this->adjust('5.00000000', ['X-Correlation-ID' => 'corr-p2b3-adjust'])->assertOk();

        $adjusted = $this->assertOneAuditRow('wallet.adjusted', (string) $this->wallet->id, $this->defaultAdmin()->id, $this->pii());
        $credited = $this->assertOneAuditRow('wallet.credited', (string) $this->wallet->id, $this->defaultAdmin()->id, $this->pii());
        $this->assertSame('corr-p2b3-adjust', $adjusted->correlation_id);
        $this->assertSame('corr-p2b3-adjust', $credited->correlation_id);
        // Review R1: both rows go to the wallet's own stream (no month-wide wallet stream).
        $this->assertSame('wallet:'.$this->wallet->id.':'.now()->format('Y-m'), $adjusted->stream_id);
        $this->assertSame($adjusted->stream_id, $credited->stream_id);
        $after = json_decode($credited->after_state, true);
        $this->assertSame('105.00000000', $after['balance']);
        $this->assertSame('5.00000000', $after['amount']);
        $this->assertArrayNotHasKey('note', $after, 'the free-text note is never copied');
    }

    public function test_freeze_and_unfreeze_write_one_row_each(): void
    {
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/freeze")->assertOk()->assertJsonPath('data.status', 'frozen');
        $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/unfreeze")->assertOk()->assertJsonPath('data.status', 'active');

        $frozen = $this->assertOneAuditRow('wallet.frozen', (string) $this->wallet->id, $this->defaultAdmin()->id);
        $this->assertSame(['status' => 'active'], json_decode($frozen->before_state, true));
        $unfrozen = $this->assertOneAuditRow('wallet.unfrozen', (string) $this->wallet->id, $this->defaultAdmin()->id);
        $this->assertSame('wallet:'.$this->wallet->id.':'.now()->format('Y-m'), $frozen->stream_id);
        $this->assertSame($frozen->stream_id, $unfrozen->stream_id);
        $this->assertSame(0, Artisan::call('fintech:audit-verify', ['--stream' => $frozen->stream_id]), Artisan::output());
    }

    public function test_withdrawal_submit_approve_processing_complete_write_one_row_each(): void
    {
        $res = $this->submitWithdrawal($this->owner, $this->wallet->currency, '40.00000000')->assertStatus(201);
        $w = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->assertOneAuditRow('withdrawal.submitted', (string) $w->id, $this->owner->id, $this->pii());

        $this->approve($w)->assertOk();
        $this->assertOneAuditRow('withdrawal.approved', (string) $w->id, $this->defaultAdmin()->id, $this->pii());
        $debit = $this->assertOneAuditRow('wallet.debited', (string) $this->wallet->id, $this->defaultAdmin()->id, $this->pii());
        $this->assertSame('-40.00000000', json_decode($debit->after_state, true)['amount']);

        $this->adminCall('mark-processing', $w, null, ['transaction_hash' => 'tx-p2b3'])->assertOk();
        $this->assertOneAuditRow('withdrawal.processing', (string) $w->id);
        $this->adminCall('complete', $w, null, ['transaction_hash' => 'tx-p2b3'])->assertOk();
        $this->assertOneAuditRow('withdrawal.completed', (string) $w->id);
    }

    public function test_reject_with_refund_writes_one_rejected_and_one_credited_row(): void
    {
        $w = $this->approvedLegacy();
        $this->reject($w)->assertOk();

        $this->assertOneAuditRow('withdrawal.rejected', (string) $w->id, $this->defaultAdmin()->id, $this->pii());
        $credit = $this->assertOneAuditRow('wallet.credited', (string) $this->wallet->id);
        $this->assertSame('withdraw_request_refund', json_decode($credit->after_state, true)['reference_type']);
    }

    public function test_hold_reserve_settle_and_release_write_one_row_each(): void
    {
        $this->holdsOn();
        $settled = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');
        $released = $this->submitOk($this->owner, $this->wallet->currency, '20.00000000');
        $this->assertCount(2, $this->auditRows('hold.reserved'));

        $this->approve($settled)->assertOk();
        $this->assertOneAuditRow('hold.settled', (string) $this->holdOf($settled)->id);
        $this->reject($released)->assertOk();
        $this->assertOneAuditRow('hold.released', (string) $this->holdOf($released)->id);
    }

    public function test_hold_expiry_writes_one_row(): void
    {
        $this->holdsOn();
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 1]);
        $w = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');
        $this->travel(5)->minutes();

        $this->assertSame(0, Artisan::call('fintech:expire-holds'));
        $this->assertOneAuditRow('hold.expired', (string) $this->holdOf($w)->id);
    }

    public function test_manual_release_and_repair_write_their_rows(): void
    {
        $this->holdsOn();
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $this->grant($maker, 'release-wallet-hold', 'repair-wallet-hold');
        $this->grant($checker, 'release-wallet-hold', 'repair-wallet-hold');

        $stranded = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');
        DB::table('withdraw_requests')->where('id', $stranded->id)->update(['status' => 'rejected']);
        $hold = $this->holdOf($stranded);
        $this->actingAs($maker, 'sanctum');
        $id = $this->postJson('/api/v1/admin/wallet-holds/release-requests', [
            'hold_id' => $hold->id, 'withdrawal_id' => $stranded->id, 'withdrawal_reference' => $stranded->reference, 'reason' => 'Stranded after reject, checked',
        ])->assertStatus(201)->json('data.id');
        $this->assertOneAuditRow('approval_request.submitted', $id, $maker->id);
        $this->actingAs($checker, 'sanctum');
        $this->postJson("/api/v1/admin/wallet-holds/release-requests/{$id}/approve", ['reason' => 'Verified with finance'])->assertOk();
        $this->assertOneAuditRow('wallet_hold.manual_release', (string) $hold->id, $checker->id);

        config(['fintech.wallet.withdrawal_holds.repair_enabled' => true]);
        $approved = $this->submitOk($this->owner, $this->wallet->currency, '20.00000000');
        DB::table('withdraw_requests')->where('id', $approved->id)->update(['status' => 'approved']);
        $repair = app(RepairWithdrawalHold::class);
        $req = $repair->submit($maker->id, $approved->id, $approved->reference, 'Approved but hold still active');
        $repair->approveAndExecute((string) $req->id, $checker->id, 'No debit exists, settle it');
        $this->assertOneAuditRow('hold.repair.settled_with_debit', (string) $this->holdOf($approved)->id, $checker->id);
    }

    public function test_approval_request_lifecycle_writes_one_row_per_decision(): void
    {
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $svc = app(ApprovalRequestService::class);
        $payload = ['wallet_id' => (string) $this->wallet->id];

        $a = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, $payload, now()->addDay());
        $svc->approve((string) $a->id, $checker->id, 'ok');
        $b = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, $payload, now()->addDay());
        $svc->reject((string) $b->id, $checker->id, 'no');
        $c = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, $payload, now()->addDay());
        $svc->escalate((string) $c->id, (string) $checker->id, 'please review', $checker->id);
        $d = $svc->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, $payload, now()->addDay());
        $svc->emergencyOverride((string) $d->id, $checker->id, 'incident');

        $this->assertCount(4, $this->auditRows('approval_request.submitted'));
        $this->assertOneAuditRow('approval_request.approved', (string) $a->id, $checker->id);
        $this->assertOneAuditRow('approval_request.rejected', (string) $b->id, $checker->id);
        $this->assertOneAuditRow('approval_request.escalated', (string) $c->id);
        $this->assertOneAuditRow('approval_request.emergency_override', (string) $d->id, $checker->id);
    }

    public function test_permission_changes_write_one_row_each(): void
    {
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $res = $this->postJson('/api/v1/admin/admins', [
            'name' => 'P2B3 Admin', 'email' => 'p2b3-'.Str::lower(Str::random(6)).'@example.test',
            'username' => 'p2b3'.Str::lower(Str::random(6)), 'password' => 'Str0ng!Passw0rd#2026', 'role' => 'admin',
        ])->assertStatus(201);
        $newId = (int) $res->json('data.id');
        $this->assertOneAuditRow('permission.role_assigned', (string) $newId, $this->defaultAdmin()->id);

        Permission::firstOrCreate(['name' => 'view-wallet', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $target = User::findOrFail($newId);
        DB::transaction(fn () => $target->givePermissionTo('view-wallet'));
        $this->assertOneAuditRow('permission.granted', (string) $newId);

        $this->postJson("/api/v1/admin/users/{$newId}/revoke-permission", ['permission' => 'view-wallet', 'reason' => 'least privilege'])->assertOk();
        $this->assertOneAuditRow('permission.revoked', (string) $newId, $this->defaultAdmin()->id);
        $this->postJson("/api/v1/admin/users/{$newId}/revoke-role", ['role' => 'admin', 'reason' => 'offboarding'])->assertOk();
        $this->assertOneAuditRow('permission.role_revoked', (string) $newId, $this->defaultAdmin()->id);
    }

    public function test_reconciliation_case_status_change_writes_one_row_and_a_repeat_writes_none(): void
    {
        config(['fintech.reconciliation.enabled' => true]);
        $case = $this->openCase();
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        $this->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => 'investigating'])->assertOk();
        $row = $this->assertOneAuditRow('reconciliation_case.status_changed', (string) $case->id, $this->defaultAdmin()->id);
        $this->assertSame(['status' => 'open'], json_decode($row->before_state, true));

        $this->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => 'investigating'])
            ->assertOk()->assertJsonPath('unchanged', true);
        $this->assertCount(1, $this->auditRows('reconciliation_case.status_changed'));
    }

    // ── Idempotent repeats write no duplicate row ────────────────────────────

    public function test_repeat_approve_and_repeat_bulk_reject_write_no_new_audit_row(): void
    {
        $w = $this->approvedLegacy();
        $count = DB::table('financial_audit_entries')->count();
        $this->approve($w)->assertOk()->assertJsonPath('already_approved', true);
        $this->assertSame($count, DB::table('financial_audit_entries')->count(), 'repeat approve: no audit row');

        $this->reject($w)->assertOk();
        $count = DB::table('financial_audit_entries')->count();
        $this->bulk([$w->id], 'reject')->assertOk()->assertJsonPath('results.0.code', 'ALREADY_REJECTED');
        $this->assertSame($count, DB::table('financial_audit_entries')->count(), 'repeat reject: no audit row');
    }

    // ── Fail-closed: injected audit failure -> no financial effect, AUDIT_UNAVAILABLE ──

    public function test_adjust_fails_closed(): void
    {
        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->assertUnavailable($this->adjust('5.00000000'));
        $this->assertSame($before, $this->moneyState());
    }

    public function test_freeze_fails_closed(): void
    {
        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $this->assertUnavailable($this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/freeze"));
        $this->assertSame($before, $this->moneyState());
    }

    public function test_submit_fails_closed_with_and_without_holds(): void
    {
        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->assertUnavailable($this->submitWithdrawal($this->owner, $this->wallet->currency, '40.00000000'));
        $this->assertSame($before, $this->moneyState(), 'legacy submit');

        $this->holdsOn();
        $this->assertUnavailable($this->submitWithdrawal($this->owner, $this->wallet->currency, '40.00000000'));
        $this->assertSame($before, $this->moneyState(), 'hold-backed submit: no withdrawal, hold or outbox row');
    }

    public function test_approve_fails_closed_for_legacy_and_hold_backed_withdrawals(): void
    {
        $legacy = $this->legacyPending();
        $this->holdsOn();
        $held = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');

        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->assertUnavailable($this->approve($legacy));
        $this->assertUnavailable($this->approve($held));
        $this->assertSame($before, $this->moneyState(), 'no debit, no settle, no status change, no outbox');
        $this->assertSame(WalletHold::STATE_RESERVED, $this->holdOf($held)->state);
    }

    public function test_reject_fails_closed_for_refund_and_release(): void
    {
        $approved = $this->approvedLegacy();
        $this->holdsOn();
        $held = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');

        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->assertUnavailable($this->reject($approved));
        $this->assertUnavailable($this->reject($held));
        $this->assertSame($before, $this->moneyState(), 'no refund, no release');
    }

    public function test_mark_processing_and_complete_fail_closed(): void
    {
        $w = $this->approvedLegacy();
        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->assertUnavailable($this->adminCall('mark-processing', $w, null, ['transaction_hash' => 'tx-1']));
        $this->assertUnavailable($this->adminCall('complete', $w, null, ['transaction_hash' => 'tx-1']));
        $this->assertSame($before, $this->moneyState());
    }

    public function test_bulk_approve_stops_at_the_first_audit_failure_and_returns_503_when_nothing_succeeded(): void
    {
        $a = $this->legacyPending('10.00000000');
        $b = $this->legacyPending('10.00000000');
        $this->failAuditWrites();
        $before = $this->moneyState();

        $res = $this->bulk([$a->id, $b->id], 'approve');
        $res->assertStatus(503)->assertJsonPath('code', 'AUDIT_UNAVAILABLE');
        $this->assertSame('AUDIT_UNAVAILABLE', $res->json('results.0.code'));
        $this->assertSame('failed', $res->json('results.0.status'));
        $this->assertSame('skipped', $res->json('results.1.status'), 'nothing is attempted after the failure');
        $this->assertSame($before, $this->moneyState());
    }

    public function test_bulk_approve_with_a_later_audit_failure_keeps_earlier_items_and_reports_partial_failure(): void
    {
        $a = $this->legacyPending('10.00000000');
        $b = $this->legacyPending('10.00000000');
        $c = $this->legacyPending('10.00000000');
        // Only rows for withdrawal $b fail (its withdrawal.approved row); $a commits, $c is not attempted.
        $this->failAuditWrites(WithdrawRequest::class.':'.$b->id);

        $res = $this->bulk([$a->id, $b->id, $c->id], 'approve')->assertOk();
        $res->assertJsonPath('partial_failure', true)->assertJsonPath('code', 'AUDIT_UNAVAILABLE');
        $this->assertSame(['approved', 'failed', 'skipped'], array_column($res->json('results'), 'status'));
        $this->assertSame('approved', $a->fresh()->status);
        $this->assertSame('pending', $b->fresh()->status);
        $this->assertSame('pending', $c->fresh()->status);
        $this->assertSame(1, $this->debits($this->wallet), 'only the committed item debited');
        $this->assertSame('90.00000000', (string) $this->wallet->fresh()->balance);
    }

    public function test_manual_release_and_repair_execution_fail_closed(): void
    {
        $this->holdsOn();
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $this->grant($maker, 'release-wallet-hold', 'repair-wallet-hold');
        $this->grant($checker, 'release-wallet-hold', 'repair-wallet-hold');
        config(['fintech.wallet.withdrawal_holds.repair_enabled' => true]);

        $stranded = $this->submitOk($this->owner, $this->wallet->currency, '30.00000000');
        DB::table('withdraw_requests')->where('id', $stranded->id)->update(['status' => 'rejected']);
        $this->actingAs($maker, 'sanctum');
        $releaseId = $this->postJson('/api/v1/admin/wallet-holds/release-requests', [
            'hold_id' => $this->holdOf($stranded)->id, 'withdrawal_id' => $stranded->id, 'withdrawal_reference' => $stranded->reference, 'reason' => 'Stranded after reject, checked',
        ])->assertStatus(201)->json('data.id');

        $approved = $this->submitOk($this->owner, $this->wallet->currency, '20.00000000');
        DB::table('withdraw_requests')->where('id', $approved->id)->update(['status' => 'approved']);
        $repairId = (string) app(RepairWithdrawalHold::class)->submit($maker->id, $approved->id, $approved->reference, 'Approved but hold still active')->id;

        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->actingAs($checker, 'sanctum');
        $this->assertUnavailable($this->postJson("/api/v1/admin/wallet-holds/release-requests/{$releaseId}/approve", ['reason' => 'Verified with finance']));
        $this->assertUnavailable($this->postJson("/api/v1/admin/wallet-holds/repair-requests/{$repairId}/approve", ['reason' => 'No debit exists, settle it']));
        $this->assertSame($before, $this->moneyState(), 'approval stays PENDING, hold stays RESERVED, no debit');
    }

    public function test_generic_approval_decision_fails_closed_including_its_callback_effect(): void
    {
        [$maker, $checker] = [$this->makeAdmin(), $this->makeAdmin()];
        $a = app(ApprovalRequestService::class)->submit('MANUAL_WALLET_ADJUSTMENT', $maker->id, ['wallet_id' => (string) $this->wallet->id], now()->addDay());

        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->actingAs($checker, 'sanctum');
        $this->assertUnavailable($this->postJson("/api/v1/admin/approval-requests/{$a->id}/approve", ['reason' => 'ok']));
        $this->assertUnavailable($this->postJson("/api/v1/admin/approval-requests/{$a->id}/emergency-override", ['reason' => 'incident']));
        $this->assertSame($before, $this->moneyState());
        $this->assertSame('PENDING', ApprovalRequest::find($a->id)->status, 'status change rolled back (was committed before the audit write until 2B-3)');
    }

    public function test_permission_changes_and_case_status_fail_closed(): void
    {
        config(['fintech.reconciliation.enabled' => true]);
        $case = $this->openCase();
        $target = $this->makeAdmin();

        $this->failAuditWrites();
        $before = $this->moneyState();
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $this->assertUnavailable($this->postJson('/api/v1/admin/admins', [
            'name' => 'P2B3 Admin', 'email' => 'p2b3-fail@example.test', 'username' => 'p2b3fail',
            'password' => 'Str0ng!Passw0rd#2026', 'role' => 'admin',
        ]));
        $this->assertUnavailable($this->postJson("/api/v1/admin/users/{$target->id}/revoke-permission", ['permission' => 'view-wallet', 'reason' => 'x']));
        $this->assertUnavailable($this->postJson("/api/v1/admin/users/{$target->id}/revoke-role", ['role' => 'admin', 'reason' => 'x']));
        $this->assertUnavailable($this->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => 'investigating']));
        $this->assertSame($before, $this->moneyState(), 'no user, role, permission or case change remains');
    }

    public function test_expire_holds_stops_and_exits_failed_on_an_audit_failure(): void
    {
        $this->holdsOn();
        config(['fintech.wallet.withdrawal_holds.ttl_minutes' => 1]);
        $this->submitOk($this->owner, $this->wallet->currency, '10.00000000');
        $this->submitOk($this->owner, $this->wallet->currency, '10.00000000');
        $this->travel(5)->minutes();

        $this->failAuditWrites();
        $before = $this->moneyState();
        $exit = Artisan::call('fintech:expire-holds');
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('AUDIT_UNAVAILABLE', $out);
        $this->assertStringContainsString('OUTCOME: FAILED', $out);
        $this->assertSame($before, $this->moneyState(), 'no hold expired');
    }

    public function test_writer_refuses_a_non_pgsql_connection_while_audit_is_on(): void
    {
        config(['database.connections.p2b3_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('p2b3_sqlite');
        try {
            app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(action: 'wallet.debited', entityType: 'wallet', entityId: '1'));
            $this->fail('expected AuditUnavailableException');
        } catch (AuditUnavailableException $e) {
            $this->assertSame('AUDIT_UNAVAILABLE', $e::CODE);
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    // ── Audit off: unchanged ─────────────────────────────────────────────────

    public function test_audit_off_writes_nothing_and_an_audit_table_failure_cannot_affect_money(): void
    {
        config(['fintech.audit.enabled' => false]);
        $baseline = DB::table('financial_audit_entries')->count(); // currency fixture rows written in setUp
        $this->failAuditWrites();

        $this->adjust('5.00000000')->assertOk();
        $w = $this->legacyPending();
        $this->approve($w)->assertOk();
        $this->reject($w)->assertOk();
        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/wallets/{$this->wallet->id}/freeze")->assertOk();

        $this->assertSame($baseline, DB::table('financial_audit_entries')->count());
        $this->assertSame('105.00000000', (string) $this->wallet->fresh()->balance);
        $this->assertSame(0, app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(action: 'x', entityType: 'wallet', entityId: '1')));
    }

    private function openCase(): ReconciliationCase
    {
        return ReconciliationCase::create([
            'order_id' => null, 'case_type' => ReconciliationCase::TYPE_HOLD_REPAIR_AMBIGUOUS, 'severity' => 'high',
            'status' => ReconciliationCase::STATUS_OPEN, 'description' => 'phase2b3 audit test case',
            'internal_ref' => 'withdraw_request:p2b3-'.Str::random(8), 'opened_at' => now(), 'sla_due_at' => now()->addDay(),
        ]);
    }
}
