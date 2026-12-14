<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the read-only Private Send operator permission and gives it to the admin roles.
 * Idempotent. Deliberately NOT called from DatabaseSeeder: run it by hand when the feature is rolled out:
 *   php artisan db:seed --class=PrivateSendPermissionsSeeder
 */
class PrivateSendPermissionsSeeder extends Seeder
{
    public const PERMISSION = 'view-private-send';

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        foreach (['admin', 'super-admin', 'super_admin'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            $role?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
