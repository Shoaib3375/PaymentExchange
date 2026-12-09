<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Guest manual-review operator workflow (sign-off B, step 2). Additive, idempotent, PostgreSQL only.
 *
 * guest_review_cases:       links to the existing refund_required reconciliation case and (by reference only)
 *                           a monitoring case, the owner of an external-report-pending case, assignment time.
 * guest_review_transitions: the action name and the operator's free-text note. The note is the only free text in
 *                           the workflow. It is validated (length, control characters, personal-data heuristics)
 *                           and lives ONLY here. The audit table keeps just its length.
 *
 * No money column is added. down() refuses while any case exists (same rule as the step-1 migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE guest_review_cases
    ADD COLUMN IF NOT EXISTS reconciliation_case_uuid  varchar(64) NULL,
    ADD COLUMN IF NOT EXISTS monitoring_case_ref       varchar(64) NULL,
    ADD COLUMN IF NOT EXISTS external_report_owner_id  bigint      NULL,
    ADD COLUMN IF NOT EXISTS external_report_owner_role varchar(64) NULL,
    ADD COLUMN IF NOT EXISTS assigned_at               timestamptz NULL,
    ADD COLUMN IF NOT EXISTS cancel_requested_at       timestamptz NULL;
ALTER TABLE guest_review_transitions
    ADD COLUMN IF NOT EXISTS action varchar(48) NULL,
    ADD COLUMN IF NOT EXISTS note   text        NULL;
SQL);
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

        DB::unprepared(<<<'SQL'
ALTER TABLE IF EXISTS guest_review_transitions DROP COLUMN IF EXISTS action, DROP COLUMN IF EXISTS note;
ALTER TABLE IF EXISTS guest_review_cases
    DROP COLUMN IF EXISTS reconciliation_case_uuid,
    DROP COLUMN IF EXISTS monitoring_case_ref,
    DROP COLUMN IF EXISTS external_report_owner_id,
    DROP COLUMN IF EXISTS external_report_owner_role,
    DROP COLUMN IF EXISTS assigned_at,
    DROP COLUMN IF EXISTS cancel_requested_at;
SQL);
    }
};
