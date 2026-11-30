<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M07: Add missing columns to outbox_events.
 *
 * Existing columns (not touched):
 *   id, event_id, event_type, payload, published_at, attempts, last_error, created_at, updated_at
 *
 * Added columns:
 *   aggregate_type, aggregate_id, schema_version, correlation_id, causation_id,
 *   status, retry_count, max_retries, scheduled_at, replay_of
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->string('aggregate_type')->nullable()->after('event_type');
            $table->string('aggregate_id')->nullable()->after('aggregate_type');
            $table->string('schema_version', 20)->default('1.0')->after('aggregate_id');
            $table->string('correlation_id')->nullable()->after('schema_version');
            $table->string('causation_id')->nullable()->after('correlation_id');

            // Status enum: PENDING is the default state for new rows.
            // existing rows with published_at set will be treated as PUBLISHED by application logic.
            $table->string('status', 20)->default('PENDING')->after('causation_id');

            // retry_count mirrors attempts but is scoped to FE-M07 relay logic.
            // attempts remains for backward-compat with pre-M07 relay code.
            $table->unsignedInteger('retry_count')->default(0)->after('status');
            $table->unsignedInteger('max_retries')->default(5)->after('retry_count');

            // scheduled_at: null means "ready now"; set for delayed retries.
            $table->timestamp('scheduled_at')->nullable()->after('max_retries');

            // replay_of: UUID of the original event row this row is replaying.
            $table->string('replay_of')->nullable()->after('scheduled_at');
        });

        // Index for relay query: WHERE status IN ('PENDING') AND (scheduled_at IS NULL OR scheduled_at <= now())
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->index(['status', 'scheduled_at'], 'outbox_events_status_scheduled_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->dropIndex('outbox_events_status_scheduled_at_idx');
            $table->dropColumn([
                'aggregate_type',
                'aggregate_id',
                'schema_version',
                'correlation_id',
                'causation_id',
                'status',
                'retry_count',
                'max_retries',
                'scheduled_at',
                'replay_of',
            ]);
        });
    }
};
