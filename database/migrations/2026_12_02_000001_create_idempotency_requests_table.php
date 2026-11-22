<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M05: Idempotency requests table.
 *
 * The response_snapshot column is defined as ->json() for Eloquent/MySQL compatibility.
 * On PostgreSQL the column is stored as jsonb automatically when using ->json().
 *
 * All monetary values are NEVER stored here — this table records request identity
 * and response metadata only. No floats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_requests', function (Blueprint $table): void {
            $table->bigIncrements('id');

            // Actor who submitted the request (polymorphic ownership).
            $table->unsignedBigInteger('actor_id');
            $table->string('actor_type', 100);

            // Operation category (e.g. 'withdrawal', 'exchange', 'deposit').
            $table->string('operation_type', 100);

            // Client-supplied idempotency key (opaque string, e.g. UUID).
            $table->string('idempotency_key', 255);

            // SHA-256 hex digest of the canonical request payload.
            // Used to detect fingerprint-mismatch conflicts.
            $table->char('request_fingerprint', 64);

            // Lifecycle state.
            $table->enum('status', ['PROCESSING', 'COMPLETED', 'FAILED', 'EXPIRED'])
                  ->default('PROCESSING');

            // Opaque reference to the created resource (e.g. 'withdrawal:42').
            $table->string('result_reference', 500)->nullable();

            // Serialised response body for replay. ->json() is used for portability;
            // PostgreSQL stores this column as jsonb.
            $table->json('response_snapshot')->nullable();

            // Failure classification: TRANSIENT allows retry after backoff;
            // PERMANENT does not.
            $table->enum('error_type', ['TRANSIENT', 'PERMANENT'])->nullable();

            // Standard created_at / completed_at timestamps (nullable completed_at).
            $table->timestamp('created_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // Hard expiry: sweep job marks rows EXPIRED after this point.
            $table->timestamp('expires_at');

            // ── Constraints ───────────────────────────────────────────────────

            // One active idempotency record per actor + operation + key.
            $table->unique(
                ['actor_id', 'actor_type', 'operation_type', 'idempotency_key'],
                'idempotency_requests_actor_op_key_unique',
            );

            // Expiry sweep: SELECT … WHERE status != 'EXPIRED' AND expires_at < NOW()
            $table->index(['status', 'expires_at'], 'idempotency_requests_status_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_requests');
    }
};
