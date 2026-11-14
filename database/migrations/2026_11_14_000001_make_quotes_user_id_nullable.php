<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Make quotes.user_id nullable to support guest (unauthenticated) quote requests.
 *
 * A NULL user_id means the quote was requested by a guest.
 * Guest quotes can still be accepted and turned into orders via the guest exchange flow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            // Drop the existing non-nullable foreign key constraint first,
            // then re-add it as nullable with cascadeOnDelete.
            $table->dropForeign(['user_id']);
            $table->foreignId('user_id')
                ->nullable()
                ->change();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreignId('user_id')
                ->nullable(false)
                ->change();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }
};
