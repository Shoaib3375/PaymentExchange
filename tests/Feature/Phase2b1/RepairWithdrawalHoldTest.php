<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Exceptions\Fintech\GuestExchangeHoldException;
use App\Exceptions\Fintech\HoldRepairException;
use App\Models\ApprovalRequest;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Services\ApprovalRequestService;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\HoldStore;
use App\Services\Fintech\RepairWithdrawalHold;
use Database\Seeders\RolesAndPermissionsSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;
use Tests\Support\HoldFixtureBypass;
use Tests\TestCase;

/**
 * Phase 2B-1 (O4): RepairWithdrawalHold. Numeric examples: wallet 500.00, withdrawal and hold 100.00.
 *   A: no debit            -> wallet 400.00, hold SETTLED, ONE debit.
 *   B: debit already there -> wallet stays 400.00 (unchanged by the repair), hold SETTLED, no new debit.
 *   C: anything else       -> one reconciliation case, wallet/hold/transactions byte-identical.
 * Flags are set explicitly here; nothing is enabled by default.
 */
#[Group('phase2b1')]
class RepairWithdrawalHoldTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private User $maker;

    private User $checker;

    private static bool $failOn = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::$failOn = false;
        $this->holdsOn();
        config(['fintech.audit.enabled' => true]);
        Permission::firstOrCreate(['name' => 'repair-wallet-hold', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->maker = $this->makeAdmin();
        $this->checker = $this->makeAdmin();
        $this->maker->givePermissionTo('repair-wallet-hold');
        $this->checker->givePermissionTo('repair-wallet-hold');
        $this->defaultAdmin();
    }

    private function repairOn(): void
    {
        config(['fintech.wallet.withdrawal_holds.repair_enabled' => true]);
    }

    private function service(): RepairWithdrawalHold
    {
        return app(RepairWithdrawalHold::class);
    }

    /**
     * An approved withdrawal (100.00 of a 500.00 wallet) that still has its RESERVED hold and no debit.
     *
     * @return array{0:WithdrawRequest,1:Wallet}
     */
    private function approvedWithActiveHold(string $balance = '500.00000000', string $amount = '100.00000000'): array
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, $balance);
        $w = $this->submitOk($user, $currency, $amount);
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);

        return [$w->fresh(), $wallet];
    }

    /** Adds the debit evidence the old approve path would have left (wallet 500.00 -> 400.00). */
    private function addDebit(Wallet $wallet, WithdrawRequest $w, string $amount = '-100.00000000'): int
    {
        $after = bcadd((string) DB::table('wallets')->where('id', $wallet->id)->value('balance'), $amount, 8);
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => $after]);

        return (int) DB::table('wallet_transactions')->insertGetId([
            'wallet_id' => $wallet->id, 'type' => 'withdrawal', 'amount' => $amount, 'balance_after' => $after,
            'reference_type' => 'withdraw_request', 'reference_id' => $w->id, 'note' => 'fixture debit', 'created_at' => now(),
        ]);
    }

    private function walletBalanceOf(Wallet $wallet): string
    {
        return (string) DB::table('wallets')->where('id', $wallet->id)->value('balance');
    }

    /** Files and approves (no execution) a HOLD_REPAIR request; returns [approvalId, token]. */
    private function approvedRequest(WithdrawRequest $w): array
    {
        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
        app(ApprovalRequestService::class)->approve((string) $req->id, $this->checker->id, 'Evidence reviewed and confirmed');

        return [(string) $req->id, (string) ((array) $req->payload)['confirm_token']];
    }

    /** @return array<string,mixed> state that a C outcome and a no-op must leave untouched */
    private function money(Wallet $wallet, WithdrawRequest $w): array
    {
        $hold = json_decode((string) HoldStore::wallet()->where('reference_key', (string) $w->id)->orderBy('id')->get(['id', 'state', 'settled_amount', 'amount'])->toJson(), true);

        return [
            'balance' => $this->walletBalanceOf($wallet),
            'tx' => DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->count(),
            'holds' => $hold,
            'withdrawal_status' => DB::table('withdraw_requests')->where('id', $w->id)->value('status'),
        ];
    }

    // ── Branch A ─────────────────────────────────────────────────────────────

    public function test_branch_a_debits_and_settles_exactly_once(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $hold = $this->holdOf($w);
        $this->assertBalances($wallet, '500', '100', '400', 'before');

        $plan = $this->service()->plan($w->id);
        $this->assertSame('A', $plan['decision']);
        $this->assertSame([], $plan['evidence']['debit_ids']);

        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
        $done = $this->service()->approveAndExecute((string) $req->id, $this->checker->id, 'Verified no debit exists');

        $this->assertSame('SETTLED_WITH_DEBIT', $done['result']['outcome']);
        $this->assertSame('APPROVED', $done['approval']->status);
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));
        $this->assertSame(1, $this->debits($wallet));
        $tx = DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->where('type', 'withdrawal')->first();
        $this->assertSame('-100.00000000', (string) $tx->amount);
        $this->assertSame((int) $w->id, (int) $tx->reference_id);
        $this->assertSame('SETTLED', $hold->fresh()->state);
        $this->assertSame('100.000000000000000000', (string) $hold->fresh()->settled_amount);
        $this->assertBalances($wallet, '400', '0', '400', 'after');
        $this->assertSame(1, $this->holdEvents('hold.settled', $hold));
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'hold.repair.settled_with_debit')->count());
        $this->assertSame(0, ReconciliationCase::where('case_type', 'hold_repair_ambiguous')->count());
    }

    public function test_branch_a_rerun_is_a_no_op_with_no_second_debit_event_or_audit(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        [$approvalId, $token] = $this->approvedRequest($w);
        $first = $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);
        $this->assertSame('SETTLED_WITH_DEBIT', $first['outcome']);

        $counts = $this->rowCounts();
        $money = $this->money($wallet, $w);
        $second = $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);

        $this->assertSame('NOTHING_TO_DO', $second['outcome']);
        $this->assertSame($counts, $this->rowCounts(), 'a re-run writes no transaction, outbox, audit or hold row');
        $this->assertSame($money, $this->money($wallet, $w));
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));
        $this->assertSame(1, $this->debits($wallet));
    }

    public function test_branch_a_wallet_balance_below_the_amount_is_ambiguous_not_a_debit(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold('500.00000000', '100.00000000');
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '50.00000000']);

        $plan = $this->service()->plan($w->id);
        $this->assertSame('C', $plan['decision']);
        $this->assertContains('insufficient_wallet_balance', $plan['evidence']['reasons']);
    }

    // ── Branch B ─────────────────────────────────────────────────────────────

    public function test_branch_b_reconciles_the_hold_without_a_second_debit_and_the_wallet_balance_is_unchanged(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $debitId = $this->addDebit($wallet, $w); // wallet 400.00, hold 100.00 still RESERVED
        $hold = $this->holdOf($w);
        $this->assertBalances($wallet, '400', '100', '300', 'double reduction visible before the repair');

        $this->assertSame('B', $this->service()->plan($w->id)['decision']);
        $balanceBefore = $this->walletBalanceOf($wallet);
        $txBefore = DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->count();

        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Debit exists, hold stranded active');
        $done = $this->service()->approveAndExecute((string) $req->id, $this->checker->id, 'Debit verified in wallet_transactions');

        $this->assertSame('RECONCILED', $done['result']['outcome']);
        $this->assertSame($balanceBefore, $this->walletBalanceOf($wallet), 'branch B must not move the wallet balance (byte-identical)');
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));
        $this->assertSame($txBefore, DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->count(), 'no new wallet transaction');
        $this->assertSame(1, $this->debits($wallet), 'still exactly the one original debit');
        $fresh = $hold->fresh();
        $this->assertSame('SETTLED', $fresh->state);
        $this->assertSame('wallet_transaction:'.$debitId, $fresh->metadata['reconciled_debit_ref']);
        $this->assertBalances($wallet, '400', '0', '400', 'after reconcile');
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'hold.repair.reconciled')->count());
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'hold.settled_reconciled')->count());
    }

    public function test_branch_b_rerun_is_idempotent(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $this->addDebit($wallet, $w);
        [$approvalId, $token] = $this->approvedRequest($w);

        $this->assertSame('RECONCILED', $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id)['outcome']);
        $counts = $this->rowCounts();
        $this->assertSame('NOTHING_TO_DO', $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id)['outcome']);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));
    }

    public function test_branch_b_aborts_and_rolls_back_if_the_balance_would_move(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $this->addDebit($wallet, $w);
        [$approvalId, $token] = $this->approvedRequest($w);
        $hold = $this->holdOf($w);

        // A trigger-less way to make the wallet move during the repair: touch it when the hold settles.
        DB::listen(function ($q) use ($wallet) {
            if (str_starts_with(ltrim($q->sql), 'update "balance_holds"') && str_contains($q->sql, '"settled_at"')) {
                DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '399.00000000']);
            }
        });

        try {
            $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);
            $this->fail('expected the balance-moved guard to throw');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('changed the wallet', $e->getMessage());
        }
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet), 'rolled back, including the listener write');
        $this->assertSame('RESERVED', $hold->fresh()->state);
    }

    // ── Branch C ─────────────────────────────────────────────────────────────

    /** @return array<string,array{0:string}> */
    public static function ambiguousScenarios(): array
    {
        return [
            'hold amount != withdrawal amount (hold 100.00 vs withdrawal 90.00)' => ['amount_mismatch'],
            'two debits of 100.00' => ['duplicate_debits'],
            'rejected withdrawal but a debit exists' => ['rejected_with_debit'],
            'one debit of 90.00 vs hold 100.00' => ['debit_amount_mismatch'],
            'partially settled hold' => ['partial'],
            'wallet balance 50.00 below 100.00 and no debit' => ['insufficient'],
        ];
    }

    #[DataProvider('ambiguousScenarios')]
    public function test_branch_c_opens_one_case_and_changes_nothing_financial(string $scenario): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $expectedSeverity = 'high';
        switch ($scenario) {
            case 'amount_mismatch':
                DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '90.00000000']);
                break;
            case 'duplicate_debits':
                $this->addDebit($wallet, $w);
                $this->addDebit($wallet, $w);
                $expectedSeverity = 'critical';
                break;
            case 'rejected_with_debit':
                $this->addDebit($wallet, $w);
                DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);
                $expectedSeverity = 'critical';
                break;
            case 'debit_amount_mismatch':
                $this->addDebit($wallet, $w, '-90.00000000');
                break;
            case 'partial':
                HoldFixtureBypass::run(fn () => HoldStore::wallet()->where('reference_key', (string) $w->id)
                    ->update(['state' => 'PARTIALLY_SETTLED', 'settled_amount' => '40.000000000000000000']));
                break;
            case 'insufficient':
                DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '50.00000000']);
                break;
        }
        $w = $w->fresh();
        [$approvalId, $token] = $this->approvedRequest($w);
        $this->assertSame('C', $this->service()->plan($w->id)['decision']);

        $money = $this->money($wallet, $w);
        $txCount = DB::table('wallet_transactions')->count();
        $outboxHold = DB::table('outbox_events')->where('event_type', 'like', 'hold.%')->count();

        $r = $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);

        $this->assertSame('CASE_CREATED', $r['outcome']);
        $this->assertSame($money, $this->money($wallet, $w), 'branch C makes no financial change');
        $this->assertSame($txCount, DB::table('wallet_transactions')->count());
        $this->assertSame($outboxHold, DB::table('outbox_events')->where('event_type', 'like', 'hold.%')->count(), 'no hold event');
        $cases = ReconciliationCase::where('case_type', 'hold_repair_ambiguous')->where('internal_ref', 'withdraw_request:'.$w->id)->get();
        $this->assertCount(1, $cases);
        $this->assertSame($expectedSeverity, $cases[0]->severity);
        $this->assertSame('open', $cases[0]->status);
        $this->assertNull($cases[0]->order_id);
        $evidence = $cases[0]->evidence;
        $this->assertSame((int) $w->id, $evidence['withdrawal_id']);
        $this->assertNotEmpty($evidence['reasons']);
        $this->assertArrayHasKey('evidence_hash', $evidence);
        $this->assertStringNotContainsString((string) $w->reference, json_encode($evidence), 'ids and hashes only, no references or PII');
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'hold.repair.case_created')->count());

        // Idempotent re-run: the existing case is reported, nothing new is written.
        $counts = $this->rowCounts();
        $again = $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);
        $this->assertSame('CASE_EXISTS', $again['outcome']);
        $this->assertSame($cases[0]->id, $again['case_id']);
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame(1, ReconciliationCase::where('case_type', 'hold_repair_ambiguous')->count());
        $this->assertSame(1, DB::table('financial_audit_entries')->where('action', 'hold.repair.case_created')->count());
    }

    public function test_the_database_allows_only_one_open_case_per_withdrawal(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '90.00000000']);
        [$approvalId, $token] = $this->approvedRequest($w->fresh());
        $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);

        $this->expectException(QueryException::class);
        DB::transaction(fn () => ReconciliationCase::create([
            'case_type' => 'hold_repair_ambiguous', 'severity' => 'high', 'status' => 'open', 'description' => 'dup',
            'internal_ref' => 'withdraw_request:'.$w->id, 'source_a' => 'wallet_hold',
        ]));
    }

    // ── Nothing to do / out of scope ─────────────────────────────────────────

    public function test_nothing_to_repair_for_pending_missing_rejected_without_debit_and_non_withdrawal_holds(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '500.00000000');

        // pending with an active hold is the NORMAL state
        $pending = $this->submitOk($user, $currency, '100.00000000');
        $this->assertSame('NONE', $this->service()->plan($pending->id)['decision']);
        $this->assertSame('withdrawal_pending', $this->service()->plan($pending->id)['reason']);

        // unknown withdrawal
        $this->assertSame('withdrawal_not_found', $this->service()->plan(987654321)['reason']);

        // rejected, stranded hold, no debit: belongs to MANUAL_HOLD_RELEASE
        DB::table('withdraw_requests')->where('id', $pending->id)->update(['status' => 'rejected']);
        $this->assertSame('withdrawal_not_approved', $this->service()->plan($pending->id)['reason']);

        // approved with NO hold at all (legacy path): nothing to repair
        $legacy = $this->legacyWithdrawal($user, $currency, '10.00000000', 'approved');
        $this->assertSame('no_active_hold', $this->service()->plan($legacy->id)['reason']);
    }

    public function test_only_withdrawal_holds_are_considered_never_other_reference_types_or_purposes(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '500.00000000');
        $legacy = $this->legacyWithdrawal($user, $currency, '10.00000000', 'approved');

        // Same numeric id, but an EXCHANGE hold on another reference type (e.g. a registered-user order) and a MANUAL hold.
        $holds = app(HoldService::class);
        $holds->reserve((int) $wallet->id, (int) $user->id, (int) $currency->id, '20.00000000', 'EXCHANGE', 'order', (string) $legacy->id, now()->addDay(), (int) $user->id);
        $holds->reserve((int) $wallet->id, (int) $user->id, (int) $currency->id, '5.00000000', 'MANUAL', 'withdraw_request', (string) $legacy->id, now()->addDay(), (int) $user->id);
        $before = $this->money($wallet, $legacy);

        $plan = $this->service()->plan($legacy->id);
        $this->assertSame('NONE', $plan['decision']);
        $this->assertSame('no_active_hold', $plan['reason']);
        $this->assertSame($before, $this->money($wallet, $legacy));
    }

    public function test_guest_exchange_holds_cannot_exist_so_nothing_for_repair_to_touch(): void
    {
        $this->expectException(GuestExchangeHoldException::class);
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '500.00000000');
        app(HoldService::class)->reserve((int) $wallet->id, (int) $user->id, (int) $currency->id, '1.00000000', 'EXCHANGE', 'guest_exchange', '1', now()->addDay(), 0);
    }

    // ── Authorization, maker-checker, switch ─────────────────────────────────

    public function test_switch_defaults_to_off_and_blocks_submit_execute_and_the_command(): void
    {
        $this->assertFalse((bool) config('fintech.wallet.withdrawal_holds.repair_enabled'), 'default must be OFF');
        [$w] = $this->approvedWithActiveHold();

        try {
            $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
            $this->fail('submit must be refused while the switch is off');
        } catch (HoldRepairException $e) {
            $this->assertSame('repair_disabled', $e->errorCode);
        }
        try {
            $this->service()->executeApproved('00000000-0000-0000-0000-000000000000', $w->id, 'x', $this->checker->id);
            $this->fail('execute must be refused while the switch is off');
        } catch (HoldRepairException $e) {
            $this->assertSame('repair_disabled', $e->errorCode);
        }

        $exit = Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => (string) $w->id, '--execute' => true, '--confirm' => 'x', '--approval' => 'x', '--actor' => (string) $this->checker->id]);
        $this->assertSame(6, $exit, 'SKIPPED must not look like success');
        $this->assertStringContainsString('SKIPPED', Artisan::output());
        $this->assertSame(0, $this->debits(Wallet::where('user_id', $w->user_id)->first()));
    }

    public function test_maker_cannot_check_own_request_at_service_and_database_level(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
        $money = $this->money($wallet, $w);

        try {
            $this->service()->approveAndExecute((string) $req->id, $this->maker->id, 'self approval');
            $this->fail('maker == checker must be refused');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Checker cannot be the same as the maker', $e->getMessage());
        }
        $this->assertSame('PENDING', ApprovalRequest::find($req->id)->status);
        $this->assertSame($money, $this->money($wallet, $w));

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('approval_requests')->where('id', $req->id)->update(['checker_id' => $this->maker->id, 'status' => 'APPROVED']));
    }

    public function test_users_without_the_permission_are_refused_and_the_seeder_grants_only_finance_roles(): void
    {
        [$w] = $this->approvedWithActiveHold();
        $this->repairOn();
        $plain = $this->makeAdmin();

        try {
            $this->service()->submit($plain->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
            $this->fail('expected refusal');
        } catch (HoldRepairException $e) {
            $this->assertSame('not_authorized', $e->errorCode);
        }

        $this->actingAs($plain, 'sanctum');
        $this->postJson('/api/v1/admin/wallet-holds/repair-requests', ['withdrawal_id' => $w->id, 'withdrawal_reference' => $w->reference, 'reason' => 'Approved withdrawal still holds funds'])->assertStatus(403);

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);
        $holders = Role::whereHas('permissions', fn ($q) => $q->where('name', 'repair-wallet-hold'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['finance_admin', 'super_admin'], $holders);
        $this->assertSame(1, Permission::where('name', 'repair-wallet-hold')->where('guard_name', 'web')->count());
    }

    public function test_reason_and_withdrawal_reference_are_required_and_must_match_and_pending_requests_are_unique(): void
    {
        [$w] = $this->approvedWithActiveHold();
        $this->repairOn();
        $code = function (callable $fn): string {
            try {
                $fn();
            } catch (HoldRepairException $e) {
                return $e->errorCode;
            }

            return 'NO_EXCEPTION';
        };

        $this->assertSame('reason_required', $code(fn () => $this->service()->submit($this->maker->id, $w->id, $w->reference, 'short')));
        $this->assertSame('reference_required', $code(fn () => $this->service()->submit($this->maker->id, $w->id, '  ', 'Approved withdrawal still holds funds')));
        $this->assertSame('reference_mismatch', $code(fn () => $this->service()->submit($this->maker->id, $w->id, 'WD-WRONG', 'Approved withdrawal still holds funds')));
        $this->assertSame(0, ApprovalRequest::where('operation_type', 'HOLD_REPAIR')->count());

        $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
        $this->assertSame('pending_request_exists', $code(fn () => $this->service()->submit($this->checker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds')));
        $this->assertSame(1, ApprovalRequest::where('operation_type', 'HOLD_REPAIR')->count());
    }

    public function test_execute_requires_an_approved_request_bound_to_the_withdrawal_and_the_evidence(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');
        $token = (string) ((array) $req->payload)['confirm_token'];
        $money = $this->money($wallet, $w);
        $codeOf = function (callable $fn): string {
            try {
                $fn();
            } catch (HoldRepairException $e) {
                return $e->errorCode;
            }

            return 'NO_EXCEPTION';
        };

        $this->assertSame('approval_not_approved', $codeOf(fn () => $this->service()->executeApproved((string) $req->id, $w->id, $token, $this->checker->id)), 'still PENDING');
        app(ApprovalRequestService::class)->approve((string) $req->id, $this->checker->id, 'Evidence reviewed and confirmed');
        $this->assertSame('approval_mismatch', $codeOf(fn () => $this->service()->executeApproved((string) $req->id, $w->id + 1, $token, $this->checker->id)));
        $this->assertSame('stale_evidence', $codeOf(fn () => $this->service()->executeApproved((string) $req->id, $w->id, 'deadbeef', $this->checker->id)));
        $this->assertSame('approval_not_found', $codeOf(fn () => $this->service()->executeApproved('00000000-0000-0000-0000-000000000000', $w->id, $token, $this->checker->id)));
        $this->assertSame($money, $this->money($wallet, $w), 'every refusal left the money untouched');

        // Evidence changes after approval -> the approved token no longer matches -> refused, nothing written.
        $this->addDebit($wallet, $w);
        $this->assertSame('stale_evidence', $codeOf(fn () => $this->service()->executeApproved((string) $req->id, $w->id, $token, $this->checker->id)));
        $this->assertSame(1, $this->debits($wallet));
    }

    // ── Atomicity ────────────────────────────────────────────────────────────

    public function test_failure_after_the_debit_rolls_everything_back(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        [$approvalId, $token] = $this->approvedRequest($w);
        $money = $this->money($wallet, $w);
        $counts = $this->rowCounts();

        DB::listen(function ($q) {
            if (self::$failOn && str_starts_with(ltrim($q->sql), 'update "balance_holds"') && str_contains($q->sql, '"settled_at"')) {
                throw new RuntimeException('injected failure after the debit');
            }
        });
        self::$failOn = true;

        try {
            $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);
            $this->fail('expected the injected failure');
        } catch (RuntimeException $e) {
            $this->assertSame('injected failure after the debit', $e->getMessage());
        }
        self::$failOn = false;

        $this->assertSame($money, $this->money($wallet, $w), 'debit and settle both rolled back');
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame('500.00000000', $this->walletBalanceOf($wallet));
        $this->assertSame('RESERVED', $this->holdOf($w)->state);

        // The same approved repair then succeeds exactly once.
        $this->assertSame('SETTLED_WITH_DEBIT', $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id)['outcome']);
        $this->assertSame(1, $this->debits($wallet));
    }

    public function test_failure_while_opening_the_case_rolls_back_case_and_audit(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '90.00000000']);
        [$approvalId, $token] = $this->approvedRequest($w->fresh());
        $counts = $this->rowCounts();

        DB::listen(function ($q) {
            if (self::$failOn && str_starts_with(ltrim($q->sql), 'insert into "reconciliation_cases"')) {
                throw new RuntimeException('injected failure creating the case');
            }
        });
        self::$failOn = true;
        try {
            $this->service()->executeApproved($approvalId, $w->id, $token, $this->checker->id);
            $this->fail('expected the injected failure');
        } catch (RuntimeException) {
        }
        self::$failOn = false;

        $this->assertSame(0, ReconciliationCase::where('case_type', 'hold_repair_ambiguous')->count());
        $this->assertSame($counts, $this->rowCounts());
    }

    // ── Command ──────────────────────────────────────────────────────────────

    public function test_command_is_dry_run_by_default_prints_a_token_and_writes_nothing(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $fingerprint = $this->dataFingerprint();
        $counts = $this->rowCounts();

        $exit = Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => (string) $w->id]);
        $out = Artisan::output();

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('mode=DRY-RUN', $out);
        $this->assertStringContainsString('decision=A', $out);
        $this->assertMatchesRegularExpression('/confirm_token=[0-9a-f]{32}/', $out);
        $this->assertSame($fingerprint, $this->dataFingerprint());
        $this->assertSame($counts, $this->rowCounts());

        $this->assertSame(3, Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => '987654321']), 'nothing to do');
        $this->assertSame(2, Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => 'abc']), 'usage');
    }

    public function test_command_execute_needs_token_approval_and_actor_and_uses_distinct_exit_codes(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        [$approvalId, $token] = $this->approvedRequest($w); // also turns the switch on
        $cmd = fn (array $o) => Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => (string) $w->id, '--execute' => true] + $o);
        $money = $this->money($wallet, $w);

        $this->assertSame(2, $cmd([]), 'no token/approval/actor');
        $this->assertSame(2, $cmd(['--confirm' => $token, '--approval' => $approvalId]), 'no actor');
        $this->assertSame(1, $cmd(['--confirm' => $token, '--approval' => $approvalId, '--actor' => (string) $this->defaultAdmin()->id]), 'actor lacks the permission');
        $this->assertSame(1, $cmd(['--confirm' => 'wrongtoken', '--approval' => $approvalId, '--actor' => (string) $this->checker->id]), 'stale token');
        $this->assertSame(1, $cmd(['--confirm' => $token, '--approval' => '00000000-0000-0000-0000-000000000000', '--actor' => (string) $this->checker->id]), 'unknown approval');
        $this->assertSame($money, $this->money($wallet, $w));

        $this->assertSame(0, $cmd(['--confirm' => $token, '--approval' => $approvalId, '--actor' => (string) $this->checker->id]), Artisan::output());
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));
        $this->assertSame(3, $cmd(['--confirm' => $token, '--approval' => $approvalId, '--actor' => (string) $this->checker->id]), 're-run is NOTHING_TO_DO');
        $this->assertSame(1, $this->debits($wallet));
    }

    public function test_command_exit_codes_for_the_ambiguous_branch(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        DB::table('withdraw_requests')->where('id', $w->id)->update(['amount' => '90.00000000']);
        [$approvalId, $token] = $this->approvedRequest($w->fresh());
        $args = ['withdrawal' => (string) $w->id, '--execute' => true, '--confirm' => $token, '--approval' => $approvalId, '--actor' => (string) $this->checker->id];

        $this->assertSame(4, Artisan::call('fintech:withdrawal-holds-repair', $args), Artisan::output());
        $this->assertSame(5, Artisan::call('fintech:withdrawal-holds-repair', $args), 'the open case already exists');
        $this->assertSame(1, ReconciliationCase::where('case_type', 'hold_repair_ambiguous')->count());
    }

    // ── HTTP path ────────────────────────────────────────────────────────────

    public function test_http_flow_maker_files_checker_approves_and_repair_runs_once(): void
    {
        [$w, $wallet] = $this->approvedWithActiveHold();
        $this->repairOn();

        $this->actingAs($this->maker, 'sanctum');
        $filed = $this->postJson('/api/v1/admin/wallet-holds/repair-requests', [
            'withdrawal_id' => $w->id, 'withdrawal_reference' => $w->reference, 'reason' => 'Approved withdrawal still holds funds',
        ])->assertStatus(201)->assertJsonPath('data.operation_type', 'HOLD_REPAIR')->assertJsonPath('data.status', 'PENDING');
        $id = $filed->json('data.id');
        $this->assertSame('RESERVED', $this->holdOf($w)->state, 'filing moves nothing');

        $this->actingAs($this->maker, 'sanctum');
        $this->postJson("/api/v1/admin/wallet-holds/repair-requests/{$id}/approve", ['reason' => 'self'])->assertStatus(422);

        $this->actingAs($this->checker, 'sanctum');
        $this->postJson("/api/v1/admin/wallet-holds/repair-requests/{$id}/approve", ['reason' => 'Evidence verified'])
            ->assertOk()->assertJsonPath('result.outcome', 'SETTLED_WITH_DEBIT')->assertJsonPath('result.branch', 'A');
        $this->assertSame('400.00000000', $this->walletBalanceOf($wallet));

        $this->postJson("/api/v1/admin/wallet-holds/repair-requests/{$id}/approve", ['reason' => 'Evidence verified again'])->assertStatus(422);
        $this->assertSame(1, $this->debits($wallet));
    }

    public function test_generic_approval_endpoints_refuse_hold_repair(): void
    {
        [$w] = $this->approvedWithActiveHold();
        $this->repairOn();
        $req = $this->service()->submit($this->maker->id, $w->id, $w->reference, 'Approved withdrawal still holds funds');

        $this->actingAs($this->checker, 'sanctum');
        $this->postJson('/api/v1/admin/approval-requests', ['operation_type' => 'HOLD_REPAIR', 'payload' => ['withdrawal_id' => $w->id]])
            ->assertStatus(422)->assertJsonPath('code', 'use_dedicated_endpoint');
        $this->postJson("/api/v1/admin/approval-requests/{$req->id}/approve", ['reason' => 'sneaky generic approve'])
            ->assertStatus(422)->assertJsonPath('code', 'use_dedicated_endpoint');
        $this->assertSame('PENDING', ApprovalRequest::find($req->id)->status);
    }
}
