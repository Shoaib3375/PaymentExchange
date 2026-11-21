<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * PII redaction service for audit_pii_details rows.
 *
 * Rules (m03-design.md §C.3):
 *   - Redaction sets redacted_at and redacted_by on audit_pii_details rows.
 *   - Replaces pii_value_encrypted with '[REDACTED]'.
 *   - NEVER deletes or modifies any financial_audit_entries row.
 *   - Writes a financial_audit_entries row recording the redaction itself
 *     (stream: config:YYYY-MM, action: audit_pii_redacted).
 *
 * This is a stub implementation. The full implementation depends on:
 *   - Q10: encryption key scheme decision (counsel).
 *   - Q13: owner approval for scrubbing existing rows.
 *
 * SHADOW-ONLY: no live flow calls this until config('fintech.audit.enabled')
 * is true and the redaction workflow is activated.
 */
final class FinancialAuditRedactionService
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    /**
     * Redact all PII detail rows for a given audit entry.
     *
     * @param  int     $entryId     The financial_audit_entries.id to redact PII for.
     * @param  string  $reason      Why the PII is being redacted (e.g. 'gdpr_erasure').
     * @param  int     $redactedBy  User id performing the redaction.
     * @throws RuntimeException  If the audit entry does not exist.
     */
    public function redact(int $entryId, string $reason, int $redactedBy): void
    {
        DB::transaction(function () use ($entryId, $reason, $redactedBy): void {
            // Verify the audit entry exists (must not create orphan PII redaction records).
            $exists = DB::selectOne(
                'SELECT id FROM financial_audit_entries WHERE id = ?',
                [$entryId]
            );
            if (! $exists) {
                throw new RuntimeException(
                    "FinancialAuditRedactionService: audit entry {$entryId} not found."
                );
            }

            // Find all PII detail rows for this entry.
            $rows = DB::select(
                'SELECT id FROM audit_pii_details WHERE audit_entry_id = ? AND redacted_at IS NULL',
                [$entryId]
            );

            if (empty($rows)) {
                return;
            }

            $piiIds = array_column($rows, 'id');
            $placeholders = implode(',', array_fill(0, count($piiIds), '?'));

            // Redact: replace value with '[REDACTED]', set timestamps.
            DB::statement(
                "UPDATE audit_pii_details
                    SET pii_value_encrypted = '[REDACTED]',
                        redacted_at = now(),
                        redacted_by = ?
                  WHERE id IN ({$placeholders})",
                array_merge([$redactedBy], $piiIds)
            );

            // Write an audit entry recording the redaction itself.
            // This entry has no PII — only the audit entry id and reason.
            foreach ($piiIds as $piiDetailId) {
                $this->writer->write(new FinancialAuditEntry(
                    action:     'audit_pii_redacted',
                    entityType: 'AuditPiiDetail',
                    entityId:   (string) $piiDetailId,
                    actorId:    $redactedBy,
                    actorType:  'App\\Models\\User',
                    afterState: ['audit_entry_id' => (string) $entryId],
                    reason:     $reason,
                    streamId:   'config:' . now()->format('Y-m'),
                ));
            }
        });
    }
}
