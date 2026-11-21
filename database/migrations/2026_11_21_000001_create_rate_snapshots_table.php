<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M01 part A: immutable rate snapshots (AT-M01-04).
 *
 * Additive. One new table; no existing table or column is touched. Asset identity is
 * stored as `asset_key` strings (no foreign key to `currencies`), so currency rows,
 * including guest-used ones, are unaffected. `subject_type`/`subject_id` let a later,
 * owner-approved step link a snapshot to an executed exchange or order without
 * altering those tables.
 *
 * Amounts and rates use unconstrained `numeric` so no digit is silently rounded by
 * PostgreSQL. PostgreSQL only: the immutability trigger rejects UPDATE and DELETE.
 * Rollback: down() drops the trigger, function and table (data in it is lost).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();

            $table->string('base_asset_key', 120);
            $table->unsignedSmallInteger('base_decimals');
            $table->string('quote_asset_key', 120);
            $table->unsignedSmallInteger('quote_decimals');
            $table->string('direction', 4);

            $table->rawColumn('bid', 'numeric');
            $table->rawColumn('ask', 'numeric');
            $table->rawColumn('mid', 'numeric');
            $table->rawColumn('provider_rate', 'numeric')->nullable();
            $table->rawColumn('customer_rate', 'numeric');
            $table->rawColumn('spread_bps', 'numeric');

            $table->rawColumn('base_amount', 'numeric');
            $table->rawColumn('quote_amount', 'numeric');
            $table->rawColumn('exact_quote_amount', 'numeric');
            $table->rawColumn('fee_amount', 'numeric');
            $table->string('rounding_mode', 12);
            $table->string('rounding_operation', 60);

            $table->string('source', 100);
            $table->timestampTz('source_observed_at', 6);
            $table->timestampTz('quoted_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->string('pricing_version', 20);
            $table->json('payload')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['subject_type', 'subject_id'], 'rate_snapshots_subject_idx');
            $table->index(['base_asset_key', 'quote_asset_key', 'quoted_at'], 'rate_snapshots_pair_idx');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE rate_snapshots
            ADD CONSTRAINT rate_snapshots_positive_rates CHECK (bid > 0 AND ask >= bid AND mid >= bid AND mid <= ask AND customer_rate > 0),
            ADD CONSTRAINT rate_snapshots_direction CHECK (direction IN (\'BUY\', \'SELL\')),
            ADD CONSTRAINT rate_snapshots_expiry CHECK (expires_at > quoted_at)');

        DB::unprepared("CREATE OR REPLACE FUNCTION rate_snapshots_immutable() RETURNS trigger AS \$\$
            BEGIN
                RAISE EXCEPTION 'rate_snapshots rows are immutable (% blocked)', TG_OP;
            END;
            \$\$ LANGUAGE plpgsql");

        DB::unprepared('CREATE TRIGGER rate_snapshots_no_change
            BEFORE UPDATE OR DELETE ON rate_snapshots
            FOR EACH ROW EXECUTE FUNCTION rate_snapshots_immutable()');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS rate_snapshots_no_change ON rate_snapshots');
            DB::unprepared('DROP FUNCTION IF EXISTS rate_snapshots_immutable()');
        }

        Schema::dropIfExists('rate_snapshots');
    }
};
