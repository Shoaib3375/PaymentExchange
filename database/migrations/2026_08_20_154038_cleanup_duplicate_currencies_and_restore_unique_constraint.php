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
        // Step 1: Delete duplicate currency records (keep only the proper currencies)
        // We'll keep currencies where name matches their proper full name, not payment provider names
        
        // Delete any currencies that look like payment providers (Wise, Paypal, Skrill, etc.)
        DB::table('currencies')->where('name', 'LIKE', '%Wise%')->where('name', 'LIKE', '%USD%')->delete();
        DB::table('currencies')->where('name', 'LIKE', '%Paypal%')->delete();
        DB::table('currencies')->where('name', 'LIKE', '%Skrill%')->delete();
        
        // Delete any USD entries that aren't "US Dollar"
        DB::table('currencies')->where('code', 'USD')->where('name', '!=', 'US Dollar')->delete();
        
        // Delete any EUR entries that aren't "Euro"
        DB::table('currencies')->where('code', 'EUR')->where('name', '!=', 'Euro')->delete();
        
        // Delete any BDT entries that aren't "Bangladeshi Taka"
        DB::table('currencies')->where('code', 'BDT')->where('name', '!=', 'Bangladeshi Taka')->delete();
        
        // Step 2: Restore the unique constraint on currency code
        $driver = DB::getDriverName();
        
        if ($driver === 'mysql') {
            // Check if unique index already exists
            $indexes = DB::select("SHOW INDEX FROM currencies WHERE Key_name = 'currencies_code_unique'");
            if (empty($indexes)) {
                DB::statement('ALTER TABLE currencies ADD UNIQUE INDEX currencies_code_unique (code)');
            }
        } else if ($driver === 'pgsql') {
            // PostgreSQL
            $constraintExists = DB::select(
                "SELECT constraint_name FROM information_schema.table_constraints 
                 WHERE table_name = 'currencies' AND constraint_name = 'currencies_code_unique'"
            );
            if (empty($constraintExists)) {
                DB::statement('ALTER TABLE currencies ADD CONSTRAINT currencies_code_unique UNIQUE (code)');
            }
        } else if ($driver === 'sqlite') {
            // SQLite - we need to recreate the table, but let's skip for now
            // This is more complex and requires recreating the table
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Drop the unique constraint again if needed
        $driver = DB::getDriverName();
        
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE currencies DROP INDEX IF EXISTS currencies_code_unique');
        } else if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE currencies DROP CONSTRAINT IF EXISTS currencies_code_unique');
        }
    }
};
