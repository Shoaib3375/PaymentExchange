<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Guest manual-review operator case workflow (sign-off B). Additive, idempotent, PostgreSQL only.
 *
 * Tables:
 *   guest_review_cases       one row per guest order that enters operator review (order uuid only, no PII)
 *   guest_review_transitions append-only state-change log with actor id and role at the time
 *   guest_review_sla_markers one row per (case, SLA type) so an sla_breach is emitted once
 *
 * Why a dedicated table and not approval_requests: that table has a fixed enum of operation types,
 * a maker/checker pair (one approval step) and a unique-pending-per-maker index. The guest workflow needs
 * three or four distinct roles per case (recommender, compliance decider, refund approver, recorder).
 *
 * Money safety: "refund" is a recorded manual case only. Nothing here moves funds, touches wallets,
 * holds or the ledger. The destination is stored as a keyed hash plus the last four characters.
 *
 * Separation of duties that is always enforced by the database (the app-level fintech.guest.manual_review.sod.strict
 * switch adds further checks and cannot relax these): recommender <> approver, approver <> recorder,
 * compliance decider <> refund approver.
 *
 * down() refuses to run while any case exists.
 */
return new class extends Migration
{
    private const STATES = [
        'pending_review', 'in_review', 'resolved_release', 'cancel_requested', 'escalated_compliance',
        'refund_recommended', 'cancelled', 'cleared', 'compliance_hold', 'external_report_pending',
        'refund_approved', 'refund_rejected', 'refund_recorded',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $states = "'".implode("','", self::STATES)."'";

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guest_review_append_only()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION '% rows are append-only', TG_TABLE_NAME
        USING ERRCODE = 'P0001';
END;
$$;
SQL);

        DB::unprepared(<<<SQL
CREATE TABLE IF NOT EXISTS guest_review_cases (
    id                          bigserial     PRIMARY KEY,
    uuid                        uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    order_uuid                  varchar(64)   NOT NULL,
    state                       varchar(32)   NOT NULL DEFAULT 'pending_review',
    reason_code                 varchar(64)   NOT NULL,
    opened_at                   timestamptz   NOT NULL DEFAULT now(),
    initial_review_due_at       timestamptz   NOT NULL,
    resolution_due_at           timestamptz   NOT NULL,
    first_reviewed_at           timestamptz   NULL,
    resolved_at                 timestamptz   NULL,

    reviewer_id                 bigint        NULL,
    reviewer_role               varchar(64)   NULL,
    escalated_by_id             bigint        NULL,
    escalated_by_role           varchar(64)   NULL,
    escalated_at                timestamptz   NULL,
    escalation_reason_code      varchar(64)   NULL,
    cancel_requested_by_id      bigint        NULL,
    cancel_requested_by_role    varchar(64)   NULL,
    resolved_by_id              bigint        NULL,
    resolved_by_role            varchar(64)   NULL,

    compliance_decider_id       bigint        NULL,
    compliance_decider_role     varchar(64)   NULL,
    compliance_decision         varchar(32)   NULL,
    compliance_decision_code    varchar(64)   NULL,
    compliance_decided_at       timestamptz   NULL,

    refund_asset                varchar(32)   NULL,
    refund_network              varchar(64)   NULL,
    refund_amount               numeric(38,18) NULL,
    refund_destination_hash     char(64)      NULL,
    refund_destination_last4    varchar(4)    NULL,
    refund_reason_code          varchar(64)   NULL,
    refund_recommended_by_id    bigint        NULL,
    refund_recommended_by_role  varchar(64)   NULL,
    refund_recommended_at       timestamptz   NULL,

    refund_approver_id          bigint        NULL,
    refund_approver_role        varchar(64)   NULL,
    refund_decision_code        varchar(64)   NULL,
    refund_decided_at           timestamptz   NULL,

    refund_recorded_by_id       bigint        NULL,
    refund_recorded_by_role     varchar(64)   NULL,
    refund_external_tx_ref      varchar(128)  NULL,
    refund_executed_amount      numeric(38,18) NULL,
    refund_recorded_at          timestamptz   NULL,

    created_at                  timestamptz   NOT NULL DEFAULT now(),
    updated_at                  timestamptz   NOT NULL DEFAULT now(),

    CONSTRAINT uq_guest_review_cases_order UNIQUE (order_uuid),
    CONSTRAINT chk_guest_review_cases_state CHECK (state IN ({$states})),
    CONSTRAINT chk_grc_compliance_decision CHECK (compliance_decision IS NULL OR compliance_decision IN ('clear','hold','report_escalate')),
    CONSTRAINT chk_grc_sod_recommender_approver CHECK (refund_recommended_by_id IS NULL OR refund_approver_id IS NULL OR refund_recommended_by_id <> refund_approver_id),
    CONSTRAINT chk_grc_sod_approver_recorder CHECK (refund_approver_id IS NULL OR refund_recorded_by_id IS NULL OR refund_approver_id <> refund_recorded_by_id),
    CONSTRAINT chk_grc_sod_compliance_approver CHECK (compliance_decider_id IS NULL OR refund_approver_id IS NULL OR compliance_decider_id <> refund_approver_id),
    CONSTRAINT chk_grc_refund_recommended_fields CHECK (
        state NOT IN ('refund_recommended','refund_approved','refund_rejected','refund_recorded')
        OR (refund_asset IS NOT NULL AND refund_network IS NOT NULL AND refund_amount IS NOT NULL AND refund_amount > 0
            AND refund_destination_hash IS NOT NULL AND refund_destination_last4 IS NOT NULL
            AND refund_reason_code IS NOT NULL AND refund_recommended_by_id IS NOT NULL)
    ),
    CONSTRAINT chk_grc_refund_decided_fields CHECK (
        state NOT IN ('refund_approved','refund_rejected','refund_recorded')
        OR (refund_approver_id IS NOT NULL AND refund_decided_at IS NOT NULL)
    ),
    CONSTRAINT chk_grc_refund_recorded_fields CHECK (
        state <> 'refund_recorded'
        OR (refund_recorded_by_id IS NOT NULL AND refund_external_tx_ref IS NOT NULL
            AND refund_executed_amount IS NOT NULL AND refund_executed_amount > 0 AND refund_recorded_at IS NOT NULL)
    ),
    CONSTRAINT chk_grc_compliance_decided_fields CHECK (
        state NOT IN ('cleared','compliance_hold','external_report_pending')
        OR (compliance_decider_id IS NOT NULL AND compliance_decision IS NOT NULL AND compliance_decided_at IS NOT NULL)
    )
);
CREATE INDEX IF NOT EXISTS idx_grc_state_due ON guest_review_cases (state, initial_review_due_at);
CREATE INDEX IF NOT EXISTS idx_grc_resolution_due ON guest_review_cases (resolution_due_at) WHERE resolved_at IS NULL;
SQL);

        DB::unprepared(<<<SQL
CREATE TABLE IF NOT EXISTS guest_review_transitions (
    id          bigserial    PRIMARY KEY,
    case_id     bigint       NOT NULL REFERENCES guest_review_cases (id) ON DELETE RESTRICT,
    order_uuid  varchar(64)  NOT NULL,
    from_state  varchar(32)  NULL,
    to_state    varchar(32)  NOT NULL,
    actor_id    bigint       NULL,
    actor_role  varchar(64)  NULL,
    reason_code varchar(64)  NULL,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT chk_grt_from_state CHECK (from_state IS NULL OR from_state IN ({$states})),
    CONSTRAINT chk_grt_to_state CHECK (to_state IN ({$states}))
);
CREATE INDEX IF NOT EXISTS idx_grt_case ON guest_review_transitions (case_id, id);
SQL);

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS guest_review_sla_markers (
    id         bigserial   PRIMARY KEY,
    case_id    bigint      NOT NULL REFERENCES guest_review_cases (id) ON DELETE RESTRICT,
    sla_type   varchar(32) NOT NULL,
    emitted_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT chk_grsm_sla_type CHECK (sla_type IN ('initial_review','resolution')),
    CONSTRAINT uq_grsm_case_type UNIQUE (case_id, sla_type)
);
SQL);

        // Transitions are an append-only log (updates and deletes are rejected).
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grt_no_update ON guest_review_transitions;');
        DB::unprepared('CREATE TRIGGER trg_grt_no_update BEFORE UPDATE ON guest_review_transitions FOR EACH ROW EXECUTE FUNCTION guest_review_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grt_no_delete ON guest_review_transitions;');
        DB::unprepared('CREATE TRIGGER trg_grt_no_delete BEFORE DELETE ON guest_review_transitions FOR EACH ROW EXECUTE FUNCTION guest_review_append_only();');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_grt_no_truncate ON guest_review_transitions;');
        DB::unprepared('CREATE TRIGGER trg_grt_no_truncate BEFORE TRUNCATE ON guest_review_transitions FOR EACH STATEMENT EXECUTE FUNCTION guest_review_append_only();');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['guest_review_cases']);
        if ($exists && $exists->t !== null && DB::table('guest_review_cases')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: guest_review_cases holds operator case history. Export it first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS guest_review_sla_markers CASCADE;');
        DB::unprepared('DROP TABLE IF EXISTS guest_review_transitions CASCADE;');
        DB::unprepared('DROP TABLE IF EXISTS guest_review_cases CASCADE;');
        DB::unprepared('DROP FUNCTION IF EXISTS guest_review_append_only() CASCADE;');
    }
};
