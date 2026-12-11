<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\HoldFixtureBypass;

/**
 * STAGING ROLLBACK DRILL (Phase 2B-1, additional fix 1). Runs on the test database inside Docker.
 *
 * The five Phase 2 migrations that sit on top of the migration stack are rolled back with the real
 * `migrate:rollback --step=5` and re-applied with `migrate`, exactly as an operator would:
 *   2027_06_02_000003 reconciliation case type, 2027_06_02_000002 HOLD_REPAIR, 2027_06_02_000001 balance_holds
 *   extension, 2027_06_01_000002 MANUAL_HOLD_RELEASE, 2027_06_01_000001 funds_reserved_at.
 *
 * The test case wraps each test in a database transaction (PostgreSQL DDL is transactional), so even a
 * failed or killed drill cannot leave the shared test database half rolled back. Schema snapshots are
 * taken INSIDE that transaction right after the rollback attempt, so a partially applied rollback would
 * show up as a difference; the surrounding transaction cannot hide it.
 */
#[Group('phase2b1')]
class StagingRollbackDrillTest extends HoldStorageTestCase
{
    private const STEPS = 5;

    private const TABLES = ['balance_holds', 'approval_requests', 'withdraw_requests', 'reconciliation_cases'];

    /** @return array<string,mixed> */
    public static function schemaDetail(): array
    {
        $in = "'".implode("','", self::TABLES)."'";

        return [
            'columns' => DB::select("select table_name, column_name, data_type, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale
                from information_schema.columns where table_schema = current_schema() and table_name in ({$in}) order by table_name, column_name"),
            'constraints' => DB::select("select c.conrelid::regclass::text as t, c.conname, pg_get_constraintdef(c.oid) as def
                from pg_constraint c where c.conrelid::regclass::text in ({$in}) order by 1, 2"),
            'indexes' => DB::select("select tablename, indexname, indexdef from pg_indexes where schemaname = current_schema() and tablename in ({$in}) order by 1, 2"),
            'triggers' => DB::select("select tgrelid::regclass::text as t, tgname, pg_get_triggerdef(oid) as def from pg_trigger
                where not tgisinternal and tgrelid::regclass::text in ({$in}) order by 1, 2"),
            'functions' => DB::select("select proname from pg_proc where proname in ('balance_holds_wallet_guard','balance_holds_no_truncate') order by 1"),
        ];
    }

    public static function schemaFingerprint(): string
    {
        return md5(json_encode(self::schemaDetail(), JSON_THROW_ON_ERROR));
    }

    private function appliedMigrations(): array
    {
        return DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    }

    private function constraintDef(string $table, string $name): string
    {
        return (string) DB::scalar('select pg_get_constraintdef(c.oid) from pg_constraint c where c.conrelid = ?::regclass and c.conname = ?', [$table, $name]);
    }

    private function operationRecord(string $type): ApprovalRequest
    {
        return ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => $type, 'status' => 'PENDING',
            'maker_id' => $this->userId, 'payload' => ['drill' => true], 'requires_step_up' => false, 'expires_at' => now()->addDay(),
        ]);
    }

    private function assertLastFivePhaseTwo(): void
    {
        $last = array_slice($this->appliedMigrations(), -self::STEPS);
        $expected = [
            '2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests',
            '2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release',
            '2027_06_02_000001_extend_balance_holds_for_wallet_holds',
            '2027_06_02_000002_extend_approval_requests_operation_type_hold_repair',
            '2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair',
        ];
        $this->assertSame($expected, $last, 'the drill assumes these five are the newest applied migrations (run the drill on a fully migrated test DB)');
    }

    public function test_drill_step_1_refused_with_active_hold_and_operation_records_and_nothing_changes(): void
    {
        $this->assertLastFivePhaseTwo();
        $this->reserve('10.00000000', 'drill-1');
        $this->operationRecord('HOLD_REPAIR');
        $this->operationRecord('MANUAL_HOLD_RELEASE');
        $schema = self::schemaFingerprint();
        $migrations = $this->appliedMigrations();

        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => self::STEPS]);
        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('OVERALL: UNSAFE', $out);
        $this->assertStringContainsString('active wallet hold', $out);
        $this->assertStringContainsString('MANUAL_HOLD_RELEASE or HOLD_REPAIR', $out);

        try {
            Artisan::call('migrate:rollback', ['--step' => self::STEPS, '--force' => true]);
            $this->fail('the multi-step rollback must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Refusing to roll back 2027_06_02_000003', $e->getMessage(), 'the FIRST migration of the rollback refuses');
        }

        $this->assertSame($schema, self::schemaFingerprint(), 'nothing changed: not even the newest migration was rolled back');
        $this->assertSame($migrations, $this->appliedMigrations(), 'the migrations table is unchanged');
        $this->assertTrue(Schema::hasColumn('balance_holds', 'hold_kind'));
        $this->assertStringContainsString('HOLD_REPAIR', $this->constraintDef('approval_requests', 'approval_requests_operation_type_check'));
        $this->assertStringContainsString('hold_repair_ambiguous', $this->constraintDef('reconciliation_cases', 'reconciliation_cases_case_type_check'));
        $this->assertSame(1, DB::table('balance_holds')->where('hold_kind', 'wallet')->where('state', 'RESERVED')->count(), 'the hold was not touched');
    }

    /**
     * The acceptance-package finding: before the shared guard a condition that only the OLDEST migration checked
     * (a hold-backed pending withdrawal) refused AFTER the newer migrations had already been rolled back.
     */
    public function test_drill_step_1b_a_condition_only_the_oldest_migration_used_to_check_no_longer_causes_a_partial_rollback(): void
    {
        $this->assertLastFivePhaseTwo();
        DB::table('withdraw_requests')->insert([
            'reference' => 'WD-DRILL-'.uniqid(), 'user_id' => $this->userId, 'currency_id' => $this->assetId, 'amount' => '1.00000000',
            'fee_amount' => '0', 'net_amount' => '1.00000000', 'withdrawal_address' => 'TDrill', 'status' => 'pending',
            'funds_reserved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $schema = self::schemaFingerprint();
        $migrations = $this->appliedMigrations();

        $this->assertSame(1, Artisan::call('fintech:migration-rollback-preflight', ['--steps' => self::STEPS]));
        try {
            Artisan::call('migrate:rollback', ['--step' => self::STEPS, '--force' => true]);
            $this->fail('the multi-step rollback must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('hold-backed', $e->getMessage());
            $this->assertStringContainsString('Refusing to roll back 2027_06_02_000003', $e->getMessage(), 'refused by the NEWEST migration, before any change');
        }

        $this->assertSame($schema, self::schemaFingerprint());
        $this->assertSame($migrations, $this->appliedMigrations());
        $this->assertStringContainsString('hold_repair_ambiguous', $this->constraintDef('reconciliation_cases', 'reconciliation_cases_case_type_check'), 'the newest migration was NOT rolled back');
        $this->assertStringContainsString('HOLD_REPAIR', $this->constraintDef('approval_requests', 'approval_requests_operation_type_check'));
    }

    public function test_drill_step_2_after_draining_the_rollback_succeeds_and_reapply_restores_the_schema_and_data(): void
    {
        $this->assertLastFivePhaseTwo();
        config(['fintech.wallet.holds_enabled' => false]); // the storage copy needs a quiet table
        $original = self::schemaFingerprint();

        // Deprecated wallet_holds history, copied to balance_holds by the data migration.
        $rows = [['RELEASED', '12.000000000000000000', '0', 'r1'], ['SETTLED', '30.000000000000000000', '30.000000000000000000', 'r2'], ['EXPIRED', '7.123456789012345678', '0', 'r3']];
        foreach ($rows as [$state, $amount, $settled, $ref]) {
            DB::table('wallet_holds')->insert([
                'wallet_id' => $this->walletId, 'user_id' => $this->userId, 'asset_id' => $this->assetId, 'amount' => $amount, 'settled_amount' => $settled,
                'purpose' => 'WITHDRAWAL', 'reference_type' => 'withdraw_request', 'reference_id' => $ref, 'state' => $state,
                'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
            ]);
        }
        $this->assertSame(0, Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]), Artisan::output());
        $summary = fn () => [
            'src' => DB::select('select state, count(*) n, sum(amount) a, sum(settled_amount) s from wallet_holds group by state order by state'),
            'dst' => DB::select("select state, count(*) n, sum(amount) a, sum(settled_amount) s from balance_holds where hold_kind = 'wallet' and source_wallet_hold_id is not null group by state order by state"),
        ];
        $before = $summary();
        $this->assertSame(json_encode($before['src']), json_encode($before['dst']), 'row counts and sums per state match before the rollback');

        // An active hold plus a HOLD_REPAIR record make the rollback UNSAFE.
        config(['fintech.wallet.holds_enabled' => true]);
        $hold = $this->reserve('10.00000000', 'drill-2');
        $record = $this->operationRecord('HOLD_REPAIR');
        $this->assertSame(1, Artisan::call('fintech:migration-rollback-preflight', ['--steps' => self::STEPS]));

        // Drain. A release is not enough: the released row is history that is not a copy of wallet_holds.
        $this->service->release((int) $hold->id, 'drill drain', $this->userId, (string) Str::uuid());
        $record->delete(); // fixture only; production never deletes approval records
        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => self::STEPS]);
        $out = Artisan::output();
        $this->assertSame(1, $exit, 'released history that is not an exact copy still blocks dropping the extension: '.$out);
        $this->assertStringContainsString('not exact copies', $out);

        HoldFixtureBypass::run(fn () => DB::table('balance_holds')->where('id', $hold->id)->delete()); // test-only removal of the drill's own row
        $exit = Artisan::call('fintech:migration-rollback-preflight', ['--steps' => self::STEPS]);
        $out = Artisan::output();
        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('OVERALL: SAFE', $out);

        // Rollback for real.
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => self::STEPS, '--force' => true]), Artisan::output());
        $this->assertNotSame($original, self::schemaFingerprint(), 'the schema really changed');
        $this->assertFalse(Schema::hasColumn('balance_holds', 'hold_kind'));
        $this->assertFalse(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));
        $this->assertStringNotContainsString('HOLD_REPAIR', $this->constraintDef('approval_requests', 'approval_requests_operation_type_check'));
        $this->assertStringNotContainsString('MANUAL_HOLD_RELEASE', $this->constraintDef('approval_requests', 'approval_requests_operation_type_check'));
        $this->assertStringNotContainsString('hold_repair_ambiguous', $this->constraintDef('reconciliation_cases', 'reconciliation_cases_case_type_check'));
        $this->assertSame(3, DB::table('wallet_holds')->count(), 'wallet_holds history is never deleted by a rollback');

        // Re-apply restores the schema exactly.
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertSame($original, self::schemaFingerprint(), 're-apply restores the original schema');
        $this->assertTrue(Schema::hasColumn('balance_holds', 'hold_kind'));

        // Data-migration verification after the drill: restore the copies, verify, and a second run is a no-op.
        config(['fintech.wallet.holds_enabled' => false]);
        $this->assertSame(0, Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]), Artisan::output());
        $after = $summary();
        $this->assertSame(json_encode($after['src']), json_encode($after['dst']));
        $this->assertSame(json_encode($before['dst']), json_encode($after['dst']), 'identical to the state before the rollback');
        $this->assertSame(0, Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]));
        $this->assertStringContainsString('to_copy=0', Artisan::output());
        $this->assertSame(json_encode($before['dst']), json_encode($summary()['dst']));
    }
}
