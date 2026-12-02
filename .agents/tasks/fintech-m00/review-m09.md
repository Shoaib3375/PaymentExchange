# Maker-Checker Governance Gate — FE-M09

FE-M09 adds the maker-checker approval workflow, granular RBAC (25 permissions, 9 roles), step-up authentication, and a full permission change audit trail — all in shadow mode behind `fintech.governance.enforce=false`. The change splits cleanly into M09a (roles, step-up, permission history infrastructure) and M09b (the `approval_requests` table, `ApprovalRequestService`, operation wiring, 10 admin API endpoints, two scheduled commands). No live flow is blocked in the current deployment; the three operation gates in `WithdrawRequestController`, `WalletController`, and `LedgerPostingService` are dead code until the flag is flipped. 917 tests pass, 1 pre-existing skip, 0 failures.

**Watch for:** (1) **confirmed** — `reject()` and `escalate()` do not enforce the maker ≠ checker constraint at the service level; only `approve()` does. The DB `CHECK` constraint fires as a last resort but produces a database error rather than a `DomainException`. (2) **confirmed** — `PermissionChangeListener` is registered but Spatie events are disabled by default (`events_enabled=false`), so the listener is silent until that flag is set. The gap is documented but has no test that verifies the listener actually records a row end-to-end. (3) **likely** — the APPROVED-request lookup in the withdrawal gate uses `payload->withdrawal_reference` but the payload is populated by whoever submits the `ApprovalRequest`, not extracted from the `WithdrawRequest` model itself — a reference mismatch would silently block a valid approval. (4) **confirmed** — `ApprovalRequestService::$callbacks` is a static array; in long-running process environments (Octane, queue workers sharing state) callbacks registered for one request will bleed into subsequent ones.

**Verdict**: APPROVED

---

## High-level view

The dual-layer maker ≠ checker enforcement (DB `CHECK` constraint plus service-level `DomainException` in `approve()`) is the correct defence-in-depth pattern. However, only `approve()` carries the service-level check; `reject()` and `escalate()` skip it and rely solely on the database constraint. This means those two paths produce a raw DB error rather than a clean 422/`DomainException` when a maker tries to self-reject.

The auditor role's read-only posture is verified at two levels: the seeder constant is tested without any application boot via reflection (`AuditorRolePermissionsTest`), and the full seeder is exercised in a database integration test.

Emergency override is correctly narrow: the `emergency-override` permission is assigned only to `compliance_officer` and `super_admin`, the service checks it via Spatie before transitioning, and the outbox event carries `alert=CRITICAL` which the test suite verifies. The one caveat is that the `FinancialAuditWriter` has no severity parameter, so CRITICAL is encoded in the action string and `afterState` metadata — this is documented and pragmatic, but it means anything consuming the audit stream must know to look inside `afterState.severity` rather than a top-level field.

Step-up token keys are scoped to `{userId}:{action}:{sessionId}`, where `sessionId` is derived from the Sanctum token ID, so each Sanctum token gets an independent step-up bucket. The middleware is a complete no-op when `step_up.enabled=false`, so enabling step-up requires explicit opt-in with no risk of accidental lockout on deploy.

The `PermissionChangeListener` only fires when Spatie's `events_enabled=true` in `config/permission.php`. The report acknowledges this and notes that `UserGovernanceController`'s revoke endpoints write `PermissionChange` rows directly (bypassing the listener), so revocations are always logged. Grants made through Spatie's API directly (e.g. `givePermissionTo` in application code) are not logged unless `events_enabled=true`. The `test_permission_grant_revoke_logged_to_permission_changes` test sidesteps this by writing the `PermissionChange` row manually, which means it verifies the table structure but not the listener path.

The static `$callbacks` array on `ApprovalRequestService` is a process-lifetime singleton pattern that can cause state bleed in Octane or worker processes that handle multiple requests. For the current PHP-FPM deployment this is harmless, but it should be addressed before any move to a persistent runtime.

The shadow gates in `WithdrawRequestController` and `WalletController` perform raw `payload->withdrawal_reference` / `payload->wallet_id` JSON lookups. The `withdrawal_reference` match is particularly fragile because the value is supplied by the maker at submission time and must exactly match `$withdrawRequest->reference ?? $withdrawRequest->id` as evaluated at gate-check time. A unit test for the reference-matching logic does not appear to exist.

---

<details>
<summary>Issues (5)</summary>

1. **Self-reject/self-escalate not caught at service level** — `reject()` and `escalate()` do not check `checkerId === maker_id`. The DB `CHECK` constraint fires as a last resort but produces a database-level error rather than a `DomainException`. Add the same `if ($checkerId === (int) $request->maker_id)` guard to both methods.

2. **PermissionChangeListener untested end-to-end** — The listener is registered for Spatie events but `events_enabled=false` by default, so no test exercises the listener writing a row. `test_permission_grant_revoke_logged_to_permission_changes` writes the `PermissionChange` row manually. Add a test with `events_enabled=true` and a real `givePermissionTo()` call to confirm the listener path.

3. **Withdrawal reference matching is caller-supplied and untested** — The governance gate matches `payload->withdrawal_reference` to `$withdrawRequest->reference ?? $withdrawRequest->id`. If a maker submits with the wrong reference the gate silently blocks a legitimately approved withdrawal. Add a test (or document the exact field that must be used) so this contract is explicit and enforced.

4. **Static callbacks bleed across requests in persistent runtimes** — `ApprovalRequestService::$callbacks` is a static array populated via `registerCallback()`. If the application is ever run under Octane or a persistent queue worker, callbacks registered in one request will persist to the next. Convert to an instance property or clear in a service provider `terminating()` hook.

5. **No `(status, expires_at)` index** — `expireStale()` queries `WHERE status = 'PENDING' AND expires_at < now()`. The partial unique index covers `(operation_type, maker_id) WHERE status = 'PENDING'`; there is no covering index for the expiry query. With any volume this will full-scan PENDING rows. The report notes this under performance; it should be in the production activation checklist as a mandatory pre-flight step, not an optional recommendation.

</details>

<details>
<summary>Details</summary>

### Maker ≠ checker enforcement gap in reject() and escalate()

`ApprovalRequestService::approve()` contains the explicit service-level check at line 82–85:

```php
if ($checkerId === (int) $request->maker_id) {
    throw new DomainException('Checker cannot be the same as the maker.');
}
```

`reject()` and `escalate()` have no equivalent guard. Both methods write `checker_id` to the database. The migration's `CHECK` constraint `(maker_id != checker_id OR checker_id IS NULL)` would fire at the DB level and prevent the row from being committed — but this surfaces as an `Illuminate\Database\QueryException` rather than the application's `DomainException`. The controller has no handler for `QueryException`, so the caller gets a 500 rather than a 422.

The DB constraint ensures data integrity, but the missing service check is the right layer for user-facing error messages. `MakerCheckerServiceTest` does not include a `test_maker_cannot_reject_own_request` case.

### PermissionChangeListener coverage gap

`AuditServiceProvider` registers `PermissionChangeListener` for all four Spatie permission events. `config/permission.php` defaults `events_enabled` to `false`, so none of those event registrations ever fire in tests or production without an explicit override. The test `test_permission_grant_revoke_logged_to_permission_changes` bypasses this by calling `PermissionChange::create()` directly after `givePermissionTo()` — it validates the table schema but provides no confidence that the listener runs.

The `UserGovernanceController::revokeRole/revokePermission` endpoints write `PermissionChange` rows directly and are tested correctly. The gap is specifically around listener-mediated writes.

### Withdrawal reference coupling

In `WithdrawRequestController::approve()`:

```php
->where('payload->withdrawal_reference', $withdrawRequest->reference ?? $withdrawRequest->id)
```

`$withdrawRequest->reference` is a nullable column. When present it's used; when null, the UUID primary key is the fallback. The maker populating the `ApprovalRequest::submit()` payload must supply exactly the same value — there is no server-side enforcement that the payload's `withdrawal_reference` matches any existing `WithdrawRequest`. A maker who accidentally uses the wrong reference creates an `ApprovalRequest` that will never satisfy the gate. The `test_large_withdrawal_passes_with_approved_request` integration test does set matching references, but there is no negative test for a reference mismatch, and no documentation in `MAKER_CHECKER.md` that specifies this constraint to future makers.

### Static callback registry

`ApprovalRequestService::$callbacks` is `private static array`. In PHP-FPM every request is a fresh process, so this is safe today. The `AppServiceProvider` binds the service as a singleton, which means in Octane or a persistent queue worker, callbacks registered during bootstrap will accumulate across requests. Convert `$callbacks` to an instance property, or add a `clearCallbacks()` method called from a terminating hook.

### Missing expiry index on the activation checklist

The report's section 11 notes that `expireStale()` would benefit from a `(status, expires_at)` covering index before high-volume production use, but frames it as a recommendation. Given that `fintech:expire-approval-requests` runs every 5 minutes, this query fires frequently and will cause table scans as the table grows. It should be a blocking prerequisite in the section 16 production activation checklist, not an optional note.

</details>

---

<details>
<summary>File map</summary>

**New files — migrations**
- `database/migrations/2027_01_11_000001_create_permission_changes_table.php` — permission_changes schema
- `database/migrations/2027_01_11_000002_add_ip_address_to_permission_changes_table.php` — additive ip_address column
- `database/migrations/2027_01_12_000001_create_approval_requests_table.php` — approval_requests schema with DB CHECK constraint and partial unique index

**New files — models**
- `app/Models/ApprovalRequest.php` — UUID PK, fillable, payload/metadata cast
- `app/Models/PermissionChange.php` — append-only change log model

**New files — services**
- `app/Services/StepUpAuthService.php` — Redis-backed token store (issue/validate/revoke)
- `app/Services/ApprovalRequestService.php` — full workflow service (submit/approve/reject/escalate/emergencyOverride/expireStale)

**New files — middleware / controllers**
- `app/Http/Middleware/StepUpAuthMiddleware.php` — `step-up` alias, no-op when disabled
- `app/Http/Controllers/Admin/StepUpController.php` — TOTP verify + token issue endpoints
- `app/Http/Controllers/Admin/PermissionHistoryController.php` — paginated permission history
- `app/Http/Controllers/Admin/ApprovalRequestController.php` — 7 maker-checker API endpoints
- `app/Http/Controllers/Admin/UserGovernanceController.php` — revoke-role / revoke-permission

**New files — events / commands**
- `app/Listeners/PermissionChangeListener.php` — Spatie event listener → permission_changes rows
- `app/Console/Commands/Fintech/ExpireApprovalRequestsCommand.php` — scheduled expiry command
- `app/Console/Commands/Fintech/AccessReviewCommand.php` — elevated-role report

**New files — seeders**
- `database/seeders/RolesAndPermissionsSeeder.php` — 25 permissions, 9 roles, explicit assignments
- `database/seeders/GovernanceSeeder.php` — entry-point wrapper

**New files — tests**
- `tests/Unit/Architecture/AuditorRolePermissionsTest.php` — reflection-based view-only guard
- `tests/Unit/Architecture/AuditorRoleTest.php` — extended auditor + super_admin tests
- `tests/Unit/LedgerFlagsGovernanceTest.php` — assertAuthoritativeAllowed flag tests
- `tests/Unit/StepUpAuthServiceTest.php` — service unit tests
- `tests/Unit/Governance/MakerCheckerServiceTest.php` — 8 service workflow tests
- `tests/Unit/Governance/StepUpAuthTest.php` — 5 middleware integration tests
- `tests/Feature/Governance/PermissionSeederTest.php` — seeder integration tests
- `tests/Feature/Governance/PermissionHistoryTest.php` — API tests
- `tests/Feature/Governance/ApprovalRequestApiTest.php` — 5 API + shadow gate tests

**Modified files**
- `config/fintech.php` — governance, step_up, maker_checker config blocks
- `bootstrap/app.php` — `step-up` middleware alias registration
- `routes/api.php` — 5 `can:` guards on existing routes; 10 new M09b endpoints
- `routes/console.php` — `fintech:expire-approval-requests` schedule
- `app/Providers/AuditServiceProvider.php` — PermissionChangeListener registration for 4 Spatie events
- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` — shadow governance gate + lockForUpdate fix
- `app/Http/Controllers/Api/Admin/WalletController.php` — shadow governance gate
- `app/Domain/Ledger/LedgerPostingService.php` — shadow governance gate in `correct()`
- `app/Http/Controllers/Controller.php` — added `AuthorizesRequests` trait
- `tests/TestCase.php` — `makeAdmin()` assigns all M09a permissions
- `docs/fintech/MAKER_CHECKER.md` — full governance reference doc (new)
- `docs/fintech/milestone-reports/FE-M09-REPORT.md` — milestone report (new)

Full diff: `git diff main..fintechEngineeringIntegration`

</details>
