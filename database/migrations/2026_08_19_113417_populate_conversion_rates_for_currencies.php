<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Populate conversion_rate from rate_to_base for currencies that don't have it set
        // The conversion_rate is the rate of 1 unit of this currency relative to the site base currency (BDT)
        DB::table('currencies')
            ->whereNull('conversion_rate')
            ->orWhere('conversion_rate', 0)
            ->update([
                'conversion_rate' => DB::raw('rate_to_base')
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // This is a data migration, reverting would lose data
        // Optionally set conversion_rate back to null
        DB::table('currencies')->update(['conversion_rate' => null]);
    }
};
