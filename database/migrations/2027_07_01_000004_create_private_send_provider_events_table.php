<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AGIO Private Send: redacted provider call log and observations, append-only. Additive, PostgreSQL only.
 * Replaces the shared provider_api_logs for this module (that logger has no address redaction).
 * Uses private_send_append_only() created by migration 000003. down() refuses to run while rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS private_send_provider_events (
    id                  bigserial    PRIMARY KEY,
    transfer_id         bigint       NULL REFERENCES private_send_transfers (id) ON DELETE RESTRICT,
    quote_id            bigint       NULL REFERENCES private_send_quotes (id) ON DELETE RESTRICT,
    operation           varchar(24)  NOT NULL,
    provider_mode       varchar(8)   NOT NULL,
    http_status         smallint     NULL,
    outcome             varchar(16)  NOT NULL,
    error_kind          varchar(32)  NULL,
    latency_ms          integer      NULL,
    provider_status_raw varchar(32)  NULL,
    redacted_request    jsonb        NULL,
    redacted_response   jsonb        NULL,
    response_hmac       char(64)     NULL,
    request_id          varchar(64)  NULL,
    created_at          timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT chk_ps_pevents_operation CHECK (operation IN ('estimate','create','status','validate_address')),
    CONSTRAINT chk_ps_pevents_outcome CHECK (outcome IN ('success','definitive_error','unknown','rate_limited','timeout','not_found','malformed'))
);
SQL);
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_pevents_transfer ON private_send_provider_events (transfer_id, id);');
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_pevents_operation ON private_send_provider_events (operation, created_at);');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_pevents_no_update ON private_send_provider_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_pevents_no_update BEFORE UPDATE ON private_send_provider_events FOR EACH ROW EXECUTE FUNCTION private_send_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_pevents_no_delete ON private_send_provider_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_pevents_no_delete BEFORE DELETE ON private_send_provider_events FOR EACH ROW EXECUTE FUNCTION private_send_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_ps_pevents_no_truncate ON private_send_provider_events;');
        DB::unprepared('CREATE TRIGGER trg_ps_pevents_no_truncate BEFORE TRUNCATE ON private_send_provider_events FOR EACH STATEMENT EXECUTE FUNCTION private_send_append_only();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['private_send_provider_events']);
        if ($exists && $exists->t !== null && DB::table('private_send_provider_events')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: private_send_provider_events holds provider evidence. Export it first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS private_send_provider_events CASCADE;');
    }
};
