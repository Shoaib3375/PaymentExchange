<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Models\ApprovalRequest;
use App\Models\ReconciliationCase;
use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\HoldFixtureBypass;

/**
 * Phase 2B-1 (additional fix 1): the shared rollback guard. Every Phase 2 / 2B-1 down() calls
 * PhaseTwoRollbackGuard::assertSafe() first, so whichever migration a multi-step rollback reaches first
 * refuses before any change. The full multi-step drill is StagingRollbackDrillTest.
 */
#[Group('phase2b1')]
class PhaseTwoRollbackGuardTest extends HoldStorageTestCase
{
    private function migrationFiles(): array
    {
        $files = [];
        foreach (glob(database_path('migrations/*.php')) as $path) {
            $files[basename($path, '.php')] = $path;
        }

        return $files;
    }

    /** @return array<string,array{0:string}> */
    public static function phaseTwoMigrations(): array
    {
        return array_map(fn (string $n) => [$n], array_combine(array_keys(PhaseTwoRollbackGuard::registry()), array_keys(PhaseTwoRollbackGuard::registry())));
    }

    public function test_every_phase_two_migration_is_registered_exists_and_calls_the_guard_in_down(): void
    {
        $files = $this->migrationFiles();
        foreach (array_keys(PhaseTwoRollbackGuard::registry()) as $name) {
            $this->assertArrayHasKey($name, $files, "{$name} is registered but the file does not exist");
            $src = (string) file_get_contents($files[$name]);
            $this->assertStringContainsString('PhaseTwoRollbackGuard::assertSafe(basename(__FILE__', $src, "{$name} down() must call the shared guard");
            $down = substr($src, (int) strpos($src, 'function down'));
            $this->assertLessThan(
                600,
                (int) strpos($down, 'PhaseTwoRollbackGuard::assertSafe'),
                "{$name}: the guard must be among the first statements of down()",
            );
        }

        // Any migration that mentions a Phase 2 object but is not registered would be a hole.
        $markers = '/wallet_holds|funds_reserved_at|MANUAL_HOLD_RELEASE|HOLD_REPAIR|hold_repair_ambiguous|hold_kind/';
        $unregistered = [];
        foreach ($files as $name => $path) {
            if (! PhaseTwoRollbackGuard::isRegistered($name) && preg_match($markers, (string) file_get_contents($path))) {
                $unregistered[] = $name;
            }
        }
        $this->assertSame([], $unregistered, 'Phase 2 migrations missing from PhaseTwoRollbackGuard::registry()');
    }

    public function test_a_clean_database_has_no_violations(): void
    {
        foreach (array_keys(PhaseTwoRollbackGuard::registry()) as $name) {
            $this->assertSame([], PhaseTwoRollbackGuard::evaluate($name), $name);
        }
    }

    public function test_each_condition_is_detected_for_every_registered_migration(): void
    {
        // 1. active wallet hold
        $hold = $this->reserve('10.00000000', 'g-1');
        $this->assertViolation('active wallet hold');
        HoldFixtureBypass::run(fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['state' => 'RELEASED', 'released_at' => now()]));
        $this->assertSame([], PhaseTwoRollbackGuard::evaluate('2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release'), 'a drained (RELEASED) hold is not active');

        // 2. a MANUAL_HOLD_RELEASE / HOLD_REPAIR approval row in ANY status
        foreach (['MANUAL_HOLD_RELEASE', 'HOLD_REPAIR'] as $type) {
            $row = ApprovalRequest::create([
                'id' => (string) Str::uuid(), 'operation_type' => $type, 'status' => 'PENDING',
                'maker_id' => $this->userId, 'payload' => ['k' => 'v'], 'requires_step_up' => false, 'expires_at' => now()->addDay(),
            ]);
            $this->assertViolation('approval_requests row(s)');
            $row->delete();
            $this->assertSame([], PhaseTwoRollbackGuard::evaluate('2027_06_02_000002_extend_approval_requests_operation_type_hold_repair'));
        }

        // 3. hold-backed pending withdrawal
        $wid = DB::table('withdraw_requests')->insertGetId([
            'reference' => 'WD-G-'.uniqid(), 'user_id' => $this->userId, 'currency_id' => $this->assetId, 'amount' => '1.00000000',
            'fee_amount' => '0', 'net_amount' => '1.00000000', 'withdrawal_address' => 'TG', 'status' => 'pending',
            'funds_reserved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertViolation('hold-backed');
        DB::table('withdraw_requests')->where('id', $wid)->update(['status' => 'rejected']);
        $this->assertSame([], PhaseTwoRollbackGuard::evaluate('2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests'), 'terminal withdrawals do not block');

        // 4. a hold_repair_ambiguous case
        $case = ReconciliationCase::create([
            'case_type' => 'hold_repair_ambiguous', 'severity' => 'high', 'status' => 'open', 'description' => 'guard test',
            'internal_ref' => 'withdraw_request:'.$wid, 'source_a' => 'wallet_hold',
        ]);
        $this->assertViolation('hold_repair_ambiguous');
        $case->delete();

        // 5. wallet-kind rows that are not exact copies of wallet_holds rows (history would be lost)
        $this->assertViolation('not exact copies', ['2027_06_02_000001_extend_balance_holds_for_wallet_holds']);
        $this->assertSame([], PhaseTwoRollbackGuard::evaluate('2027_06_02_000002_extend_approval_requests_operation_type_hold_repair'), 'history rows only block the storage migration');

        // 6. wallet_holds still has rows (only the migration that drops the table)
        DB::table('wallet_holds')->insert([
            'wallet_id' => $this->walletId, 'user_id' => $this->userId, 'asset_id' => $this->assetId, 'amount' => '1', 'settled_amount' => '0',
            'purpose' => 'WITHDRAWAL', 'reference_type' => 'withdraw_request', 'reference_id' => 'legacy-1', 'state' => 'RELEASED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertViolation('wallet_holds still has', ['2026_12_01_000001_create_wallet_holds_table']);
        $this->assertSame([], PhaseTwoRollbackGuard::evaluate('2026_12_01_000002_fix_wallet_holds_unique_constraint'));
    }

    /** @param list<string>|null $only restrict to these migrations */
    private function assertViolation(string $needle, ?array $only = null): void
    {
        foreach ($only ?? array_keys(PhaseTwoRollbackGuard::registry()) as $name) {
            $joined = implode(' | ', PhaseTwoRollbackGuard::evaluate($name));
            $this->assertStringContainsString($needle, $joined, "{$name} must report: {$needle}");
        }
    }

    #[DataProvider('phaseTwoMigrations')]
    public function test_down_refuses_with_an_active_hold_before_changing_anything(string $name): void
    {
        $this->reserve('10.00000000', 'd-'.$name);
        $before = $this->schemaFingerprint();

        $migration = require $this->migrationFiles()[$name];
        try {
            $migration->down();
            $this->fail("{$name}::down() must refuse while an active hold exists");
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Refusing to roll back', $e->getMessage());
            $this->assertStringContainsString('active wallet hold', $e->getMessage());
        }

        $this->assertSame($before, $this->schemaFingerprint(), "{$name}: refusal must not change the schema");
        $this->assertSame(1, DB::table('balance_holds')->where('hold_kind', 'wallet')->where('state', 'RESERVED')->count());
    }

    public function test_the_manual_hold_release_down_also_refuses_for_dependent_operation_records_in_any_status(): void
    {
        $name = '2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release';
        $before = $this->schemaFingerprint();
        ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'HOLD_REPAIR', 'status' => 'PENDING',
            'maker_id' => $this->userId, 'payload' => [], 'requires_step_up' => false, 'expires_at' => now()->addDay(),
        ]);

        $migration = require $this->migrationFiles()[$name];
        try {
            $migration->down();
            $this->fail('expected refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('MANUAL_HOLD_RELEASE or HOLD_REPAIR', $e->getMessage());
        }
        $this->assertSame($before, $this->schemaFingerprint());
    }

    public function test_preflight_reports_unsafe_then_safe_and_never_writes(): void
    {
        $hold = $this->reserve('10.00000000', 'pf-1');
        $fingerprint = $this->dataFingerprint();

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 5]);
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('UNSAFE', $out);
        $this->assertStringContainsString('OVERALL: UNSAFE', $out);
        $this->assertStringContainsString('partially apply', $out);
        $this->assertSame($fingerprint, $this->dataFingerprint(), 'read-only');

        HoldFixtureBypass::run(fn () => DB::table('balance_holds')->where('id', $hold->id)->delete());
        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 5]);
        $out = Artisan::output();
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('OVERALL: SAFE', $out);
        $this->assertStringNotContainsString('UNSAFE', $out);
    }

    public function test_preflight_warns_when_newer_safe_migrations_would_roll_back_before_a_migration_specific_refusal(): void
    {
        // A drained (RELEASED) hold created directly in balance_holds: only the storage migration's own
        // history condition is violated, so the two newer 2B-1 migrations are SAFE and would roll back first.
        $hold = $this->reserve('10.00000000', 'pf-partial');
        HoldFixtureBypass::run(fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['state' => 'RELEASED', 'released_at' => now()]));

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 5]);
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('OVERALL: UNSAFE (1 migration(s) would refuse)', $out);
        $this->assertStringContainsString('PARTIAL ROLLBACK RISK: the first 2 Phase 2 migration(s)', $out);

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 2]);
        $out = Artisan::output();
        $this->assertSame(0, $exit, $out);
        $this->assertStringNotContainsString('PARTIAL ROLLBACK RISK', $out);
    }

    public function test_preflight_usage_and_non_phase_two_migrations_are_reported_honestly(): void
    {
        $this->assertSame(2, Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 'abc']));

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => 9]);
        $out = Artisan::output();
        $this->assertStringContainsString('NOT_EVALUATED', $out, 'migrations the guard does not know are never reported SAFE');
        $this->assertSame(0, $exit);
    }

    private function dataFingerprint(): string
    {
        $parts = [];
        foreach (['balance_holds', 'wallets', 'withdraw_requests', 'approval_requests', 'reconciliation_cases'] as $t) {
            $parts[$t] = DB::table($t)->orderBy('id')->get()->toJson();
        }

        return md5(json_encode($parts));
    }

    /** Columns, constraints, indexes and triggers of the tables the Phase 2 migrations touch. */
    private function schemaFingerprint(): string
    {
        return StagingRollbackDrillTest::schemaFingerprint();
    }
}
