<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\ReconciliationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migration 2027_01_22_000001_extend_reconciliation_cases_status_check.
 */
class ReconciliationStatusCheckMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_STATUSES = ['awaiting_provider', 'awaiting_approval', 'rejected', 'escalated'];

    private function migration(): object
    {
        return require database_path('migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php');
    }

    private function insertCase(string $status): void
    {
        DB::table('reconciliation_cases')->insert([
            'uuid'                  => (string) \Illuminate\Support\Str::uuid(),
            'reconciliation_run_id' => ReconciliationRun::factory()->create()->id,
            'case_type'             => 'MISSING_INTERNAL',
            'severity'              => 'low',
            'status'                => $status,
            'description'           => 'migration test',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);
    }

    private function constraintDef(): string
    {
        return (string) DB::scalar(
            "select pg_get_constraintdef(oid) from pg_constraint where conname = 'reconciliation_cases_status_check'"
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-only CHECK constraint.');
        }
    }

    public function test_up_allows_new_statuses_and_keeps_legacy_ones(): void
    {
        foreach (array_merge(['open', 'investigating', 'action_required', 'resolved', 'auto_resolved'], self::NEW_STATUSES) as $s) {
            $this->insertCase($s);
        }

        $this->assertSame(9, DB::table('reconciliation_cases')->count());
    }

    public function test_values_outside_the_list_are_still_rejected(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::transaction(fn () => $this->insertCase('ESCALATED'));
    }

    public function test_down_succeeds_when_no_row_uses_new_statuses_and_restores_old_check(): void
    {
        $this->insertCase('open');

        $this->migration()->down();

        $this->assertStringNotContainsString('awaiting_provider', $this->constraintDef());
        $this->assertStringContainsString('auto_resolved', $this->constraintDef());
        $this->assertSame(1, DB::table('reconciliation_cases')->count());

        // Old constraint now rejects a new status.
        DB::beginTransaction();
        try {
            $this->insertCase('rejected');
            $this->fail('Legacy constraint should reject rejected');
        } catch (\Illuminate\Database\QueryException) {
            $this->addToAssertionCount(1);
        } finally {
            DB::rollBack();
        }
    }

    public function test_down_refuses_when_rows_use_new_statuses_and_changes_nothing(): void
    {
        foreach (self::NEW_STATUSES as $s) {
            $this->insertCase($s);
        }
        $before = $this->constraintDef();

        try {
            $this->migration()->down();
            $this->fail('down() must refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('4 row(s)', $e->getMessage());
            $this->assertStringContainsString('no data was changed', $e->getMessage());
        }

        $this->assertSame($before, $this->constraintDef());
        $this->assertSame(4, DB::table('reconciliation_cases')->count());
    }

    public function test_up_and_down_are_idempotent(): void
    {
        $m = $this->migration();

        $m->up();
        $m->up();
        $this->assertStringContainsString('escalated', $this->constraintDef());

        $m->down();
        $m->down();
        $this->assertStringNotContainsString('escalated', $this->constraintDef());

        $m->up();
        $this->assertStringContainsString('awaiting_approval', $this->constraintDef());
        $this->insertCase('awaiting_approval');
    }
}
