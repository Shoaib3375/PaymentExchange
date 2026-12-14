<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b2;

use App\Models\Wallet;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;
use Tests\TestCase;

/**
 * Phase 2B-2 fix 4: PASSED (0) / FAILED (1) / SKIPPED (3) per command, "SKIPPED: <reason>" as the first
 * output line, --allow-skip, and the required checks never exiting 0 when skipped. Plus follow-up (d):
 * the operator messages for an approved withdrawal with an active hold point at the repair procedure.
 * (fintech:wallet-ledger-compare has its own test, WalletLedgerCompareTest.)
 */
#[Group('phase2b2')]
class CommandOutcomeTest extends TestCase
{
    use WithdrawalHoldFixtures;

    /** @return array<string,array{0:string,1:array<string,mixed>}> required checks that skip on holds_enabled=false */
    public static function holdsFlagChecks(): array
    {
        return [
            'wallet-integrity-check' => ['fintech:wallet-integrity-check', []],
            'detect-orphan-holds' => ['fintech:detect-orphan-holds', []],
        ];
    }

    private function cmd(string $command, array $args = []): array
    {
        $exit = Artisan::call($command, $args);

        return [$exit, Artisan::output()];
    }

    private function firstLine(string $out): string
    {
        return strtok(ltrim($out), "\n") ?: '';
    }

    #[DataProvider('holdsFlagChecks')]
    public function test_required_check_is_skipped_with_exit_3_when_holds_are_off_and_never_exit_0(string $command, array $args): void
    {
        $this->holdsOff();

        [$exit, $out] = $this->cmd($command, $args);
        $this->assertSame(3, $exit, $out);
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));
        $this->assertStringContainsString('fintech.wallet.holds_enabled = false', $out);
        $this->assertStringContainsString('OUTCOME: SKIPPED', $out);
        $this->assertStringNotContainsString('OUTCOME: PASSED', $out);

        [$exit, $out] = $this->cmd($command, $args + ['--allow-skip' => true]);
        $this->assertSame(0, $exit, '--allow-skip turns SKIPPED into 0');
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out), 'a skip is still reported as a skip');
        $this->assertStringContainsString('allowed by --allow-skip', $out);
    }

    #[DataProvider('holdsFlagChecks')]
    public function test_required_check_passes_with_exit_0_when_it_ran_clean(string $command, array $args): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '10.00000000');

        [$exit, $out] = $this->cmd($command, $args + ['--allow-skip' => true]);
        $this->assertSame(0, $exit, $out);
        $this->assertStringNotContainsString('SKIPPED', $out);
        $this->assertStringContainsString('OUTCOME: PASSED', $out);
    }

    public function test_wallet_integrity_check_fails_with_exit_1_on_a_violation(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '30.00000000']); // available < 0

        [$exit, $out] = $this->cmd('fintech:wallet-integrity-check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('INV-HOLD-1 VIOLATED', $out);
        $this->assertStringContainsString('OUTCOME: FAILED', $out);
    }

    public function test_detect_orphan_holds_fails_with_exit_1_when_suspects_are_found(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);

        [$exit, $out] = $this->cmd('fintech:detect-orphan-holds');
        $this->assertSame(1, $exit, 'OD-B2-6: suspects are a FAILED check (previously exit 0)');
        $this->assertMatchesRegularExpression('/Found [1-9]\d* suspect holds/', $out, 'the existing summary line stays');
        $this->assertStringContainsString('OUTCOME: FAILED', $out);
    }

    public function test_rollback_check_passes_fails_and_points_approved_withdrawals_at_the_repair_procedure(): void
    {
        $this->holdsOn();
        // Phase 2B-3 review R2 (decision A): holds on + audit off fails the check (gate DISABLED under the
        // test default); with audit on it passes. Audit is set explicitly so an audit-on env run sees the same.
        $auditBefore = (bool) config('fintech.audit.enabled');
        config(['fintech.audit.enabled' => false]);
        [$exit, $out] = $this->cmd('fintech:withdrawal-holds-rollback-check');
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('AUDIT_REQUIRED gate: DISABLED', $out);
        config(['fintech.audit.enabled' => true]);
        [$exit, $out] = $this->cmd('fintech:withdrawal-holds-rollback-check');
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('OUTCOME: PASSED', $out);
        config(['fintech.audit.enabled' => $auditBefore]);

        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);

        [$exit, $out] = $this->cmd('fintech:withdrawal-holds-rollback-check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("withdrawal_id={$w->id}", $out);
        $this->assertStringContainsString('fintech:withdrawal-holds-repair', $out, 'follow-up (d)');
        $this->assertStringContainsString('HOLD_REPAIR', $out);
        $this->assertStringNotContainsString('finance investigation', $out);
        $this->assertStringContainsString('OUTCOME: FAILED', $out);
    }

    public function test_rollback_check_is_skipped_when_the_wallet_hold_storage_columns_do_not_exist(): void
    {
        Schema::shouldReceive('hasColumn')->with('balance_holds', 'hold_kind')->andReturn(false);
        Schema::shouldReceive('hasColumn')->andReturn(true);

        [$exit, $out] = $this->cmd('fintech:withdrawal-holds-rollback-check');
        $this->assertSame(3, $exit, $out);
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));

        [$exit] = $this->cmd('fintech:withdrawal-holds-rollback-check', ['--allow-skip' => true]);
        $this->assertSame(0, $exit);
    }

    public function test_manual_release_refusal_for_an_approved_withdrawal_points_at_the_repair_procedure(): void
    {
        $this->holdsOn();
        Permission::firstOrCreate(['name' => 'release-wallet-hold', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $maker = $this->makeAdmin();
        $maker->givePermissionTo('release-wallet-hold');
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'approved']);

        $this->actingAs($maker, 'sanctum');
        $res = $this->postJson('/api/v1/admin/wallet-holds/release-requests', [
            'hold_id' => $this->holdOf($w)->id, 'withdrawal_id' => $w->id, 'withdrawal_reference' => $w->reference,
            'reason' => 'Approved withdrawal still holding funds',
        ]);

        $res->assertStatus(422)->assertJsonPath('code', 'requires_finance_investigation'); // stable API value (OD-B2-10)
        $this->assertStringContainsString('fintech:withdrawal-holds-repair', $res->json('message'));
        $this->assertStringContainsString('HOLD_REPAIR', $res->json('message'));
        $this->assertStringNotContainsString('finance investigation', $res->json('message'));
    }

    public function test_preflight_is_skipped_when_nothing_would_be_evaluated(): void
    {
        $repo = Mockery::mock(MigrationRepositoryInterface::class);
        $repo->shouldReceive('getLast')->andReturn([]);
        $repo->shouldReceive('getMigrations')->andReturn([
            (object) ['migration' => '0001_01_01_000000_create_users_table', 'batch' => 1],
        ]);
        $this->app->instance('migration.repository', $repo);

        [$exit, $out] = $this->cmd('fintech:migration-rollback-preflight', ['--steps' => 0]);
        $this->assertSame(3, $exit, 'empty rollback list: previously exit 0');
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));
        $this->assertStringContainsString('no migrations would be rolled back', $out);

        [$exit, $out] = $this->cmd('fintech:migration-rollback-preflight', ['--steps' => 1]);
        $this->assertSame(3, $exit, 'no Phase 2 migration in the list: nothing evaluated');
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));
        $this->assertStringContainsString('0001_01_01_000000_create_users_table NOT_EVALUATED', $out);
        $this->assertStringNotContainsString('OVERALL: SAFE', $out);

        [$exit] = $this->cmd('fintech:migration-rollback-preflight', ['--steps' => 1, '--allow-skip' => true]);
        $this->assertSame(0, $exit);

        $this->assertSame(2, Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 'abc']), 'usage stays 2');
    }

    public function test_preflight_passes_with_an_outcome_line_when_phase_two_migrations_are_safe(): void
    {
        $repo = Mockery::mock(MigrationRepositoryInterface::class);
        $repo->shouldReceive('getMigrations')->andReturn([
            (object) ['migration' => '2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair', 'batch' => 9],
            (object) ['migration' => '0001_01_01_000000_create_users_table', 'batch' => 1],
        ]);
        $this->app->instance('migration.repository', $repo);

        [$exit, $out] = $this->cmd('fintech:migration-rollback-preflight', ['--steps' => 2]);
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('OVERALL: SAFE', $out);
        $this->assertStringContainsString('OUTCOME: PASSED - 1 Phase 2 migration(s) SAFE, 1 NOT_EVALUATED.', $out);
    }

    public function test_expire_holds_skips_with_exit_3_and_the_schedule_passes_allow_skip(): void
    {
        $this->holdsOff();
        [$exit, $out] = $this->cmd('fintech:expire-holds');
        $this->assertSame(3, $exit);
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));
        $this->assertSame(0, Artisan::call('fintech:expire-holds', ['--allow-skip' => true]));

        $this->holdsOn();
        [$exit, $out] = $this->cmd('fintech:expire-holds');
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('Expired 0 holds.', $out);

        $schedule = (string) file_get_contents(base_path('routes/console.php'));
        $this->assertSame(1, substr_count($schedule, "Schedule::command('fintech:expire-holds"));
        $this->assertStringContainsString("Schedule::command('fintech:expire-holds --allow-skip')", $schedule, 'OD-B2-9: the scheduler keeps exit 0 while holds are off');
        foreach (['wallet-integrity-check', 'detect-orphan-holds', 'wallet-ledger-compare'] as $required) {
            $this->assertStringNotContainsString($required, $schedule, "{$required} is not scheduled");
        }
    }

    public function test_reconcile_disabled_is_skipped_with_exit_3_distinct_from_a_failed_run(): void
    {
        config(['fintech.reconciliation.enabled' => false]);
        [$exit, $out] = $this->cmd('fintech:reconcile', ['type' => 'WALLET_BALANCE']);
        $this->assertSame(3, $exit, 'previously 2, the same code as a failed run');
        $this->assertStringStartsWith('SKIPPED: ', $this->firstLine($out));
        $this->assertStringContainsString('Reconciliation is disabled', $out);
        $this->assertSame(0, Artisan::call('fintech:reconcile', ['type' => 'WALLET_BALANCE', '--allow-skip' => true]));

        config(['fintech.reconciliation.enabled' => true]);
        $this->assertSame(2, Artisan::call('fintech:reconcile', ['type' => 'NOT_A_TYPE']), 'usage/failure stays 2');
    }

    public function test_every_required_check_declares_allow_skip(): void
    {
        $all = Artisan::all();
        foreach (['fintech:wallet-integrity-check', 'fintech:detect-orphan-holds', 'fintech:withdrawal-holds-rollback-check',
            'fintech:migration-rollback-preflight', 'fintech:wallet-ledger-compare'] as $name) {
            $this->assertArrayHasKey($name, $all);
            $this->assertTrue($all[$name]->getDefinition()->hasOption('allow-skip'), "{$name} --allow-skip");
        }
        $this->assertSame(0, Wallet::query()->where('balance', '<', 0)->count(), 'sanity: fixtures never leave a negative wallet');
    }
}
