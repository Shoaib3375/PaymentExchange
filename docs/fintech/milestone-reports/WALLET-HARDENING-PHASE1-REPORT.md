# Wallet Hardening, Phase 1 report

Branch `fintechEngineeringIntegration`. Base `ae55132` (origin). Phase 1 commits `7f1fe2c` to `df0cceb`. Not pushed.
Phase 2 (fund holds wired into withdrawals) is **not started**. Withdrawal fund reservation behavior is unchanged (HoldService is not wired).

Detailed working notes: `.agents/tasks/fintech-m00/phase1-fix-a.md`, `phase1-fix-b.md`, `phase1-item6-investigation.md`.

## Status

| # | Item | Status | Commit(s) |
|---|---|---|---|
| 1 | Maker ≠ checker on `reject()` / `escalate()` | Fixed | `7f1fe2c` |
| 2 | `(status, expires_at)` index on `approval_requests` | Fixed | `5673df9` |
| 3 | Spatie permission events | Fixed (2 listener bugs found and fixed) | `de062e3`, `e21d0c5` |
| 4 | Negative tests for withdrawal governance gate | Fixed (**gate weakness found and fixed**) | `1182cf8` |
| 5 | Hardcoded reconciliation matcher severity | Fixed (default severity values need owner confirmation) | `7e6dd6a` |
| 6 | Duplicate `ReconciliationCase` model | Fixed. Side finding is blocked on an owner decision | `57e1c5b` |
| 7 | Custody `network` column always null | Partially fixed (multi-network assets stay null until accounts are tagged) | `301785f` |

Owner decisions are open on two side issues: the reconciliation status CHECK vs the transition whitelist (from item 6), and whether binding fields become mandatory for LARGE_WITHDRAWAL submissions (from item 4).

## 1. Findings and root causes

### Item 4: withdrawal governance gate mismatch (security finding)
`WithdrawRequestController::approve` requires an APPROVED `LARGE_WITHDRAWAL` approval request when `fintech.governance.enforce` is on and the amount is above the threshold. The gate matched only on `payload->withdrawal_reference`. An APPROVED request with the right reference but a different `withdrawal_id`, `user_id` or `amount` still satisfied the gate. Against the old controller, the negative test returned 200, approved the withdrawal and debited the wallet. This was confirmed by temporarily reverting the fix.

Fix: each candidate approval must also match every binding field present in its payload. `withdrawal_id` and `user_id` must be equal, and `amount` must be numeric and equal under `bccomp(..., 8)`. The threshold comparison now uses `bccomp` instead of PHP `>`. Reference-only payloads still pass, for backward compatibility. Nothing changes when enforce is false (the default). 8 negative and positive gate tests were added.

### Item 1: maker ≠ checker
`approve()` checked maker ≠ checker, but `reject()` did not. The DB CHECK `chk_maker_checker_differ` caught a self-reject only as a `QueryException`, which returned HTTP 500. `escalate()` had no actor parameter and does not set `checker_id`, so a maker could escalate their own request, even to themselves. Fix: `reject()` throws the same `DomainException` as `approve()`. `escalate()` gained an optional `?int $actorId` and always refuses escalation to the maker. The admin controller passes the actor and maps `DomainException` to 422 for approve, reject and escalate. The DB constraint is unchanged and still acts as a backstop.

### Item 2: index
`expireStale()` filters on `status = 'PENDING' AND expires_at < now()`, and no index covered that filter. The fix adds the index (see section 3).

### Item 3: Spatie permission events
`config/permission.php` now sets `events_enabled` from `PERMISSION_EVENTS_ENABLED` (default true). Two listener bugs showed up once events fired:
- `PermissionChangeListener` was registered twice, once by auto-discovery and once explicitly in `AuditServiceProvider`, so every change wrote 2 rows. The explicit registration was removed.
- Spatie passes ids, so `permission_or_role` would have stored `"3"` instead of the role or permission name. Ids are now resolved to names.

The only test change was in `InvestigationEndpointsTest` setUp, to isolate `permission_changes` counts. Endpoint code is unchanged.

### Item 5: matcher severity
`ReconciliationService::run()` hardcoded `$severity = 'medium'`, so `reconciliation.case.critical` could never be emitted for matcher runs. The new `SeverityClassifier` is driven by `fintech.reconciliation.severity` config. It takes the highest of three results: the case-type rule, the run-type floor, and an amount threshold compared with `bccomp`. Cases now also store `asset_code` and `difference_amount`, using columns that already existed. Behavior change: WALLET_BALANCE and LEDGER_INTEGRITY runs now default to `high`, and amounts of 1000 or more escalate to high, 10000 or more to critical. All of these are config values. No auto-correction was added.

### Item 6: duplicate `ReconciliationCase` model (investigation summary)
`App\Models\Fintech\ReconciliationCase` was a second model on the same table with UPPERCASE severity and status constants. The DB CHECK constraints allow lowercase only, so those values could never be stored. The model's only reference was `Fintech\ReconciliationRun::cases()`, which nothing uses. Both databases hold 0 rows, so no data migration is needed. Resolution: the Fintech class is now a `@deprecated` subclass of the canonical `App\Models\ReconciliationCase`. It inherits the lowercase constants and keeps its `TYPE_*` constants (which match the CHECK) and its M08 helpers. No symbol was removed.

Side finding, not fixed (needs an owner decision): `Admin\ReconciliationController::updateCaseStatus()` accepts `AWAITING_PROVIDER`, `AWAITING_APPROVAL`, `REJECTED` and `ESCALATED`. The lowercased values violate `reconciliation_cases_status_check`, so those four transitions return HTTP 500. Fixing this needs either a CHECK migration or a mapping change (review-m08 issue 4).

### Item 7: custody network
`FinanceDashboardController::custodyAssets()` hardcoded `'network' => null`. The ledger has no network dimension. Custody accounts are `platform_treasury` accounts with a `purpose` field and no network id. The network is now derived read-only from `asset_networks` joined to `networks`:
1. If the account `purpose` matches a network of the asset, that network is used.
2. Otherwise, if the asset has exactly one network, that network is used.
3. Otherwise the value is `null`.

Balances are never split or merged across networks. The response shape is unchanged and the frontend is untouched. Limitation: multi-network assets such as USDT show `null` until custody accounts carry the network in `purpose`.

## 2. Files changed (`ae55132..HEAD`, 25 files)

App and config:
- `app/Http/Controllers/Admin/ApprovalRequestController.php`
- `app/Http/Controllers/Admin/FinanceDashboardController.php`
- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`
- `app/Listeners/PermissionChangeListener.php`
- `app/Models/Fintech/ReconciliationCase.php`
- `app/Providers/AuditServiceProvider.php`
- `app/Services/ApprovalRequestService.php`
- `app/Services/Reconciliation/SeverityClassifier.php` (new)
- `app/Services/ReconciliationService.php`
- `config/fintech.php`
- `config/permission.php`

Migration:
- `database/migrations/2027_01_21_000001_add_status_expires_at_index_to_approval_requests.php` (new)

Tests:
- New: `tests/Feature/Admin/FinanceCustodyNetworkTest.php`, `tests/Feature/Fintech/Reconciliation/ReconciliationCaseModelConsolidationTest.php`, `tests/Feature/Fintech/Reconciliation/ReconciliationSeverityTest.php`, `tests/Feature/Governance/ApprovalRequestIndexMigrationTest.php`, `tests/Feature/Governance/PermissionChangeListenerTest.php`, `tests/Feature/Governance/WithdrawalGovernanceGateTest.php`, `tests/Unit/Reconciliation/SeverityClassifierTest.php`
- Modified: `tests/Feature/Governance/ApprovalRequestApiTest.php` (+1 test), `tests/Unit/Governance/MakerCheckerServiceTest.php` (+5 tests), `tests/Feature/Investigation/InvestigationEndpointsTest.php` (setUp isolation only)

Working notes: `.agents/tasks/fintech-m00/phase1-fix-a.md`, `phase1-fix-b.md`, `phase1-item6-investigation.md`.

No Guest Exchange, provider integration, frontend, `.env.docker` or agio-investigation files changed.

## 3. Database migration details

Item 2 adds the only migration: `2027_01_21_000001_add_status_expires_at_index_to_approval_requests.php`.
- up: `CREATE INDEX IF NOT EXISTS approval_requests_status_expires_at_index ON approval_requests (status, expires_at)`
- down: `DROP INDEX IF EXISTS approval_requests_status_expires_at_index` (this index only)
- The migration is additive and idempotent, and it rewrites no data. It does not use `CONCURRENTLY`, because the table is small and that option cannot run inside a migration transaction.
- Tested via `pg_indexes`. Down removes exactly one index, up and down are safe to run twice, and `expireStale()` behavior is unchanged.

## 4. Tests executed and results

All commands ran inside `payment-exchange-app`.

| Command | Result |
|---|---|
| Full suite `php artisan test --compact` (verification run, HEAD `df0cceb`) | **1074 passed, 1 skipped, 0 failed (9414 assertions), 829 s** |
| Baseline (FE-M11, before Phase 1) | 1032 passed, 1 skipped, 0 failed |
| Guest tests `tests/Feature/GuestLiveOrderTest.php tests/Feature/Ledger/GuestRegressionTest.php` | 23 passed (146 assertions) |
| Frontend Jest / tsc | Not run, because Phase 1 changed no frontend files (`git diff` confirms) |

The difference from baseline is +42 passing tests, all new Phase 1 tests. No existing test was removed, and only `InvestigationEndpointsTest` setUp was adjusted.

Discarded run: the first full-suite attempt in this verification overlapped with another `php artisan test` process on the same test DB that I did not start. It reported 26 failed, 1048 passed, 1 skipped. The failures were `relation "ledger_account_types" does not exist` and deadlocks in Ledger Reversal, ShadowCompare, TrialBalance, Referral and SwapFailure tests. I waited for the other process to exit and reran the suite on its own. The clean result above is the result of record.

Per-item targeted runs (fix-a and fix-b) are recorded in the working notes.

### Static analysis
- No PHPStan or Larastan is installed or configured: there is no `phpstan.neon`, no composer entry, and nothing in `vendor/bin`. No static-analysis results exist.
- Pint (`laravel/pint` in composer.json, no `pint.json`, so the default Laravel preset applies). `vendor/bin/pint --test` on the 22 changed PHP files found 19 files with style issues.
  - Modified files: 11 of the 13 fail. 12 of those 13 already failed at baseline `ae55132`, so this is pre-existing debt. `config/permission.php` and `AuditServiceProvider.php` pass now.
  - New files: 8 of the 9 new PHP files fail on style only. The migration passes. This is new style debt from Phase 1. It was not reformatted, so the commits stay reviewable.
- Every changed file is loaded by the full suite, so there are no syntax errors.

## 5. Remaining risks

- The gate still accepts reference-only approval payloads, for back-compat. Before enforce is turned on, makers should be required to submit `withdrawal_id`, `user_id` and `amount`. That is an owner decision.
- `escalate()` checks the actor only when `actorId` is passed. The admin controller passes it, and no other callers exist today.
- Four reconciliation status transitions return HTTP 500 because of the status CHECK (item 6 side finding). This needs an owner decision.
- The default severity floors change run results for WALLET_BALANCE and LEDGER_INTEGRITY. The owner should confirm the config values.
- Custody network is `null` for multi-network assets until accounts are tagged by purpose.
- `permission_changes` now grows with every role or permission change. Set `PERMISSION_EVENTS_ENABLED=false` to disable it.
- Pre-existing items left untouched: the `evidence` double-encoding and PostgreSQL-only snapshot SQL in `ReconciliationService::run()` (review-m08), and the static `$callbacks` on `ApprovalRequestService` (review-m09).
- There is Pint style debt in the touched and new files.
- Full-suite runs share one test DB, and concurrent runs corrupt each other's results.

## 6. Recommended next milestone

**Phase 2: wire fund holds (HoldService) into the withdrawal flow behind a feature flag, default off.** Phase 2 changes withdrawal fund reservation, so it needs explicit owner approval and has **not been started**. Before or alongside it, the owner should decide on the reconciliation status CHECK vs the transition whitelist, the mandatory LARGE_WITHDRAWAL binding fields, and the severity config values.
