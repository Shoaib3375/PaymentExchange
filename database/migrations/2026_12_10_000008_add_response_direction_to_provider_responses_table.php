<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06 fix: adds 'response' as a valid value for the provider_responses.direction enum.
 *
 * The original migration created direction as enum('outbound','inbound').
 * ProviderApiLogger now writes a second INSERT row with direction='response' for
 * the response half of each outbound call, instead of issuing an UPDATE that the
 * append-only PG trigger blocks.
 *
 * PostgreSQL: ALTER TYPE ... is not needed; we ALTER COLUMN using the native approach.
 * MySQL/SQLite (test environments): enum is emulated, ALTER COLUMN works directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = config('database.default');

        if ($driver === 'pgsql') {
            // PostgreSQL: use a CHECK constraint approach — Eloquent enums on PG
            // are stored as VARCHAR with a check constraint by Blueprint::enum().
            DB::unprepared(<<<'SQL'
                ALTER TABLE provider_responses
                    DROP CONSTRAINT IF EXISTS provider_responses_direction_check;

                ALTER TABLE provider_responses
                    ADD CONSTRAINT provider_responses_direction_check
                    CHECK (direction IN ('outbound', 'inbound', 'response'));
            SQL);
        } elseif ($driver === 'mysql') {
            DB::unprepared(
                "ALTER TABLE provider_responses MODIFY COLUMN direction ENUM('outbound', 'inbound', 'response') NOT NULL DEFAULT 'outbound'"
            );
        }
        // SQLite (used in test suite) has no enforcement on enum/check — no action needed.
    }

    public function down(): void
    {
        $driver = config('database.default');

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE provider_responses
                    DROP CONSTRAINT IF EXISTS provider_responses_direction_check;

                ALTER TABLE provider_responses
                    ADD CONSTRAINT provider_responses_direction_check
                    CHECK (direction IN ('outbound', 'inbound'));
            SQL);
        } elseif ($driver === 'mysql') {
            DB::unprepared(
                "ALTER TABLE provider_responses MODIFY COLUMN direction ENUM('outbound', 'inbound') NOT NULL DEFAULT 'outbound'"
            );
        }
    }
};
