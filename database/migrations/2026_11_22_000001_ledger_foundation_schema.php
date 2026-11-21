<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M02 Part 1, migration A: ledger foundation schema (additive).
 *
 * New tables: ledger_account_types, ledger_account_mappings, accounting_periods,
 * ledger_audit_events. New nullable/defaulted columns on journal_entries, ledger_accounts and
 * ledger_postings. Existing rows stay valid (engine = 'legacy'). Every new foreign key uses
 * RESTRICT. Nothing is dropped or retyped.
 *
 * Rollback: down() refuses when any engine = 'v2' journal exists, because dropping would
 * destroy posted financial records (restore from backup instead).
 */
return new class extends Migration
{
    public function up(): void
    {
        $pg = DB::getDriverName() === 'pgsql';

        Schema::create('ledger_account_types', function (Blueprint $table) {
            $table->string('code', 40)->primary();
            $table->string('account_class', 12);
            $table->char('normal_side', 1);
            $table->json('allowed_owner_types');
            $table->boolean('allow_negative_default')->default(false);
            $table->string('legacy_account_type', 40)->nullable();
            $table->string('status', 12)->default('PROPOSED');
            $table->boolean('enabled')->default(false);
            $table->string('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_ref')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('ledger_account_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 60);
            $table->string('leg_role', 40);
            $table->char('side', 1);
            $table->string('account_type_code', 40);
            $table->string('owner_scope', 20);
            $table->string('status', 12)->default('PROPOSED');
            $table->boolean('enabled')->default(false);
            $table->string('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['event_type', 'leg_role', 'side']);
            $table->foreign('account_type_code')->references('code')->on('ledger_account_types')->restrictOnDelete();
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->timestampTz('starts_at', 6)->unique();
            $table->timestampTz('ends_at', 6);
            $table->string('status', 10)->default('open');
            $table->timestampTz('closed_at', 6)->nullable();
            $table->string('closed_by_type', 20)->nullable();
            $table->unsignedBigInteger('closed_by_id')->nullable();
            $table->text('close_reason')->nullable();
            $table->char('trial_balance_hash', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->string('account_type_code', 40)->nullable();
            $table->string('account_class', 12)->nullable();
            $table->char('normal_side', 1)->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('purpose', 40)->nullable();
            $table->string('engine', 8)->default('legacy');
            $table->unsignedBigInteger('dim_provider_id')->nullable();
            $table->unsignedBigInteger('dim_treasury_id')->nullable();
            $table->unsignedBigInteger('dim_exchange_id')->nullable();

            $table->foreign('account_type_code')->references('code')->on('ledger_account_types')->restrictOnDelete();
            $table->index('account_type_code');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('engine', 8)->default('legacy');
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->char('content_hash', 64)->nullable();
            $table->string('posting_reference', 40)->nullable()->unique();
            $table->string('entry_kind', 20)->nullable();
            $table->timestampTz('booked_at', 6)->nullable();
            $table->date('value_date')->nullable();
            $table->foreignId('accounting_period_id')->nullable()->constrained('accounting_periods')->restrictOnDelete();
            $table->timestampTz('posted_at', 6)->nullable();
            $table->foreignId('adjustment_of_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestampTz('reversed_at', 6)->nullable();
            $table->text('reversal_reason')->nullable();
            $table->text('reason')->nullable();
            $table->string('approver_type', 20)->nullable();
            $table->unsignedBigInteger('approver_id')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->string('workflow_id', 64)->nullable();
            $table->string('source_event_id', 64)->nullable();
            $table->foreignId('rate_snapshot_id')->nullable()->constrained('rate_snapshots')->restrictOnDelete();

            $table->index(['engine', 'status']);
            $table->index(['reference_type', 'reference_id', 'entry_kind'], 'journal_entries_ref_kind_idx');
            $table->index('correlation_id');
        });

        Schema::table('ledger_postings', function (Blueprint $table) {
            $table->unsignedSmallInteger('line_no')->nullable();
            $table->unsignedBigInteger('dim_user_id')->nullable();
            $table->unsignedBigInteger('dim_wallet_id')->nullable();
            $table->unsignedBigInteger('dim_provider_id')->nullable();
            $table->unsignedBigInteger('dim_treasury_id')->nullable();
            $table->unsignedBigInteger('dim_exchange_id')->nullable();

            $table->index(['currency_id', 'dim_user_id'], 'ledger_postings_ccy_user_idx');
        });

        Schema::create('ledger_audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 30);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('accounting_period_id')->nullable()->constrained('accounting_periods')->restrictOnDelete();
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('approver_type', 20)->nullable();
            $table->unsignedBigInteger('approver_id')->nullable();
            $table->text('reason')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index('event');
        });

        if (! $pg) {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE ledger_account_types
    ADD CONSTRAINT lat_class CHECK (account_class IN ('ASSET','LIABILITY','EQUITY','REVENUE','EXPENSE')),
    ADD CONSTRAINT lat_side CHECK (normal_side IN ('D','C')),
    ADD CONSTRAINT lat_class_side CHECK (
        (account_class IN ('ASSET','EXPENSE') AND normal_side = 'D')
        OR (account_class IN ('LIABILITY','EQUITY','REVENUE') AND normal_side = 'C')),
    ADD CONSTRAINT lat_status CHECK (status IN ('PROPOSED','APPROVED')),
    ADD CONSTRAINT lat_enabled_needs_approval CHECK (NOT enabled OR (status = 'APPROVED' AND approved_by IS NOT NULL AND approved_at IS NOT NULL));

ALTER TABLE ledger_account_mappings
    ADD CONSTRAINT lam_side CHECK (side IN ('D','C')),
    ADD CONSTRAINT lam_status CHECK (status IN ('PROPOSED','APPROVED')),
    ADD CONSTRAINT lam_enabled_needs_approval CHECK (NOT enabled OR (status = 'APPROVED' AND approved_by IS NOT NULL AND approved_at IS NOT NULL));

ALTER TABLE accounting_periods
    ADD CONSTRAINT ap_range CHECK (ends_at > starts_at),
    ADD CONSTRAINT ap_status CHECK (status IN ('open','closed')),
    ADD CONSTRAINT ap_closed_complete CHECK (status = 'open' OR (closed_at IS NOT NULL AND trial_balance_hash IS NOT NULL AND closed_by_type IS NOT NULL));

ALTER TABLE ledger_accounts
    ADD CONSTRAINT la_engine CHECK (engine IN ('legacy','v2')),
    ADD CONSTRAINT la_v2_typed CHECK (engine = 'legacy' OR (account_type_code IS NOT NULL AND account_class IS NOT NULL AND normal_side IS NOT NULL));

ALTER TABLE journal_entries
    ADD CONSTRAINT je_engine CHECK (engine IN ('legacy','v2')),
    ADD CONSTRAINT je_entry_kind CHECK (entry_kind IS NULL OR entry_kind IN ('standard','reversal','correction','adjustment','opening_balance','reclass','fx_conversion')),
    ADD CONSTRAINT je_v2_posted_complete CHECK (engine = 'legacy' OR status = 'pending' OR (
        idempotency_key IS NOT NULL AND content_hash IS NOT NULL AND posting_reference IS NOT NULL
        AND entry_kind IS NOT NULL AND booked_at IS NOT NULL AND posted_at IS NOT NULL
        AND value_date IS NOT NULL AND accounting_period_id IS NOT NULL)),
    ADD CONSTRAINT je_v2_reversal_link CHECK (engine = 'legacy' OR ((entry_kind = 'reversal') = (reversal_of IS NOT NULL))),
    ADD CONSTRAINT je_v2_reason_required CHECK (engine = 'legacy' OR entry_kind IN ('standard','fx_conversion') OR (reason IS NOT NULL AND length(trim(reason)) > 0)),
    ADD CONSTRAINT je_v2_adjustment_link CHECK (engine = 'legacy' OR ((entry_kind IN ('correction','adjustment')) = (adjustment_of_id IS NOT NULL)));

CREATE UNIQUE INDEX je_v2_one_reversal_per_original ON journal_entries (reversal_of) WHERE engine = 'v2' AND reversal_of IS NOT NULL;
CREATE INDEX journal_entries_period_idx ON journal_entries (accounting_period_id);
CREATE INDEX journal_entries_adjustment_idx ON journal_entries (adjustment_of_id);

CREATE UNIQUE INDEX la_v2_unique_account ON ledger_accounts
    (owner_type, COALESCE(owner_id, 0), currency_id, account_type_code, COALESCE(purpose, '')) WHERE engine = 'v2';

CREATE UNIQUE INDEX ledger_postings_line_no_uq ON ledger_postings (journal_entry_id, line_no) WHERE line_no IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        if (Schema::hasColumn('journal_entries', 'engine')
            && DB::table('journal_entries')->where('engine', 'v2')->exists()) {
            throw new RuntimeException(
                'Refusing to roll back ledger foundation: v2 journals exist. Restore from backup instead.'
            );
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS je_v2_one_reversal_per_original;
DROP INDEX IF EXISTS journal_entries_period_idx;
DROP INDEX IF EXISTS journal_entries_adjustment_idx;
DROP INDEX IF EXISTS la_v2_unique_account;
DROP INDEX IF EXISTS ledger_postings_line_no_uq;
ALTER TABLE journal_entries
    DROP CONSTRAINT IF EXISTS je_engine, DROP CONSTRAINT IF EXISTS je_entry_kind,
    DROP CONSTRAINT IF EXISTS je_v2_posted_complete, DROP CONSTRAINT IF EXISTS je_v2_reversal_link,
    DROP CONSTRAINT IF EXISTS je_v2_reason_required, DROP CONSTRAINT IF EXISTS je_v2_adjustment_link;
ALTER TABLE ledger_accounts DROP CONSTRAINT IF EXISTS la_engine, DROP CONSTRAINT IF EXISTS la_v2_typed;
SQL);
        }

        Schema::dropIfExists('ledger_audit_events');

        Schema::table('ledger_postings', function (Blueprint $table) {
            $table->dropIndex('ledger_postings_ccy_user_idx');
            $table->dropColumn(['line_no', 'dim_user_id', 'dim_wallet_id', 'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id']);
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign(['accounting_period_id']);
            $table->dropForeign(['adjustment_of_id']);
            $table->dropForeign(['reversed_by_id']);
            $table->dropForeign(['rate_snapshot_id']);
            $table->dropIndex(['engine', 'status']);
            $table->dropIndex('journal_entries_ref_kind_idx');
            $table->dropIndex(['correlation_id']);
            $table->dropUnique(['idempotency_key']);
            $table->dropUnique(['posting_reference']);
            $table->dropColumn([
                'engine', 'idempotency_key', 'content_hash', 'posting_reference', 'entry_kind', 'booked_at',
                'value_date', 'accounting_period_id', 'posted_at', 'adjustment_of_id', 'reversed_by_id',
                'reversed_at', 'reversal_reason', 'reason', 'approver_type', 'approver_id', 'correlation_id',
                'workflow_id', 'source_event_id', 'rate_snapshot_id',
            ]);
        });

        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->dropForeign(['account_type_code']);
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['account_type_code']);
            $table->dropColumn([
                'account_type_code', 'account_class', 'normal_side', 'parent_id', 'purpose', 'engine',
                'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id',
            ]);
        });

        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('ledger_account_mappings');
        Schema::dropIfExists('ledger_account_types');
    }
};
