<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Risk monitoring foundation: monitoring_audit_entries, append-only and hash-chained (decision D-09,
 * option B in docs/fintech/RISK_MONITORING_ARCHITECTURE.md section 10).
 *
 * A dedicated table rather than a stream in financial_audit_entries, because FinancialAuditWriter
 * writes nothing while fintech.audit.enabled is false and financial_audit_entries is readable by the
 * investigation API. No guest guard is relaxed.
 *
 * Same immutability pattern as FE-M03 (financial_audit_entries): BEFORE UPDATE, BEFORE DELETE and
 * BEFORE TRUNCATE triggers. Same trust limitation: a privileged DBA can bypass triggers with
 * session_replication_role = replica; external signed checkpoints are the production mitigation.
 *
 * No source_ip column by design. PostgreSQL only; a no-op elsewhere. Idempotent.
 *
 * down() refuses to run while the table holds rows: audit history must not be dropped silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION monitoring_audit_entries_immutable()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'monitoring_audit_entries rows are immutable'
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS monitoring_audit_entries (
    id              bigserial     PRIMARY KEY,
    stream_id       varchar(64)   NOT NULL,
    sequence        bigint        NOT NULL,
    prev_hash       char(64)      NOT NULL DEFAULT repeat('0', 64),
    entry_hash      char(64)      NOT NULL,
    actor_id        bigint        NULL,
    actor_type      varchar(64)   NULL,
    action          varchar(128)  NOT NULL,
    entity_type     varchar(64)   NOT NULL,
    entity_id       varchar(64)   NOT NULL,
    before_state    jsonb         NULL,
    after_state     jsonb         NULL,
    reason          text          NULL,
    request_id      varchar(64)   NULL,
    correlation_id  varchar(64)   NULL,
    ruleset_version varchar(32)   NULL,
    ruleset_hash    char(64)      NULL,
    created_at      timestamptz   NOT NULL DEFAULT now(),
    CONSTRAINT uq_monitoring_audit_stream_seq UNIQUE (stream_id, sequence)
);
CREATE INDEX IF NOT EXISTS idx_mae_entity ON monitoring_audit_entries (entity_type, entity_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_mae_action ON monitoring_audit_entries (action, created_at DESC);
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_mae_no_update ON monitoring_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_mae_no_update BEFORE UPDATE ON monitoring_audit_entries FOR EACH ROW EXECUTE FUNCTION monitoring_audit_entries_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_mae_no_delete ON monitoring_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_mae_no_delete BEFORE DELETE ON monitoring_audit_entries FOR EACH ROW EXECUTE FUNCTION monitoring_audit_entries_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_mae_no_truncate ON monitoring_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_mae_no_truncate BEFORE TRUNCATE ON monitoring_audit_entries FOR EACH STATEMENT EXECUTE FUNCTION monitoring_audit_entries_immutable();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['monitoring_audit_entries']);
        if ($exists && $exists->t !== null && DB::table('monitoring_audit_entries')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: monitoring_audit_entries holds append-only audit rows. '
                .'Export them to an external archive first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS monitoring_audit_entries CASCADE;');
        DB::unprepared('DROP FUNCTION IF EXISTS monitoring_audit_entries_immutable();');
    }
};
