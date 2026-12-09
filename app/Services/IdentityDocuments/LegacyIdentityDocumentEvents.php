<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writer for the append-only guest_document_events table. Counts and hashed identifiers only, no PII.
 * A write failure never breaks the caller when $swallow is true (used on request paths).
 */
final class LegacyIdentityDocumentEvents
{
    public function record(string $tool, string $event, string $mode, ?string $subjectHash = null, array $summary = [], ?int $actorId = null, bool $swallow = false): void
    {
        try {
            DB::table('guest_document_events')->insert([
                'tool' => $tool,
                'event' => $event,
                'mode' => $mode,
                'subject_hash' => $subjectHash,
                'actor_id' => $actorId,
                'summary' => $summary === [] ? null : json_encode($summary, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            if (! $swallow) {
                throw $e;
            }
        }
    }

    /** Hashed subject ids that already have the given event (used to skip already-processed files). */
    public function subjectsWith(string $tool, string $event): array
    {
        return DB::table('guest_document_events')->where('tool', $tool)->where('event', $event)
            ->whereNotNull('subject_hash')->pluck('subject_hash')->all();
    }
}
