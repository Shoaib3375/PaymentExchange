<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Test-only: fixtures that must fabricate states the production guard forbids (terminal row mutation,
 * deletes) run with triggers disabled via session_replication_role = replica (test DB user is superuser).
 * Production code never does this. Phase 2B-1 storage notes list every use.
 */
final class HoldFixtureBypass
{
    public static function run(callable $fn): mixed
    {
        // Restore the caller's previous value (a teardown may already run as replica).
        $previous = (string) DB::scalar('SHOW session_replication_role');
        DB::statement("SET session_replication_role = 'replica'");
        try {
            return $fn();
        } finally {
            DB::statement('SET session_replication_role = '.DB::getPdo()->quote($previous));
        }
    }
}
