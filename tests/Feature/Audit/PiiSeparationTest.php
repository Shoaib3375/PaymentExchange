<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditRedactionService;
use App\Domain\Audit\FinancialAuditWriter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * PII separation model — financial_audit_entries must contain no PII fields,
 * and the redaction workflow must leave the financial entry intact.
 *
 * Design ref: m03-design.md §C.
 *
 */
#[Group('audit-m03')]
class PiiSeparationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fintech.audit.enabled' => true]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function writer(): FinancialAuditWriter
    {
        return app(FinancialAuditWriter::class);
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    /**
     * financial_audit_entries rows use integer actor_id only — no name/email/address.
     * before_state and after_state must not contain PII field keys.
     */
    public function test_financial_record_uses_opaque_id_not_name_or_email(): void
    {
        $userId = 42;

        $id = $this->writer()->write(new FinancialAuditEntry(
            action:      'withdraw_request.approved',
            entityType:  'App\\Models\\WithdrawRequest',
            entityId:    '123',
            actorId:     $userId,
            actorType:   'App\\Models\\User',
            // Intentionally PII-free state snapshots (design rule).
            beforeState: ['status' => 'pending', 'amount' => '500.00000000', 'currency_id' => 1],
            afterState:  ['status' => 'approved', 'approved_by' => $userId, 'approved_at' => '2026-11-16T10:00:00Z'],
            streamId:    'withdraw:test-pii',
        ));

        $row = DB::selectOne('SELECT * FROM financial_audit_entries WHERE id = ?', [$id]);

        // Row must have integer actor_id.
        $this->assertSame($userId, (int) $row->actor_id, 'actor_id must be the user integer id.');

        // Decode state snapshots and check for PII keys.
        $piiKeys    = ['email', 'name', 'address', 'phone', 'full_name', 'first_name', 'last_name'];
        $beforeKeys = array_keys(json_decode($row->before_state ?? '{}', true));
        $afterKeys  = array_keys(json_decode($row->after_state ?? '{}', true));

        foreach ($piiKeys as $piiKey) {
            $this->assertNotContains($piiKey, $beforeKeys, "before_state must not contain PII key '{$piiKey}'.");
            $this->assertNotContains($piiKey, $afterKeys,  "after_state must not contain PII key '{$piiKey}'.");
        }
    }

    /**
     * When FinancialAuditWriter::writePiiDetail() is called, the PII detail row
     * goes to audit_pii_details, not to financial_audit_entries.
     */
    public function test_pii_detail_row_is_in_separate_table(): void
    {
        $auditId = $this->writer()->write(new FinancialAuditEntry(
            action:     'admin.user_created',
            entityType: 'App\\Models\\User',
            entityId:   '55',
            actorId:    1,
            actorType:  'App\\Models\\User',
            afterState: ['status' => 'active'],
            streamId:   'permission:test-pii',
        ));

        $this->assertGreaterThan(0, $auditId);

        // Write a PII detail row linked to this audit entry.
        $piiId = $this->writer()->writePiiDetail(
            auditEntryId:        $auditId,
            subjectType:         'App\\Models\\User',
            subjectId:           55,
            piiKey:              'email',
            piiValuePlaceholder: '(redacted-test)',
        );

        $this->assertGreaterThan(0, $piiId, 'writePiiDetail must return a positive row id.');

        // The PII row must be in audit_pii_details.
        $piiRow = DB::selectOne('SELECT * FROM audit_pii_details WHERE id = ?', [$piiId]);
        $this->assertNotNull($piiRow, 'PII detail row must exist in audit_pii_details.');
        $this->assertSame($auditId, (int) $piiRow->audit_entry_id);
        $this->assertSame('email', $piiRow->pii_key);

        // The financial_audit_entries row must NOT contain the email value.
        $auditRow = DB::selectOne('SELECT * FROM financial_audit_entries WHERE id = ?', [$auditId]);
        $rowJson  = json_encode($auditRow);
        $this->assertStringNotContainsString('(redacted-test)', $rowJson,
            'PII value must not appear in the financial_audit_entries row.'
        );
    }

    /**
     * Redacting PII detail rows must NOT delete or modify the financial_audit_entries row.
     * After redaction, audit_pii_details rows for that entry have redacted_at set.
     */
    public function test_redaction_workflow_does_not_delete_financial_entry(): void
    {
        $user    = $this->makeUser();
        $userId  = $user->id;

        $auditId = $this->writer()->write(new FinancialAuditEntry(
            action:     'admin.user_created',
            entityType: 'App\\Models\\User',
            entityId:   (string) $userId,
            actorId:    $userId,
            actorType:  'App\\Models\\User',
            afterState: ['status' => 'active'],
            streamId:   'permission:test-redact',
        ));

        // Write a PII detail row.
        $this->writer()->writePiiDetail(
            auditEntryId:        $auditId,
            subjectType:         'App\\Models\\User',
            subjectId:           $userId,
            piiKey:              'phone',
            piiValuePlaceholder: '(placeholder-phone)',
        );

        // Perform redaction using the real user's id (satisfies FK on redacted_by).
        $redactionService = app(FinancialAuditRedactionService::class);
        $redactionService->redact($auditId, 'gdpr_erasure_test', $userId);

        // The financial_audit_entries row must still exist and be unchanged.
        $auditRow = DB::selectOne('SELECT * FROM financial_audit_entries WHERE id = ?', [$auditId]);
        $this->assertNotNull($auditRow, 'financial_audit_entries row must still exist after redaction.');
        $this->assertSame('admin.user_created', $auditRow->action,
            'financial_audit_entries row action must not be changed by redaction.'
        );

        // The audit_pii_details rows for this entry must have redacted_at set.
        $piiRows = DB::select(
            'SELECT * FROM audit_pii_details WHERE audit_entry_id = ?',
            [$auditId]
        );
        $this->assertNotEmpty($piiRows, 'audit_pii_details rows must exist for the redacted entry.');
        foreach ($piiRows as $piiRow) {
            $this->assertNotNull($piiRow->redacted_at,
                "audit_pii_details row id={$piiRow->id} must have redacted_at set after redaction."
            );
        }
    }

    /**
     * The retention config key must be present, an integer, and >= 1.
     */
    public function test_retention_policy_config_loaded(): void
    {
        $retentionDays = config('fintech.audit.retention_days');

        $this->assertIsInt($retentionDays, 'fintech.audit.retention_days must be an integer.');
        $this->assertGreaterThanOrEqual(1, $retentionDays,
            'fintech.audit.retention_days must be >= 1.'
        );
    }
}
