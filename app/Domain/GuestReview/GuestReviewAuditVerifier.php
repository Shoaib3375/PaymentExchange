<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Verifies the guest_review_audit_entries hash chain: per stream the sequence is contiguous from 1, every
 * prev_hash equals the previous entry_hash, and every entry_hash matches a recomputation from the stored fields.
 * Read-only. The same algorithm can verify monitoring_audit_entries later (same canonical hash function).
 */
final class GuestReviewAuditVerifier
{
    /** @return array{ok: bool, streams: int, entries: int, errors: list<string>} */
    public function verify(): array
    {
        $errors = [];
        $entries = 0;
        $streams = DB::table('guest_review_audit_entries')->distinct()->orderBy('stream_id')->pluck('stream_id');

        foreach ($streams as $stream) {
            $expectedSeq = 1;
            $prevHash = str_repeat('0', 64);

            foreach (DB::table('guest_review_audit_entries')->where('stream_id', $stream)->orderBy('sequence')->cursor() as $row) {
                $entries++;
                if ((int) $row->sequence !== $expectedSeq) {
                    $errors[] = "{$stream}: sequence gap, expected {$expectedSeq} got {$row->sequence}";
                    $expectedSeq = (int) $row->sequence;
                }
                if (trim((string) $row->prev_hash) !== $prevHash) {
                    $errors[] = "{$stream}#{$row->sequence}: prev_hash does not match the previous entry";
                }

                $metadata = $row->metadata === null ? null : json_decode((string) $row->metadata, true);
                $expected = GuestReviewAuditWriter::computeHash([
                    'action' => $row->action,
                    'actor_id' => $row->actor_id === null ? null : (int) $row->actor_id,
                    'actor_role' => $row->actor_role,
                    'case_id' => $row->case_id === null ? null : (int) $row->case_id,
                    'created_at' => Carbon::parse((string) $row->created_at)->setTimezone((string) config('app.timezone'))->format('Y-m-d\TH:i:s.u\Z'),
                    'from_state' => $row->from_state,
                    'metadata' => $metadata,
                    'order_uuid' => $row->order_uuid,
                    'prev_hash' => trim((string) $row->prev_hash),
                    'reason_code' => $row->reason_code,
                    'sequence' => (int) $row->sequence,
                    'stream_id' => $row->stream_id,
                    'to_state' => $row->to_state,
                ]);
                if (! hash_equals($expected, trim((string) $row->entry_hash))) {
                    $errors[] = "{$stream}#{$row->sequence}: entry_hash does not match the stored fields";
                }

                $prevHash = trim((string) $row->entry_hash);
                $expectedSeq++;
            }
        }

        return ['ok' => $errors === [], 'streams' => $streams->count(), 'entries' => $entries, 'errors' => $errors];
    }
}
