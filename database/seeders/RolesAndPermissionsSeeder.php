<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * FE-M09a: Granular RBAC foundation.
 *
 * Idempotent — safe to run multiple times. Uses firstOrCreate so existing
 * rows are not duplicated, and syncPermissions so the role-to-permission
 * mapping stays exact.
 *
 * Guard: web (matches existing seeded roles and the sanctum API layer reads
 * it transparently via HasRoles trait).
 *
 * RULE: No permissions are granted solely because an account has an admin
 * role. All permissions are explicitly listed per role.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    // ── Permission definitions ────────────────────────────────────────────────

    private const FINANCIAL_PERMISSIONS = [
        'view-ledger',
        'post-ledger-entry',
        'reverse-ledger-entry',
        'view-wallet',
        'freeze-wallet',
        'adjust-wallet-balance',
        'approve-withdrawal',
        'reject-withdrawal',
        'view-audit-log',
        'view-reconciliation',
        'resolve-reconciliation-case',
        'view-webhooks',
        'replay-webhooks',
        'view-provider-logs',
        // Phase 2: maker-checker manual release of stranded withdrawal holds (finance_admin + super_admin only).
        'release-wallet-hold',
        // Phase 2B-1 (O4): maker-checker repair of an approved withdrawal with an active hold (finance_admin + super_admin only).
        'repair-wallet-hold',
    ];

    private const GOVERNANCE_PERMISSIONS = [
        'approve-maker-checker',
        'view-maker-checker',
        'emergency-override',
        'manage-roles',
        'manage-permissions',
        'view-permission-history',
    ];

    private const CONFIG_PERMISSIONS = [
        'manage-fee-config',
        'manage-rate-config',
        'manage-asset-config',
        'manage-withdrawal-limits',
        'manage-provider-config',
    ];

    // Shadow risk monitoring (read-only review queue; nothing acts on a decision).
    private const MONITORING_PERMISSIONS = [
        'view-monitoring',
        'resolve-monitoring-case',
    ];

    // Guest manual-review case workflow (separation of duties by role; see docs/fintech/GUEST_MANUAL_REVIEW_AND_RECONCILIATION.md).
    // Granted only per the matrix below. super_admin receives them through the __all__ sentinel (break-glass use must be audited).
    private const GUEST_REVIEW_PERMISSIONS = [
        'view-guest-manual-review',
        'review-guest-manual-review',
        'recommend-guest-refund',
        'escalate-guest-manual-review',
        'decide-guest-compliance-hold',
        'approve-guest-refund',
        'record-guest-refund',
        'cancel-guest-manual-review-order',
        'resolve-guest-manual-review',
    ];

    // ── Role definitions ──────────────────────────────────────────────────────

    private const ROLES = [
        'super_admin',
        'finance_admin',
        'treasury_operator',
        'compliance_officer',
        'reconciliation_operator',
        'withdrawal_approver',
        'auditor',
        'support_operator',
        'service_account',
        'operations_reviewer',
        'finance_approver',
    ];

    // ── Permission assignments per role ───────────────────────────────────────
    // Explicitly listed — no wildcard grants.

    private const ROLE_PERMISSIONS = [
        'super_admin' => [
            // All permissions — derived at seed time.
            '__all__',
        ],

        'finance_admin' => [
            'view-ledger',
            'post-ledger-entry',
            'reverse-ledger-entry',
            'view-wallet',
            'freeze-wallet',
            'adjust-wallet-balance',
            'approve-withdrawal',
            'reject-withdrawal',
            'view-audit-log',
            'view-reconciliation',
            'resolve-reconciliation-case',
            'view-webhooks',
            'replay-webhooks',
            'view-provider-logs',
            'approve-maker-checker',
            'view-maker-checker',
            'view-permission-history',
            'manage-fee-config',
            'manage-rate-config',
            'manage-asset-config',
            'manage-withdrawal-limits',
            'release-wallet-hold',
            'repair-wallet-hold',
        ],

        'treasury_operator' => [
            'view-ledger',
            'post-ledger-entry',
            'view-wallet',
            'adjust-wallet-balance',
            'view-audit-log',
            'view-reconciliation',
            'view-maker-checker',
            'approve-maker-checker',
        ],

        'compliance_officer' => [
            'view-ledger',
            'view-wallet',
            'view-audit-log',
            'view-reconciliation',
            'resolve-reconciliation-case',
            'view-webhooks',
            'view-provider-logs',
            'view-maker-checker',
            'view-permission-history',
            'emergency-override',
            'view-monitoring',
            'resolve-monitoring-case',
            'view-guest-manual-review',
            'decide-guest-compliance-hold',
        ],

        'reconciliation_operator' => [
            'view-ledger',
            'view-wallet',
            'view-audit-log',
            'view-reconciliation',
            'resolve-reconciliation-case',
        ],

        'withdrawal_approver' => [
            'view-ledger',
            'view-wallet',
            'approve-withdrawal',
            'reject-withdrawal',
            'view-audit-log',
            'approve-maker-checker',
            'view-maker-checker',
        ],

        // Auditor: read-only. ZERO write/modify permissions.
        'auditor' => [
            'view-ledger',
            'view-wallet',
            'view-audit-log',
            'view-reconciliation',
            'view-webhooks',
            'view-provider-logs',
            'view-maker-checker',
            'view-permission-history',
            'view-monitoring',
            'view-guest-manual-review',
        ],

        'support_operator' => [
            'view-ledger',
            'view-wallet',
            'view-audit-log',
            'view-webhooks',
        ],

        'service_account' => [
            'view-ledger',
            'view-wallet',
        ],

        // Guest manual review: triage, evidence, cancel/resolve, recommend refund, escalate. No approvals.
        'operations_reviewer' => [
            'view-guest-manual-review',
            'review-guest-manual-review',
            'recommend-guest-refund',
            'escalate-guest-manual-review',
            'cancel-guest-manual-review-order',
            'resolve-guest-manual-review',
        ],

        // Guest manual review: approve/reject refund recommendations, record the externally executed refund.
        'finance_approver' => [
            'view-guest-manual-review',
            'approve-guest-refund',
            'record-guest-refund',
        ],
    ];

    public function run(): void
    {
        // Reset cached permissions so changes are reflected immediately.
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        // 1. Seed all permissions (additive — existing rows are not removed).
        $allPermissions = array_merge(
            self::FINANCIAL_PERMISSIONS,
            self::GOVERNANCE_PERMISSIONS,
            self::CONFIG_PERMISSIONS,
            self::MONITORING_PERMISSIONS,
            self::GUEST_REVIEW_PERMISSIONS,
        );

        foreach ($allPermissions as $permission) {
            Permission::firstOrCreate([
                'name'       => $permission,
                'guard_name' => 'web',
            ]);
        }

        // 2. Seed all roles.
        foreach (self::ROLES as $roleName) {
            Role::firstOrCreate([
                'name'       => $roleName,
                'guard_name' => 'web',
            ]);
        }

        // 3. Assign permissions to roles.
        foreach (self::ROLE_PERMISSIONS as $roleName => $permissions) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

            if (! $role) {
                continue;
            }

            if ($permissions === ['__all__']) {
                // super_admin receives every permission explicitly.
                $role->syncPermissions(Permission::where('guard_name', 'web')->pluck('name')->toArray());
            } else {
                $role->syncPermissions($permissions);
            }
        }

        $this->command?->info('RolesAndPermissionsSeeder: ' . count($allPermissions) . ' permissions and ' . count(self::ROLES) . ' roles seeded.');
    }
}
