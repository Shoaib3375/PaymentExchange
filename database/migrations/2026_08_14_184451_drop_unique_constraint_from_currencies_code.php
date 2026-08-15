<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Use raw SQL to drop the unique constraint if it exists
        // Different databases have different ways to check/drop constraints
        $driver = DB::getDriverName();
        
        if ($driver === 'pgsql') {
            // PostgreSQL way - use information_schema to check first
            $constraintExists = DB::select(
                "SELECT constraint_name FROM information_schema.table_constraints 
                 WHERE table_name = 'currencies' AND constraint_name = 'currencies_code_unique'"
            );
            
            if (!empty($constraintExists)) {
                DB::statement('ALTER TABLE currencies DROP CONSTRAINT currencies_code_unique');
            }
        } else if ($driver === 'mysql') {
            // MySQL way
            DB::statement('ALTER TABLE currencies DROP INDEX currencies_code_unique');
        } else if ($driver === 'sqlite') {
            // SQLite doesn't support dropping constraints easily, so we skip
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Do nothing on rollback - we're not recreating the constraint
    }
};


