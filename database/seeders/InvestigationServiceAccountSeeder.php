<?php

namespace Database\Seeders;

use App\Domain\Investigation\InvestigationServiceIdentity;
use Illuminate\Database\Seeder;

/**
 * FE-M11.1: creates the dedicated, read-only AGIO investigation service user (role service_account).
 * Requires RolesAndPermissionsSeeder to have run. Idempotent. Issues no token: use
 * `php artisan fintech:investigation-issue-token`.
 */
class InvestigationServiceAccountSeeder extends Seeder
{
    public function run(): void
    {
        InvestigationServiceIdentity::ensure();
    }
}
