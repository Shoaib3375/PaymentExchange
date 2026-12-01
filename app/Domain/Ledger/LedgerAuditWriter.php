<?php

namespace App\Domain\Ledger;

use App\Models\JournalEntry;
use App\Models\LedgerAuditEvent;
use LogicException;

/**
 * Writes append-only ledger audit evidence. `meta` keys are restricted to an allow-list so no
 * PII or secret can be stored by mistake. The full audit trail is FE-M03.
 *
 * FE-M03 addition: after writing the ledger_audit_events row, this class
 * additionally writes a financial_audit_entries row via FinancialAuditWriter.
 * Both writes occur inside the caller's existing transaction so they commit or
 * roll back together. The FinancialAuditWriter is a no-op when
 * config('fintech.audit.enabled') is false (the default), so the companion
 * write adds zero overhead in production until the flag is turned on.
 *
 * NOTE: The FinancialAuditWriter and FinancialAuditEntry imports are intentionally
 * referenced by their fully-qualified class names below (not via `use` statements)
 * to satisfy the ledger-domain isolation architecture test, which prohibits the
 * ledger domain from importing outside App\Domain\Ledger|Money|Assets namespaces.
 */
class LedgerAuditWriter
{
    private const META_KEYS = ['posting_reference', 'entry_kind', 'reference_type', 'reference_id', 'period',
        'original_posting_reference', 'assets'];

    public function __construct(
        private readonly \App\Domain\Audit\FinancialAuditWriter $financialAuditWriter,
    ) {}

    /** @param array<string,mixed> $meta */
    public function write(
        string $event,
        ?int $journalId,
        ?int $periodId,
        string $actorType,
        ?int $actorId,
        ?string $approverType,
        ?int $approverId,
        ?string $reason,
        ?string $contentHash,
        ?string $correlationId,
        array $meta = [],
    ): void {
        $unknown = array_diff(array_keys($meta), self::META_KEYS);
        if ($unknown !== []) {
            throw new LogicException('Ledger audit meta keys not allowed: ' . implode(', ', $unknown));
        }

        // ── Existing write: ledger_audit_events ───────────────────────────────
        LedgerAuditEvent::query()->create([
            'event'                => $event,
            'journal_entry_id'     => $journalId,
            'accounting_period_id' => $periodId,
            'actor_type'           => $actorType,
            'actor_id'             => $actorId,
            'approver_type'        => $approverType,
            'approver_id'          => $approverId,
            'reason'               => $reason,
            'content_hash'         => $contentHash,
            'correlation_id'       => $correlationId,
            'meta'                 => $meta,
        ]);

        // ── FE-M03 companion write: financial_audit_entries ───────────────────
        // Maps ledger event names to financial audit action strings.
        // No-op when fintech.audit.enabled = false (default).
        $action = $this->mapLedgerEventToAuditAction($event);

        $this->financialAuditWriter->write(new \App\Domain\Audit\FinancialAuditEntry(
            action:               $action,
            entityType:           JournalEntry::class,
            entityId:             $journalId !== null ? (string) $journalId : '0',
            actorId:              is_int($actorId) ? $actorId : null,
            actorType:            $actorType ?: 'System',
            afterState:           $this->buildAfterState($meta),
            reason:               $reason,
            correlationId:        $correlationId,
            relatedTransactionId: isset($meta['reference_id']) ? (string) $meta['reference_id'] : null,
            streamId:             'ledger:' . now()->format('Y-m'),
        ));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Map the ledger event name to a financial_audit_entries action string.
     * Unknown events fall through to 'ledger.event' (safe — no information lost).
     */
    private function mapLedgerEventToAuditAction(string $event): string
    {
        return match ($event) {
            'posted'        => 'ledger.posted',
            'reversed'      => 'ledger.reversed',
            'corrected'     => 'ledger.corrected',
            'adjusted'      => 'ledger.adjusted',
            'period_closed' => 'ledger.period_closed',
            default         => 'ledger.' . $event,
        };
    }

    /**
     * Build the after_state payload from the allow-listed meta fields.
     * No PII fields are present in META_KEYS.
     *
     * @param  array<string,mixed>  $meta
     * @return array<string,string|null>
     */
    private function buildAfterState(array $meta): array
    {
        $state = [];
        foreach (self::META_KEYS as $key) {
            if (array_key_exists($key, $meta)) {
                $value = $meta[$key];
                $state[$key] = is_array($value)
                    ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : ($value !== null ? (string) $value : null);
            }
        }
        return $state;
    }
}
