<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M11.1: investigation_api_requests, the append-only request log of the internal
 * investigation API (/api/internal/investigation/v1/).
 *
 * One row per request, written by the AuditInvestigationRequest middleware whether the
 * request succeeded or failed. The row never stores a token, a request body, a response
 * body or a raw query string. Query parameters are stored as a SHA-256 hash only.
 *
 * No foreign keys: rows must survive deletion of a token or the service user.
 *
 * Immutability follows the FE-M03 pattern (financial_audit_entries): BEFORE UPDATE,
 * BEFORE DELETE and BEFORE TRUNCATE triggers raise an exception. A privileged DBA can
 * still bypass triggers with session_replication_role = replica (same trust limit as M03).
 *
 * Additive and PostgreSQL only. down() drops the table, the triggers and the function.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION investigation_api_requests_immutable()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'investigation_api_requests rows are immutable'
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS investigation_api_requests (
    id               bigserial     PRIMARY KEY,
    service_user_id  bigint        NULL,
    token_id         bigint        NULL,
    token_name       varchar(120)  NULL,
    http_method      varchar(10)   NOT NULL,
    route_name       varchar(120)  NULL,
    endpoint         varchar(255)  NOT NULL,
    params_hash      char(64)      NOT NULL,
    response_status  smallint      NOT NULL,
    outcome          varchar(24)   NOT NULL,
    correlation_id   varchar(64)   NULL,
    request_id       varchar(64)   NULL,
    source_ip        varchar(45)   NULL,
    duration_ms      integer       NULL,
    created_at       timestamptz   NOT NULL DEFAULT now()
);
SQL);

        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_iar_created ON investigation_api_requests (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_iar_service ON investigation_api_requests (service_user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_iar_correlation ON investigation_api_requests (correlation_id) WHERE correlation_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_iar_status ON investigation_api_requests (response_status, created_at DESC);
SQL);

        DB::unprepared('CREATE TRIGGER trg_iar_no_update BEFORE UPDATE ON investigation_api_requests FOR EACH ROW EXECUTE FUNCTION investigation_api_requests_immutable();');
        DB::unprepared('CREATE TRIGGER trg_iar_no_delete BEFORE DELETE ON investigation_api_requests FOR EACH ROW EXECUTE FUNCTION investigation_api_requests_immutable();');
        DB::unprepared('CREATE TRIGGER trg_iar_no_truncate BEFORE TRUNCATE ON investigation_api_requests FOR EACH STATEMENT EXECUTE FUNCTION investigation_api_requests_immutable();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS trg_iar_no_truncate ON investigation_api_requests;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_iar_no_delete ON investigation_api_requests;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_iar_no_update ON investigation_api_requests;');
        DB::unprepared('DROP TABLE IF EXISTS investigation_api_requests CASCADE;');
        DB::unprepared('DROP FUNCTION IF EXISTS investigation_api_requests_immutable();');
    }
};
