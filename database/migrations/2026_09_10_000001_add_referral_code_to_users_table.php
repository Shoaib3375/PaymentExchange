<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 32)->nullable()->unique()->after('username');
        });

        // Backfill existing users with unique referral codes
        User::query()->whereNull('referral_code')->chunkById(100, function ($users) {
            foreach ($users as $user) {
                $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $user->username ?: 'USER'));
                if (strlen($base) < 3) {
                    $base = 'USER';
                }
                $code = substr($base, 0, 8) . rand(100, 999);
                while (User::where('referral_code', $code)->exists()) {
                    $code = substr($base, 0, 6) . strtoupper(Str::random(4));
                }
                $user->updateQuietly(['referral_code' => $code]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('referral_code');
        });
    }
};
