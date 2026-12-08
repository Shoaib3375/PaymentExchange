<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M03-07 — sequential audit writes maintain uniqueness (single-process happy path).
 *
 * Note: true parallel-connection race tests (the full AT-M03-07 from m03-design.md)
 * require the FE-QA harness with multiple concurrent database connections. This test
 * validates the advisory-lock + MAX(sequence)+1 happy path in sequential calls within
 * one process. It is a smoke test for the per-stream sequence allocator.
 *
 */
#[Group('audit-m03')]
class ConcurrentAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fintech.audit.enabled' => true]);
    }

    /**
     * Write 20 entries to the same stream and assert all (stream_id, sequence) pairs
     * are unique and that sequences are 1..N (monotonically increasing, no gaps).
     */
    public function test_concurrent_writes_to_same_stream_maintain_sequence_uniqueness(): void
    {
        $writer   = app(FinancialAuditWriter::class);
        $streamId = 'withdraw:test-seq-' . bin2hex(random_bytes(4));
        $ids      = [];

        for ($i = 1; $i <= 20; $i++) {
            $ids[] = $writer->write(new FinancialAuditEntry(
                action:     "test.sequential.{$i}",
                entityType: 'App\\Models\\WithdrawRequest',
                entityId:   (string) $i,
                actorId:    1,
                actorType:  'App\\Models\\User',
                afterState: ['step' => $i],
                streamId:   $streamId,
            ));
        }

        $this->assertCount(20, $ids, 'All 20 write calls must return an id.');
        $this->assertSame(array_unique($ids), $ids, 'All returned ids must be unique.');

        // Fetch all entries for this stream ordered by sequence.
        $rows = DB::select(
            'SELECT sequence FROM financial_audit_entries WHERE stream_id = ? ORDER BY sequence ASC',
            [$streamId]
        );

        $this->assertCount(20, $rows, 'All 20 entries must be stored in the DB.');

        $sequences = array_column($rows, 'sequence');

        // All sequences must be unique.
        $this->assertSame(
            array_unique($sequences),
            $sequences,
            'All (stream_id, sequence) pairs must be unique.'
        );

        // Sequences must be a contiguous range 1..20 (no gaps, since the stream is empty at start).
        $expected = range(1, 20);
        $actual   = array_map('intval', $sequences);
        $this->assertSame($expected, $actual,
            'Sequences must be 1..20 for a fresh stream with 20 sequential writes.'
        );
    }
}
