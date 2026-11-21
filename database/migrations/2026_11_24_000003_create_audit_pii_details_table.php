<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M03 Step 2: audit_pii_details table.
 *
 * PII is separated from financial_audit_entries so that redaction (GDPR or
 * similar erasure requests) never touches the main audit trail rows.
 *
 * Encryption key scheme: PROPOSED (blocked by Q10 — counsel to decide
 * jurisdiction and key management). The column stores the placeholder
 * '(redacted)' until a real encryption scheme is activated in production.
 * Production activation requires a dedicated audit-encryption key separate
 * from APP_KEY.
 *
 * Retention: config('fintech.audit.pii_retention_days') — PROPOSED default
 * 365 days. Legal review required before production activation (Q10).
 *
 * Redaction: sets redacted_at + redacted_by and replaces pii_value_encrypted
 * with '[REDACTED]'. Never deletes rows from financial_audit_entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS audit_pii_details (
    id                   bigserial    PRIMARY KEY,
    audit_entry_id       bigint       NOT NULL
                             REFERENCES financial_audit_entries(id) ON DELETE RESTRICT,
    subject_type         varchar(128) NOT NULL,
    subject_id           bigint       NOT NULL,
    pii_key              varchar(64)  NOT NULL,
    -- Store placeholder '(redacted)' for now.
    -- Actual encryption is a production-activation decision (Q10).
    pii_value_encrypted  text         NOT NULL DEFAULT '(redacted)',
    redacted_at          timestamptz  NULL,
    redacted_by          bigint       NULL
                             REFERENCES users(id) ON DELETE RESTRICT,
    created_at           timestamptz  NOT NULL DEFAULT now(),

    CONSTRAINT uq_audit_pii_entry_subject_key
        UNIQUE (audit_entry_id, subject_type, subject_id, pii_key)
);
SQL);

        DB::unprepared(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_audit_pii_subject
    ON audit_pii_details (subject_type, subject_id);

CREATE INDEX IF NOT EXISTS idx_audit_pii_entry
    ON audit_pii_details (audit_entry_id);
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TABLE IF EXISTS audit_pii_details CASCADE;');
    }
};
