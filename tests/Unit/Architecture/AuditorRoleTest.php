<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Database\Seeders\RolesAndPermissionsSeeder;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * FE-M09a architectural test: Auditor role read-only enforcement.
 *
 * Plain PHPUnit — no database, no application boot.
 *
 * Uses reflection to read the ROLE_PERMISSIONS constant from the seeder
 * and asserts the auditor role contains ONLY view-* permissions, and
 * NONE of the write/modify permissions.
 */
class AuditorRoleTest extends TestCase
{
    /**
     * Explicit list of write/modify permission names that the auditor role
     * must NEVER hold. Any match here fails the test.
     */
    private const WRITE_PERMISSIONS = [
        'post-ledger-entry',
        'reverse-ledger-entry',
        'freeze-wallet',
        'adjust-wallet-balance',
        'approve-withdrawal',
        'reject-withdrawal',
        'resolve-reconciliation-case',
        'replay-webhooks',
        'approve-maker-checker',
        'emergency-override',
        'manage-roles',
        'manage-permissions',
        'manage-fee-config',
        'manage-rate-config',
        'manage-asset-config',
        'manage-withdrawal-limits',
        'manage-provider-config',
    ];

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function auditorPermissions(): array
    {
        $seeder = new ReflectionClass(RolesAndPermissionsSeeder::class);
        $constant = $seeder->getConstant('ROLE_PERMISSIONS');

        $this->assertIsArray($constant, 'ROLE_PERMISSIONS constant must be an array');
        $this->assertArrayHasKey('auditor', $constant, 'auditor key must exist in ROLE_PERMISSIONS');

        return $constant['auditor'];
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_auditor_role_exists_in_seeder(): void
    {
        $seeder = new ReflectionClass(RolesAndPermissionsSeeder::class);
        $constant = $seeder->getConstant('ROLE_PERMISSIONS');

        $this->assertIsArray($constant);
        $this->assertArrayHasKey('auditor', $constant, 'Auditor role must be defined in ROLE_PERMISSIONS');
    }

    public function test_every_auditor_permission_is_a_view_permission(): void
    {
        $permissions = $this->auditorPermissions();

        $this->assertNotEmpty($permissions, 'Auditor role must have at least one permission');

        foreach ($permissions as $permission) {
            $this->assertStringStartsWith(
                'view-',
                $permission,
                "Auditor permission '{$permission}' does not start with 'view-'. Auditor role must be strictly read-only.",
            );
        }
    }

    public function test_auditor_role_contains_no_write_or_modify_permissions(): void
    {
        $permissions = $this->auditorPermissions();

        foreach (self::WRITE_PERMISSIONS as $forbidden) {
            $this->assertNotContains(
                $forbidden,
                $permissions,
                "Auditor role must NOT contain write/modify permission '{$forbidden}'.",
            );
        }
    }

    public function test_auditor_does_not_hold_all_permissions_sentinel(): void
    {
        $permissions = $this->auditorPermissions();

        $this->assertNotContains(
            '__all__',
            $permissions,
            'Auditor must not use the __all__ sentinel (reserved for super_admin only).',
        );
    }

    public function test_super_admin_uses_all_sentinel(): void
    {
        $seeder = new ReflectionClass(RolesAndPermissionsSeeder::class);
        $constant = $seeder->getConstant('ROLE_PERMISSIONS');

        $this->assertSame(
            ['__all__'],
            $constant['super_admin'] ?? null,
            'super_admin must use the __all__ sentinel so it always receives every permission.',
        );
    }
}
