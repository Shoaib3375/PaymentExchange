# FE-M09b Implementation Note

**Branch:** `fintechEngineeringIntegration`
**Commit:** `557a7dd` — `feat(governance): FE-M09b maker-checker approval workflow`
**Date:** 2027-01-12

---

## Overview

FE-M09b adds the maker-checker approval workflow in shadow mode. All logic is gated by `fintech.governance.enforce=false` (the default), so no live flow behaviour changes until the flag is activated.

---

## Files Created

### Database / Migrations
- `database/migrations/2027_01_12_000001_create_approval_requests_table.php`
  — `approval_requests` table with:
  - UUID primary key, 9-value `operation_type` enum, 6-value `status` enum (default `PENDING`)
  - `maker_id` / `checker_id` / `escalated_to_id` FK columns
  - `payload` (json), `metadata` (json nullable), `requires_step_up`, `expires_at`, `decided_at`, `decision_reason`, `emergency_override`, `override_reason`
  - DB-level constraint `chk_maker_checker_differ` via raw SQL `ALTER TABLE`
  - Partial unique index `idx_approval_pending_maker_type` via raw SQL (Laravel schema builder has no partial-index API)
  - `down()` drops the table

### Model
- `app/Models/ApprovalRequest.php`
  — UUID primary key via `HasUuids`, fillable, `payload`/`metadata` cast to `array`, `requires_step_up`/`emergency_override` cast to `boolean`, timestamp casts for `expires_at`/`decided_at`.
  — Relationships: `maker`, `checker`, `escalatedTo` (all `BelongsTo User`).

### Service
- `app/Services/ApprovalRequestService.php`
  — `submit()` — creates `ApprovalRequest`, writes audit (gated on `fintech.audit.enabled`), dispatches outbox event.
  — `approve()` — validates PENDING status, enforces `checker != maker`, validates step-up token when `requires_step_up && step_up.enabled`, transitions to APPROVED, invokes registered callback, writes audit + outbox.
  — `reject()` — validates PENDING, transitions to REJECTED, writes audit + outbox.
  — `escalate()` — validates PENDING, transitions to ESCALATED, sets `escalated_to_id`, writes audit + outbox.
  — `emergencyOverride()` — checks `emergency-override` Spatie permission on actor (throws `DomainException` if absent), transitions to APPROVED, sets `emergency_override=true`. NOTE: `FinancialAuditWriter` has no severity parameter — the CRITICAL nature is encoded in the action name `approval_request.emergency_override` and `afterState.severity='CRITICAL'`.
  — `expireStale()` — bulk-expires all PENDING rows past `expires_at`; writes audit + outbox per record; returns count.
  — `registerCallback()` — stores callables in a static array keyed by operation_type; `approve()` and `emergencyOverride()` invoke them after transition.
  — Singleton registered in `AppServiceProvider`.

### Commands
- `app/Console/Commands/Fintech/ExpireApprovalRequestsCommand.php` — `fintech:expire-approval-requests`
  Calls `ApprovalRequestService::expireStale()`, outputs count. Scheduled every 5 minutes in `routes/console.php`.
- `app/Console/Commands/Fintech/AccessReviewCommand.php` — `fintech:access-review`
  Read-only report of users with elevated roles (all roles except `auditor` and `support_operator`). Columns: id, email, roles, permission count, last_login_at/last_seen_at (or 'unknown'). Optional `--output=PATH` flag writes to file.

### Admin Controllers
- `app/Http/Controllers/Admin/ApprovalRequestController.php`
  7 endpoints as specified:
  - `GET  /api/v1/admin/approval-requests`           — `can:view-maker-checker`
  - `GET  /api/v1/admin/approval-requests/{id}`      — `can:view-maker-checker`
  - `POST /api/v1/admin/approval-requests`           — `can:approve-maker-checker`
  - `POST /api/v1/admin/approval-requests/{id}/approve`          — `can:approve-maker-checker`
  - `POST /api/v1/admin/approval-requests/{id}/reject`           — `can:approve-maker-checker`
  - `POST /api/v1/admin/approval-requests/{id}/escalate`         — `can:approve-maker-checker`
  - `POST /api/v1/admin/approval-requests/{id}/emergency-override` — `can:emergency-override`

- `app/Http/Controllers/Admin/UserGovernanceController.php`
  2 endpoints:
  - `POST /api/v1/admin/users/{user}/revoke-role`       — `can:manage-roles`
  - `POST /api/v1/admin/users/{user}/revoke-permission` — `can:manage-permissions`
  Both create a `PermissionChange` record (action `ROLE_REMOVED` or `REVOKED`, with reason and ip_address).

---

## Operation Wiring (Shadow Mode)

| Location | Gate |
|---|---|
| `WithdrawRequestController::approve()` | Checks `ApprovalRequest(APPROVED, LARGE_WITHDRAWAL, payload->withdrawal_reference)` when `enforce=true && amount > threshold` |
| `WalletController::adjust()` | Checks `ApprovalRequest(APPROVED, MANUAL_WALLET_ADJUSTMENT, payload->wallet_id)` when `enforce=true` |
| `LedgerPostingService::correct()` | Checks `ApprovalRequest(APPROVED, LEDGER_CORRECTION, payload->correction_reference)` when `enforce=true` |

All three guards are dead code when `fintech.governance.enforce=false`.

---

## Routes Added

Appended to the existing `v1/admin` auth-guarded group in `routes/api.php`:
```
GET    api/v1/admin/approval-requests
POST   api/v1/admin/approval-requests
GET    api/v1/admin/approval-requests/{id}
POST   api/v1/admin/approval-requests/{id}/approve
POST   api/v1/admin/approval-requests/{id}/reject
POST   api/v1/admin/approval-requests/{id}/escalate
POST   api/v1/admin/approval-requests/{id}/emergency-override
POST   api/v1/admin/users/{user}/revoke-role
POST   api/v1/admin/users/{user}/revoke-permission
```

---

## Schedule Added

`routes/console.php`:
```php
Schedule::command('fintech:expire-approval-requests')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();
```

---

## Migration Run

```
docker exec payment-exchange-app php artisan migrate
```

Result: `2027_01_12_000001_create_approval_requests_table` — 316ms DONE

---

## Test Results

```
docker exec payment-exchange-app php artisan test tests/Unit --stop-on-failure
```
**405 passed** (2444 assertions) ✅

```
docker exec payment-exchange-app php artisan test tests/Feature/Governance --stop-on-failure
```
**13 passed** (106 assertions) ✅

```
docker exec payment-exchange-app php artisan test tests/Feature/Hotfix --stop-on-failure
```
**44 passed** (1330 assertions) ✅ — confirms `WithdrawRequestController::approve()` shadow gate does not break existing behaviour.

---

## Governance Flags (unchanged — both still false)

`fintech.governance.enforce = false` — all three operation wiring gates are inert.
`fintech.governance.signed_off = false` — no ledger authoritative action is unblocked.

---

## Notes

- `FinancialAuditWriter` does not accept a severity parameter. Emergency override CRITICAL severity is recorded in the `action` string (`approval_request.emergency_override`) and in `afterState.severity = 'CRITICAL'`. A comment in `ApprovalRequestService::emergencyOverride()` documents this.
- The `AccessReviewCommand` reads `last_login_at` or falls back to `last_seen_at` on the User model; if neither column exists the value shows as `'unknown'` without crashing.
- Partial unique index and DB check constraint use raw `DB::statement()` calls in the migration; `down()` drops the table which removes both implicitly.

---

*Implementation note generated by FE-M09b step.*
