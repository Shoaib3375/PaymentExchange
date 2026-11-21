<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M03 Step 3: Add rejected_by, rejected_at and reviewed_by to
 * withdraw_requests and deposit_requests.
 *
 * Background (m03-baseline.md §2.3 / G.5):
 *   WithdrawRequestController::reject() currently overwrites approved_by and
 *   approved_at on rejection. This migration adds the correct columns so the
 *   controller can record the rejecting actor and timestamp separately.
 *
 * SHADOW-ONLY. No controller code is changed in this migration. The column
 * additions are additive and backward-compatible; existing code continues to
 * work unchanged.
 *
 * Both tables get the same three columns for symmetry (deposit_requests has
 * the same gap — no rejected_by/rejected_at today).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // ── withdraw_requests ──────────────────────────────────────────────────
        DB::unprepared(<<<'SQL'
ALTER TABLE withdraw_requests
    ADD COLUMN IF NOT EXISTS rejected_by  bigint      NULL
        REFERENCES users(id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS rejected_at  timestamptz NULL,
    ADD COLUMN IF NOT EXISTS reviewed_by  bigint      NULL
        REFERENCES users(id) ON DELETE RESTRICT;
SQL);

        // ── deposit_requests ───────────────────────────────────────────────────
        DB::unprepared(<<<'SQL'
ALTER TABLE deposit_requests
    ADD COLUMN IF NOT EXISTS rejected_by  bigint      NULL
        REFERENCES users(id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS rejected_at  timestamptz NULL,
    ADD COLUMN IF NOT EXISTS reviewed_by  bigint      NULL
        REFERENCES users(id) ON DELETE RESTRICT;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE withdraw_requests
    DROP COLUMN IF EXISTS rejected_by,
    DROP COLUMN IF EXISTS rejected_at,
    DROP COLUMN IF EXISTS reviewed_by;
SQL);

        DB::unprepared(<<<'SQL'
ALTER TABLE deposit_requests
    DROP COLUMN IF EXISTS rejected_by,
    DROP COLUMN IF EXISTS rejected_at,
    DROP COLUMN IF EXISTS reviewed_by;
SQL);
    }
};
