<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use Illuminate\Support\Facades\DB;

/**
 * The ONLY writer of guest_review_audit_entries (append-only, hash-chained, stream guest_review:YYYY-MM).
 *
 * Same chain design as MonitoringAuditWriter (per-stream advisory lock, MAX(sequence)+1, prev_hash, sha256
 * of the canonical entry) but a separate table, so the FE-M03 writer keeps its guest guard.
 * Callers pass the order uuid, actor id, role, state codes and a metadata array of codes and hashes. No PII.
 */
final class GuestReviewAuditWriter
{
    /** @param  array<string, mixed>|null  $metadata */
    public function write(
        string $action,
        string $orderUuid,
        ?int $actorId = null,
        ?string $actorRole = null,
        ?int $caseId = null,
        ?string $fromState = null,
        ?string $toState = null,
        ?string $reasonCode = null,
        ?array $metadata = null,
    ): int {
        $run = fn (): int => $this->doWrite($action, $orderUuid, $actorId, $actorRole, $caseId, $fromState, $toState, $reasonCode, $metadata);

        return DB::transactionLevel() === 0 ? DB::transaction($run) : $run();
    }

    private function doWrite(
        string $action,
        string $orderUuid,
        ?int $actorId,
        ?string $actorRole,
        ?int $caseId,
        ?string $fromState,
        ?string $toState,
        ?string $reasonCode,
        ?array $metadata,
    ): int {
        $stream = 'guest_review:'.now()->format('Y-m');
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['grae_stream:'.$stream]);

        $next = DB::selectOne('SELECT COALESCE(MAX(sequence), 0) + 1 AS n FROM guest_review_audit_entries WHERE stream_id = ?', [$stream]);
        $sequence = (int) $next->n;
        $prev = DB::selectOne('SELECT entry_hash FROM guest_review_audit_entries WHERE stream_id = ? ORDER BY sequence DESC LIMIT 1', [$stream]);
        $prevHash = $prev ? (string) $prev->entry_hash : str_repeat('0', 64);

        $createdAt = now()->format('Y-m-d\TH:i:s.u\Z');

        $entryHash = self::computeHash([
            'action' => $action,
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'case_id' => $caseId,
            'created_at' => $createdAt,
            'from_state' => $fromState,
            'metadata' => $metadata,
            'order_uuid' => $orderUuid,
            'prev_hash' => $prevHash,
            'reason_code' => $reasonCode,
            'sequence' => $sequence,
            'stream_id' => $stream,
            'to_state' => $toState,
        ]);

        $row = DB::selectOne(<<<'SQL'
INSERT INTO guest_review_audit_entries (
    stream_id, sequence, prev_hash, entry_hash, actor_id, actor_role,
    action, order_uuid, case_id, from_state, to_state, reason_code, metadata, created_at
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::timestamptz)
RETURNING id
SQL, [
            $stream, $sequence, $prevHash, $entryHash, $actorId, $actorRole,
            $action, $orderUuid, $caseId, $fromState, $toState, $reasonCode,
            $metadata === null ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $createdAt,
        ]);

        return (int) $row->id;
    }

    /** @param  array<string, mixed>  $fields */
    public static function computeHash(array $fields): string
    {
        ksort($fields);

        return hash('sha256', (string) json_encode(self::canonical($fields), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
                ksort($value);
            }

            return array_map(fn ($v) => self::canonical($v), $value);
        }

        return (string) $value;
    }
}
