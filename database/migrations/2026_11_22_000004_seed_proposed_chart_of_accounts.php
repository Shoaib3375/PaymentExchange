<?php

use App\Domain\Ledger\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FE-M02 Part 1, migration D: seed the PROPOSED chart of accounts from config/fintech.php.
 *
 * Every row is status PROPOSED and enabled = false, so nothing can create an account or
 * resolve a posting rule until a human accountant approves it (Q32, G1). Idempotent: existing
 * rows are never touched. down() removes only rows that are still PROPOSED and unapproved.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ChartOfAccounts())->syncProposedDefaults();
    }

    public function down(): void
    {
        DB::table('ledger_account_mappings')->where('status', 'PROPOSED')->whereNull('approved_at')->delete();

        DB::table('ledger_account_types')
            ->where('status', 'PROPOSED')
            ->whereNull('approved_at')
            ->whereNotIn('code', DB::table('ledger_accounts')->whereNotNull('account_type_code')->select('account_type_code'))
            ->whereNotIn('code', DB::table('ledger_account_mappings')->select('account_type_code'))
            ->delete();
    }
};
