<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('user_two_factor_authentications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->onDelete('cascade');

            // Encrypted active TOTP secret (promoted from pending on enable)
            $table->text('secret')->nullable();

            // Encrypted enrollment secret (cleared after enable)
            $table->text('pending_secret')->nullable();

            // When the pending enrollment expires (10 minutes from setup start)
            $table->timestamp('pending_expires_at')->nullable();

            // When 2FA was activated
            $table->timestamp('enabled_at')->nullable();

            // Last matched TOTP time-step counter — replay prevention
            $table->bigInteger('last_used_step')->nullable();

            // Array of individually bcrypt-hashed recovery codes (JSONB)
            $table->jsonb('recovery_codes')->nullable();

            // Last time 2FA was successfully confirmed
            $table->timestamp('confirmed_at')->nullable();

            $table->timestamps();

            // Each user can have only one 2FA record
            $table->unique('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_two_factor_authentications');
    }
};
