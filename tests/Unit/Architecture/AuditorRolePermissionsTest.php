<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Database\Seeders\RolesAndPermissionsSeeder;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * FE-M09a architectural test: Auditor role permissions are view-only.
 *
 * Plain PHPUnit — no database, no application boot.
 *
 * Uses reflection to read the ROLE_PERMISSIONS constant from the seeder
 * and asserts the auditor role contains ONLY view-* permissions.
 */
class AuditorRolePermissionsTest extends TestCase
{
    public function test_auditor_role_has_only_view_permissions(): void
    {
        $auditor = $this->auditorPermissions();
        $this->assertNotEmpty($auditor, 'Auditor should have at least one permission');

        foreach ($auditor as $permission) {
            $this->assertStringStartsWith('view-', $permission,
                "Auditor has non-view permission: {$permission}");
        }
    }

    public function test_auditor_has_at_least_one_permission(): void
    {
        $auditor = $this->auditorPermissions();

        $this->assertGreaterThan(0, count($auditor),
            'Auditor role must have at least one permission defined');
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function auditorPermissions(): array
    {
        $reflection = new ReflectionClass(RolesAndPermissionsSeeder::class);
        $constant   = $reflection->getConstant('ROLE_PERMISSIONS');

        $this->assertIsArray($constant, 'ROLE_PERMISSIONS constant must be an array');
        $this->assertArrayHasKey('auditor', $constant, 'auditor key must exist in ROLE_PERMISSIONS');

        return $constant['auditor'];
    }
}
