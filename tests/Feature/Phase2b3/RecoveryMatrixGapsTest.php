<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use App\Services\Fintech\RepairWithdrawalHold;
use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\HoldFixtureBypass;
use Tests\TestCase;

/**
 * Phase 2B-3 D.6: rows of docs/fintech/ACTIVE_HOLD_RECOVERY.md that had no test before this step.
 * Defect states are fabricated with the same test-only bypass the Phase 2 tests use; production code never
 * writes them. These are characterization tests: they pin what the code does today, including the
 * findings listed in the recovery document (they do not endorse those behaviors).
 */
#[Group('phase2b3-gates')]
class RecoveryMatrixGapsTest extends TestCase
{
    use Phase2b3Fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->holdsOn();
        $this->defaultAdmin();
    }

    /** Row "pending + two active holds" (class INVALID): unreachable, the partial unique index refuses it. */
    public function test_a_second_active_hold_for_one_withdrawal_is_refused_by_the_database(): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        $hold = $this->holdOf($w);
        $row = (array) DB::table('balance_holds')->where('id', $hold->id)->first();
        unset($row['id']);
        $row['attempt'] = (int) $row['attempt'] + 1;
        $row['uuid'] = array_key_exists('uuid', $row) ? (string) Str::uuid() : null;
        if ($row['uuid'] === null) {
            unset($row['uuid']);
        }

        try {
            DB::transaction(fn () => DB::table('balance_holds')->insert($row));
            $this->fail('a second active hold for the same withdrawal must be refused');
        } catch (QueryException $e) {
            $this->assertStringContainsString('bh_wallet_one_active_per_ref', $e->getMessage());
        }
        $this->assertSame(1, WalletHold::reference('withdraw_request', (string) $w->id)->count());
    }

    /**
     * Row "pending + PARTIALLY_SETTLED" (no code path creates it for withdrawals). Approve fails safe: no debit,
     * no hold change, request stays pending. Finding R-1: it surfaces as a server error, not a stable HOLD_* code.
     */
    public function test_approve_of_a_pending_withdrawal_with_a_partially_settled_hold_writes_nothing(): void
    {
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        HoldFixtureBypass::run(fn () => HoldStore::wallet()->where('id', $this->holdOf($w)->id)
            ->update(['state' => 'PARTIALLY_SETTLED', 'settled_amount' => '20.000000000000000000']));
        $before = $this->moneyState();

        $res = $this->approve($w);

        $this->assertGreaterThanOrEqual(400, $res->status(), 'never a success');
        $this->assertSame($before, $this->moneyState(), 'no debit, no hold change, no status change, no audit/outbox row');
        $this->assertSame('pending', $w->fresh()->status);
        $this->assertSame(0, $this->debits($wallet));

        // Reject (characterization): releases the remaining reservation; no debit, no refund, total unchanged.
        $this->reject($w)->assertOk();
        $this->assertSame('rejected', $w->fresh()->status);
        $this->assertSame(WalletHold::STATE_RELEASED, $this->holdOf($w)->state);
        $this->assertSame(0, $this->debits($wallet));
        $this->assertBalances($wallet, '100', '0', '100', 'after reject');
    }

    /** Rows "processing + active hold" and "completed + active hold": the repair plan is branch A (no debit). */
    #[DataProvider('approvedLikeStatuses')]
    public function test_processing_and_completed_withdrawals_with_an_active_hold_are_repair_candidates(string $status): void
    {
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '500.00000000');
        $w = $this->submitOk($user, $currency, '100.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => $status]);
        $before = $this->moneyState();

        $plan = app(RepairWithdrawalHold::class)->plan((int) $w->id);

        $this->assertSame('A', $plan['decision'], "{$status}: no debit exists, branch A");
        $this->assertSame($before, $this->moneyState(), 'planning writes nothing');
        $this->assertSame(1, Artisan::call('fintech:withdrawal-holds-rollback-check'));
        $this->assertMatchesRegularExpression(
            '/withdrawal_id='.$w->id.' hold_id=\d+ withdrawal_status='.$status.' resolution=hold repair procedure/',
            Artisan::output(),
        );
    }

    public static function approvedLikeStatuses(): array
    {
        return ['processing' => ['processing'], 'completed' => ['completed']];
    }

    /**
     * Row "any withdrawal + DISPUTED hold" (no code path creates DISPUTED). Characterization of finding R-2:
     * the hold is not counted as reserved and the rollback-check does not list it, but the migration rollback
     * guard treats it as active; manual release refuses it. Resolution: reconciliation case + owner decision.
     */
    public function test_a_disputed_hold_is_refused_by_manual_release_and_blocks_only_the_schema_rollback(): void
    {
        Permission::firstOrCreate(['name' => 'release-wallet-hold', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $maker = $this->makeAdmin();
        $maker->givePermissionTo('release-wallet-hold');
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '60.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);
        HoldFixtureBypass::run(fn () => HoldStore::wallet()->where('id', $this->holdOf($w)->id)->update(['state' => 'DISPUTED']));

        $this->actingAs($maker, 'sanctum');
        $this->postJson('/api/v1/admin/wallet-holds/release-requests', [
            'hold_id' => $this->holdOf($w)->id, 'withdrawal_id' => $w->id, 'withdrawal_reference' => $w->reference,
            'reason' => 'Disputed hold, verified with finance',
        ])->assertStatus(422)->assertJsonPath('code', 'hold_not_active');

        $this->assertBalances($wallet, '100', '0', '100', 'DISPUTED is not counted as reserved');
        // Review R2 (decision A): the rollback check passes only with audit on while holds are on.
        config(['fintech.audit.enabled' => true]);
        $this->artisan('fintech:withdrawal-holds-rollback-check')->assertExitCode(0);
        $this->assertNotSame([], PhaseTwoRollbackGuard::evaluate('2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair'), 'the schema rollback guard counts DISPUTED as active');
    }
}
