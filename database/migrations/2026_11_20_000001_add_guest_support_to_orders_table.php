<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guest live orders: orders.user_id becomes nullable (NULL = guest order) and
 * four additive columns are added. Existing rows are untouched.
 *
 *   guest_token_hash     sha256 of the per-order guest token (token never stored)
 *   guest_email          optional contact email supplied by the guest
 *   refund_address       optional refund address (sent only to providers that support it)
 *   created_from_country ISO-2 country resolved from a trusted header, audit only
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreignId('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('guest_token_hash', 64)->nullable()->index();
            $table->string('guest_email', 190)->nullable();
            $table->string('refund_address', 200)->nullable();
            $table->string('created_from_country', 2)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Cannot restore NOT NULL on orders.user_id while guest orders exist.');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['guest_token_hash']);
            $table->dropColumn(['guest_token_hash', 'guest_email', 'refund_address', 'created_from_country']);

            $table->dropForeign(['user_id']);
            $table->foreignId('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
