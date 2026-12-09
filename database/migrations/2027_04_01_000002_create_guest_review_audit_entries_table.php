<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * guest_review_audit_entries: append-only, hash-chained audit trail for the guest manual-review workflow.
 *
 * Same design as monitoring_audit_entries (BEFORE UPDATE / DELETE / TRUNCATE triggers, per-stream sequence,
 * prev_hash, sha256 entry_hash). A dedicated table and writer on purpose: the FE-M03 writer and
 * financial_audit_entries keep their guest guard, and this table is not read by the investigation API.
 *
 * No PII: order uuid, actor id, role, codes and hashes only. Same trust limitation as the other audit tables
 * (a privileged DBA can bypass triggers; external signed checkpoints are the production mitigation).
 * PostgreSQL only; a no-op elsewhere. Idempotent. down() refuses while the table holds rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guest_review_audit_entries_immutable()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'guest_review_audit_entries rows are immutable'
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS guest_review_audit_entries (
    id          bigserial    PRIMARY KEY,
    stream_id   varchar(64)  NOT NULL,
    sequence    bigint       NOT NULL,
    prev_hash   char(64)     NOT NULL DEFAULT repeat('0', 64),
    entry_hash  char(64)     NOT NULL,
    actor_id    bigint       NULL,
    actor_role  varchar(64)  NULL,
    action      varchar(128) NOT NULL,
    order_uuid  varchar(64)  NOT NULL,
    case_id     bigint       NULL,
    from_state  varchar(32)  NULL,
    to_state    varchar(32)  NULL,
    reason_code varchar(64)  NULL,
    metadata    jsonb        NULL,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT uq_guest_review_audit_stream_seq UNIQUE (stream_id, sequence)
);
CREATE INDEX IF NOT EXISTS idx_grae_order ON guest_review_audit_entries (order_uuid, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_grae_action ON guest_review_audit_entries (action, created_at DESC);
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_grae_no_update ON guest_review_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_grae_no_update BEFORE UPDATE ON guest_review_audit_entries FOR EACH ROW EXECUTE FUNCTION guest_review_audit_entries_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grae_no_delete ON guest_review_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_grae_no_delete BEFORE DELETE ON guest_review_audit_entries FOR EACH ROW EXECUTE FUNCTION guest_review_audit_entries_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grae_no_truncate ON guest_review_audit_entries;');
        DB::unprepared('CREATE TRIGGER trg_grae_no_truncate BEFORE TRUNCATE ON guest_review_audit_entries FOR EACH STATEMENT EXECUTE FUNCTION guest_review_audit_entries_immutable();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['guest_review_audit_entries']);
        if ($exists && $exists->t !== null && DB::table('guest_review_audit_entries')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: guest_review_audit_entries holds append-only audit rows. '
                .'Export them to an external archive first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS guest_review_audit_entries CASCADE;');
        DB::unprepared('DROP FUNCTION IF EXISTS guest_review_audit_entries_immutable();');
    }
};
