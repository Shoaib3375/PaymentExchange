<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // First, rename the column
        Schema::table('exchange_requests', function (Blueprint $table) {
            $table->renameColumn('receiving_wallet', 'receiving_wallet_data');
        });
        
        // Then change the type to JSON using raw SQL for PostgreSQL compatibility
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE exchange_requests ALTER COLUMN receiving_wallet_data TYPE json USING receiving_wallet_data::json');
        } else {
            Schema::table('exchange_requests', function (Blueprint $table) {
                $table->json('receiving_wallet_data')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Change back to string
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE exchange_requests ALTER COLUMN receiving_wallet_data TYPE varchar(500) USING receiving_wallet_data::varchar(500)');
        } else {
            Schema::table('exchange_requests', function (Blueprint $table) {
                $table->string('receiving_wallet_data')->nullable()->change();
            });
        }
        
        Schema::table('exchange_requests', function (Blueprint $table) {
            $table->renameColumn('receiving_wallet_data', 'receiving_wallet');
        });
    }
};
