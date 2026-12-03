<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * FE-M09a: Governance seeder entry point.
 *
 * Idempotent — safe to run multiple times.
 * Delegates to RolesAndPermissionsSeeder which uses firstOrCreate for all
 * roles and permissions, and syncPermissions for role-to-permission mappings.
 *
 * Run: php artisan db:seed --class=GovernanceSeeder
 */
class GovernanceSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
    }
}
