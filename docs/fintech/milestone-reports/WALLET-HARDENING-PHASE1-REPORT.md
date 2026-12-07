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


---

# Phase 1b: owner decisions (2026-12-06)

Branch `fintechEngineeringIntegration`, base `85ef2c6`, commits `39f7547` to `b55b740`. Not pushed.
**Phase 2 has NOT been started.** No HoldService integration, fund reservation, withdrawal settlement or fund release was added. Phase 2 needs the owner's explicit written approval.
**PHPStan is not configured in this project**, so no static analysis was run. Pint was run on new files only.
Evidence files: `.agents/tasks/fintech-m00/phase1b-*.txt` and `phase1b-d*.md`.

## 1. Changes per decision
| # | Decision | What changed | Commit(s) |
|---|---|---|---|
| 1 | Revert 354b8da controller change | `ExchangeRequestController::index` lost the 4-line `?status=` filter (restored to pre-354b8da, forward commit). Frontend dashboard improvements kept. `/transactions` Classic tab filters the fetched page client-side. `ExchangeRequestIndexTest` now characterizes the post-revert behavior. New `ExchangeRequestStatusFilterGuestLinkedTest` holds the contract for the filter and is skipped (4 tests). | `39f7547`, `e9be4a3` |
| 2 | Idempotent same-status PATCH | Every `ReconciliationCase` status has a self-edge. PATCH to the current status returns 200 `{unchanged:true}` before any write: no model events, outbox or audit rows, no timestamp changes. Real transitions are unchanged. Terminal states still cannot be reopened (422). | `446d029` |
| 3 | Severity default high | `fintech.reconciliation.severity.default` is `high` (env `FINTECH_RECONCILIATION_SEVERITY_DEFAULT`). Wallet balance and ledger integrity have a hard-coded floor of `high` that config cannot lower. Missing or invalid default falls back to `high`. Thresholds stay USD-equivalent (1,000 / 10,000). `asset_thresholds` exists with examples. | `d6bab33` |
| 4 | Governance gate | `WithdrawRequestController::approve` in one transaction: row lock, status recheck on the locked row, idempotent repeat approve (200 `already_approved`, no debit or events), governance gate evaluated on the locked row (withdrawal_id, user_id, amount via `bccomp`), wallet lock and ownership/amount revalidation. Lock order: withdraw_requests, then wallets. | `f5301dc` |
| 5 | Rate freshness | New nullable `currencies.rate_updated_at`, set by a model saving hook only when `conversion_rate` or `rate_to_base` changes. `AssetUsdRateResolver` uses it; NULL is stale (fail-safe). Backfill only from `exchange_rate_history`. | `d8fba39` |
| 6a | Permission-history silent failures | `PermissionHistoryHealth`, `php artisan fintech:permission-history-check [--self-test]` (exit 1 on problem), boot-time `Log::critical('permission_history.broken')` when governance enforcement is on (deduplicated 24 h). Feature flag kept. | `f5b3027`, `c7ede7a` |
| 6b | Evidence compatibility | Stored evidence keeps the original list; `severity_normalization` is an additional top-level key. Admin case detail API returns the original list shape for `evidence` and `severity_normalization` as a sibling field. Single tolerant reader `CaseEvidence::normalize()`. No stored data rewritten. | `3ac1e5a` |
| 6c | Custody network | New nullable FK `ledger_accounts.asset_network_id` (no backfill). `custodyNetwork` prefers the tag, then the old purpose/single-network fallbacks. Read-only `php artisan fintech:custody-untagged-accounts`. Runbook `CUSTODY_NETWORK_TAGGING.md`. | `967ac8e` |
| 7 | Guest Exchange untouched | See section 5. | n/a |
| verify | Verification step | Test-only fixes (section 3). | `b55b740` |

## 2. Migrations and rollback (local Docker DB `paymentexchange`; details in `phase1b-migrations.txt`)
| Migration | up() | down() |
|---|---|---|
| `2027_01_23_000001_add_rate_updated_at_to_currencies` | `alter table "currencies" add column "rate_updated_at" timestamp(0) null`; backfill from `max(exchange_rate_history.recorded_at)` where NULL; guarded and idempotent | drops only `rate_updated_at` (guarded) |
| `2027_01_23_000002_add_asset_network_id_to_ledger_accounts` | `alter table "ledger_accounts" add column "asset_network_id" bigint null`; FK to `asset_networks(id)` `on delete restrict`; no backfill | drops the FK, then the column (guarded) |
Executed: `migrate --pretend` (SQL captured), `migrate`, `migrate:rollback --step=4` (the whole batch 12: these two plus the Phase 1 close-out migrations `2027_01_21_000001` and `2027_01_22_000001`), `migrate` again, and a further `migrate` (printed "Nothing to migrate"). End state: all migrations Ran, both columns present and nullable. Both migrations are additive and nullable, so they do not break existing readers. Rolling back loses only values written after deploy (`rate_updated_at`, custody tags). Caveats: `migrate --pretend` and `rollback --pretend` do not print the guarded DROP statements, because Laravel pretend mode skips `hasColumn`; down() behavior is covered by `CurrencyRateFreshnessTest` and `CustodyNetworkTagTest`. During the run, tool timeouts caused one overlapping `migrate` that failed once on a duplicate index name; the immediate re-run succeeded and the final state was verified.

## 3. Tests: executed in this run vs baseline (baseline 1157 passed, 1 skipped, 0 failed)
| Run | Result |
|---|---|
| Full default suite (`php artisan test`, sequential) | **1241 passed, 5 skipped, 1 failed** (10092 assertions, 1077 s). 1247 tests vs 1158 baseline. Skips: 1 baseline plus 4 intentional (status filter contract). |
| The 1 failure | `HotfixGroupCTest::test_h7_double_approve_of_stale_instances_debits_once`. Regression caused by Phase 1b D4: a repeat approve is now idempotent (200 `already_approved`) instead of a 422. Money assertions still held. Test updated to the new contract (no production change). Re-run of that file: 17 passed (80 assertions). The full suite was not re-run afterwards, so the expected total is 1242 passed, 5 skipped, 0 failed, with only the changed file re-verified. |
| Concurrency (by path, excluded from default suite): `ConcurrencyTest` + `WithdrawalApprovalConcurrencyTest` | 6 passed (50 assertions), 169.9 s. Withdrawal file re-run twice after test cleanup fixes: 3 passed (32 assertions) each. |
| Orphan check after concurrency | First run left 15 `ledger_accounts`, 1 `journal_entries`, 2 postings and 22 `activity_log` rows in the test DB (test cleanup defect: replica mode skips the currency FK cascade). `tearDown` fixed, leftovers removed, final run: 0 rows in withdraw_requests, wallets, users, journal_entries, ledger_postings, ledger_accounts, outbox_events, currencies, activity_log. |
| Guest regression: GuestLiveOrderTest 19, Ledger/GuestRegressionTest 4, QuoteOrderFlowTest 24, ExchangeRequestIndexTest 5 | 52 passed (257 assertions), 4 skipped (`ExchangeRequestStatusFilterGuestLinkedTest`) |
| Frontend | `tsc --noEmit` exit 0. Jest 12 suites, 116 tests passed. |
| Migrations | see section 2 |
| Static analysis | PHPStan not configured. Not run. |

## 4. Security implications
- Approving a large withdrawal can no longer pass on a stale snapshot: gate, ownership and amount are checked on the locked row. Concurrent approvals produce one debit (tested with real parallel processes).
- Repeat approvals are 200 no-ops. API clients that treated the old 422 as the "already approved" signal will now see 200 with `already_approved: true`.
- A hard `high` floor protects wallet balance and ledger integrity cases from config downgrades.
- Permission history failures now surface as a critical log when enforcement is on. The log carries problem codes only, no PII.
- `evidence` API shape is backward compatible. The Investigation API still exposes no evidence.
- The status filter on `GET /api/exchange-requests` is gone (revert). Behavior is the pre-354b8da one; no data exposure change (own rows only, tested).

## 5. Guest Exchange protection verification
- Path check against base `85ef2c6` (`phase1b-diff-review.txt`): the only guest or exchange application path changed is `app/Http/Controllers/Api/ExchangeRequestController.php`, a 4-line removal (the revert). A regex scan of changed paths for guest|provider|HoldService|ExchangeRequest|Liquidity|Quote|Order matched only that controller, `AuditServiceProvider.php` (a Laravel service provider for audit/permission events, not a payment provider), and tests.
- No GuestExchange model, service or controller, no provider integration and no `config/providers` file is in the diff.
- No added line references HoldService, hold reservation or release. No added line uses `floatval`, `(float)`, `round(`, `number_format` in `app/`. Money in `approve()` uses decimal strings and `bccomp`.
- Guest regression suites pass (section 3).
- Diff stat `85ef2c6..HEAD`: 49 files, 2949 insertions, 83 deletions (includes docs and `.agents` notes; re-measured after the final docs commit).

## 6. Remaining risks
1. Classic exchange status filter is client-side only: a filtered page can look short or empty while other pages hold matches; the total reflects the unfiltered list.
2. After deploy, stablecoins without rate history have `rate_updated_at` NULL and count as stale until a rate is saved through the model. Raw SQL rate updates bypass the hook.
3. `bulkAction()` on withdrawals has no governance gate and no idempotency change (out of requested scope). Bulk approve bypasses the large-withdrawal gate when enforcement is on.
4. The explicit `by_case_type` severities (six types `medium`, DELAYED_SETTLEMENT `low`) were not raised; the `high` default applies only to unspecified types.
5. Custody accounts of multi-network assets stay `network: null` until tagged. Re-tagging, one account per network, and balance moves are undecided.
6. Boot-time permission-history warning is deduplicated by a 24 h cache window, not per deploy.
7. Stored evidence for new rows is still double-encoded (reads are tolerant).
8. Only the changed HotfixGroupCTest file was re-run after the full suite; no second full run.
9. Shared test DB contention caused flaky first runs in earlier steps (migrations table missing, duplicate types). Reruns were clean.

## 7. Items requiring owner decision
1. Reinstate the `?status=` filter on `ExchangeRequestController` (4 lines from 354b8da) after Guest Exchange impact is verified? Needs explicit written approval. Reinstating also means removing the skip in `ExchangeRequestStatusFilterGuestLinkedTest`.
2. Raise the explicit `by_case_type` severities to `high`? Also: the config key is `fintech.reconciliation.severity.default`; `fintech.governance.reconciliation.severity.default` never existed.
3. Put `severity_normalization` inside `evidence` in the API response (changes list to object), or keep it as a sibling field (current)? Expose it in the Investigation API (contract change)?
4. Tag existing custody accounts per network (four-eyes SQL in the runbook), and decide on re-tagging or per-network accounts.
5. Add the governance gate and idempotency to withdrawal `bulkAction()`.
6. Accept the 422 to 200 behavior change on repeat approve (clients and the H7 test now expect 200 `already_approved`).
7. Save rates once through the admin UI/model for stablecoins with no history to clear the NULL-stale state.
8. Written approval to start Phase 2. Not requested here and not started.
