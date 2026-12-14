<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Exceptions\Fintech\AuditUnavailableException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * The ONLY writer of financial_audit_entries.
 *
 * Design (m03-design.md §G.1, §B):
 *   - Accepts a FinancialAuditEntry DTO.
 *   - Acquires a per-stream PostgreSQL advisory lock (transaction-scoped) so
 *     that concurrent writes to the same stream serialise without a table lock.
 *   - Allocates the next sequence number via MAX(sequence)+1 under the lock.
 *   - Loads the prev_hash from the latest entry in the stream.
 *   - Computes canonical JSON (all fields except entry_hash, keys ksorted) and
 *     SHA-256 to produce entry_hash.
 *   - Inserts the row via a raw DB statement (no Eloquent model — avoids
 *     observer loops and event overhead).
 *   - If the caller has an active DB transaction, the writer joins it.
 *     If there is no active transaction, the writer opens its own.
 *
 * Flag guard:
 *   When config('fintech.audit.enabled') is false (default), the writer logs
 *   a debug message and returns 0 without writing. This keeps the entire
 *   observer stack registerable without side effects.
 *
 * PII policy:
 *   This writer never reads or stores PII from the DTO directly. The caller
 *   is responsible for not putting PII into before_state/after_state.
 *   audit_pii_details rows are written separately via writePiiDetail().
 *
 * Trust limitation (m03-design.md §B.4):
 *   Hash chaining does not prevent a privileged DBA from rewriting history
 *   by setting session_replication_role = replica and re-inserting rows.
 *   External signed checkpoints (audit_checkpoints table, Q11) are the
 *   production mitigation.
 */
final class FinancialAuditWriter
{
    /**
     * Write one audit entry.
     *
     * @return int  The new row id, or 0 if the audit flag is off.
     * @throws LogicException  If not supported outside pgsql.
     */
    public function write(FinancialAuditEntry $entry): int
    {
        if (! config('fintech.audit.enabled', false)) {
            Log::debug('FinancialAuditWriter: audit disabled; skipping write.', [
                'action'      => $entry->action,
                'entity_type' => $entry->entityType,
                'entity_id'   => $entry->entityId,
            ]);
            return 0;
        }

        // Phase 2B-3 (O6, fail-closed): with audit on, a write that cannot happen aborts the caller.
        // A non-pgsql connection used to skip silently (fail-open); it now throws AUDIT_UNAVAILABLE.
        if (DB::getDriverName() !== 'pgsql') {
            throw $this->unavailable($entry->action, new LogicException('FinancialAuditWriter supports only pgsql.'));
        }

        $writeCallback = function () use ($entry): int {
            return $this->doWrite($entry);
        };

        // Any failure (SQL error, lock failure, constraint) is wrapped and rethrown, never retried or
        // continued: inside PostgreSQL a failed statement aborts the surrounding transaction, so the
        // only safe reaction is to let the caller's transaction roll back.
        try {
            if (DB::transactionLevel() === 0) {
                return DB::transaction($writeCallback);
            }

            return $writeCallback();
        } catch (AuditUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->unavailable($entry->action, $e);
        }
    }

    /**
     * Structured, PII-free critical log line (the monitoring alert matches the prefix
     * "fintech.audit.unavailable") plus the exception the caller must let propagate.
     */
    private function unavailable(string $action, Throwable $previous): AuditUnavailableException
    {
        Log::critical('fintech.audit.unavailable action='.$action, [
            'action' => $action,
            'error_class' => $previous::class,
        ]);

        return new AuditUnavailableException($action, $previous);
    }

    /**
     * Write a PII detail row linked to a previously written audit entry.
     *
     * Callers invoke this inside the same transaction as write(). The
     * pii_value_encrypted column stores a placeholder '(redacted)' until
     * production encryption is activated (Q10).
     *
     * @return int  The new audit_pii_details row id, or 0 if audit is off.
     */
    public function writePiiDetail(
        int    $auditEntryId,
        string $subjectType,
        int    $subjectId,
        string $piiKey,
        string $piiValuePlaceholder = '(redacted)',
    ): int {
        if (! config('fintech.audit.enabled', false)) {
            return 0;
        }

        try {
            $result = DB::selectOne(<<<'SQL'
INSERT INTO audit_pii_details
    (audit_entry_id, subject_type, subject_id, pii_key, pii_value_encrypted, created_at)
VALUES
    (?, ?, ?, ?, ?, now())
ON CONFLICT (audit_entry_id, subject_type, subject_id, pii_key) DO NOTHING
RETURNING id
SQL, [$auditEntryId, $subjectType, $subjectId, $piiKey, $piiValuePlaceholder]);
        } catch (Throwable $e) {
            throw $this->unavailable('audit_pii_detail', $e);
        }

        return $result ? (int) $result->id : 0;
    }

    // ── Internal ─────────────────────────────────────────────────────────────

    /**
     * Core write logic — must run inside a DB transaction.
     */
    private function doWrite(FinancialAuditEntry $entry): int
    {
        // 1. Acquire per-stream advisory lock (transaction-scoped).
        //    hashtext() is a PostgreSQL built-in that maps a string to int4.
        //    pg_advisory_xact_lock() is released automatically at COMMIT/ROLLBACK.
        DB::statement(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['fae_stream:' . $entry->streamId]
        );

        // 2. Next sequence number.
        $seqRow = DB::selectOne(
            'SELECT COALESCE(MAX(sequence), 0) + 1 AS next_seq FROM financial_audit_entries WHERE stream_id = ?',
            [$entry->streamId]
        );
        $sequence = (int) $seqRow->next_seq;

        // 3. prev_hash — hash of the previous entry in this stream, or 64 zeros.
        $prevRow = DB::selectOne(
            'SELECT entry_hash FROM financial_audit_entries WHERE stream_id = ? ORDER BY sequence DESC LIMIT 1',
            [$entry->streamId]
        );
        $prevHash = $prevRow ? (string) $prevRow->entry_hash : str_repeat('0', 64);

        // 4. created_at — captured now so it is included in the hash.
        $createdAt = now()->format('Y-m-d\TH:i:s.u\Z');

        // 5. Canonical JSON for entry_hash computation.
        //    Fields included: all schema columns except entry_hash itself.
        //    id is not yet known, so we use 0 as a placeholder; the hash is
        //    recomputed by fintech:audit-verify using the stored id, which the
        //    verify command reads back from the DB. We store id=0 during the
        //    hash computation and then immediately set the real id after insert.
        //
        //    NOTE: The verify command must use the same id=0 placeholder when
        //    recomputing. See AuditVerify::recomputeHash().
        $canonicalInput = [
            'action'                 => $entry->action,
            'actor_id'               => $entry->actorId === null ? 'null' : (string) $entry->actorId,
            'actor_type'             => $entry->actorType ?? 'null',
            'after_state'            => $entry->afterState ?? 'null',
            'approval_reference'     => $entry->approvalReference ?? 'null',
            'before_state'           => $entry->beforeState ?? 'null',
            'correlation_id'         => $entry->correlationId ?? 'null',
            'created_at'             => $createdAt,
            'entity_id'              => $entry->entityId,
            'entity_type'            => $entry->entityType,
            'id'                     => '0',   // placeholder — real id not yet known
            'prev_hash'              => $prevHash,
            'reason'                 => $entry->reason ?? 'null',
            'related_transaction_id' => $entry->relatedTransactionId ?? 'null',
            'request_id'             => $entry->requestId ?? 'null',
            'sequence'               => (string) $sequence,
            'source_ip'              => $entry->sourceIp ?? 'null',
            'stream_id'              => $entry->streamId,
        ];

        $entryHash = $this->computeHash($canonicalInput);

        // 6. Insert.
        $row = DB::selectOne(<<<'SQL'
INSERT INTO financial_audit_entries (
    stream_id, sequence, prev_hash, entry_hash,
    actor_id, actor_type,
    action, entity_type, entity_id,
    before_state, after_state,
    reason, source_ip, request_id, correlation_id,
    related_transaction_id, approval_reference,
    created_at
) VALUES (
    ?, ?, ?, ?,
    ?, ?,
    ?, ?, ?,
    ?::jsonb, ?::jsonb,
    ?, ?, ?, ?,
    ?, ?,
    ?::timestamptz
)
RETURNING id
SQL, [
            $entry->streamId,
            $sequence,
            $prevHash,
            $entryHash,
            $entry->actorId,
            $entry->actorType,
            $entry->action,
            $entry->entityType,
            $entry->entityId,
            $entry->beforeState === null ? null : json_encode($entry->beforeState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $entry->afterState  === null ? null : json_encode($entry->afterState,  JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $entry->reason,
            $entry->sourceIp,
            $entry->requestId,
            $entry->correlationId,
            $entry->relatedTransactionId,
            $entry->approvalReference,
            $createdAt,
        ]);

        return (int) $row->id;
    }

    /**
     * Compute SHA-256 of the canonical serialisation.
     *
     * Canonical rules (m03-design.md §B.1):
     *   1. Keys sorted lexicographically (ksort on the input array before call).
     *   2. All scalar values are strings; nulls are the string "null".
     *   3. Arrays/objects are recursively canonicalised.
     *   4. JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES.
     *   5. entry_hash is excluded from the input (the caller never passes it).
     *
     * @param  array<string,mixed>  $fields  Pre-sorted array of fields.
     * @return string  64-char lowercase hex SHA-256.
     */
    public function computeHash(array $fields): string
    {
        ksort($fields);
        $canonical = $this->canonicalise($fields);
        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash('sha256', $json);
    }

    /**
     * Recursively canonicalise a value for hashing.
     *
     * - Arrays with string keys: ksort, recurse on values.
     * - Arrays with integer keys: preserve order, recurse on values.
     * - null, bool, int, float → string representation.
     * - string → kept as string.
     */
    private function canonicalise(mixed $value): mixed
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            // Floats must not appear in audit entries (money is always strings).
            // Cast defensively to avoid silent precision loss.
            return rtrim(rtrim(number_format($value, 18, '.', ''), '0'), '.');
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            // Check if it is an associative array (string keys) or a list.
            $isAssoc = array_keys($value) !== range(0, count($value) - 1);
            if ($isAssoc) {
                ksort($value);
            }
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->canonicalise($v);
            }
            return $result;
        }

        // Objects (e.g. stdClass from JSON decode) — convert to array first.
        if (is_object($value)) {
            return $this->canonicalise((array) $value);
        }

        return (string) $value;
    }
}
