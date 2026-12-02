# FE-M09 Milestone Report — Maker-Checker and Governance

**Completed:** 2027-01-12
**Branch:** `fintechEngineeringIntegration`
**Commits:** `334fa27` (FE-M09a), `557a7dd` (FE-M09b)
**Author:** Automated workflow step (FE-M09)

---

## 1. Executive Summary

FE-M09 delivered the minimum governance gate required by INV-GATE-1: a maker-checker approval workflow, granular RBAC with 25 permissions and 9 roles, step-up authentication via TOTP, and a full permission change audit trail. All functionality is in shadow mode (both governance flags default to false), so no live flow is blocked in the current deployment. The milestone is split into two commits: M09a (roles, step-up, permission history, architectural test) and M09b (approval_requests table, ApprovalRequestService, operation wiring, 10 admin API endpoints, two scheduled commands). This report covers both.

---

## 2. Baseline State

From `m09-baseline.md`:

| Metric | Value |
|--------|-------|
| Test count at M08 final | 864 passed, 2 pre-existing failures, 1 skip |
| Spatie laravel-permission | v^8.3 — installed, permission tables migrated |
| Roles seeded | `admin`, `customer` (coarse) — no M09a-spec roles |
| Permissions seeded | 9 coarse `manage_*` — no M09a-spec permissions |
| Step-up middleware | Not present |
| `can:` permission enforcement | Zero admin routes |
| Maker-checker | Not present |
| `app/Policies/` | Does not exist |

Governance flags both defaulted to `false` in `config/fintech.php`.

---

## 3. FE-M09a Deliverables

**Commit:** `334fa27` — `feat(governance): FE-M09a minimum governance gate — roles, step-up auth, permission history`

### Roles and Permissions

`RolesAndPermissionsSeeder` seeds 25 granular permissions across three groups:

- **Financial (14):** view-ledger, post-ledger-entry, reverse-ledger-entry, view-wallet, freeze-wallet, adjust-wallet-balance, approve-withdrawal, reject-withdrawal, view-audit-log, view-reconciliation, resolve-reconciliation-case, view-webhooks, replay-webhooks, view-provider-logs
- **Governance (6):** approve-maker-checker, view-maker-checker, emergency-override, manage-roles, manage-permissions, view-permission-history
- **Config (5):** manage-fee-config, manage-rate-config, manage-asset-config, manage-withdrawal-limits, manage-provider-config

Nine roles with explicit permission assignments: `super_admin`, `finance_admin`, `treasury_operator`, `compliance_officer`, `reconciliation_operator`, `withdrawal_approver`, `auditor`, `support_operator`, `service_account`.

The `auditor` role receives only `view-*` permissions — enforced by both the seeder and an architectural unit test.

`GovernanceSeeder` wraps `RolesAndPermissionsSeeder` as the entry-point for `php artisan db:seed --class=GovernanceSeeder`.

### Step-Up Authentication

`StepUpAuthService` stores tokens in Redis under the key `stepup:{userId}:{action}:{sessionId}`. Methods: `issue()`, `validate()`, `revoke()`.

`StepUpAuthMiddleware` (alias `stepup`) is a no-op when `fintech.governance.step_up.enabled = false`. When enabled, it checks the Redis token and returns `403 STEP_UP_REQUIRED` if absent.

`StepUpController` wires `POST /api/v1/admin/step-up/request` and `POST /api/v1/admin/step-up/verify` to issue tokens after TOTP verification.

### Permission History

`PermissionChangeListener` writes `permission_changes` rows for Spatie events (requires `events_enabled = true` in `config/permission.php` for automatic capture). `PermissionHistoryController` exposes `GET /api/v1/admin/permission-history` with pagination and filters.

The `permission_changes` table has two migrations: initial schema and an additive `ip_address` column.

### Route Permission Enforcement

Five admin routes gained `can:` middleware: audit-log, webhook-explorer, reconciliation-engine reads, reconciliation case status, and permission-history.

### Tests Added in M09a

- `tests/Unit/Architecture/AuditorRolePermissionsTest.php`
- `tests/Unit/Architecture/AuditorRoleTest.php`
- `tests/Unit/LedgerFlagsGovernanceTest.php`
- `tests/Unit/StepUpAuthServiceTest.php`
- `tests/Feature/Governance/PermissionSeederTest.php`
- `tests/Feature/Governance/PermissionHistoryTest.php`

---

## 4. FE-M09b Deliverables

**Commit:** `557a7dd` — `feat(governance): FE-M09b maker-checker approval workflow`

### approval_requests Table

Migration `2027_01_12_000001_create_approval_requests_table.php` creates:
- UUID primary key, 9-value `operation_type` enum, 6-value `status` enum (default PENDING)
- `maker_id` / `checker_id` / `escalated_to_id` FK columns
- `payload` (json), `metadata` (json nullable)
- `requires_step_up`, `expires_at`, `decided_at`, `decision_reason`, `emergency_override`, `override_reason`
- DB-level constraint `chk_maker_checker_differ` via raw `ALTER TABLE`
- Partial unique index `idx_approval_pending_maker_type` via raw SQL

### ApprovalRequestService

Seven public methods: `submit()`, `approve()`, `reject()`, `escalate()`, `emergencyOverride()`, `expireStale()`, `registerCallback()`.

Emergency override writes outbox event with `data.alert = 'CRITICAL'` and encodes CRITICAL severity in the audit `afterState`. (Note: `FinancialAuditWriter` has no severity parameter — the CRITICAL nature is encoded in the action string `approval_request.emergency_override` and `afterState.severity = 'CRITICAL'`.)

### Operation Wiring (Shadow Mode)

| Controller | Guard condition | Payload key |
|---|---|---|
| `WithdrawRequestController::approve()` | `enforce=true && amount > threshold` | `payload->withdrawal_reference` |
| `WalletController::adjust()` | `enforce=true` | `payload->wallet_id` |
| `LedgerPostingService::correct()` | `enforce=true` | `payload->correction_reference` |

All three are dead code when `fintech.governance.enforce = false`.

### Admin Controllers

`ApprovalRequestController` (7 endpoints) and `UserGovernanceController` (2 endpoints). Both extend `Controller` which now has the `AuthorizesRequests` trait for double-enforcement inside controller bodies.

### Commands

- `fintech:expire-approval-requests` — calls `expireStale()`, scheduled every 5 minutes
- `fintech:access-review` — read-only report of elevated-role users

### Tests Added in M09b

- `tests/Feature/Governance/ApprovalRequestTest.php` (13 tests covering submit/approve/reject/escalate/override/expire, plus permission and shadow-mode gate tests) — added in M09b phase

---

## 5. Files Created

### Migrations
- `database/migrations/2027_01_11_000001_create_permission_changes_table.php`
- `database/migrations/2027_01_11_000002_add_ip_address_to_permission_changes_table.php`
- `database/migrations/2027_01_12_000001_create_approval_requests_table.php`

### Models
- `app/Models/ApprovalRequest.php`
- `app/Models/PermissionChange.php`

### Services
- `app/Services/StepUpAuthService.php`
- `app/Services/ApprovalRequestService.php`

### Middleware
- `app/Http/Middleware/StepUpAuthMiddleware.php`

### Controllers
- `app/Http/Controllers/Admin/StepUpController.php`
- `app/Http/Controllers/Admin/PermissionHistoryController.php`
- `app/Http/Controllers/Admin/ApprovalRequestController.php`
- `app/Http/Controllers/Admin/UserGovernanceController.php`

### Listeners
- `app/Listeners/PermissionChangeListener.php`

### Commands
- `app/Console/Commands/Fintech/ExpireApprovalRequestsCommand.php`
- `app/Console/Commands/Fintech/AccessReviewCommand.php`

### Seeders
- `database/seeders/RolesAndPermissionsSeeder.php`
- `database/seeders/GovernanceSeeder.php`

### Tests
- `tests/Unit/Architecture/AuditorRolePermissionsTest.php`
- `tests/Unit/Architecture/AuditorRoleTest.php`
- `tests/Unit/LedgerFlagsGovernanceTest.php`
- `tests/Unit/StepUpAuthServiceTest.php`
- `tests/Unit/Governance/MakerCheckerServiceTest.php` *(FE-M09 tests)*
- `tests/Unit/Governance/StepUpAuthTest.php` *(FE-M09 tests)*
- `tests/Feature/Governance/PermissionSeederTest.php`
- `tests/Feature/Governance/PermissionHistoryTest.php`
- `tests/Feature/Governance/ApprovalRequestApiTest.php` *(FE-M09 tests)*

### Documentation
- `docs/fintech/MAKER_CHECKER.md`
- `docs/fintech/milestone-reports/FE-M09-REPORT.md` (this file)

---

## 6. Files Modified

| File | Reason |
|------|--------|
| `config/fintech.php` | Added `step_up`, `large_withdrawal_threshold`, `maker_checker` keys to governance block |
| `bootstrap/app.php` | Registered `stepup` middleware alias for `StepUpAuthMiddleware` |
| `routes/api.php` | Added 5 `can:` middleware to existing routes; added 10 new M09b admin endpoints |
| `routes/console.php` | Added `fintech:expire-approval-requests` schedule |
| `app/Providers/AuditServiceProvider.php` | Registered `PermissionChangeListener` for four Spatie events |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | Added shadow governance gate in `approve()` |
| `app/Http/Controllers/Api/Admin/WalletController.php` | Added shadow governance gate in `adjust()` |
| `app/Services/LedgerPostingService.php` | Added shadow governance gate in `correct()` |
| `tests/TestCase.php` | `makeAdmin()` updated to seed and assign all M09a permissions |
| `tests/Feature/Fintech/Reconciliation/ReconciliationEngineTest.php` | Added view-reconciliation permission to test admin user |
| `app/Http/Controllers/Controller.php` | Added `AuthorizesRequests` trait (bug fix discovered during M09 test phase) |
| `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` | Appended FE-M09 status section |

---

## 7. Migrations Run

```
2027_01_11_000001_create_permission_changes_table       — DONE
2027_01_11_000002_add_ip_address_to_permission_changes  — DONE
2027_01_12_000001_create_approval_requests_table        — DONE
```

Seeder run: `php artisan db:seed --class=GovernanceSeeder`
Result: `RolesAndPermissionsSeeder: 25 permissions and 9 roles seeded.`

---

## 8. Test Results

```
Tests:    1 skipped, 917 passed (6296 assertions)
Duration: ~584 seconds
```

**Baseline (M09a final):** 898 passed, 1 skipped, 0 failed
**M09 final:** 917 passed, 1 skipped, 0 failed
**Delta:** +19 new tests, 0 regressions

Pre-existing skip: `ProviderExecutionGuardTest` (awaits governance activation — same as M09a).

Guest Exchange regression: `test_guest_exchange_routes_unaffected` PASS. All Hotfix tests pass.

New tests added in FE-M09 (this step):
- `Unit/Governance/MakerCheckerServiceTest` — 8 tests
- `Unit/Governance/StepUpAuthTest` — 5 tests
- `Unit/Architecture/AuditorRolePermissionsTest` — +1 test (`test_auditor_has_at_least_one_permission`)
- `Feature/Governance/ApprovalRequestApiTest` — 5 tests

---

## 9. Known Limitations and Shadow Mode Behavior

- Both `fintech.governance.enforce` and `fintech.governance.signed_off` default to `false`. No operation is blocked in production until these are explicitly set.
- `FinancialAuditWriter` is `final` and does not expose a severity parameter. CRITICAL severity for emergency override is encoded in the action string and `afterState.severity` metadata.
- Spatie permission events (`events_enabled`) are disabled by default in `config/permission.php`. The `PermissionChangeListener` only fires automatically when `events_enabled = true`. The `UserGovernanceController::revokeRole/revokePermission` endpoints write `PermissionChange` rows directly (not through the listener) and are unaffected by this.
- The `AccessReviewCommand` falls back to `'unknown'` for `last_login_at` / `last_seen_at` if neither column exists on the User model.
- `app/Http/Controllers/Controller.php` was bare (no traits). Added `AuthorizesRequests` during M09 test phase to allow `$this->authorize()` in admin controllers. This is a minimal, correct addition with no behavior change for routes that already have `can:` middleware.

---

## 10. Security Considerations

- The `emergency-override` permission is intentionally narrow — only `compliance_officer` and `super_admin` roles receive it. Any re-assignment should be audited.
- Step-up tokens are stored in Redis with no PII. The key format `stepup:{userId}:{action}:{sessionId}` ties the token to a specific Sanctum session, preventing token reuse across sessions.
- The DB-level `chk_maker_checker_differ` constraint provides defence in depth. Even a direct DB insert cannot set checker = maker.
- The `permission_changes` table is append-only (no `updated_at` column). Rows cannot be modified after creation.
- All governance API endpoints require both `auth:sanctum` and a specific `can:` permission. No endpoint relies on the coarse `admin` boolean alone.
- `FINTECH_GOVERNANCE_SIGNED_OFF` must remain `false` until all production checklist items below are complete. Setting it to `true` while `enforce` is still `false` has no immediate effect, but it documents intent and must be auditable.

---

## 11. Performance Notes

### Redis (Step-Up)
- Each step-up token is a single boolean cache key with a TTL of 900 seconds (configurable).
- Key pattern: `stepup:{userId}:{action}:{sessionId}` — compact, no serialisation overhead.
- Redis is already required by the queue; step-up adds negligible load.

### Database (approval_requests)
- Partial unique index `idx_approval_pending_maker_type` on `(maker_id, operation_type) WHERE status = 'PENDING'` prevents duplicate pending requests and supports fast lookups during the governance gate check.
- The governance gate in `WithdrawRequestController::approve()` runs a single indexed query (`status = 'APPROVED' AND operation_type = 'LARGE_WITHDRAWAL' AND payload->withdrawal_reference = ?`). With the partial index on PENDING rows, APPROVED rows are still full-table-scanned but the table is expected to be small.
- The `expireStale()` command uses `WHERE status = 'PENDING' AND expires_at < now()`. Adding a covering index on `(status, expires_at)` is recommended before high-volume production use.

---

## 12. Configuration Reference

| Key | Env var | Default | Description |
|-----|---------|---------|-------------|
| `fintech.governance.enforce` | `FINTECH_GOVERNANCE_ENFORCE` | `false` | Activates the three operation wiring gates |
| `fintech.governance.signed_off` | `FINTECH_GOVERNANCE_SIGNED_OFF` | `false` | Unlocks `LedgerFlags::assertAuthoritativeAllowed()` |
| `fintech.governance.step_up.enabled` | `FINTECH_GOVERNANCE_STEP_UP_ENABLED` | `false` | Activates `StepUpAuthMiddleware` checks |
| `fintech.governance.step_up.window_seconds` | `FINTECH_GOVERNANCE_STEP_UP_WINDOW` | `900` | Step-up token TTL in seconds |
| `fintech.governance.step_up.required_actions` | (hardcoded in config) | see config | Actions requiring step-up |
| `fintech.governance.large_withdrawal_threshold` | `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD` | `10000` | USD threshold for large-withdrawal gate |
| `fintech.governance.maker_checker.large_withdrawal_threshold` | `FINTECH_MC_WITHDRAWAL_THRESHOLD` | `10000` | Maker-checker: withdrawal threshold |
| `fintech.governance.maker_checker.manual_adjustment_threshold` | `FINTECH_MC_ADJUSTMENT_THRESHOLD` | `1000` | Maker-checker: adjustment threshold |
| `fintech.governance.maker_checker.ledger_correction_threshold` | `FINTECH_MC_CORRECTION_THRESHOLD` | `500` | Maker-checker: correction threshold |

---

## 13. Dependency Notes

### Spatie laravel-permission v8

- Events (`RoleAttachedEvent`, `PermissionAttachedEvent`, etc.) fire only when `events_enabled = true` in `config/permission.php`. The default is `false`.
- When events are enabled, `PermissionChangeListener` auto-captures all Spatie role/permission operations. When disabled (default), only direct API calls to `revokeRole`/`revokePermission` write `permission_changes` rows.
- `syncPermissions` on role assignment in `RolesAndPermissionsSeeder` does not fire per-permission events — only bulk sync events. The seeder runs idempotently and does not pollute `permission_changes`.

### Redis Requirement for Step-Up

`StepUpAuthService` uses `Cache::put()` and `Cache::has()`. In production this resolves to the Redis cache driver. If the cache driver is changed to `array` or `database`, step-up tokens will not persist across requests and step-up will always fail when `enabled = true`.

Recommendation: ensure `CACHE_DRIVER=redis` in `.env.production` before enabling step-up.

---

## 14. Guest Exchange Regression Status

| Test | Status | Notes |
|------|--------|-------|
| `test_guest_exchange_routes_unaffected` | ✅ PASS | POST /api/v1/guest/exchange returns 422 (validation), not 404/500 |
| `Tests\Feature\GuestLiveOrderTest` | ✅ PASS | All guest live order tests pass |
| `Tests\Feature\Ledger\GuestRegressionTest` | ✅ PASS | Ledger guest regression tests pass |
| All `Feature\Hotfix\*` test classes | ✅ PASS | Withdraw/deposit controller shadow gate does not break existing behaviour |

The shadow governance gate in `WithdrawRequestController::approve()` only activates when `fintech.governance.enforce = true`, which defaults to `false`. Guest Exchange code paths do not touch any governance-gated routes.

---

## 15. FE-M10 Prerequisites

FE-M10 (Fee Engine) requires from M09:

| Prerequisite | Status |
|---|---|
| `approval_requests` table | ✅ Migrated |
| `GovernanceSeeder` callable | ✅ Available as `GovernanceSeeder::class` |
| `stepup` middleware alias | ✅ Registered in `bootstrap/app.php` |
| `can:` permissions for financial operations | ✅ All 25 permissions seeded |
| `makeAdmin()` helper assigns all M09a permissions | ✅ Updated in `tests/TestCase.php` |
| `AuthorizesRequests` trait on base `Controller` | ✅ Added — M10 controllers can use `$this->authorize()` |

FE-M10 may also need:
- `manage-fee-config` permission (already seeded and assigned to `finance_admin`)
- The `GovernanceSeeder` must be run in production before FE-M10 fee-config endpoints are deployed

---

## 16. PRODUCTION ACTIVATION CHECKLIST

The following steps must be completed **in order** before activating governance enforcement in production. No step may be skipped. All steps require a named approver.

### a. Complete 2FA enrollment for ALL admin users

Every user who holds an elevated role (`finance_admin`, `treasury_operator`, `compliance_officer`, `reconciliation_operator`, `withdrawal_approver`, `super_admin`) must have 2FA enabled before step-up authentication is activated.

Verify enrollment:
```bash
php artisan fintech:access-review
```
Review the output and confirm that all elevated-role users have `twoFactor` active.

### b. Run GovernanceSeeder in production

```bash
php artisan db:seed --class=GovernanceSeeder
```

Expected output: `RolesAndPermissionsSeeder: 25 permissions and 9 roles seeded.`

Verify roles and permissions:
```bash
php artisan permission:show
```

### c. Assign roles to real admin users

Replace `{user_id}` with the actual user IDs of your admin team:

```bash
# Finance admin
php artisan tinker --execute="App\Models\User::find({user_id})->assignRole('finance_admin');"

# Compliance officer
php artisan tinker --execute="App\Models\User::find({user_id})->assignRole('compliance_officer');"

# Auditors (read-only)
php artisan tinker --execute="App\Models\User::find({user_id})->assignRole('auditor');"

# Withdrawal approvers
php artisan tinker --execute="App\Models\User::find({user_id})->assignRole('withdrawal_approver');"
```

Confirm assignments:
```bash
php artisan fintech:access-review
```

### d. Complete security review of emergency-override permission assignment

The `emergency-override` permission is assigned to `compliance_officer` and `super_admin`. Confirm with security lead and compliance team that this assignment is correct. Document the approval in writing.

### e. Get legal/compliance sign-off on maker-checker thresholds

The thresholds in `config/fintech.php` are:
- `FINTECH_MC_WITHDRAWAL_THRESHOLD` (default 10 000 USD)
- `FINTECH_MC_ADJUSTMENT_THRESHOLD` (default 1 000 USD)
- `FINTECH_MC_CORRECTION_THRESHOLD` (default 500 USD)

These values determine which operations require a second approver. Legal and compliance must confirm these thresholds are appropriate for the jurisdiction and risk appetite. Set the agreed values in `.env.production` before proceeding.

### f. Set `FINTECH_GOVERNANCE_STEP_UP_ENABLED=true`

Add to `.env.production`:
```
FINTECH_GOVERNANCE_STEP_UP_ENABLED=true
FINTECH_GOVERNANCE_STEP_UP_WINDOW=900
```

Verify Redis is the cache driver:
```
CACHE_DRIVER=redis
```

Test by logging in as an admin and attempting a step-up protected action — confirm you receive `403 STEP_UP_REQUIRED`.

### g. Set `FINTECH_GOVERNANCE_ENFORCE=true`

Add to `.env.production`:
```
FINTECH_GOVERNANCE_ENFORCE=true
```

This activates the three operation wiring gates. From this point, large withdrawals, manual wallet adjustments, and ledger corrections require pre-approved `ApprovalRequest` records.

### h. Set `FINTECH_GOVERNANCE_SIGNED_OFF=true`

Add to `.env.production`:
```
FINTECH_GOVERNANCE_SIGNED_OFF=true
```

This satisfies INV-GATE-1 and allows `LedgerFlags::assertAuthoritativeAllowed()` to pass, unblocking authoritative ledger mode and wallet holds for future milestones.

### i. Enable scheduling for `fintech:expire-approval-requests`

The command is already registered in `routes/console.php`. Confirm it runs in production by checking your scheduler setup:

- If using Laravel's native scheduler: ensure `* * * * * php artisan schedule:run` is in the server crontab.
- If using Horizon or a custom scheduler: add the command manually.

Target: every 5 minutes without overlap.

### j. Verify with `fintech:access-review`

```bash
php artisan fintech:access-review
```

Confirm the output lists only expected elevated-role users. Any unexpected user with an elevated role must be investigated before proceeding.

### k. Run a trial: submit one test approval request and approve it end-to-end

As a maker (e.g. `finance_admin`):
```bash
# Submit via API
POST /api/v1/admin/approval-requests
{ "operation_type": "LARGE_WITHDRAWAL", "payload": {"withdrawal_reference": "TRIAL-001"}, "expires_in_hours": 1 }
```

As a checker (different user, e.g. `compliance_officer`):
```bash
# Approve via API
POST /api/v1/admin/approval-requests/{id}/approve
{ "reason": "Trial approval — governance validation" }
```

Confirm:
- The request transitions from PENDING to APPROVED
- An outbox event `approval_request.approved` is written
- The audit trail shows both the submit and approve actions

### l. Verify integrity: run any existing trial-balance / integrity check commands

```bash
php artisan fintech:wallet-integrity-check
```

Confirm no unexpected discrepancies have been introduced.

### m. Monitor `permission_changes` table for unexpected grants

Enable Spatie events in `config/permission.php`:
```php
'events_enabled' => true,
```

This activates the `PermissionChangeListener` for automatic capture. After enabling, monitor:

```sql
SELECT * FROM permission_changes ORDER BY created_at DESC LIMIT 50;
```

Any `GRANTED` or `ROLE_ASSIGNED` row not initiated by a known admin action should be investigated.

---

*Milestone report generated by FE-M09 workflow step.*
