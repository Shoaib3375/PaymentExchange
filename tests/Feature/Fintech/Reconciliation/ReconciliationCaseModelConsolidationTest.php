<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\Fintech\ReconciliationCase as FintechCase;
use App\Models\Fintech\ReconciliationRun as FintechRun;
use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1 hardening, item 6: App\Models\Fintech\ReconciliationCase is a thin
 * deprecated subclass of the canonical model. The DB CHECK constraints only
 * allow lowercase severity/status, so both classes must agree on lowercase.
 */
class ReconciliationCaseModelConsolidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_fintech_model_extends_canonical_and_shares_table(): void
    {
        $this->assertTrue(is_subclass_of(FintechCase::class, ReconciliationCase::class));
        $this->assertSame('reconciliation_cases', (new FintechCase())->getTable());
        $this->assertSame('reconciliation_cases', (new ReconciliationCase())->getTable());
    }

    public function test_severity_and_status_constants_are_lowercase_and_identical(): void
    {
        foreach (['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'] as $level) {
            $this->assertSame(
                constant(ReconciliationCase::class . '::SEVERITY_' . $level),
                constant(FintechCase::class . '::SEVERITY_' . $level),
            );
            $this->assertSame(strtolower($level), constant(FintechCase::class . '::SEVERITY_' . $level));
        }

        foreach (['OPEN', 'INVESTIGATING', 'RESOLVED'] as $status) {
            $this->assertSame(strtolower($status), constant(FintechCase::class . '::STATUS_' . $status));
        }

        $this->assertSame(ReconciliationCase::OPEN_STATUSES, FintechCase::OPEN_STATUSES);
        $this->assertSame('MISSING_INTERNAL', FintechCase::TYPE_MISSING_INTERNAL);
    }

    public function test_case_written_via_fintech_model_is_visible_to_canonical_model(): void
    {
        $run = ReconciliationRun::factory()->create();

        $case = FintechCase::create([
            'reconciliation_run_id' => $run->id,
            'case_type'             => FintechCase::TYPE_MISSING_INTERNAL,
            'severity'              => FintechCase::SEVERITY_CRITICAL,
            'status'                => FintechCase::STATUS_OPEN,
            'description'           => 'consolidation check',
        ]);

        $this->assertNotEmpty($case->uuid);
        $this->assertNotNull($case->opened_at);
        $this->assertSame('critical', DB::table('reconciliation_cases')->where('id', $case->id)->value('severity'));
        $this->assertSame('open', DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));

        $canonical = ReconciliationCase::critical()->open()->find($case->id);
        $this->assertNotNull($canonical);
        $this->assertTrue($canonical->isCritical());

        $viaRun = FintechRun::find($run->id)->cases;
        $this->assertCount(1, $viaRun);
        $this->assertInstanceOf(FintechCase::class, $viaRun->first());
        $this->assertTrue($viaRun->first()->isHighOrAbove());
    }
}
