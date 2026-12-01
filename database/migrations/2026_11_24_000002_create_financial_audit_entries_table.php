<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M03 Step 1: financial_audit_entries table with append-only enforcement.
 *
 * SHADOW-ONLY. No existing live flow writes to this table until
 * config('fintech.audit.enabled') is set to true.
 *
 * Immutability: three layers
 *   1. BEFORE UPDATE row-level trigger  — blocks all UPDATE statements
 *   2. BEFORE DELETE row-level trigger  — blocks all DELETE statements
 *   3. BEFORE TRUNCATE statement trigger — blocks TRUNCATE
 *
 * Trust limitation: a privileged DBA can bypass these triggers by setting
 * session_replication_role = replica. External signed checkpoints (Q11,
 * audit_checkpoints table, migration 2026_11_24_000005) are the production
 * mitigation. No production code sets session_replication_role.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // ── 1. Immutability function ───────────────────────────────────────────
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION financial_audit_entries_immutable()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'financial_audit_entries rows are immutable'
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        // ── 2. Main table ──────────────────────────────────────────────────────
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS financial_audit_entries (
    id                     bigserial        PRIMARY KEY,

    -- Hash-chain partitioning
    stream_id              varchar(64)      NOT NULL,
    sequence               bigint           NOT NULL,
    prev_hash              char(64)         NOT NULL DEFAULT repeat('0', 64),
    entry_hash             char(64)         NOT NULL,

    -- Attribution (integer IDs only — no PII)
    actor_id               bigint           NULL,
    actor_type             varchar(64)      NULL,

    -- Action and subject
    action                 varchar(128)     NOT NULL,
    entity_type            varchar(128)     NOT NULL,
    entity_id              varchar(64)      NOT NULL,

    -- State snapshot (no PII fields; allow-list enforced by FinancialAuditWriter)
    before_state           jsonb            NULL,
    after_state            jsonb            NULL,

    -- Causality
    reason                 text             NULL,
    source_ip              varchar(45)      NULL,
    request_id             varchar(64)      NULL,
    correlation_id         varchar(64)      NULL,
    related_transaction_id varchar(64)      NULL,
    approval_reference     varchar(128)     NULL,

    created_at             timestamptz      NOT NULL DEFAULT now(),

    CONSTRAINT uq_financial_audit_stream_seq UNIQUE (stream_id, sequence)
);
SQL);

        // ── 3. Indexes ─────────────────────────────────────────────────────────
        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_fae_entity
    ON financial_audit_entries (entity_type, entity_id, created_at DESC);

CREATE INDEX IF NOT EXISTS idx_fae_correlation
    ON financial_audit_entries (correlation_id)
    WHERE correlation_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_fae_actor
    ON financial_audit_entries (actor_id, created_at DESC)
    WHERE actor_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_fae_stream_seq
    ON financial_audit_entries (stream_id, sequence ASC);

CREATE INDEX IF NOT EXISTS idx_fae_created
    ON financial_audit_entries (created_at DESC);

CREATE INDEX IF NOT EXISTS idx_fae_action
    ON financial_audit_entries (action, created_at DESC);
SQL);

        // ── 4. Immutability triggers ───────────────────────────────────────────
        DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_fae_no_update
BEFORE UPDATE ON financial_audit_entries
FOR EACH ROW EXECUTE FUNCTION financial_audit_entries_immutable();
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_fae_no_delete
BEFORE DELETE ON financial_audit_entries
FOR EACH ROW EXECUTE FUNCTION financial_audit_entries_immutable();
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_fae_no_truncate
BEFORE TRUNCATE ON financial_audit_entries
FOR EACH STATEMENT EXECUTE FUNCTION financial_audit_entries_immutable();
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Drop triggers first (cascade not available for triggers on DROP TABLE,
        // but explicit drop is cleaner)
        DB::unprepared('DROP TRIGGER IF EXISTS trg_fae_no_truncate ON financial_audit_entries;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_fae_no_delete   ON financial_audit_entries;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_fae_no_update   ON financial_audit_entries;');

        // Drop the table (CASCADE drops the unique constraint and indexes)
        DB::unprepared('DROP TABLE IF EXISTS financial_audit_entries CASCADE;');

        // Drop the function (safe after the triggers are gone)
        DB::unprepared('DROP FUNCTION IF EXISTS financial_audit_entries_immutable();');
    }
};
