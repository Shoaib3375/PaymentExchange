<?php

// FE-M04 additive migration; down() is safe, no data migration needed.

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Creates the wallet_holds table as an off-ledger encumbrance store.
     * This migration is SHADOW-ONLY. No financial operation reads or writes
     * this table while config('fintech.wallet.holds_enabled') is false.
     *
     * FK on-delete behaviour:
     *   - wallet_id, user_id, asset_id, actor_id  → RESTRICT (holds must not silently vanish)
     *   - actor_id                                 → SET NULL (nullable actor)
     * Q15 decision (D-01, D-07): holds are off-ledger encumbrances.
     * Available = Total − Reserved (computed, never stored).
     */
    public function up(): void
    {
        Schema::create('wallet_holds', function (Blueprint $table) {
            // ── Primary key ───────────────────────────────────────────────────
            $table->bigIncrements('id');

            // ── Core foreign keys ─────────────────────────────────────────────
            // RESTRICT: a hold references a wallet — the wallet must not be
            // deleted while holds are open. Use manual FK to control the action.
            $table->unsignedBigInteger('wallet_id');
            $table->foreign('wallet_id')
                  ->references('id')
                  ->on('wallets')
                  ->restrictOnDelete();

            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')
                  ->references('id')
                  ->on('users')
                  ->restrictOnDelete();

            $table->unsignedBigInteger('asset_id');
            $table->foreign('asset_id')
                  ->references('id')
                  ->on('currencies')   // canonical asset table (M01; no separate assets table)
                  ->restrictOnDelete();

            // ── Amounts (numeric(40,18); PHP reads/writes as string — NEVER float) ──
            $table->decimal('amount', 40, 18);

            // ── Settled amount: portion consumed by journal postings ───────────
            $table->decimal('settled_amount', 40, 18)->default('0');

            // ── Purpose ───────────────────────────────────────────────────────
            // VARCHAR with an application-enforced enum; a CHECK constraint is
            // added via raw SQL after the column so we avoid ALTER TYPE on PG.
            $table->string('purpose');

            // ── Reference polymorphic key ─────────────────────────────────────
            $table->string('reference_type', 100);
            $table->string('reference_id', 100);

            // ── State machine ─────────────────────────────────────────────────
            // VARCHAR + CHECK for portability (avoids PostgreSQL ALTER TYPE).
            // Valid values: PENDING, RESERVED, PARTIALLY_SETTLED, SETTLED,
            //               RELEASED, EXPIRED, DISPUTED
            $table->string('state')->default('PENDING');

            // ── Optional expiry ───────────────────────────────────────────────
            $table->timestamp('expires_at')->nullable();

            // ── Settlement timestamp ───────────────────────────────────────────
            $table->timestamp('settled_at')->nullable();

            // ── Release fields ────────────────────────────────────────────────
            $table->timestamp('released_at')->nullable();
            $table->string('released_reason')->nullable();

            // ── Actor: human or system that triggered the last state change ───
            // SET NULL on delete so actor audit history survives user deletion.
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->foreign('actor_id')
                  ->references('id')
                  ->on('users')
                  ->nullOnDelete();

            // ── Free-form metadata ────────────────────────────────────────────
            $table->jsonb('metadata')->nullable();

            // ── Timestamps ────────────────────────────────────────────────────
            $table->timestamps();
        });

        // ── CHECK constraints (raw SQL, PostgreSQL) ───────────────────────────
        // Added NOT VALID so existing rows are not scanned at migration time.
        // Run VALIDATE CONSTRAINT separately after a data audit.
        DB::statement(
            "ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_state_values
             CHECK (state IN ('PENDING','RESERVED','PARTIALLY_SETTLED','SETTLED',
                              'RELEASED','EXPIRED','DISPUTED'))
             NOT VALID"
        );
        DB::statement(
            "ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_purpose_values
             CHECK (purpose IN ('WITHDRAWAL','EXCHANGE','FEE','TRANSFER','MANUAL'))
             NOT VALID"
        );
        DB::statement(
            "ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_amount_positive
             CHECK (amount > 0)
             NOT VALID"
        );
        DB::statement(
            "ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_settled_amount_non_negative
             CHECK (settled_amount >= 0 AND settled_amount <= amount)
             NOT VALID"
        );

        // ── Composite indexes ─────────────────────────────────────────────────

        // Balance computation: fast SUM of active holds per wallet+asset
        DB::statement(
            'CREATE INDEX wh_wallet_asset_state
             ON wallet_holds (wallet_id, asset_id, state)'
        );

        // Polymorphic reference lookup (find hold from source record)
        DB::statement(
            'CREATE INDEX wh_reference_lookup
             ON wallet_holds (reference_type, reference_id)'
        );

        // Expiry job: find candidate holds without scanning all rows.
        // Partial index: only rows that can still expire (non-terminal states).
        DB::statement(
            "CREATE INDEX wh_expiry_candidates
             ON wallet_holds (expires_at, state)
             WHERE state IN ('PENDING','RESERVED','PARTIALLY_SETTLED')"
        );

        // State-only index (admin queries, reconciliation scans)
        DB::statement(
            'CREATE INDEX wh_state
             ON wallet_holds (state)'
        );

        // ── Unique constraint (idempotency) ───────────────────────────────────
        // One hold per (wallet, reference_type, reference_id, purpose).
        // Prevents duplicate holds for the same source operation.
        DB::statement(
            'ALTER TABLE wallet_holds
             ADD CONSTRAINT wh_unique_ref_purpose
             UNIQUE (wallet_id, reference_type, reference_id, purpose)'
        );
    }

    /**
     * Reverse the migrations.
     *
     * -- FE-M04 additive migration; down() is safe, no data migration needed.
     */
    public function down(): void
    {
        // Phase 2B-1: refuses while holds are active, operation records exist or wallet_holds has rows
        // (deprecated history). Before: this dropped the table unconditionally.
        PhaseTwoRollbackGuard::assertSafe(basename(__FILE__, '.php'));

        Schema::dropIfExists('wallet_holds');
    }
};
