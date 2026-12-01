<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M08 — Create reconciliation_snapshots table.
 *
 * Stores point-in-time immutable snapshots of a single record or balance
 * captured during a reconciliation run. Append-only after insert — no
 * updated_at column, no UPDATE trigger.
 *
 * ON DELETE RESTRICT on run_id: snapshots are evidence; deleting a run
 * that still has snapshots is refused at the DB level.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_snapshots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));

            $table->foreignId('run_id')
                ->constrained('reconciliation_runs')
                ->restrictOnDelete();

            // Source identifier (e.g. 'ledger', 'wallet', 'blockchain_deposit')
            $table->string('source_name', 64);

            // Snapshot payload — the full record from the source at capture time
            // NO PII: no email, name, phone, raw webhook body
            $table->jsonb('snapshot_data');

            // When the value was read from the source
            $table->timestamp('fetched_at');

            // How many records this snapshot covers
            $table->unsignedInteger('record_count')->default(0);

            // Single record fields (nullable for multi-record snapshots)
            $table->string('source_ref', 191)->nullable();
            $table->string('asset_code', 30)->nullable();
            $table->char('direction', 2)->nullable();       // 'DR' or 'CR'
            $table->decimal('amount', 40, 8)->nullable();   // BCMath-safe; never float
            $table->decimal('balance_before', 40, 8)->nullable();
            $table->decimal('balance_after', 40, 8)->nullable();

            $table->string('status', 40)->default('raw');
            // 'raw' | 'matched' | 'unmatched' | 'disputed'

            // Append-only: created_at only, no updated_at
            $table->timestamp('created_at')->useCurrent();

            // Indexes
            $table->index(['run_id', 'source_name'], 'rec_snap_run_source_idx');
            $table->index(['asset_code', 'direction'], 'rec_snap_asset_direction_idx');
        });

        // Partial index for unmatched/disputed only (PostgreSQL)
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "CREATE INDEX rec_snap_status_idx ON reconciliation_snapshots (status) " .
                "WHERE status IN ('unmatched', 'disputed')"
            );
        }

        // Direction check constraint
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE reconciliation_snapshots " .
                "ADD CONSTRAINT rec_snap_direction_check CHECK (direction IS NULL OR direction IN ('DR', 'CR')) NOT VALID"
            );
            DB::statement(
                "ALTER TABLE reconciliation_snapshots " .
                "ADD CONSTRAINT rec_snap_status_check CHECK (status IN ('raw', 'matched', 'unmatched', 'disputed')) NOT VALID"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Guard: refuse if matched or disputed rows exist
            $count = DB::table('reconciliation_snapshots')
                ->whereIn('status', ['matched', 'disputed'])
                ->count();
            if ($count > 0) {
                throw new \RuntimeException(
                    "Cannot drop reconciliation_snapshots: {$count} matched/disputed row(s) exist. " .
                    'Archive or resolve those snapshots first.'
                );
            }
        }

        Schema::dropIfExists('reconciliation_snapshots');
    }
};
