<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06 migration: creates the provider_responses append-only evidence table.
 *
 * This table stores every HTTP request made to or received from a provider.
 * It is append-only: a PostgreSQL trigger prevents any UPDATE after insert.
 * The down() method exists for pre-production use only; never run in production.
 *
 * Design: m06-design.md §2.1
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_responses', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // Which provider this call was made to or received from
            $table->foreignId('provider_id')
                ->constrained('liquidity_providers')
                ->restrictOnDelete(); // M06 rule: no cascade on evidence rows

            // Optional links (nullable — a response may arrive before execution row exists)
            $table->foreignId('provider_execution_id')
                ->nullable()
                ->constrained('provider_executions')
                ->nullOnDelete(); // execution deleted during cleanup: preserve evidence

            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->nullOnDelete();

            // Direction: 'outbound' = we called the provider; 'inbound' = provider called us
            $table->enum('direction', ['outbound', 'inbound'])->default('outbound');

            // HTTP layer
            $table->string('http_method', 10)->nullable();      // GET, POST, etc.
            $table->text('endpoint_url')->nullable();            // REDACTED: no API key in URL
            $table->unsignedSmallInteger('http_status')->nullable(); // 200, 429, 503, etc.
            $table->unsignedInteger('latency_ms')->nullable();   // round-trip milliseconds

            // Payload evidence (redacted before storage — see ProviderResponseRedactor)
            $table->json('request_headers_redacted')->nullable();
            $table->json('request_body_redacted')->nullable();
            $table->json('response_headers_redacted')->nullable();
            $table->json('response_body_redacted')->nullable();

            // Classification
            $table->string('operation', 64)->nullable();   // 'createExecution', 'getStatus', etc.
            $table->boolean('is_error')->default(false);
            $table->string('error_class', 128)->nullable();     // PHP exception class
            $table->text('error_message_redacted')->nullable();

            // Append-only marker: once written, no UPDATE is allowed by application code.
            // Enforced by this Postgres trigger + convention in the service layer.
            $table->timestamp('recorded_at')->useCurrent();

            // Indexes
            $table->index(['provider_id', 'recorded_at']);
            $table->index(['order_id', 'recorded_at']);
            $table->index(['provider_execution_id']);
            $table->index(['direction', 'is_error', 'recorded_at']);
        });

        // Append-only trigger — PostgreSQL only.
        // Prevents any UPDATE on this table after insert.
        // Named function so it can be replaced idempotently.
        if (config('database.default') === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION provider_responses_no_update()
                RETURNS TRIGGER LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'provider_responses rows are append-only and cannot be updated';
                END;
                $$;

                CREATE TRIGGER trg_provider_responses_no_update
                    BEFORE UPDATE ON provider_responses
                    FOR EACH ROW EXECUTE FUNCTION provider_responses_no_update();
            SQL);
        }
    }

    public function down(): void
    {
        // FORWARD-ONLY after first production run. This down() exists for
        // pre-production use only. Before running in any shared environment,
        // take a full database backup first.
        if (config('database.default') === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_provider_responses_no_update ON provider_responses;');
            DB::unprepared('DROP FUNCTION IF EXISTS provider_responses_no_update();');
        }

        Schema::dropIfExists('provider_responses');
    }
};
