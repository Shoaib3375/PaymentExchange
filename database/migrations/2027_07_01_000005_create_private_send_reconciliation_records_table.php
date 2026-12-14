<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AGIO Private Send: reconciliation records (workflow table, mutable). Additive, idempotent, PostgreSQL only.
 * Deliberately not the shared reconciliation_cases table. Every resolution also writes a transfer event.
 * down() refuses to run while rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS private_send_reconciliation_records (
    id                          bigserial    PRIMARY KEY,
    uuid                        uuid         NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    transfer_id                 bigint       NOT NULL REFERENCES private_send_transfers (id) ON DELETE RESTRICT,
    kind                        varchar(32)  NOT NULL,
    severity                    varchar(8)   NOT NULL,
    status                      varchar(14)  NOT NULL DEFAULT 'open',
    details                     jsonb        NULL,
    opened_at                   timestamptz  NOT NULL DEFAULT now(),
    resolved_at                 timestamptz  NULL,
    resolved_by                 varchar(64)  NULL,
    resolution_code             varchar(48)  NULL,
    resolution_note             varchar(500) NULL,
    provider_transfer_id_found  varchar(64)  NULL,
    created_at                  timestamptz  NOT NULL DEFAULT now(),
    updated_at                  timestamptz  NOT NULL DEFAULT now(),
    CONSTRAINT chk_ps_recon_kind CHECK (kind IN ('create_unknown','status_not_found','status_unmapped','provider_regression','amount_mismatch','payout_evidence_missing','stale_no_progress','duplicate_payin_address','provider_auth_failure')),
    CONSTRAINT chk_ps_recon_severity CHECK (severity IN ('low','medium','high','critical')),
    CONSTRAINT chk_ps_recon_status CHECK (status IN ('open','investigating','resolved','dismissed'))
);
SQL);
        DB::unprepared("CREATE UNIQUE INDEX IF NOT EXISTS uq_ps_recon_open ON private_send_reconciliation_records (transfer_id, kind) WHERE status IN ('open','investigating');");
        DB::unprepared('CREATE INDEX IF NOT EXISTS idx_ps_recon_status ON private_send_reconciliation_records (status, severity);');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $exists = DB::selectOne('SELECT to_regclass(?) AS t', ['private_send_reconciliation_records']);
        if ($exists && $exists->t !== null && DB::table('private_send_reconciliation_records')->count() > 0) {
            throw new RuntimeException(
                'Cannot roll back: private_send_reconciliation_records holds operator records. Export them first; no data was changed.'
            );
        }

        DB::unprepared('DROP TABLE IF EXISTS private_send_reconciliation_records CASCADE;');
    }
};
