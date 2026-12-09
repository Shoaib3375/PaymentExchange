<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * guest_document_events: append-only event log for the legacy identity-document governance tools
 * (inventory, encrypt, purge) and for access to those documents.
 *
 * BEFORE UPDATE / DELETE / TRUNCATE triggers, like the other append-only tables. No PII: tool name, mode,
 * counts and hashed identifiers only. PostgreSQL only; a no-op elsewhere. Idempotent. down() refuses while
 * the table holds rows. Not hash-chained (a privileged DBA can bypass triggers; same trust limitation as
 * the other audit tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guest_document_events_immutable()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'guest_document_events rows are immutable'
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS guest_document_events (
    id           bigserial    PRIMARY KEY,
    tool         varchar(64)  NOT NULL,
    event        varchar(64)  NOT NULL,
    mode         varchar(16)  NOT NULL,
    subject_hash varchar(64)  NULL,
    actor_id     bigint       NULL,
    summary      jsonb        NULL,
    created_at   timestamptz  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_gde_tool_event ON guest_document_events (tool, event, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_gde_subject ON guest_document_events (subject_hash);
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_gde_no_update ON guest_document_events;');
        DB::unprepared('CREATE TRIGGER trg_gde_no_update BEFORE UPDATE ON guest_document_events FOR EACH ROW EXECUTE FUNCTION guest_document_events_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_gde_no_delete ON guest_document_events;');
        DB::unprepared('CREATE TRIGGER trg_gde_no_delete BEFORE DELETE ON guest_document_events FOR EACH ROW EXECUTE FUNCTION guest_document_events_immutable();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_gde_no_truncate ON guest_document_events;');
        DB::unprepared('CREATE TRIGGER trg_gde_no_truncate BEFORE TRUNCATE ON guest_document_events FOR EACH STATEMENT EXECUTE FUNCTION guest_document_events_immutable();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['guest_document_events']);
        if ($exists && $exists->t !== null && DB::table('guest_document_events')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: guest_document_events holds append-only audit rows. '
                .'Export them to an external archive first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS guest_document_events CASCADE;');
        DB::unprepared('DROP FUNCTION IF EXISTS guest_document_events_immutable();');
    }
};
