<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\FinancialAuditWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * fintech:audit-verify — Verify the cryptographic hash chain of a stream.
 *
 * Usage:
 *   php artisan fintech:audit-verify --stream=withdraw:2026-11
 *   php artisan fintech:audit-verify --stream=withdraw:2026-11 --from=2026-11-01 --to=2026-11-30
 *   php artisan fintech:audit-verify --stream=withdraw:2026-11 --report-path=/tmp/report.json
 *
 * Exit codes:
 *   0 — no chain breaks found
 *   1 — one or more chain breaks found
 *
 * Trust limitation:
 *   Hash chaining does NOT prevent a privileged DBA from rewriting history.
 *   A superuser can set session_replication_role = replica, disable triggers,
 *   delete and re-insert rows, and re-compute all hashes. This command detects
 *   accidental corruption or software bugs, not deliberate superuser tampering.
 *   External signed checkpoints (audit_checkpoints table, Q11) are the
 *   production mitigation for the DBA-bypass gap.
 *
 * @see App\Domain\Audit\FinancialAuditWriter  for hash computation details.
 */
final class AuditVerify extends Command
{
    protected $signature = 'fintech:audit-verify
        {--stream= : Stream ID to verify (required)}
        {--from=   : Start date (inclusive), e.g. 2026-11-01}
        {--to=     : End date (inclusive), e.g. 2026-11-30}
        {--report-path= : Optional file path to write JSON report}';

    protected $description = 'Verify the cryptographic hash chain of a financial_audit_entries stream.';

    public function __construct(
        private readonly FinancialAuditWriter $hashHelper,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $streamId = $this->option('stream');
        if (empty($streamId)) {
            $this->error('--stream is required.');
            return self::FAILURE;
        }

        // ── Build query ───────────────────────────────────────────────────────
        $query = DB::table('financial_audit_entries')
            ->where('stream_id', $streamId)
            ->orderBy('sequence');

        if ($from = $this->option('from')) {
            $query->where('created_at', '>=', $from);
        }
        if ($to = $this->option('to')) {
            $query->where('created_at', '<=', $to . ' 23:59:59');
        }

        $entries = $query->get();
        $total   = $entries->count();

        if ($total === 0) {
            $this->info("Stream [{$streamId}]: no entries found.");
            $this->writeReport($streamId, 0, [], $this->option('report-path'));
            return self::SUCCESS;
        }

        // ── Verify chain ──────────────────────────────────────────────────────
        $breaks        = [];
        $expectedPrev  = str_repeat('0', 64); // first entry must have all-zero prev_hash

        foreach ($entries as $entry) {
            $prevHashOk = ($entry->prev_hash === $expectedPrev);

            // Recompute hash using stored fields (excluding entry_hash).
            // The id=0 placeholder matches what FinancialAuditWriter used at insert time.
            $recomputed = $this->recomputeHash($entry);
            $hashOk     = ($recomputed === $entry->entry_hash);

            if (! $hashOk || ! $prevHashOk) {
                $breaks[] = [
                    'sequence'      => (int) $entry->sequence,
                    'expected_hash' => $recomputed,
                    'stored_hash'   => $entry->entry_hash,
                    'prev_hash_ok'  => $prevHashOk,
                ];
            }

            // Advance expected prev for next entry.
            $expectedPrev = $entry->entry_hash;
        }

        // ── Output ────────────────────────────────────────────────────────────
        $breakCount = count($breaks);

        if ($breakCount === 0) {
            $this->info("Stream [{$streamId}]: {$total} entries — OK (no breaks).");
        } else {
            $this->error("Stream [{$streamId}]: {$total} entries — {$breakCount} break(s) found.");
            $this->error("First break at sequence: {$breaks[0]['sequence']}.");
        }

        $this->writeReport($streamId, $total, $breaks, $this->option('report-path'));

        return $breakCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Recompute the entry_hash for a stored entry row.
     *
     * Uses id=0 as the placeholder, matching the FinancialAuditWriter insert-time
     * convention (the real id is not known until after the INSERT returns).
     *
     * @param  object  $entry  stdClass row from DB::table()->get()
     * @return string  64-char lowercase hex SHA-256
     */
    private function recomputeHash(object $entry): string
    {
        // Decode JSONB columns (PostgreSQL returns JSON strings via PDO).
        $beforeState = $entry->before_state !== null ? json_decode($entry->before_state, true) : null;
        $afterState  = $entry->after_state  !== null ? json_decode($entry->after_state,  true) : null;

        // Format created_at as the writer does.
        $createdAt = \Carbon\Carbon::parse($entry->created_at)->format('Y-m-d\TH:i:s.u\Z');

        $fields = [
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
            'id'                     => '0',   // placeholder matching writer convention
            'prev_hash'              => $entry->prev_hash,
            'reason'                 => $entry->reason ?? 'null',
            'related_transaction_id' => $entry->related_transaction_id ?? 'null',
            'request_id'             => $entry->request_id ?? 'null',
            'sequence'               => (string) (int) $entry->sequence,
            'source_ip'              => $entry->source_ip ?? 'null',
            'stream_id'              => $entry->stream_id,
        ];

        return $this->hashHelper->computeHash($fields);
    }

    /**
     * Write a JSON report to the given path, or skip if path is null/empty.
     *
     * @param  array<int,array<string,mixed>>  $breaks
     */
    private function writeReport(
        string  $streamId,
        int     $total,
        array   $breaks,
        ?string $path,
    ): void {
        if (empty($path)) {
            return;
        }

        $report = json_encode([
            'stream_id'     => $streamId,
            'total_entries' => $total,
            'breaks'        => $breaks,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        file_put_contents($path, $report);
        $this->line("Report written to: {$path}");
    }
}
