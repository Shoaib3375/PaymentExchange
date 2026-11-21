<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M03 Fix 1: TRUNCATE guard on ledger_accounts (review-m02.md finding #3).
 *
 * Approach: BEFORE TRUNCATE statement-level trigger using a dedicated function
 * fn_ledger_accounts_no_truncate(). This is distinct from the shared ledger_block_change()
 * used by M02, so the down() can drop it cleanly without affecting M02 triggers.
 *
 * Note: the M02 migration (2026_11_22_000003) already adds ledger_accounts_no_truncate
 * via ledger_block_change(). This migration is idempotent: IF NOT EXISTS guards prevent
 * errors on a fresh DB where M02 runs first; on a DB where M02 ran, the trigger already
 * exists and the CREATE IF NOT EXISTS is a no-op. The down() drops only the objects this
 * migration created; it does NOT drop the M02 trigger.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Create the dedicated guard function for this migration.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fn_ledger_accounts_no_truncate()
RETURNS trigger LANGUAGE plpgsql SET search_path = public AS $$
BEGIN
    RAISE EXCEPTION 'TRUNCATE on ledger_accounts is not permitted'
        USING ERRCODE = 'integrity_constraint_violation';
END;
$$;
SQL);

        // Add the trigger only if the M02 trigger (ledger_accounts_no_truncate) is absent.
        // On a DB where M02 already ran, ledger_accounts_no_truncate already exists via
        // ledger_block_change(), so we skip adding a duplicate.
        $exists = DB::selectOne(<<<'SQL'
SELECT 1 AS found
FROM pg_trigger t
JOIN pg_class c ON c.oid = t.tgrelid
WHERE c.relname = 'ledger_accounts'
  AND t.tgname = 'ledger_accounts_no_truncate'
SQL);

        if (! $exists) {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ledger_accounts_no_truncate
BEFORE TRUNCATE ON ledger_accounts
FOR EACH STATEMENT EXECUTE FUNCTION fn_ledger_accounts_no_truncate();
SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Only drop the trigger if it uses our dedicated function (not the M02 ledger_block_change).
        // This protects the M02 trigger when this migration is rolled back independently.
        DB::unprepared(<<<'SQL'
DO $$
DECLARE
    fn_oid oid;
    tg_fn oid;
BEGIN
    -- Resolve our function OID
    SELECT oid INTO fn_oid FROM pg_proc
    WHERE proname = 'fn_ledger_accounts_no_truncate' AND pronamespace = 'public'::regnamespace
    LIMIT 1;

    IF fn_oid IS NULL THEN
        RETURN;
    END IF;

    -- Check if the trigger points to our function
    SELECT t.tgfoid INTO tg_fn
    FROM pg_trigger t
    JOIN pg_class c ON c.oid = t.tgrelid
    WHERE c.relname = 'ledger_accounts' AND t.tgname = 'ledger_accounts_no_truncate';

    IF tg_fn = fn_oid THEN
        DROP TRIGGER IF EXISTS ledger_accounts_no_truncate ON ledger_accounts;
    END IF;
END;
$$;
DROP FUNCTION IF EXISTS fn_ledger_accounts_no_truncate();
SQL);
    }
};
