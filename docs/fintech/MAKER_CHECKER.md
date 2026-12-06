# Maker-Checker and Governance

**Milestone:** FE-M09 (M09a + M09b)
**Branch:** `fintechEngineeringIntegration`
**Status:** COMPLETE — shadow mode (enforce=false by default)

---

## 1. Overview

The maker-checker pattern enforces segregation of duties for high-risk operations. A *maker* initiates an operation by submitting an `ApprovalRequest`. A *checker* (a different person) must approve or reject it before the operation proceeds. Neither role can approve their own request; this constraint is enforced at both the database and service layer.

All logic is behind the `fintech.governance.enforce` flag, which defaults to `false`. In shadow mode the governance gate code exists and is exercised by tests, but no live flow is blocked.

---

## 2. Operation Types

| Enum value | Trigger |
|---|---|
| `LARGE_WITHDRAWAL` | Admin withdrawal approval when `amount > large_withdrawal_threshold` |
| `MANUAL_WALLET_ADJUSTMENT` | `WalletController::adjust()` when enforce=true |
| `LEDGER_CORRECTION` | `LedgerPostingService::correct()` when enforce=true |
| `ROLE_CHANGE` | Reserved for role grant/revoke workflows |
| `PERMISSION_GRANT` | Reserved for direct permission grant workflows |
| `CONFIGURATION_CHANGE` | Reserved for config mutations |
| `PROVIDER_CONFIG_CHANGE` | Reserved for liquidity provider reconfiguration |
| `EMERGENCY_ACCESS` | Reserved for break-glass access grants |
| `BULK_OPERATION` | Reserved for batch financial operations |

The first three are wired; the remaining six are reserved for future milestones.

---

## 3. Status Lifecycle

```
                ┌─────────────────────────────────┐
                │             PENDING              │
                └──┬──────┬────────┬──────────┬───┘
                   │      │        │          │
               approve  reject  escalate  expires_at < now
                   │      │        │          │
                   ▼      ▼        ▼          ▼
               APPROVED REJECTED ESCALATED EXPIRED
```

Additionally: `CANCELLED` is available for makers who withdraw their own request (not yet wired to an API endpoint).

Transitions:
- `PENDING → APPROVED` via `ApprovalRequestService::approve()` or `emergencyOverride()`
- `PENDING → REJECTED` via `ApprovalRequestService::reject()`
- `PENDING → ESCALATED` via `ApprovalRequestService::escalate()`
- `PENDING → EXPIRED` via `ApprovalRequestService::expireStale()` (scheduled command)
- Any terminal state (`APPROVED`, `REJECTED`, `EXPIRED`, `ESCALATED`, `CANCELLED`) rejects further transitions with `DomainException`

---

## 4. Maker-Checker Constraint

### Database level

The `approval_requests` table carries a `CHECK` constraint:

```sql
ALTER TABLE approval_requests
    ADD CONSTRAINT chk_maker_checker_differ
    CHECK (checker_id IS NULL OR checker_id <> maker_id);
```

This prevents any database write that would set checker = maker.

### Service level

`ApprovalRequestService::approve()` performs an explicit runtime check:

```php
if ($checkerId === (int) $request->maker_id) {
    throw new DomainException('Checker cannot be the same as the maker.');
}
```

If a constraint is bypassed at one layer, the other still fires.

---

## 5. Emergency Override

An emergency override bypasses the normal checker flow. Any user with the `emergency-override` permission can call `emergencyOverride()` to immediately approve a PENDING request.

What it records:
- Sets `emergency_override = true` on the approval request
- Sets `override_reason` with the actor's stated justification
- Writes an audit entry with `action = 'approval_request.emergency_override'` and `afterState.severity = 'CRITICAL'`
- Dispatches an outbox event `approval_request.emergency_override` with `data.alert = 'CRITICAL'` and `data.actor_id`

Spatie permission check: `$actor->hasPermissionTo('emergency-override')` — throws `DomainException` if absent.

The `emergency-override` permission is assigned only to `compliance_officer` and `super_admin` roles by the `RolesAndPermissionsSeeder`. Assigning it to any other role requires a manual seeder change and must be recorded in the production activation checklist.

---

## 6. Step-Up Authentication

Step-up authentication requires a user to re-verify their identity (via TOTP/2FA) before performing sensitive actions. This integrates with the existing `TotpService` infrastructure.

### How it works

1. Admin calls `POST /api/v1/admin/step-up/request` to trigger the TOTP challenge
2. Admin submits their TOTP code to `POST /api/v1/admin/step-up/verify`
3. `StepUpController` calls `TotpService` to verify the code, then calls `StepUpAuthService::issue()` to store a time-limited token in Redis
4. The `stepup:{userId}:{action}:{sessionId}` cache key is set with TTL = `fintech.governance.step_up.window_seconds` (default 900 seconds)
5. Protected routes carry the `stepup:action-name` middleware. The middleware calls `StepUpAuthService::validate()`. If the token is absent or expired, it returns 403 with `error: STEP_UP_REQUIRED`

### Configuration

```
FINTECH_GOVERNANCE_STEP_UP_ENABLED=false   (default: disabled)
FINTECH_GOVERNANCE_STEP_UP_WINDOW=900      (seconds, default: 15 min)
```

When `step_up.enabled = false`, `StepUpAuthMiddleware` is a complete no-op — it passes all requests through without checking for a token.

### Maker-checker integration

When an `ApprovalRequest` has `requires_step_up = true`, the `approve()` method checks whether the checker has a valid step-up token:

```php
if ($request->requires_step_up && config('fintech.governance.step_up.enabled', false)) {
    $valid = $this->stepUp->validate($checkerId, 'approve-maker-checker', $stepUpToken);
    if (!$valid) {
        throw new DomainException('Step-up authentication required to approve this request.');
    }
}
```

---

## 7. Shadow Mode

`fintech.governance.enforce = false` is the default. In shadow mode:

- The `ApprovalRequestService` is fully functional — requests can be submitted, approved, rejected
- The three operation wiring gates (large withdrawal, wallet adjustment, ledger correction) are **dead code**: their `if (config('fintech.governance.enforce'))` guards prevent them from blocking anything
- All 10 admin API endpoints work normally
- The `fintech:expire-approval-requests` command runs but only affects explicitly created requests
- Audit writes are gated separately by `fintech.audit.enabled` (also false by default)

To activate governance enforcement: set `FINTECH_GOVERNANCE_ENFORCE=true` and `FINTECH_GOVERNANCE_SIGNED_OFF=true` in `.env.production` after completing all items in the production activation checklist in `FE-M09-REPORT.md`.

---

## 8. API Endpoint Reference

All endpoints are under `/api/v1/admin/` and require `auth:sanctum` + `admin` middleware.

| Method | Path | Required permission | Description |
|--------|------|--------------------|-|
| `GET` | `approval-requests` | `view-maker-checker` | Paginated list (filters: status, type, maker_id) |
| `GET` | `approval-requests/{id}` | `view-maker-checker` | Single request with maker/checker/escalatedTo |
| `POST` | `approval-requests` | `approve-maker-checker` | Submit (maker action) |
| `POST` | `approval-requests/{id}/approve` | `approve-maker-checker` | Approve (checker action) |
| `POST` | `approval-requests/{id}/reject` | `approve-maker-checker` | Reject (checker action) |
| `POST` | `approval-requests/{id}/escalate` | `approve-maker-checker` | Escalate to another user |
| `POST` | `approval-requests/{id}/emergency-override` | `emergency-override` | Bypass checker — CRITICAL |
| `POST` | `users/{user}/revoke-role` | `manage-roles` | Revoke a role with reason |
| `POST` | `users/{user}/revoke-permission` | `manage-permissions` | Revoke a permission with reason |
| `GET` | `permission-history` | `view-permission-history` | Paginated permission change log |

---

## 9. Scheduled Commands

| Command | Schedule | Artisan signature |
|---|---|---|
| `fintech:expire-approval-requests` | Every 5 minutes (without overlap, 4-min lock) | Calls `ApprovalRequestService::expireStale()`, outputs count |
| `fintech:access-review` | Manual (or scheduled by ops) | Prints users with elevated roles; `--output=PATH` to write file |

Schedule registration in `routes/console.php`:

```php
Schedule::command('fintech:expire-approval-requests')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();
```

---

## 10. Permission change history (Spatie events)

Role and permission changes on `User` models are recorded in `permission_changes` by
`App\Listeners\PermissionChangeListener`. It handles four Spatie events:
`RoleAttachedEvent` (ROLE_ASSIGNED), `RoleDetachedEvent` (ROLE_REMOVED),
`PermissionAttachedEvent` (GRANTED) and `PermissionDetachedEvent` (REVOKED).

**Dependencies (both must hold or history stops):**

1. `config('permission.events_enabled')`, env `PERMISSION_EVENTS_ENABLED` (default `true`). Spatie only
   dispatches the events when this is true.
2. Laravel event auto-discovery. The listener is not registered manually; Laravel finds the
   `handle*` methods in `app/Listeners` by their type-hinted event. Disabling discovery
   (for example `->withEvents(discover: false)`) or caching events without it removes the listener.

Either failure is silent: no error is raised and no rows are written.

**Verify:**

```bash
php artisan event:list --event=Spatie
```

Each of the four Spatie events must list `App\Listeners\PermissionChangeListener@handle...` exactly once. Other listeners (for example `RoleChangeAuditListener` on the role events) may appear alongside it.
If events are cached in a deployment, run `php artisan event:clear && php artisan event:cache` after deploys.

**Loud failure modes (Phase 1b D6a):**

- `php artisan fintech:permission-history-check` checks the flag and that `PermissionChangeListener` is registered exactly once per Spatie event. Exit code 1 on any problem. Add `--self-test` to grant one permission to an existing user inside a transaction that is always rolled back and confirm one `permission_changes` row appeared (skipped when no user or no ungranted permission exists). Run it in the deploy pipeline.
- When `fintech.governance.enforce` is true and a problem exists, the app writes one `Log::critical('permission_history.broken', {problems, ...})` after boot. It is deduplicated through the cache (one record per distinct problem set per 24 h per cache store), so it is not logged per request. If the cache is unavailable it logs anyway. Context holds problem codes only. Alert on that message.
- Nothing here changes business behavior; with the flag off the history is still not written, it is now reported.

**Tests:** `tests/Feature/Governance/PermissionChangeListenerTest.php` fails if the listener is not
registered exactly once per event, and checks that with the flag off no rows are written and no error occurs.

---

## Appendix: Configuration Keys

| Key | Env var | Default | Description |
|-----|---------|---------|-------------|
| `fintech.governance.enforce` | `FINTECH_GOVERNANCE_ENFORCE` | `false` | Activates operation wiring gates |
| `fintech.governance.signed_off` | `FINTECH_GOVERNANCE_SIGNED_OFF` | `false` | Unlocks authoritative ledger mode |
| `fintech.governance.step_up.enabled` | `FINTECH_GOVERNANCE_STEP_UP_ENABLED` | `false` | Activates step-up middleware checks |
| `fintech.governance.step_up.window_seconds` | `FINTECH_GOVERNANCE_STEP_UP_WINDOW` | `900` | Step-up token TTL |
| `fintech.governance.large_withdrawal_threshold` | `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD` | `10000` | USD threshold for large-withdrawal gate |
| `fintech.governance.maker_checker.large_withdrawal_threshold` | `FINTECH_MC_WITHDRAWAL_THRESHOLD` | `10000` | Maker-checker: withdrawal threshold |
| `fintech.governance.maker_checker.manual_adjustment_threshold` | `FINTECH_MC_ADJUSTMENT_THRESHOLD` | `1000` | Maker-checker: adjustment threshold |
| `fintech.governance.maker_checker.ledger_correction_threshold` | `FINTECH_MC_CORRECTION_THRESHOLD` | `500` | Maker-checker: correction threshold |
