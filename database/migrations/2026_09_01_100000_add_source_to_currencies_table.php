<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add `source` column to currencies.
 *
 * classic — manually created by the operator (your own rates, own gateway)
 * live    — synced from ChangeNOW; rates come from the provider API
 *
 * All existing rows are tagged 'classic' because they were there before
 * ChangeNOW sync was introduced. The SyncChangeNowCurrencies job sets
 * source = 'live' on newly inserted rows going forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->enum('source', ['classic', 'live'])
                ->default('classic')
                ->after('status');
        });

        // Tag all existing rows as classic (they were manually created)
        DB::table('currencies')->update(['source' => 'classic']);
    }

    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
