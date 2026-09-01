<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen currencies.code from varchar(10) to varchar(30)
 * to accommodate ChangeNOW ticker+network codes like USDT-ASSETHUB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->string('code', 30)->change();
        });
    }

    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->string('code', 10)->change();
        });
    }
};
