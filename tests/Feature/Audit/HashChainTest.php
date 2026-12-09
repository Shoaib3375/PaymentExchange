<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M03-02 — cryptographic hash-chain integrity.
 *
 * Tests verify:
 *  - Sequential entries chain correctly (prev_hash links).
 *  - A tampered record is detected by fintech:audit-verify.
 *  - Clean data produces exit code 0.
 *
 * Trust limitation note (m03-design.md §B.4):
 *  Hash chaining does NOT prevent a privileged DBA from rewriting history.
 *  The trigger-bypass technique used in test_tampered_record_detected_by_verify_command
 *  simulates a privileged DBA attack using DISABLE TRIGGER ALL — this is documented as
 *  the known superuser-bypass gap. No production code uses DISABLE TRIGGER.
 *
 */
#[Group('audit-m03')]
class HashChainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fintech.audit.enabled' => true]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function writeEntry(FinancialAuditWriter $writer, string $streamId, string $suffix = ''): int
    {
        return $writer->write(new FinancialAuditEntry(
            action:     'test.chain' . $suffix,
            entityType: 'App\\Models\\WithdrawRequest',
            entityId:   (string) random_int(1, 999999),
            actorId:    1,
            actorType:  'App\\Models\\User',
            afterState: ['status' => 'pending'],
            streamId:   $streamId,
        ));
    }

    private function fetchEntry(int $id): object
    {
        return DB::selectOne('SELECT * FROM financial_audit_entries WHERE id = ?', [$id]);
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    /**
     * AT-M03-02a: entries in a stream link correctly.
     *
     * - Entry 1: prev_hash = 64 zeros.
     * - Entry 2: prev_hash = entry 1's entry_hash.
     * - Entry 3: prev_hash = entry 2's entry_hash.
     * - Each entry_hash matches a fresh computation from stored fields.
     */
    public function test_sequential_records_chain_correctly(): void
    {
        $writer   = app(FinancialAuditWriter::class);
        $streamId = 'withdraw:test-chain-' . bin2hex(random_bytes(4));

        $id1 = $this->writeEntry($writer, $streamId, '_1');
        $id2 = $this->writeEntry($writer, $streamId, '_2');
        $id3 = $this->writeEntry($writer, $streamId, '_3');

        $e1 = $this->fetchEntry($id1);
        $e2 = $this->fetchEntry($id2);
        $e3 = $this->fetchEntry($id3);

        // First entry: prev_hash must be 64 zeros.
        $this->assertSame(str_repeat('0', 64), $e1->prev_hash, 'Entry 1 prev_hash must be 64 zeros.');

        // Chain links.
        $this->assertSame($e1->entry_hash, $e2->prev_hash, 'Entry 2 prev_hash must equal entry 1 entry_hash.');
        $this->assertSame($e2->entry_hash, $e3->prev_hash, 'Entry 3 prev_hash must equal entry 2 entry_hash.');

        // Recompute hashes and verify they match the stored values.
        // The writer uses id=0 as a placeholder during hash computation (see FinancialAuditWriter).
        foreach ([$e1, $e2, $e3] as $entry) {
            $recomputed = $writer->computeHash($this->buildHashFields($entry));
            $this->assertSame(
                $entry->entry_hash,
                $recomputed,
                "entry_hash mismatch for sequence {$entry->sequence}."
            );
        }
    }

    /**
     * AT-M03-02b: a tampered record is detected by fintech:audit-verify.
     *
     * Disabling triggers simulates a privileged DBA attack (the known superuser-bypass gap).
     * This is intentional and documented — not a production code path.
     * See m03-design.md §B.4.
     */
    public function test_tampered_record_detected_by_verify_command(): void
    {
        $writer   = app(FinancialAuditWriter::class);
        $streamId = 'withdraw:test-tamper-' . bin2hex(random_bytes(4));

        $id1 = $this->writeEntry($writer, $streamId, '_t1');
        $id2 = $this->writeEntry($writer, $streamId, '_t2');

        // Simulate a privileged DBA attack:
        // 1. Disable immutability triggers (session_replication_role = replica also works;
        //    DISABLE TRIGGER ALL is simpler for a test savepoint).
        // 2. Corrupt the stored entry_hash of the first entry.
        // 3. Re-enable triggers.
        // This is the documented DBA-bypass gap. No production code does this.
        DB::statement('ALTER TABLE financial_audit_entries DISABLE TRIGGER ALL');
        DB::statement(
            "UPDATE financial_audit_entries SET entry_hash = ? WHERE id = ?",
            [str_repeat('a', 64), $id1]
        );
        DB::statement('ALTER TABLE financial_audit_entries ENABLE TRIGGER ALL');

        $exitCode = Artisan::call('fintech:audit-verify', ['--stream' => $streamId]);

        $this->assertSame(1, $exitCode, 'audit-verify must exit 1 when chain is broken.');
    }

    /**
     * AT-M03-02c: clean data exits 0.
     */
    public function test_verify_command_exits_zero_on_clean_data(): void
    {
        $writer   = app(FinancialAuditWriter::class);
        $streamId = 'withdraw:test-clean-' . bin2hex(random_bytes(4));

        $this->writeEntry($writer, $streamId, '_c1');
        $this->writeEntry($writer, $streamId, '_c2');
        $this->writeEntry($writer, $streamId, '_c3');

        $exitCode = Artisan::call('fintech:audit-verify', ['--stream' => $streamId]);

        $this->assertSame(0, $exitCode, 'audit-verify must exit 0 on clean data.');
    }

    // ── Hash recomputation helper (mirrors AuditVerify::recomputeHash) ────────

    /**
     * Build the canonical hash input fields from a stored DB row.
     * Uses id=0 as placeholder, matching the FinancialAuditWriter insert-time convention.
     *
     * @param  object  $entry  stdClass row from DB::selectOne
     * @return array<string,mixed>
     */
    private function buildHashFields(object $entry): array
    {
        $beforeState = $entry->before_state !== null ? json_decode($entry->before_state, true) : null;
        $afterState  = $entry->after_state  !== null ? json_decode($entry->after_state,  true) : null;

        $createdAt = \Carbon\Carbon::parse($entry->created_at)->format('Y-m-d\TH:i:s.u\Z');

        return [
            'action'                 => $entry->action,
            'actor_id'               => $entry->actor_id === null ? 'null' : (string) $entry->actor_id,
            'actor_type'             => $entry->actor_type ?? 'null',
            'after_state'            => $afterState  ?? 'null',
            'approval_reference'     => $entry->approval_reference ?? 'null',
            'before_state'           => $beforeState ?? 'null',
            'correlation_id'         => $entry->correlation_id ?? 'null',
            'created_at'             => $createdAt,
            'entity_id'              => $entry->entity_id,
            'entity_type'            => $entry->entity_type,
            'id'                     => '0',
            'prev_hash'              => $entry->prev_hash,
            'reason'                 => $entry->reason ?? 'null',
            'related_transaction_id' => $entry->related_transaction_id ?? 'null',
            'request_id'             => $entry->request_id ?? 'null',
            'sequence'               => (string) (int) $entry->sequence,
            'source_ip'              => $entry->source_ip ?? 'null',
            'stream_id'              => $entry->stream_id,
        ];
    }
}
