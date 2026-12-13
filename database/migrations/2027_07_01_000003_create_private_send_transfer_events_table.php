<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AGIO Private Send: append-only transfer status history. Additive, idempotent, PostgreSQL only.
 * Owns the private_send_append_only() trigger function (separate from the guest-review one).
 * Evidence JSON is redacted before insert: no addresses, hashes or tx ids. down() refuses to run while rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION private_send_append_only()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION '% rows are append-only', TG_TABLE_NAME
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS private_send_transfer_events (
    id                   bigserial    PRIMARY KEY,
    transfer_id          bigint       NOT NULL REFERENCES private_send_transfers (id) ON DELETE RESTRICT,
    seq                  integer      NOT NULL,
    from_state           varchar(24)  NULL,
    to_state             varchar(24)  NOT NULL,
    event_type           varchar(32)  NOT NULL,
    source               varchar(12)  NOT NULL,
    provider_status_raw  varchar(32)  NULL,
    actor                varchar(64)  NULL,
    reason_code          varchar(64)  NULL,
    evidence             jsonb        NULL,
    dedupe_key           char(64)     NOT NULL,
    occurred_at          timestamptz  NOT NULL,
    recorded_at          timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT chk_ps_events_source CHECK (source IN ('internal','poll','operator','system')),
    CONSTRAINT uq_ps_events_seq UNIQUE (transfer_id, seq),
    CONSTRAINT uq_ps_events_dedupe UNIQUE (transfer_id, dedupe_key)
);
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_events_no_update ON private_send_transfer_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_events_no_update BEFORE UPDATE ON private_send_transfer_events FOR EACH ROW EXECUTE FUNCTION private_send_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_events_no_delete ON private_send_transfer_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_events_no_delete BEFORE DELETE ON private_send_transfer_events FOR EACH ROW EXECUTE FUNCTION private_send_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_events_no_truncate ON private_send_transfer_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_events_no_truncate BEFORE TRUNCATE ON private_send_transfer_events FOR EACH STATEMENT EXECUTE FUNCTION private_send_append_only();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['private_send_transfer_events']);
        if ($exists && $exists->t !== null && DB::table('private_send_transfer_events')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: private_send_transfer_events holds the transfer history. Export it first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS private_send_transfer_events CASCADE;');
        // The provider events migration (000004) rolls back before this one, so the function is no longer in use.
        DB::unprepared('DROP FUNCTION IF EXISTS private_send_append_only() CASCADE;');
    }
};
