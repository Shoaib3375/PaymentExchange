<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06 Section B — Additive migration: webhook pipeline hardening columns.
 *
 * Adds the following columns to webhook_events IF they do not already exist:
 *   processing_status   ENUM  — coarse pipeline state for the hardening layer
 *   processing_attempts INT   — how many times the hardening pipeline has attempted this event
 *   last_error          TEXT  — already exists in the original migration; skipped here
 *   ip_address          VARCHAR(45) — originating IP recorded at receipt
 *
 * Uses addColumnIfNotExists pattern (hasColumn check) to be safely re-runnable.
 *
 * NOT VALID constraints are used for the new check constraints on PostgreSQL
 * so that existing rows do not need to be validated on the spot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            // processing_status — pipeline state for the hardening layer.
            // The existing 'status' column tracks job processing; this column
            // tracks the HTTP-layer receipt pipeline.
            if (! Schema::hasColumn('webhook_events', 'processing_status')) {
                $table->enum('processing_status', [
                    'RECEIVED',
                    'PROCESSING',
                    'PROCESSED',
                    'FAILED',
                    'DUPLICATE',
                ])->default('RECEIVED')->after('status');
            }

            // processing_attempts — how many times this event has been attempted
            // by the hardening pipeline layer.
            if (! Schema::hasColumn('webhook_events', 'processing_attempts')) {
                $table->integer('processing_attempts')->default(0)->after('processing_status');
            }

            // ip_address — the originating IP recorded at receipt for allowlist auditing.
            // The existing 'received_ip' column (added in m06 column migration) stores the
            // same data for the design-doc path; this column satisfies the Section B spec.
            if (! Schema::hasColumn('webhook_events', 'ip_address')) {
                $table->string('ip_address', 45)->nullable()->after('processing_attempts');
            }
        });

        // Add NOT VALID check constraint on PostgreSQL so existing rows are not
        // validated immediately. New rows will be validated on insert.
        // Use IF NOT EXISTS pattern by checking pg_constraint catalog first.
        if (config('database.default') === 'pgsql') {
            $exists = \Illuminate\Support\Facades\DB::selectOne(
                "SELECT 1 FROM pg_constraint WHERE conname = 'webhook_events_processing_status_check'"
            );
            if (! $exists) {
                \Illuminate\Support\Facades\DB::statement(
                    "ALTER TABLE webhook_events
                     ADD CONSTRAINT webhook_events_processing_status_check
                     CHECK (processing_status IN ('RECEIVED','PROCESSING','PROCESSED','FAILED','DUPLICATE'))
                     NOT VALID"
                );
            }
        }
    }

    public function down(): void
    {
        if (config('database.default') === 'pgsql') {
            \Illuminate\Support\Facades\DB::statement(
                "ALTER TABLE webhook_events
                 DROP CONSTRAINT IF EXISTS webhook_events_processing_status_check"
            );
        }

        Schema::table('webhook_events', function (Blueprint $table) {
            // Drop in reverse order of creation
            if (Schema::hasColumn('webhook_events', 'ip_address')) {
                $table->dropColumn('ip_address');
            }
            if (Schema::hasColumn('webhook_events', 'processing_attempts')) {
                $table->dropColumn('processing_attempts');
            }
            if (Schema::hasColumn('webhook_events', 'processing_status')) {
                $table->dropColumn('processing_status');
            }
        });
    }
};
