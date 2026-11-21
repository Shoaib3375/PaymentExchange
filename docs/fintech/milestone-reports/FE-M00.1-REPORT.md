# FE-M00.1 Milestone Report: hotfixes H1 to H9

Status: IMPLEMENTED IN WORKING TREE, UNCOMMITTED, UNSTAGED. Pending owner written approval per item and an independent reviewer (roadmap section 4 and 12).
Evidence sources: `git status` / `git diff` (read-only), `.agents/tasks/fintech-m00/m001-baseline.md`, `m001-impl-a.md`, `m001-impl-b.md`, `m001-impl-c.md`, the roadmap, and a full-suite run made for this report (`m001-final.xml`, `m001-final-failed-names.txt`, same folder). Line numbers are from the current working tree. Anything not verified is marked NEEDS_VERIFICATION.

## 1. Headline

| | Baseline (before changes) | Final (this report) |
|---|---|---|
| Tests | 352 | 396 |
| Passed | 305 | 349 |
| Failed | 47 | 47 |
| New failures | n/a | **0** |
| New hotfix tests | n/a | 44 (A 12, B 15, C 17), all pass |

- The 47 failing test names are identical to the baseline list (`m001-failed-names.txt`): compared by name, zero differences.
- H1, H3, H4, H5, H7 (deposit/withdraw), H9: fixed. H2, H8: partly fixed, remainder blocked on owner decisions. H6: not performed (owner action).
- Guest Exchange: no changed or new path matches a Guest Exchange file (section 15).
- Nothing committed, staged, migrated or pushed.

## 2. Per-hotfix summary

| ID | Result | Evidence (file:line, working tree) |
|---|---|---|
| H1 amount normalisation | **FIXED** | `app/Services/WalletLedgerService.php:219` strips trailing zeros only when the value has a decimal point. Baseline reproduced debit of 1 for a sell of 100. Tests AT-H1-01, AT-H1-02 pass. |
| H2 random rate drift | **PARTIALLY FIXED.** Drift removed. Stale flag, alert and max-age block **BLOCKED** (Q21 open; no stale column exists and the roadmap says no schema change) | `app/Services/ExchangeRateService.php:82` skips currencies with no source rate (rate unchanged, no history row, debug log). AT-H2-01 covers only the unchanged-rate half. AT-H2-02 not implemented. |
| H3 signature prefix `ltrim` | **FIXED** | `app/Http/Middleware/VerifyProviderWebhook.php:113` literal `str_starts_with` + `substr`. Baseline: 1004 of 4000 valid digests (25%) were altered, causing false 401. AT-H3-01 passes (400 bodies x 3 header forms plus negative cases). |
| H4 currency delete cascade | **FIXED** | `app/Http/Controllers/Api/Admin/CurrencyController.php:17` (reference list, 15 table/column pairs), `:95` check returning 409. Baseline: delete returned 200 and removed a wallet with balance 500 and a withdraw request. AT-H4-01, AT-H4-02 pass. |
| H5 unsigned webhooks | **FIXED** (both places) | Tatum: `app/Http/Controllers/Webhooks/TatumWebhookController.php:150` (unsigned only when APP_ENV is exactly local or testing). Sandbox provider: `app/Http/Middleware/VerifyProviderWebhook.php:51`. AT-H5-01 passes for local, testing, staging, production, qa, `Local2`. |
| H6 committed secrets | **NOT PERFORMED** (owner action: rotation, history purge, attestation). No code change possible | Baseline lists tracked files with secret-like literals: `.env.docker`, `docker-compose.yml`, `docs/security_issues.md`, and (not in the roadmap list) `.env.testing`, `.env.example`. Which values are real: NEEDS_VERIFICATION. No secret value is in this report. |
| H7 request-row concurrency | **FIXED for deposit and withdraw admin controllers.** Exchange path (GX-1): **not changed, REQUIRES EXPLICIT OWNER AUTHORIZATION** | `WithdrawRequestController.php:27` (`lockAndRefresh`), used at `:111` approve, `:178` markProcessing, `:215` complete, `:251` reject, `:333` bulk (savepoint per item). `DepositRequestController.php:24`, used at `:108` confirm, `:164` reject, `:213` bulk. Baseline reproduced double debit (wallet 800, 2 `wallet_transactions`); AT-H7-01 now debits once. A real two-connection race is not exercised (section 7). |
| H8 activity-log PII | **PARTIALLY FIXED.** Allow-lists and read-time masking done. Scrub of existing rows **BLOCKED** (Q13) | Allow-lists: `app/Models/User.php:81`, `app/Models/WithdrawRequest.php:49`, `app/Models/DepositRequest.php:41`. Masking: `app/Http/Controllers/Api/Admin/ActivityLogController.php:31` (applied) and `:52` (mask function). AT-H8-01..03 pass. AT-H8-04 (owner read-only count) not run. |
| H9 outbox relay | **FIXED** (at-least-once remains) | `app/Console/Commands/PublishOutboxEvents.php:43` `FOR UPDATE SKIP LOCKED` inside one transaction spanning select, publish and mark; `:72` per-row retry after batch failure; `:100` `markPublished` does not consume an attempt; `:123` one `outbox.event_dead` alert per capped row. AT-H9-02, -03, -04 pass. AT-H9-01 full two-process form not run. |

Defect classification corrections found during baseline (recorded for the roadmap, not yet edited there):
1. H3 is a false reject of valid signatures, not a signature bypass.
2. H8: model-event data is stored in `attribute_changes` (spatie/laravel-activitylog 5.1.0). The endpoint returns only `properties`, so exposure of credentials through the endpoint was not reproduced. Roadmap AT-H8-03 and the owner SQL count query target `properties` and would return a false 0; they should target `attribute_changes::text`.
3. H5 provider middleware: non-sandbox providers without a secret were already rejected; only the `sandbox` provider was affected.

## 3. Implemented features (behaviour a user will notice)

- H1: sell exchange debits are the full amount. Customers may now see insufficient-balance errors where the old under-debit let a request through.
- H2: currencies with no source rate keep the last rate instead of wandering. Stale rates are quoted silently (debug log only) until Q21.
- H3: valid provider webhooks that were wrongly rejected are now accepted. Expect a possible burst of late events (idempotency is by event id).
- H4: deleting a referenced currency returns 409 ("disable it instead").
- H5: Tatum webhooks without `TATUM_WEBHOOK_SECRET` return 401 in every environment except local and testing. Staging must set the secret before deploy.
- H7: a concurrent or repeated approve, confirm, reject, complete or markProcessing returns the same 422 message instead of applying twice. Bulk withdraw reports "No longer pending". Deposit reject now runs in one transaction.
- H8: new activity-log rows for users, withdrawals and deposits carry fewer fields (admins lose field diffs for name, email, phone, address, notes). Existing rows unchanged.
- H9: no duplicate relaying between overlapping relays. A row gets 5 failed attempts (success no longer counts). A batch failure no longer fails good rows. A stuck row raises one alert.

## 4. Existing files modified (12, all `M` in `git status`)

1. `app/Console/Commands/PublishOutboxEvents.php` (H9)
2. `app/Http/Controllers/Api/Admin/ActivityLogController.php` (H8)
3. `app/Http/Controllers/Api/Admin/CurrencyController.php` (H4)
4. `app/Http/Controllers/Api/Admin/DepositRequestController.php` (H7)
5. `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` (H7)
6. `app/Http/Controllers/Webhooks/TatumWebhookController.php` (H5)
7. `app/Http/Middleware/VerifyProviderWebhook.php` (H3, H5)
8. `app/Models/DepositRequest.php` (H8)
9. `app/Models/User.php` (H8)
10. `app/Models/WithdrawRequest.php` (H8)
11. `app/Services/ExchangeRateService.php` (H2)
12. `app/Services/WalletLedgerService.php` (H1)

Diffstat: 303 insertions, 122 deletions.

## 5. New files (untracked)

- `tests/Feature/Hotfix/HotfixGroupATest.php` (12 tests)
- `tests/Feature/Hotfix/HotfixGroupBTest.php` (15 tests)
- `tests/Feature/Hotfix/HotfixGroupCTest.php` (17 tests, includes a `FakeOutboxPublisher`, no socket)
- `docs/fintech/` (the four FE-M00 documents, untracked: `FINTECH_ENGINEERING_AUDIT.md`, `FINTECH_GAP_ANALYSIS.md`, `FINTECH_ARCHITECTURE.md`, `FINTECH_IMPLEMENTATION_ROADMAP.md`). The roadmap received three "Status note" paragraphs under FE-M00.1 (groups A, B, C; roadmap lines about 379 to 383). Because the folder is untracked, `git diff` cannot show this edit; it is verified by reading the file.
- `docs/fintech/milestone-reports/FE-M00.1-REPORT.md` (this file)
- `.agents/tasks/fintech-m00/` (working notes and evidence, including `m001-final.xml` and `m001-final-failed-names.txt` produced for this report)

## 6. Migrations

None. No migration file was added or changed (`git status -- database routes config` is empty). Therefore no `down()`, no backfill, and nothing was run outside the local test database. Consequence: the H2 stale flag could not be added (needs an additive migration, owner ruling required).

## 7. Tests executed and results

Integration re-run (later than the run below): 396 tests, 348 passed, 48 failed. The 48 are the 47 baseline names plus `ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer`. That test returns 500 because `POST /api/v1/auth/register` sends mail through the Mailtrap SMTP account, which now answers 535 "email limit is reached". It is an external quota failure, not a hotfix regression (the sibling test `..._with_username_sets_referrer` is already in the baseline list for the same path). The previous run (below) had 47. Details: `.agents/tasks/fintech-m00/verification-m001.md`.

Command: `docker exec payment-exchange-app php artisan test --compact --log-junit /tmp/m001-final.xml`, database `paymentexchange_test` (phpunit.xml forces it; `tests/TestCase.php` has a guard against the production-named database). Provider and broker calls are faked.

| | Tests | Passed | Failed | Assertions |
|---|---|---|---|---|
| Baseline | 352 | 305 | 47 | 959 |
| Final (this report) | 396 | 349 | 47 | 2289 |

Baseline assertion count is from JUnit; the final figure is from the CLI summary. They are the same unit but taken from different tools (NEEDS_VERIFICATION if exact comparison matters). Final duration 555 s.

**New failures: 0.** All 44 tests in `tests/Feature/Hotfix` pass.

**Pre-existing failures (47, identical to baseline, unrelated to H1-H9):**

| Count | Class | Cause |
|---|---|---|
| 5 | `Unit\ChangeNowProviderTest` | `OrderService::__construct()` called with 1 argument |
| 20 | `Unit\ChangellyProviderTest` | test Changelly key is not valid hex (`hex2bin`) |
| 13 | `Unit\OrderServiceTest` | `OrderService::__construct()` called with 1 argument |
| 1 | `Feature\BackendArchitectureJobsTest::test_reconcile_wallet_balances_runs_without_error` | `handle()` called with too few arguments |
| 1 | `Feature\ReferralSystemTest::test_user_registration_with_username_sets_referrer` | 500 instead of 201 (cause not investigated) |
| 3 | `Feature\SwapFailureTest` | FK `provider_executions_provider_id_foreign` (2), missing role `admin` (1) |
| 2 | `Feature\SwapLifecycleTest` | FK `provider_executions_provider_id_foreign` |
| 1 | `Feature\SwapMinimalTest::test_b_order_service_direct` | `Quote::factory()` undefined |
| 1 | `Feature\WebhookTest::test_duplicate_webhook_returns_200_without_creating_second_record` | SQLSTATE 25P02 inside the wrapping test transaction |

Full names: `.agents/tasks/fintech-m00/m001-failed-names.txt` (baseline) and `m001-final-failed-names.txt` (final).

**Traceability acceptance tests:**

| AT ID | Status |
|---|---|
| AT-H1-01, AT-H1-02 | PASS |
| AT-H2-01 | PASS, partial (unchanged rate and no history only; stale-flag half not implemented) |
| AT-H2-02 | NOT IMPLEMENTED (blocked, Q21) |
| AT-H3-01 | PASS |
| AT-H4-01, AT-H4-02 | PASS |
| AT-H5-01 | PASS |
| AT-H6-01 | NOT RUN (CI secret scan arrives with FE-QA, AT-QA-02) |
| AT-H6-02 | NOT RUN (owner attestation) |
| AT-H7-01, -02, -03, -04 | PASS (stale-instance form; savepoint form in a single-connection test) |
| AT-H7-05 | PASS: `GuestLiveOrderTest` green and no Guest Exchange path changed |
| AT-H8-01, -02, -03 | PASS |
| AT-H8-04 | NOT RUN (owner read-only count; use `attribute_changes::text`, see section 2) |
| AT-H9-02, -03, -04 | PASS |
| AT-H9-01 (two-process race), AT-M04-11 (parallel connections) | NOT RUN: the test DB wraps each test in one transaction on one connection, so real lock blocking is not exercised. Needs the FE-QA harness. |

Per-ID pass/fail was taken from the implementer notes and the all-green result for `tests/Feature/Hotfix` in this run (44 of 44 passing); I did not map every test method to its AT ID again.

## 8. API endpoints affected

- Admin withdrawals: approve, mark-processing, complete, reject, bulk action. Same routes and messages. Concurrency now returns the existing 422; bulk reports "No longer pending" in `errors`.
- Admin deposits: confirm, reject, bulk action. Same routes; bulk skips non-pending items (no new response key).
- Admin currencies: `DELETE` now may return 409.
- Admin activity log `index`: same shape, `properties` masked (`[REDACTED]`).
- Webhooks: provider webhook middleware (H3, H5) and the Tatum webhook controller (H5). Response codes change only as described in section 3.
- No route, request schema or response schema was edited (`routes/` unchanged).

## 9. RabbitMQ events affected

- No event name, payload envelope, routing key or exchange topology changed. `OutboxPublisherService.php` is unmodified.
- Relay behaviour changed (`PublishOutboxEvents`): lock spans publish, `SKIP LOCKED`, per-row fallback after a batch failure, attempts count failures only, alert on capped rows.
- Delivery is still at-least-once. A crash between broker ACK and commit, and the per-row fallback after a partially accepted batch, can resend a row. `message_id` equals `event_id`. The Python investigation consumer must dedupe on `event_id` (NEEDS_VERIFICATION).
- First run after deploy may alert for rows already at the cap. Owner pre-count: `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`.

## 10. Performance considerations

- H9: a DB transaction and row locks on up to 100 outbox rows are held during the network publish (up to the 30 s ack wait). A long broker stall holds one connection and those locks. Happy-path throughput is unchanged. `routes/console.php` overlap setting left as is.
- H7: one extra `SELECT ... FOR UPDATE` per request action. Lock order is request row, then wallet row.
- H4: up to 15 `EXISTS` queries per delete attempt, admin-only and rare.
- H8 masking: recursive walk over `properties` per log row on a paginated read.

## 11. Security considerations

- H3 removes false rejects; no bypass was opened (literal prefix only). H5 closes unsigned acceptance outside local/testing. `APP_ENV` values other than exactly `local` or `testing` are treated as non-dev.
- H8 stops new credential and PII writes to the activity log. **Existing rows still hold credentials in `attribute_changes`** until the Q13 scrub is approved and run.
- Side finding, not fixed: `users.two_factor_secret` has no `encrypted` cast, so it is stored in plain text in `users`. NEEDS_VERIFICATION and owner decision.
- H6 remains open: tracked files contain secret-like literals, including `.env.testing` and `.env.example`. `TATUM_API_KEY` in `.env.testing` may be a real key and equals the one in `.env` (NEEDS_VERIFICATION, owner).
- The test database is a separate database on the same Postgres server and credentials as the dev database. Writes are rolled back per test.
- The activity-log alert for H9 carries event id, type and attempts only, no payload.

## 12. Known limitations

1. H2: no stale marker, no alert, no max age (Q21 plus schema ruling).
2. H8: existing rows not scrubbed (Q13); `attribute_changes` not exposed or masked by the endpoint (product decision); `User` allow-list drops `name` and `email` and no masked marker was implemented (G3 decision).
3. H1: customers already under-debited are not remediated (Q14, finance owner, read-only audit first). The same class of risk in `ExchangeService` was not addressed.
4. H7: exchange approval path still exposed to the race (GX-1). True parallel-connection races are untested.
5. H4: the reference list excludes `exchange_pairs`, `asset_networks`, `exchange_rate_history`, `payment_methods` so a new currency stays deletable. Owner may want `exchange_pairs` added.
6. H9: at-least-once delivery; consumers must dedupe.
7. H6: not started. The H6 scrub of `docs/security_issues.md` is left for owner approval.
8. Lock order for `WalletFundingController` and `WalletWithdrawalController` user paths against the new request-then-wallet order: NEEDS_VERIFICATION.
9. 47 pre-existing test failures remain (section 7). They hide any regression in those areas.

## 13. Rollback per hotfix

No schema or data change was made, so rollback is code-only. Do not run these without owner instruction; nothing is committed, so `git checkout` discards uncommitted work.

| Hotfix | Rollback | Consequence |
|---|---|---|
| H1 | `git checkout -- app/Services/WalletLedgerService.php` | Under-debit defect returns |
| H2 | `git checkout -- app/Services/ExchangeRateService.php` | Random drift returns |
| H3 | `git checkout -- app/Http/Middleware/VerifyProviderWebhook.php` (also reverts the H5 sandbox part) | About 25% of valid signatures rejected again |
| H4 | `git checkout -- app/Http/Controllers/Api/Admin/CurrencyController.php` | Delete cascades again |
| H5 | `git checkout -- app/Http/Controllers/Webhooks/TatumWebhookController.php` and the H5 lines in `VerifyProviderWebhook.php` (`:50-51`) | Unsigned accepted outside production |
| H6 | Nothing to roll back | n/a |
| H7 | `git checkout -- app/Http/Controllers/Api/Admin/WithdrawRequestController.php app/Http/Controllers/Api/Admin/DepositRequestController.php` | Double-apply race returns |
| H8 | `git checkout -- app/Models/User.php app/Models/WithdrawRequest.php app/Models/DepositRequest.php app/Http/Controllers/Api/Admin/ActivityLogController.php` | PII logging returns. Rows written while the fix was live stay as written. |
| H9 | `git checkout -- app/Console/Commands/PublishOutboxEvents.php` | Duplicate relaying and silent dead rows return. Cache keys `outbox_dead_row_alert:*` expire after 30 days. |

Delete the matching file under `tests/Feature/Hotfix/` when reverting a group (A: H1, H2, H4; B: H3, H5; C: H7, H8, H9). Note H3 and H5 share one file, so revert them together or by hunk.

## 14. Owner approvals still required

1. Written approval per item H1 to H9, and a reviewer other than the author (roadmap sections 4 and 12). Security lead (G3) reads the H3, H5, H8 and H9 diffs.
2. Blocked open decisions:
   - Q21 (H2): keep last rate with stale flag and alert, or block quotes after a maximum age; plus a ruling whether an additive column on `currencies` is allowed.
   - Q13 (H8): scrub credentials from existing activity-log rows.
   - Q14 (H1): remediation of under-debited customers (finance owner).
3. G3 approves the H8 allow-lists (`User`, `WithdrawRequest`, `DepositRequest`) and the H9 alert content. Decide whether `attribute_changes` should be exposed or masked by the endpoint.
4. Owner confirms the H4 reference list (include `exchange_pairs`?).
5. H6: owner rotates credentials, purges history, scrubs `docs/security_issues.md`, files attestation in `docs/fintech/reviews/`, and decides on `.env.testing` and `.env.example`.
6. Staging environments must set `TATUM_WEBHOOK_SECRET` before deploying H5. Announce first.
7. Owner runs AT-H8-04 and the H9 pre-count query.
8. **REQUIRES EXPLICIT OWNER AUTHORIZATION (Guest Exchange), not done, not proposed here:** H7 on `app/Services/ExchangeService.php` (`approve`, `reject`, `complete`) and `app/Http/Controllers/Api/Admin/ExchangeRequestController.php` (GX-1). Also record that H3, H5 and H9 change shared infrastructure (webhook auth, outbox relay) that guest live orders use; no guest file changed.
9. Roadmap corrections (section 2 items 1 and 2, plus AT-H8-03 target column) need owner approval before the roadmap is edited.

## 15. Guest Exchange untouched: path check

Commands (read-only):
- `git diff --name-only` plus `git ls-files --others --exclude-standard`, filtered for `guest`, `ExchangeService`, `ExchangeRequestController` (case-insensitive): **zero matches**.
- `git status --short -- database routes config`: **empty**.

The only changed paths are the 12 files in section 4, the three test files and the docs/agent-notes folders in section 5. The only Guest Exchange related content read by the change is a read-only existence check against the `guest_exchanges` table inside `CurrencyController` (H4); no guest code was modified. `GuestLiveOrderTest` passes in the final run (part of the 349 passed; the failing list contains no guest test).

Unrelated and not touched: `e:\laravel\payments\agio-investigation\PaymentExchange.code-workspace` shows as modified in the `agio-investigation` repository. This step did not touch it; I did not inspect why it changed.

## 16. Next milestone: FE-M01 dependencies (not started)

- FE-M00 approval and this milestone's approvals (roadmap section 3 gates). FE-M01 (money, canonical asset registry, rate snapshots, rounding) may run in parallel with M09a in shadow only.
- H1 and H2 outcome inform M01: the H1 fix is a stopgap in `WalletLedgerService::normalize()`; M01 replaces string money handling. H2's open Q21 feeds the rate-snapshot staleness policy.
- FE-M09a depends on H8 (done, pending approval).
- FE-QA harness is needed for the parallel-connection and two-relay tests (AT-H7 real race, AT-H9-01, AT-M04-11) and the CI secret scan (AT-QA-02, AT-H6-01).
- Open decisions to resolve before M01 design lock: Q13, Q14, Q21.
- Fixing the 47 pre-existing failures is not scheduled in FE-M00.1; owner decides whether to schedule it before FE-M01.

## 17. Complete list of changed files

Modified (12): see section 4.
Untracked: `tests/Feature/Hotfix/HotfixGroupATest.php`, `tests/Feature/Hotfix/HotfixGroupBTest.php`, `tests/Feature/Hotfix/HotfixGroupCTest.php`, `docs/fintech/` (including this report), `.agents/tasks/fintech-m00/`.
Committed or staged: none.
