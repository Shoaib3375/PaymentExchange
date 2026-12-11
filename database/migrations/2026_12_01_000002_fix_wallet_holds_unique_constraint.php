<?php

// FE-M04 fix: add asset_id to the wallet_holds idempotency unique constraint.
//
// The original constraint wh_unique_ref_purpose covered
//   (wallet_id, reference_type, reference_id, purpose)
// which omits asset_id. The application idempotency query in
// HoldService::reserve() includes asset_id in the WHERE clause.
//
// Without asset_id the DB constraint incorrectly rejects a second reserve
// for the same (reference_type, reference_id, purpose) on a *different* asset
// on the same wallet — even though the application correctly treats those as
// independent operations.
//
// This migration drops the old constraint and replaces it with one that
// includes asset_id:
//   UNIQUE (wallet_id, asset_id, reference_type, reference_id, purpose)
//
// down() restores the original (narrow) constraint so the migration is
// fully reversible.

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE wallet_holds
             DROP CONSTRAINT IF EXISTS wh_unique_ref_purpose'
        );

        DB::statement(
            'ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_unique_ref_purpose
             UNIQUE (wallet_id, asset_id, reference_type, reference_id, purpose)'
        );
    }

    public function down(): void
    {
        // Phase 2B-1: shared Phase 2 guard first, so a multi-step rollback refuses before any change.
        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        DB::statement(
            'ALTER TABLE wallet_holds
             DROP CONSTRAINT IF EXISTS wh_unique_ref_purpose'
        );

        DB::statement(
            'ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_unique_ref_purpose
             UNIQUE (wallet_id, reference_type, reference_id, purpose)'
        );
    }
};
