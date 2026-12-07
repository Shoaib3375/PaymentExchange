<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

use Illuminate\Support\Facades\DB;

/**
 * The ONLY writer of monitoring_audit_entries (append-only, hash-chained, stream monitoring:YYYY-MM).
 *
 * Same chain design as FE-M03 (per-stream advisory lock, MAX(sequence)+1, prev_hash, sha256 of the
 * canonical entry) but a separate table and writer, independent of fintech.audit.enabled and never read
 * by the investigation API (decision D-09). It does not write financial_audit_entries.
 *
 * Callers pass opaque ids and state snapshots without PII. A human decision reason is free text typed
 * by a reviewer; reviewers must not enter personal data (documented in the build notes).
 */
final class MonitoringAuditWriter
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function write(
        string $action,
        string $entityType,
        string $entityId,
        ?int $actorId = null,
        ?string $actorType = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?string $correlationId = null,
    ): int {
        $run = fn (): int => $this->doWrite($action, $entityType, $entityId, $actorId, $actorType, $before, $after, $reason, $correlationId);

        return DB::transactionLevel() === 0 ? DB::transaction($run) : $run();
    }

    private function doWrite(
        string $action,
        string $entityType,
        string $entityId,
        ?int $actorId,
        ?string $actorType,
        ?array $before,
        ?array $after,
        ?string $reason,
        ?string $correlationId,
    ): int {
        $stream = 'monitoring:'.now()->format('Y-m');
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['mae_stream:'.$stream]);

        $next = DB::selectOne('SELECT COALESCE(MAX(sequence), 0) + 1 AS n FROM monitoring_audit_entries WHERE stream_id = ?', [$stream]);
        $sequence = (int) $next->n;
        $prev = DB::selectOne('SELECT entry_hash FROM monitoring_audit_entries WHERE stream_id = ? ORDER BY sequence DESC LIMIT 1', [$stream]);
        $prevHash = $prev ? (string) $prev->entry_hash : str_repeat('0', 64);

        $createdAt = now()->format('Y-m-d\TH:i:s.u\Z');
        $rulesetHash = MonitoringConfig::rulesetHash();

        $entryHash = self::computeHash([
            'action' => $action,
            'actor_id' => $actorId,
            'actor_type' => $actorType,
            'after_state' => $after,
            'before_state' => $before,
            'correlation_id' => $correlationId,
            'created_at' => $createdAt,
            'entity_id' => $entityId,
            'entity_type' => $entityType,
            'prev_hash' => $prevHash,
            'reason' => $reason,
            'ruleset_hash' => $rulesetHash,
            'ruleset_version' => MonitoringConfig::RULESET_VERSION,
            'sequence' => $sequence,
            'stream_id' => $stream,
        ]);

        $row = DB::selectOne(<<<'SQL'
INSERT INTO monitoring_audit_entries (
    stream_id, sequence, prev_hash, entry_hash, actor_id, actor_type,
    action, entity_type, entity_id, before_state, after_state, reason,
    correlation_id, ruleset_version, ruleset_hash, created_at
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?::timestamptz)
RETURNING id
SQL, [
            $stream, $sequence, $prevHash, $entryHash, $actorId, $actorType,
            $action, $entityType, $entityId,
            $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $reason, $correlationId, MonitoringConfig::RULESET_VERSION, $rulesetHash, $createdAt,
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
            if (array_keys($value) !== range(0, count($value) - 1)) {
                ksort($value);
            }

            return array_map(fn ($v) => self::canonical($v), $value);
        }

        return (string) $value;
    }
}
