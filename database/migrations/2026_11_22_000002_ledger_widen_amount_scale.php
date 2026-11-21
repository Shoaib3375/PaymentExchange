<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M02 Part 1, migration B (D-M02-3): widen ledger_postings.debit/credit from
 * numeric(30,8) to numeric(40,18).
 *
 * Why: assets with more than 8 decimals (ETH has 18) would be silently rounded by PostgreSQL
 * on insert. Integer digits stay at 22, so every existing value is preserved exactly.
 *
 * RISK: changing the scale rewrites the table under an ACCESS EXCLUSIVE lock. Run only on the
 * local/test DB until production table size is known and a staging copy plus backup/restore
 * test exist (roadmap start gates 3 and 4). Kept in its own file so it can be held separately.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE ledger_postings
            ALTER COLUMN debit TYPE numeric(40,18),
            ALTER COLUMN credit TYPE numeric(40,18)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $lossy = DB::selectOne('SELECT COUNT(*) AS c FROM ledger_postings
            WHERE debit <> round(debit, 8) OR credit <> round(credit, 8)');

        if ((int) $lossy->c > 0) {
            throw new RuntimeException('Refusing to narrow ledger_postings: rows have more than 8 decimal places.');
        }

        DB::statement('ALTER TABLE ledger_postings
            ALTER COLUMN debit TYPE numeric(30,8),
            ALTER COLUMN credit TYPE numeric(30,8)');
    }
};
