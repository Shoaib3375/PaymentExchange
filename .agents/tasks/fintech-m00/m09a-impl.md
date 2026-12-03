# FE-M09a Implementation Note

**Branch:** `fintechEngineeringIntegration`
**Commit:** `334fa27` — `feat(governance): FE-M09a minimum governance gate — roles, step-up auth, permission history`
**Date:** 2026-12-02

---

## Files Created

### Database / Seeders
- `database/seeders/RolesAndPermissionsSeeder.php` — idempotent seeder: 9 M09a roles, 25 granular permissions (14 financial + 6 governance + 5 config). Auditor gets only `view-*` permissions. Super admin uses `__all__` sentinel.
- `database/seeders/GovernanceSeeder.php` — entry-point wrapper that calls `RolesAndPermissionsSeeder`.

### Migrations
- `database/migrations/2027_01_11_000001_create_permission_changes_table.php` — `permission_changes` table: `id`, `user_id` (FK), `changed_by` (FK), `action` enum, `permission_or_role`, `reason`, `created_at`.
- `database/migrations/2027_01_11_000002_add_ip_address_to_permission_changes_table.php` — adds `ip_address (nullable string)` to the existing table (additive migration because the first ran without it).

### App Services / Middleware / Controllers
- `app/Services/StepUpAuthService.php` — Redis-backed step-up token store: `issue()`, `validate()`, `revoke()`. Key: `stepup:{userId}:{action}:{sessionId}`.
- `app/Http/Middleware/StepUpAuthMiddleware.php` — `stepup` alias. No-op when `fintech.governance.step_up.enabled=false`. Returns 403 JSON `{message, error, required_action}` when token missing/invalid.
- `app/Http/Controllers/Admin/StepUpController.php` — `POST /api/admin/step-up/request` and `POST /api/admin/step-up/verify`. Verifies TOTP via existing `TotpService`, issues step-up token via `StepUpAuthService`.
- `app/Http/Controllers/Admin/PermissionHistoryController.php` — `GET /api/admin/permission-history` paginated (15/page), filters: `user_id`, `action`, `from`, `to`. Requires `can:view-permission-history`.
- `app/Listeners/PermissionChangeListener.php` — listens to Spatie `RoleAttachedEvent`, `RoleDetachedEvent`, `PermissionAttachedEvent`, `PermissionDetachedEvent`; writes `permission_changes` rows.
- `app/Models/PermissionChange.php` — fillable model; fillable includes `ip_address`; relations to `user` and `changedByUser`.

### Tests
- `tests/Unit/Architecture/AuditorRolePermissionsTest.php` — `test_auditor_role_has_only_view_permissions()` using seeder reflection. ✅
- `tests/Unit/Architecture/AuditorRoleTest.php` — Extended auditor + super_admin sentinel tests. ✅
- `tests/Unit/LedgerFlagsGovernanceTest.php` — Verifies `assertAuthoritativeAllowed()` throws when flags false. ✅
- `tests/Unit/StepUpAuthServiceTest.php` — Unit tests for `StepUpAuthService`. ✅
- `tests/Feature/Governance/PermissionSeederTest.php` — Integration tests for seeder (all roles/permissions, idempotency, auditor read-only). ✅
- `tests/Feature/Governance/PermissionHistoryTest.php` — API tests for permission history endpoint. ✅

---

## Migrations Run

```
docker exec payment-exchange-app php artisan migrate
```

Result: `2027_01_11_000002_add_ip_address_to_permission_changes_table` — 187ms DONE

---

## Seeder Run

```
docker exec payment-exchange-app php artisan db:seed --class=GovernanceSeeder
```

Result: `RolesAndPermissionsSeeder: 25 permissions and 9 roles seeded.` ✅

---

## Config Changes

`config/fintech.php` governance block updated:
- `step_up.enabled` now reads `FINTECH_GOVERNANCE_STEP_UP_ENABLED` (was `FINTECH_STEP_UP_ENABLED`)
- `step_up.window_seconds` now reads `FINTECH_GOVERNANCE_STEP_UP_WINDOW` (was `FINTECH_STEP_UP_WINDOW_SECONDS`)
- Added `large_withdrawal_threshold` key reading `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD` (default 10000)

Env var defaults unchanged (`false`, `900`). No behavior change when env vars are not set.

---

## Permission Enforcement Wired

| Route | Before | After |
|-------|--------|-------|
| `GET /admin/audit-log` | Stub comment (always allowed) | `can:view-audit-log` middleware + `abort_if` in controller |
| `GET /admin/webhook-explorer` | No permission check | `can:view-webhooks` middleware |
| `GET /admin/reconciliation-engine/*` | Stub comment (always allowed) | `can:view-reconciliation` middleware |
| `PATCH /admin/reconciliation-engine/cases/{id}/status` | Stub comment (always allowed) | `can:view-reconciliation` + `can:resolve-reconciliation-case` |
| `GET /admin/permission-history` | Already protected | `can:view-permission-history` (unchanged) |

---

## Middleware Registration

`stepup` alias registered in `bootstrap/app.php` → `StepUpAuthMiddleware::class`. ✅ (was already registered from prior work)

---

## Test Results

```
docker exec payment-exchange-app php artisan test --stop-on-failure
```

**Result: 898 passed, 1 skipped, 0 failed**

The 1 skip is `ProviderExecutionGuardTest` — pre-existing, awaiting M09a governance gate activation.

Baseline (M08 final): 864 total. M09a adds 34 new tests.

### Tests Updated for M09a Permission Enforcement

- `tests/Feature/Fintech/Reconciliation/ReconciliationEngineTest.php` — added `givePermissionTo(['view-reconciliation', 'resolve-reconciliation-case'])` to test admin users in `test_patch_case_status_requires_permission` and `test_dashboard_returns_correct_counts`.
- `tests/TestCase.php::makeAdmin()` — updated to seed and assign all M09a permissions to test admin users so existing feature tests continue to pass.
- `tests/Feature/Governance/PermissionSeederTest.php` — fixed incorrect `assertDatabaseHas` calls that were passing failure messages as the connection name argument.

---

## Governance Flags (unchanged — both still false)

`LedgerFlags::assertAuthoritativeAllowed()` still reads `fintech.governance.enforce` and `fintech.governance.signed_off`, both defaulting to `false`. No authoritative ledger action is unblocked by M09a. ✅

---

*Implementation note generated by FE-M09a step.*
