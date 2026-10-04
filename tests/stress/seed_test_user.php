<?php
// Creates a non-admin test user for stress testing if they don't exist.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$email    = 'test@example.com';
$password = 'password';

$user = \App\Models\User::where('email', $email)->first();
if ($user) {
    printf("User already exists: %s (id=%d)\n", $user->email, $user->id);
} else {
    $user = \App\Models\User::create([
        'name'              => 'Stress Test User',
        'username'          => 'stress_test_user',
        'email'             => $email,
        'password'          => \Illuminate\Support\Facades\Hash::make($password),
        'email_verified_at' => now(),
        'country'           => 'US',
        'status'            => 'active',
        'kyc_status'        => 'none',
    ]);
    printf("Created user: %s (id=%d)\n", $user->email, $user->id);
}

// Verify login works
$res = \Illuminate\Support\Facades\Auth::attempt(['email' => $email, 'password' => $password]);
printf("Login check: %s\n", $res ? "✅ OK" : "❌ FAILED");
