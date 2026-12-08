<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M03-01 — append-only immutability enforcement on financial_audit_entries.
 *
 * Tests verify PostgreSQL triggers block UPDATE, DELETE and TRUNCATE.
 * These tests require a live PostgreSQL test DB (the triggers are pgsql-specific).
 *
 */
#[Group('audit-m03')]
class AuditAppendOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Enable the audit writer for all tests in this class.
        config(['fintech.audit.enabled' => true]);
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    private function insertEntry(string $suffix = ''): int
    {
        $writer = app(FinancialAuditWriter::class);

        return $writer->write(new FinancialAuditEntry(
            action:     'test.append_only' . $suffix,
            entityType: 'App\\Models\\WithdrawRequest',
            entityId:   '999',
            actorId:    1,
            actorType:  'App\\Models\\User',
            afterState: ['status' => 'pending'],
            streamId:   'withdraw:test-ao',
        ));
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_insert_financial_audit_entry_succeeds(): void
    {
        $id = $this->insertEntry();

        $this->assertGreaterThan(0, $id);
        $this->assertDatabaseHas('financial_audit_entries', ['id' => $id, 'action' => 'test.append_only']);
    }

    /**
     * AT-M03-01 UPDATE rejected — trigger raises SQLSTATE P0001.
     * Wraps in a nested transaction (savepoint) so the outer test transaction survives.
     */
    public function test_update_financial_audit_entry_is_rejected_at_db_level(): void
    {
        $id = $this->insertEntry('_upd');

        $thrown = false;
        try {
            DB::transaction(function () use ($id): void {
                DB::statement("UPDATE financial_audit_entries SET action = 'tampered' WHERE id = ?", [$id]);
            });
        } catch (\Exception $e) {
            $thrown = true;
            $msg = strtolower($e->getMessage());
            $this->assertTrue(
                str_contains($msg, 'immutable') || str_contains($msg, 'p0001'),
                "Expected 'immutable' or 'P0001' in exception message; got: {$e->getMessage()}"
            );
        }

        $this->assertTrue($thrown, 'Expected the UPDATE to be rejected by the DB trigger.');
    }

    /**
     * AT-M03-01 DELETE rejected — trigger raises SQLSTATE P0001.
     */
    public function test_delete_financial_audit_entry_is_rejected_at_db_level(): void
    {
        $id = $this->insertEntry('_del');

        $thrown = false;
        try {
            DB::transaction(function () use ($id): void {
                DB::statement("DELETE FROM financial_audit_entries WHERE id = ?", [$id]);
            });
        } catch (\Exception $e) {
            $thrown = true;
            $msg = strtolower($e->getMessage());
            $this->assertTrue(
                str_contains($msg, 'immutable') || str_contains($msg, 'p0001'),
                "Expected 'immutable' or 'P0001' in exception message; got: {$e->getMessage()}"
            );
        }

        $this->assertTrue($thrown, 'Expected the DELETE to be rejected by the DB trigger.');
    }

    /**
     * AT-M03-01 TRUNCATE rejected — either the statement-level trigger fires (P0001 / 'immutable')
     * or PostgreSQL rejects the TRUNCATE because a child table (audit_pii_details) has a FK to
     * financial_audit_entries ON DELETE RESTRICT — either way the TRUNCATE cannot succeed.
     */
    public function test_truncate_financial_audit_entries_is_rejected(): void
    {
        // Insert a row so the table is not empty.
        $this->insertEntry('_trunc');

        $thrown = false;
        try {
            DB::transaction(function (): void {
                DB::statement('TRUNCATE financial_audit_entries');
            });
        } catch (\Exception $e) {
            $thrown = true;
            $msg = strtolower($e->getMessage());
            // The TRUNCATE trigger raises 'immutable' (P0001).
            // If the child FK fires first, PostgreSQL raises SQLSTATE 0A000 about a
            // referenced table. Either rejection means the TRUNCATE is blocked.
            $blocked = str_contains($msg, 'immutable')
                || str_contains($msg, 'p0001')
                || str_contains($msg, 'foreign key')
                || str_contains($msg, 'referenced')
                || str_contains($msg, '0a000');
            $this->assertTrue($blocked,
                "Expected TRUNCATE to be blocked; got: {$e->getMessage()}"
            );
        }

        $this->assertTrue($thrown, 'Expected the TRUNCATE to be rejected.');
    }
}
