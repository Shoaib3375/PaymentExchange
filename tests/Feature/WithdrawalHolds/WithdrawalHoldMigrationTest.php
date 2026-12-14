<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\ApprovalRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Additive, idempotent migrations with refusing down(). PostgreSQL DDL is transactional, so every
 * up()/down() here runs inside the test transaction and is rolled back with it.
 */
#[Group('withdrawal-holds')]
class WithdrawalHoldMigrationTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private const MARKER = '2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests.php';

    private const OPTYPE = '2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release.php';

    private function migration(string $file): Migration
    {
        return require database_path('migrations/'.$file);
    }

    public function test_marker_migration_pretend_sql_is_additive_and_idempotent(): void
    {
        $queries = DB::pretend(fn () => $this->migration(self::MARKER)->up());
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString('ADD COLUMN IF NOT EXISTS funds_reserved_at timestamptz NULL', $sql);
        $this->assertStringContainsString('CREATE INDEX IF NOT EXISTS', $sql);
        $this->assertStringNotContainsString('DROP', $sql);
        $this->assertStringNotContainsString('DEFAULT', $sql, 'no default: metadata-only add, existing rows stay NULL (legacy)');
    }

    public function test_marker_migration_applies_twice_rolls_back_when_clean_and_reapplies(): void
    {
        $m = $this->migration(self::MARKER);
        $m->up();
        $m->up(); // idempotent
        $this->assertTrue(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));

        $m->down();
        $this->assertFalse(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));

        $m->up();
        $this->assertTrue(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));
    }

    public function test_marker_rollback_refuses_while_a_hold_backed_pending_withdrawal_exists(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        $this->assertNotNull($w->fresh()->funds_reserved_at);

        try {
            $this->migration(self::MARKER)->down();
            $this->fail('down() must refuse while a hold-backed pending withdrawal exists');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('hold-backed', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));
    }

    public function test_marker_rollback_refuses_while_an_active_withdrawal_hold_exists_even_if_terminal(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $w = $this->submitOk($user, $currency, '10.00000000');
        DB::table('withdraw_requests')->where('id', $w->id)->update(['status' => 'rejected']);

        try {
            $this->migration(self::MARKER)->down();
            $this->fail('down() must refuse while an active withdrawal hold exists');
        } catch (RuntimeException $e) {
            // Phase 2B-1 step 3: the refusal now comes from the shared PhaseTwoRollbackGuard ("active wallet hold(s)").
            $this->assertStringContainsString('active wallet hold', $e->getMessage());
        }

        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('reference_key', (string) $w->id)->update(['state' => 'RELEASED']));
        $this->migration(self::MARKER)->down(); // now allowed
        $this->assertFalse(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));
        $this->migration(self::MARKER)->up();
    }

    public function test_operation_type_migration_pretend_sql_and_constraint_behaviour(): void
    {
        $queries = DB::pretend(fn () => $this->migration(self::OPTYPE)->up());
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString('DROP CONSTRAINT IF EXISTS approval_requests_operation_type_check', $sql);
        $this->assertStringContainsString("'MANUAL_HOLD_RELEASE'", $sql);
        $this->assertStringContainsString("'LARGE_WITHDRAWAL'", $sql, 'existing values preserved');

        $m = $this->migration(self::OPTYPE);
        $m->up(); // idempotent re-apply
        $maker = $this->makeAdmin();
        $make = fn (string $type) => ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => $type, 'status' => 'PENDING', 'maker_id' => $maker->id,
            'payload' => ['x' => 1], 'requires_step_up' => false, 'expires_at' => now()->addHour(),
        ]);

        $row = $make('MANUAL_HOLD_RELEASE');
        $this->assertSame('MANUAL_HOLD_RELEASE', $row->fresh()->operation_type);

        try {
            $m->down();
            $this->fail('down() must refuse while MANUAL_HOLD_RELEASE rows exist');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('MANUAL_HOLD_RELEASE', $e->getMessage());
        }

        $row->delete();
        $m->down();
        $threw = false;
        try {
            DB::transaction(fn () => $make('MANUAL_HOLD_RELEASE'));
        } catch (QueryException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'after rollback the constraint refuses the new type again');
        $this->assertSame('LARGE_WITHDRAWAL', $make('LARGE_WITHDRAWAL')->fresh()->operation_type);

        $m->up(); // re-apply
        $this->assertSame('MANUAL_HOLD_RELEASE', $make('MANUAL_HOLD_RELEASE')->fresh()->operation_type);
    }

    public function test_no_new_reservation_table_and_balance_holds_untouched(): void
    {
        $migrations = glob(database_path('migrations/2027_06_01_*.php'));
        $this->assertCount(2, $migrations);
        foreach ($migrations as $file) {
            $src = (string) file_get_contents($file);
            $this->assertStringNotContainsString('Schema::create', $src);
            $this->assertStringNotContainsString('balance_holds', $src);
            $this->assertStringNotContainsString('wallet_holds', str_contains($file, '000002') ? $src : '');
        }
    }
}
