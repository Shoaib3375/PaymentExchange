<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1b D6c: optional network tag on ledger accounts (custody accounts of multi-network assets).
 *
 * Additive and nullable. No backfill: existing accounts stay NULL and are never guessed, merged
 * or split. The column is not part of the account identity frozen by ledger_accounts_guard_update
 * (currency, owner, type, class, side, engine), so an untagged account can be tagged later
 * without touching postings. The FK is RESTRICT like every FE-M02 foreign key.
 *
 * down() drops only this index/FK/column (the tags are the only data lost; the tagging audit
 * trail lives in ledger_audit_events and is not touched).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ledger_accounts', 'asset_network_id')) {
            Schema::table('ledger_accounts', function (Blueprint $table) {
                $table->foreignId('asset_network_id')->nullable()->constrained('asset_networks')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ledger_accounts', 'asset_network_id')) {
            Schema::table('ledger_accounts', function (Blueprint $table) {
                $table->dropForeign(['asset_network_id']);
                $table->dropColumn('asset_network_id');
            });
        }
    }
};
