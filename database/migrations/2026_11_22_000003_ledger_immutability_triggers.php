<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M02 Part 1, migration C: database-level immutability for the ledger (PostgreSQL only).
 *
 * - ledger_postings, ledger_audit_events: UPDATE, DELETE, TRUNCATE always rejected. DELETE
 *   triggers also stop referential cascades from journal_entries, ledger_accounts and
 *   currencies (cascade actions fire row triggers on the referencing table).
 * - journal_entries: DELETE/TRUNCATE rejected. UPDATE restricted to the exact writes the
 *   legacy LedgerService performs (legacy rows) or to whitelisted state transitions (v2 rows).
 *   v2 uses an allow-list of mutable columns, so any column added later is immutable by default.
 * - accounting_periods: one open -> closed transition; never reopened, never deleted.
 * - ledger_accounts / ledger_account_types: identity columns frozen once postings/accounts exist.
 *
 * Limits: a PostgreSQL superuser can disable triggers (ALTER TABLE ... DISABLE TRIGGER or
 * session_replication_role = replica). The triggers are the enforced control for application
 * code and ordinary roles; REVOKE from a non-owner app role is a runbook step (Q12).
 *
 * Rollback: down() drops the triggers and functions only. No data changes. Break-glass use only.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        ['ledger_postings', 'ledger_postings_no_update', 'ledger_postings_no_delete', 'ledger_postings_no_truncate'],
        ['ledger_audit_events', 'ledger_audit_events_no_update', 'ledger_audit_events_no_delete', 'ledger_audit_events_no_truncate'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ledger_block_change() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION '% rows are immutable (% blocked)', TG_TABLE_NAME, TG_OP
        USING ERRCODE = 'integrity_constraint_violation';
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION ledger_postings_insert_guard() RETURNS trigger AS $$
DECLARE
    j_engine text;
    j_status text;
    a_currency bigint;
    a_active boolean;
    a_engine text;
BEGIN
    SELECT engine, status INTO j_engine, j_status FROM journal_entries WHERE id = NEW.journal_entry_id;
    IF j_engine IS DISTINCT FROM 'v2' THEN
        RETURN NEW; -- legacy behaviour is unchanged
    END IF;

    IF j_status <> 'pending' THEN
        RAISE EXCEPTION 'cannot add postings to a % journal', j_status USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.debit < 0 OR NEW.credit < 0 OR ((NEW.debit > 0) = (NEW.credit > 0)) THEN
        RAISE EXCEPTION 'a v2 posting must have exactly one positive side' USING ERRCODE = 'check_violation';
    END IF;

    SELECT currency_id, active, engine INTO a_currency, a_active, a_engine
      FROM ledger_accounts WHERE id = NEW.ledger_account_id;
    IF a_engine IS DISTINCT FROM 'v2' OR a_active IS NOT TRUE THEN
        RAISE EXCEPTION 'v2 postings require an active v2 account' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF a_currency <> NEW.currency_id THEN
        RAISE EXCEPTION 'posting currency differs from account currency' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION journal_entries_insert_guard() RETURNS trigger AS $$
BEGIN
    IF NEW.engine = 'v2' AND NEW.status <> 'pending' THEN
        RAISE EXCEPTION 'a v2 journal must be inserted as pending' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION journal_entries_guard_update() RETURNS trigger AS $$
DECLARE
    v2_mutable text[] := ARRAY['status','posted_at','reversed_by_id','reversed_at','reversal_reason','updated_at'];
    legacy_mutable text[] := ARRAY['status','reversal_of','updated_at'];
    n_lines integer;
    n_bad integer;
    p_status text;
    p_start timestamptz;
    p_end timestamptz;
    rev_ok integer;
BEGIN
    IF NEW.engine IS DISTINCT FROM OLD.engine OR NEW.id IS DISTINCT FROM OLD.id
       OR NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'journal identity and engine are immutable' USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    IF OLD.engine = 'legacy' THEN
        IF (to_jsonb(NEW) - legacy_mutable) IS DISTINCT FROM (to_jsonb(OLD) - legacy_mutable) THEN
            RAISE EXCEPTION 'posted journal data is immutable' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF NEW.status IS DISTINCT FROM OLD.status AND NOT
           ((OLD.status = 'pending' AND NEW.status = 'posted') OR (OLD.status = 'posted' AND NEW.status = 'reversed')) THEN
            RAISE EXCEPTION 'illegal journal status transition % -> %', OLD.status, NEW.status USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF NEW.reversal_of IS DISTINCT FROM OLD.reversal_of AND OLD.reversal_of IS NOT NULL THEN
            RAISE EXCEPTION 'reversal link is immutable' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;

    -- v2 rows
    IF (to_jsonb(NEW) - v2_mutable) IS DISTINCT FROM (to_jsonb(OLD) - v2_mutable) THEN
        RAISE EXCEPTION 'v2 journal data is immutable' USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    IF NEW.status IS NOT DISTINCT FROM OLD.status THEN
        IF NEW.posted_at IS DISTINCT FROM OLD.posted_at OR NEW.reversed_by_id IS DISTINCT FROM OLD.reversed_by_id
           OR NEW.reversed_at IS DISTINCT FROM OLD.reversed_at OR NEW.reversal_reason IS DISTINCT FROM OLD.reversal_reason THEN
            RAISE EXCEPTION 'v2 journal state fields change only with a status transition' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'pending' AND NEW.status = 'posted' THEN
        SELECT count(*) INTO n_lines FROM ledger_postings WHERE journal_entry_id = NEW.id;
        IF n_lines < 2 THEN
            RAISE EXCEPTION 'a posted journal needs at least 2 postings' USING ERRCODE = 'check_violation';
        END IF;

        SELECT count(*) INTO n_bad FROM (
            SELECT currency_id FROM ledger_postings WHERE journal_entry_id = NEW.id
            GROUP BY currency_id
            HAVING SUM(debit) <> SUM(credit) OR SUM(debit) <= 0
        ) x;
        IF n_bad > 0 THEN
            RAISE EXCEPTION 'journal is not balanced per asset' USING ERRCODE = 'check_violation';
        END IF;

        SELECT status, starts_at, ends_at INTO p_status, p_start, p_end
          FROM accounting_periods WHERE id = NEW.accounting_period_id FOR SHARE;
        IF p_status IS DISTINCT FROM 'open' THEN
            RAISE EXCEPTION 'journal period is missing or not open' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF NEW.booked_at IS NULL OR NEW.booked_at < p_start OR NEW.booked_at >= p_end THEN
            RAISE EXCEPTION 'booking time is outside the journal period' USING ERRCODE = 'check_violation';
        END IF;
        IF NEW.posted_at IS NULL OR NEW.reversed_by_id IS NOT NULL OR NEW.reversed_at IS NOT NULL OR NEW.reversal_reason IS NOT NULL THEN
            RAISE EXCEPTION 'invalid state fields for posted transition' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.status = 'posted' AND NEW.status = 'reversed' THEN
        IF NEW.reversed_by_id IS NULL OR NEW.reversed_at IS NULL OR NEW.reversal_reason IS NULL
           OR NEW.posted_at IS DISTINCT FROM OLD.posted_at THEN
            RAISE EXCEPTION 'reversal needs reversed_by_id, reversed_at and reason' USING ERRCODE = 'check_violation';
        END IF;
        SELECT count(*) INTO rev_ok FROM journal_entries
         WHERE id = NEW.reversed_by_id AND reversal_of = OLD.id AND entry_kind = 'reversal' AND status = 'posted';
        IF rev_ok <> 1 THEN
            RAISE EXCEPTION 'reversed_by_id must reference the posted reversal journal' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'illegal journal status transition % -> %', OLD.status, NEW.status USING ERRCODE = 'integrity_constraint_violation';
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION accounting_periods_insert_guard() RETURNS trigger AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('accounting_periods'));
    IF EXISTS (SELECT 1 FROM accounting_periods
                WHERE tstzrange(starts_at, ends_at) && tstzrange(NEW.starts_at, NEW.ends_at)) THEN
        RAISE EXCEPTION 'accounting period overlaps an existing period' USING ERRCODE = 'exclusion_violation';
    END IF;
    IF NEW.status <> 'open' THEN
        RAISE EXCEPTION 'a period is created open' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION accounting_periods_guard_update() RETURNS trigger AS $$
DECLARE
    mutable text[] := ARRAY['status','closed_at','closed_by_type','closed_by_id','close_reason','trial_balance_hash','updated_at'];
BEGIN
    IF OLD.status = 'closed' THEN
        RAISE EXCEPTION 'a closed accounting period is final' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF (to_jsonb(NEW) - mutable) IS DISTINCT FROM (to_jsonb(OLD) - mutable) THEN
        RAISE EXCEPTION 'accounting period boundaries are immutable' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.status = 'open' AND (NEW.closed_at IS NOT NULL OR NEW.trial_balance_hash IS NOT NULL) THEN
        RAISE EXCEPTION 'close fields require status closed' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION ledger_accounts_guard_update() RETURNS trigger AS $$
BEGIN
    IF (NEW.currency_id IS DISTINCT FROM OLD.currency_id OR NEW.owner_type IS DISTINCT FROM OLD.owner_type
        OR NEW.owner_id IS DISTINCT FROM OLD.owner_id OR NEW.account_type_code IS DISTINCT FROM OLD.account_type_code
        OR NEW.account_class IS DISTINCT FROM OLD.account_class OR NEW.normal_side IS DISTINCT FROM OLD.normal_side
        OR NEW.engine IS DISTINCT FROM OLD.engine OR NEW.account_type IS DISTINCT FROM OLD.account_type)
       AND EXISTS (SELECT 1 FROM ledger_postings WHERE ledger_account_id = OLD.id) THEN
        RAISE EXCEPTION 'identity of an account with postings is immutable' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF OLD.engine = 'v2' AND (NEW.account_class IS DISTINCT FROM OLD.account_class
        OR NEW.normal_side IS DISTINCT FROM OLD.normal_side OR NEW.account_type_code IS DISTINCT FROM OLD.account_type_code) THEN
        RAISE EXCEPTION 'v2 account classification is immutable' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;

CREATE OR REPLACE FUNCTION ledger_account_types_guard_update() RETURNS trigger AS $$
BEGIN
    IF (NEW.account_class IS DISTINCT FROM OLD.account_class OR NEW.normal_side IS DISTINCT FROM OLD.normal_side)
       AND EXISTS (SELECT 1 FROM ledger_accounts WHERE account_type_code = OLD.code) THEN
        RAISE EXCEPTION 'class and normal side are immutable once accounts use the type' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql SET search_path = public;
SQL);

        foreach (self::TRIGGERS as [$table, $upd, $del, $trunc]) {
            DB::unprepared("CREATE TRIGGER {$upd} BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION ledger_block_change()");
            DB::unprepared("CREATE TRIGGER {$del} BEFORE DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION ledger_block_change()");
            DB::unprepared("CREATE TRIGGER {$trunc} BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION ledger_block_change()");
        }

        DB::unprepared(<<<'SQL'
CREATE TRIGGER ledger_postings_insert_guard BEFORE INSERT ON ledger_postings
    FOR EACH ROW EXECUTE FUNCTION ledger_postings_insert_guard();

CREATE TRIGGER journal_entries_insert_guard BEFORE INSERT ON journal_entries
    FOR EACH ROW EXECUTE FUNCTION journal_entries_insert_guard();
CREATE TRIGGER journal_entries_guard_update BEFORE UPDATE ON journal_entries
    FOR EACH ROW EXECUTE FUNCTION journal_entries_guard_update();
CREATE TRIGGER journal_entries_no_delete BEFORE DELETE ON journal_entries
    FOR EACH ROW EXECUTE FUNCTION ledger_block_change();
CREATE TRIGGER journal_entries_no_truncate BEFORE TRUNCATE ON journal_entries
    FOR EACH STATEMENT EXECUTE FUNCTION ledger_block_change();

CREATE TRIGGER accounting_periods_insert_guard BEFORE INSERT ON accounting_periods
    FOR EACH ROW EXECUTE FUNCTION accounting_periods_insert_guard();
CREATE TRIGGER accounting_periods_guard_update BEFORE UPDATE ON accounting_periods
    FOR EACH ROW EXECUTE FUNCTION accounting_periods_guard_update();
CREATE TRIGGER accounting_periods_no_delete BEFORE DELETE ON accounting_periods
    FOR EACH ROW EXECUTE FUNCTION ledger_block_change();
CREATE TRIGGER accounting_periods_no_truncate BEFORE TRUNCATE ON accounting_periods
    FOR EACH STATEMENT EXECUTE FUNCTION ledger_block_change();

CREATE TRIGGER ledger_accounts_guard_update BEFORE UPDATE ON ledger_accounts
    FOR EACH ROW EXECUTE FUNCTION ledger_accounts_guard_update();
CREATE TRIGGER ledger_accounts_no_truncate BEFORE TRUNCATE ON ledger_accounts
    FOR EACH STATEMENT EXECUTE FUNCTION ledger_block_change();

CREATE TRIGGER ledger_account_types_guard_update BEFORE UPDATE ON ledger_account_types
    FOR EACH ROW EXECUTE FUNCTION ledger_account_types_guard_update();
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS ledger_postings_no_update ON ledger_postings;
DROP TRIGGER IF EXISTS ledger_postings_no_delete ON ledger_postings;
DROP TRIGGER IF EXISTS ledger_postings_no_truncate ON ledger_postings;
DROP TRIGGER IF EXISTS ledger_postings_insert_guard ON ledger_postings;
DROP TRIGGER IF EXISTS ledger_audit_events_no_update ON ledger_audit_events;
DROP TRIGGER IF EXISTS ledger_audit_events_no_delete ON ledger_audit_events;
DROP TRIGGER IF EXISTS ledger_audit_events_no_truncate ON ledger_audit_events;
DROP TRIGGER IF EXISTS journal_entries_insert_guard ON journal_entries;
DROP TRIGGER IF EXISTS journal_entries_guard_update ON journal_entries;
DROP TRIGGER IF EXISTS journal_entries_no_delete ON journal_entries;
DROP TRIGGER IF EXISTS journal_entries_no_truncate ON journal_entries;
DROP TRIGGER IF EXISTS accounting_periods_insert_guard ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_periods_guard_update ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_periods_no_delete ON accounting_periods;
DROP TRIGGER IF EXISTS accounting_periods_no_truncate ON accounting_periods;
DROP TRIGGER IF EXISTS ledger_accounts_guard_update ON ledger_accounts;
DROP TRIGGER IF EXISTS ledger_accounts_no_truncate ON ledger_accounts;
DROP TRIGGER IF EXISTS ledger_account_types_guard_update ON ledger_account_types;
DROP FUNCTION IF EXISTS ledger_block_change();
DROP FUNCTION IF EXISTS ledger_postings_insert_guard();
DROP FUNCTION IF EXISTS journal_entries_insert_guard();
DROP FUNCTION IF EXISTS journal_entries_guard_update();
DROP FUNCTION IF EXISTS accounting_periods_insert_guard();
DROP FUNCTION IF EXISTS accounting_periods_guard_update();
DROP FUNCTION IF EXISTS ledger_accounts_guard_update();
DROP FUNCTION IF EXISTS ledger_account_types_guard_update();
SQL);
    }
};
