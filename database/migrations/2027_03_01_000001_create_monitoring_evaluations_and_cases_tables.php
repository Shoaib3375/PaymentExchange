<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Risk monitoring foundation (shadow, detect-only). Additive, idempotent.
 *
 *  - monitoring_evaluations: one row per (subject, rule, rule version, window bucket). The unique key
 *    makes re-evaluation of the same subject and window a no-op.
 *  - monitoring_cases: the human review queue. One OPEN case per subject (partial unique index).
 *
 * No column holds a name, email, id number, document, raw IP or raw wallet address. Nothing here is
 * read by a guest or provider flow, and no existing table is touched. Nothing acts on a case.
 *
 * PostgreSQL only (CHECK constraints, partial index, jsonb); a no-op elsewhere.
 *
 * down() refuses to run while either table holds rows (they are review records). No data is changed
 * when it refuses.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS monitoring_evaluations (
    id             uuid         PRIMARY KEY,
    subject_type   varchar(32)  NOT NULL,
    subject_id     varchar(64)  NOT NULL,
    is_guest       boolean      NOT NULL DEFAULT false,
    rule_id        varchar(32)  NOT NULL,
    rule_version   varchar(32)  NOT NULL,
    severity       varchar(16)  NOT NULL,
    triggered      boolean      NOT NULL,
    expected       text         NULL,
    actual         text         NULL,
    evidence       jsonb        NOT NULL DEFAULT '[]'::jsonb,
    explanation    text         NOT NULL,
    window_key     varchar(32)  NOT NULL,
    correlation_id varchar(64)  NULL,
    evaluated_at   timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT monitoring_evaluations_severity_check CHECK (severity IN ('low','medium','high','critical')),
    CONSTRAINT monitoring_evaluations_unique UNIQUE (subject_type, subject_id, rule_id, rule_version, window_key)
);
CREATE INDEX IF NOT EXISTS monitoring_evaluations_subject_idx ON monitoring_evaluations (subject_type, subject_id);
CREATE INDEX IF NOT EXISTS monitoring_evaluations_rule_idx ON monitoring_evaluations (rule_id, evaluated_at DESC);
CREATE INDEX IF NOT EXISTS monitoring_evaluations_triggered_idx ON monitoring_evaluations (severity, evaluated_at DESC) WHERE triggered;
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS monitoring_cases (
    id                uuid         PRIMARY KEY,
    subject_type      varchar(32)  NOT NULL,
    subject_id        varchar(64)  NOT NULL,
    is_guest          boolean      NOT NULL DEFAULT false,
    highest_severity  varchar(16)  NOT NULL,
    status            varchar(24)  NOT NULL DEFAULT 'open',
    rule_ids          jsonb        NOT NULL DEFAULT '[]'::jsonb,
    evidence          jsonb        NOT NULL DEFAULT '[]'::jsonb,
    provider_id       varchar(64)  NULL,
    opened_at         timestamptz  NOT NULL DEFAULT now(),
    sla_due_at        timestamptz  NULL,
    assignee_id       bigint       NULL,
    decision          varchar(32)  NULL,
    decision_reason   text         NULL,
    decided_by        bigint       NULL,
    decided_at        timestamptz  NULL,
    created_at        timestamptz  NOT NULL DEFAULT now(),
    updated_at        timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT monitoring_cases_severity_check CHECK (highest_severity IN ('low','medium','high','critical')),
    CONSTRAINT monitoring_cases_status_check CHECK (status IN ('open','investigating','escalated','awaiting_provider','resolved','dismissed')),
    CONSTRAINT monitoring_cases_decision_reason_check CHECK (decision IS NULL OR (decision_reason IS NOT NULL AND decision_reason <> ''))
);
CREATE INDEX IF NOT EXISTS monitoring_cases_status_idx ON monitoring_cases (status, opened_at DESC);
CREATE INDEX IF NOT EXISTS monitoring_cases_subject_idx ON monitoring_cases (subject_type, subject_id);
CREATE UNIQUE INDEX IF NOT EXISTS monitoring_cases_one_open_per_subject
    ON monitoring_cases (subject_type, subject_id)
    WHERE status IN ('open','investigating','escalated','awaiting_provider');
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (['monitoring_cases', 'monitoring_evaluations'] as $table) {
            $exists = DB::selectOne('SELECT to_regclass(?) AS t', [$table]);
            if ($exists && $exists->t !== null && DB::table($table)->count() > 0) {
                throw new RuntimeException(
                    "Cannot roll back: {$table} holds rows (monitoring review records). "
                    .'Export or archive them first; no data was changed.'
                );
            }
        }

        DB::unprepared('DROP TABLE IF EXISTS monitoring_cases;');
        DB::unprepared('DROP TABLE IF EXISTS monitoring_evaluations;');
    }
};
