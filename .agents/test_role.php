<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

DB::beginTransaction();

$exists = \Spatie\Permission\Models\Role::where('name', 'admin_test3')->exists();
echo "Role exists before create: " . ($exists ? 'yes' : 'no') . "\n";

$r = \Spatie\Permission\Models\Role::create(['name' => 'admin_test3']);
echo "Created role ID: " . $r->id . "\n";
echo "Guard: " . $r->guard_name . "\n";

app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

$u = \App\Models\User::factory()->create(['status' => 'active', 'is_admin' => true]);
echo "Created user ID: " . $u->id . "\n";

try {
    $u->assignRole('admin_test3');
    echo "Role assigned successfully!\n";
} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

DB::rollBack();
