<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M09a: Add ip_address column to permission_changes table.
 *
 * The original migration did not include ip_address. This additive migration
 * adds the nullable column so the listener can record the requesting IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permission_changes', static function (Blueprint $table): void {
            $table->string('ip_address', 45)->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('permission_changes', static function (Blueprint $table): void {
            $table->dropColumn('ip_address');
        });
    }
};
