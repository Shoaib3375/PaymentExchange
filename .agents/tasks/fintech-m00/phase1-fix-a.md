# Phase 1 Wallet Hardening — fix-a (items 1–4, governance)

Branch: `fintechEngineeringIntegration`. Baseline: `ae55132`. Not pushed.

| Item | Status | Commit |
|---|---|---|
| 1. Maker ≠ checker on `reject()` / `escalate()` | Fixed | `7f1fe2c` |
| 2. `(status, expires_at)` index on `approval_requests` | Fixed | `5673df9` |
| 3. Enable Spatie permission events | Fixed (plus 2 listener bugs found) | `de062e3`, `e21d0c5` (test isolation) |
| 4. Negative tests for withdrawal governance gate | Fixed (**gate weakness found and fixed**) | `1182cf8` |

No Guest Exchange files changed. No provider integration changes. No change to withdrawal fund reservation (HoldService not wired). The only migration added is the item-2 index. All money comparisons use `bccomp` on strings.

---

## Item 1 — maker ≠ checker on reject/escalate

**Root cause.** `ApprovalRequestService::approve()` checked `checkerId === maker_id`, but `reject()` did not. The DB constraint `chk_maker_checker_differ` (`maker_id != checker_id OR checker_id IS NULL`) caught self-rejects as a `QueryException`, which returned HTTP 500. `escalate()` had no actor parameter, and it never sets `checker_id`, so the DB constraint did not apply to it at all. A maker could escalate their own request, including to themselves.

**Semantics verified before the change.** `escalate()` sets `status=ESCALATED` and `escalated_to_id`, and writes the audit row with the maker as actor. The admin controller requires `approve-maker-checker`, but it did not pass the caller's id to the service.

**Fix.**
- `reject()`: throws the same `DomainException('Checker cannot be the same as the maker.')` that `approve()` uses.
- `escalate()`: new optional `?int $actorId = null` as the last parameter, so existing callers still work. If the actor is the maker, it throws the same exception. If `escalated_to_id` is the maker, it always throws `DomainException('Cannot escalate a request to its own maker.')`.
- `ApprovalRequestController`: `approve`, `reject` and `escalate` catch `DomainException` and return 422 `{message}`. `escalate` now passes `actorId: $request->user()->id`. The task said to "match how approve() maps it", but `approve()` had no mapping (no handler in `bootstrap/app.php`). It returned 500 too, so I added the same 422 mapping to `approve()`.
- The DB CHECK constraint is unchanged and still acts as a backstop (tested).

**Files.** `app/Services/ApprovalRequestService.php`, `app/Http/Controllers/Admin/ApprovalRequestController.php`, `tests/Unit/Governance/MakerCheckerServiceTest.php` (+5 tests), `tests/Feature/Governance/ApprovalRequestApiTest.php` (+1 test).

## Item 2 — `(status, expires_at)` index

**Root cause.** `expireStale()` filters `status='PENDING' AND expires_at < now()`. The only existing indexes were `(status, operation_type)` plus others.

**Migration.** `database/migrations/2027_01_21_000001_add_status_expires_at_index_to_approval_requests.php`
- up: `CREATE INDEX IF NOT EXISTS approval_requests_status_expires_at_index ON approval_requests (status, expires_at)`
- down: `DROP INDEX IF EXISTS approval_requests_status_expires_at_index` (only that index)
- The migration is additive and idempotent. It does not use CONCURRENTLY, because the table is small and new and CONCURRENTLY cannot run inside a migration transaction. This is noted in the migration comment.

**Tests.** `tests/Feature/Governance/ApprovalRequestIndexMigrationTest.php` asserts the index via `pg_indexes`. It checks that down removes exactly one index, that up/down are idempotent when run twice, and that `expireStale()` still expires only stale rows.

## Item 3 — Spatie permission events

**Verified.** The installed spatie/laravel-permission reads `config('permission.events_enabled')` (`Support/Config::eventsEnabled()`). It dispatches `RoleAttachedEvent`, `RoleDetachedEvent`, `PermissionAttachedEvent` and `PermissionDetachedEvent` from `HasRoles` and `HasPermissions`. These match the listener's type-hints, so the event class names are correct.

**Change.** `config/permission.php`: `'events_enabled' => (bool) env('PERMISSION_EVENTS_ENABLED', true)`.

**Two listener bugs surfaced once events fired (fixed):**
1. **Duplicate registration.** `php artisan event:list` showed `PermissionChangeListener` registered twice for each event. Laravel event auto-discovery found it through its `handle*` type-hints, and `AuditServiceProvider` registered it a second time explicitly. Every change wrote two rows. I removed the explicit `Event::listen` calls for `PermissionChangeListener` and left a comment. The `RoleChangeAuditListener` registrations are unchanged. `event:list` now shows each handler once.
2. **IDs stored instead of names.** Spatie passes primary keys (ints) on attach and detach, so `permission_or_role` would have held `"3"` instead of `"auditor"`. `normaliseNames()` now resolves numeric ids to names through the configured role/permission model and falls back to the raw value.
- The actor is `Auth::id()` cast to int, or `null` when nobody is authenticated (console/seeder). Changes on non-User models, such as `Role::givePermissionTo`, still write nothing.

**Side effect handled.** `tests/Feature/Investigation/InvestigationEndpointsTest.php` asserted exact `permission_changes` counts. Creating the investigation service identity (`assignRole`) now adds a history row, so the test's setUp deletes `permission_changes` rows that do not belong to the fixture user. This is test-only and the endpoint code is unchanged.

**Tests.** `tests/Feature/Governance/PermissionChangeListenerTest.php` (5 tests):
- The flag defaults to true.
- `assignRole`, `givePermissionTo`, `revokePermissionTo` and `removeRole` through the normal Spatie API write exactly 4 rows with the correct actions, names and `changed_by` = the authenticated actor.
- With no authenticated user, `changed_by` is null.
- Role-level permission changes write no user history.
- `GovernanceSeeder` run twice more stays idempotent and writes 0 `permission_changes` rows (no flood).

## Item 4 — withdrawal governance gate negative tests

**Gate inspected.** `WithdrawRequestController::approve`. When `fintech.governance.enforce` is on and `amount > large_withdrawal_threshold`, it requires an APPROVED `LARGE_WITHDRAWAL` request where `payload->withdrawal_reference == $withdrawRequest->reference`.

**FINDING (security, fixed).** The gate matched on the reference string only and ignored any other binding data in the payload. An APPROVED request whose payload carried the right reference but a different `withdrawal_id`, `user_id` or `amount` satisfied the gate. With the old controller the "wrong id/user/amount" test returned 200: the withdrawal was approved and the wallet was debited. A different-reference request was already blocked.

**Fix (minimal, inside the already-gated dead path).** After the reference query, each candidate must also match every binding field present in its payload: `withdrawal_id` (equals id), `user_id` (equals withdrawal user) and `amount` (must be numeric and `bccomp(...,8) === 0`). Payloads with only a reference still pass, for backward compatibility with how M09b makers submit. The threshold comparison changed from PHP `>` on a decimal-cast string to `bccomp(..., 8) > 0`. Neither change affects anything when enforce=false.

**Tests.** `tests/Feature/Governance/WithdrawalGovernanceGateTest.php` (8 tests, enforce=true unless stated):
- (a) No approval request returns 403. Balance and status are unchanged.
- (b) An approval for a different withdrawal's reference returns 403.
- (b) Same reference but wrong id, wrong user, wrong amount or a non-numeric amount returns 403 each time, with no change.
- (c) PENDING, REJECTED or EXPIRED requests for the right withdrawal return 403.
- (d) A fully bound APPROVED request returns 200. Status becomes approved and the balance goes from 50000 to 45000.
- (d) A reference-only APPROVED request returns 200.
- (e) enforce=false returns 200, the same behavior as before.
- Below threshold with enforce=true returns 200.

---

## Tests executed (all inside `payment-exchange-app`, this run)

| Command | Result |
|---|---|
| `php artisan test tests/Unit/Governance/MakerCheckerServiceTest.php tests/Feature/Governance/ApprovalRequestApiTest.php` | 19 passed (52 assertions) |
| `php artisan test tests/Feature/Governance/ApprovalRequestIndexMigrationTest.php` | 3 passed (9 assertions); first attempt failed on my test fixture (unique pending per maker/type), fixed |
| `php artisan test tests/Feature/Governance/PermissionChangeListenerTest.php` | First run: 1 failed (8 rows ≠ 4, which exposed the duplicate registration). After the fix: 5 passed (12 assertions) |
| `php artisan test tests/Feature/Governance/WithdrawalGovernanceGateTest.php` | 8 passed (36 assertions) |
| Same gate test against the **old** controller (fix temporarily reverted, then restored) | 1 failed ("same reference but wrong id/user/amount": 200 ≠ 403), 7 passed. This confirms the finding |
| `php artisan test tests/Feature/Investigation tests/Feature/Governance tests/Unit/Governance` | Before the test isolation: 3 failed (InvestigationEndpointsTest counts). After: 134 passed (2887 assertions) |
| **Full suite** `php artisan test` (final, at HEAD `e21d0c5`) | **1054 passed, 1 skipped, 0 failed (9334 assertions), 846s** |
| `php -l` on all 5 changed app files | No syntax errors |
| `vendor/bin/pint --test` on changed files | 4 style issues. The same 4 files fail Pint at baseline `ae55132` (pre-existing), so I did not reformat them |

Static analysis: no PHPStan/Larastan is installed (`vendor/bin` has only pint), so only lint and Pint were run.

One earlier full-suite attempt reported 26 failures (QueryException/Deadlock/UniqueConstraint across unrelated suites). It overlapped with a still-running previous `artisan test` process on the same test DB. The clean, non-overlapping final run above is the result of record.

## Remaining risks

- Gate binding is only as strong as the payload. Reference-only approvals are still accepted for back-compat. Before enforce=true goes live, makers should be required to submit `withdrawal_id`, `user_id` and `amount` (a product decision, not made here).
- `escalate()` actor check applies only when `actorId` is passed. The admin controller passes it, and other callers (none found) would skip the actor check. The escalatee≠maker check always applies.
- `permission_changes` now grows with every role or permission change, including the investigation service identity bootstrap. This is intended. Set `PERMISSION_EVENTS_ENABLED=false` to disable it.
- Pre-existing Pint style debt in the 4 touched files.
- The static `$callbacks` on `ApprovalRequestService` (review-m09) is unchanged.

## Recommended next milestone

Complete Phase 1 items 5–7 (fix-b). Then decide on mandatory binding fields for LARGE_WITHDRAWAL submissions before any governance enforce rollout. Phase 2 is not started.
