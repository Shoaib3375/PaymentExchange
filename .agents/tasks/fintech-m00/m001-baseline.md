# FE-M00.1 baseline (verification only)

Date of run: 2026-11-16 (container clock). Scope: H1 to H9 only. No application code, migration, config or test file was changed. No commit. Guest Exchange untouched. No secret or PII value is printed here (only key names and lengths).

Evidence files in this folder: `m001-failed-names.txt` (47 failing test ids from the JUnit log).

Source reading note: the roadmap sections 4, 9 and 11 were read in full. The Audit, Gap Analysis, Architecture and `rev2-*` / `inv-*` notes are 100 to 230 KB each; I used targeted reads (finding IDs, H-items, Q-items, traceability) and verified every claim against code instead of trusting them.

## 1. Test safety check

| Item | Result |
|---|---|
| `phpunit.xml` | Forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`, empty `DB_READ_HOST_1/2`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `APP_ENV=testing`. Container env says `DB_DATABASE=paymentexchange`, but phpunit `force="true"` overrides it. Verified: runs report `Database: paymentexchange_test`. |
| `tests/TestCase.php` | `DatabaseTransactions` only (no `migrate:fresh`), `$connectionsToTransact=['pgsql']`. Hard guard exits if `DB_DATABASE=paymentexchange`. Post-boot guard throws if config resolves to production. |
| `.env.testing` | Not sqlite. PostgreSQL host `db`, db `paymentexchange_test`, queue sync, mail array. Has `DB_PASSWORD` (len 9), `TATUM_API_KEY` (len 51, same as `.env`), empty `TATUM_WEBHOOK_SECRET`. |
| Real DB / provider risk | The test database is a separate database on the same Postgres server (`payment-exchange-db-primary`) as the dev/production-named database. Databases present: `paymentexchange`, `paymentexchange_test`. Writes are rolled back per test. Residual risk: same server and same credentials as the dev DB. |
| Real provider / network | Provider and Tatum tests use `Http::fake()` (`TatumBlockchainScannerTest` states "no real Tatum API calls"). Tests use `StubsLiveProviders`. The `TATUM_API_KEY` in `.env.testing` may be a real key (NEEDS_VERIFICATION, owner); tests did not send it anywhere that I could see. I did not run a network capture. |
| Decision | SAFE ENOUGH TO RUN. Run inside the app container: `docker exec payment-exchange-app php artisan test --compact`. My ad-hoc reproduction scripts also forced `DB_DATABASE=paymentexchange_test`, aborted if not that, and ran inside a transaction that was rolled back. |

Finding for H6: `.env.testing` and `.env.example` are tracked and contain literal `TATUM_API_KEY` (len 51) and `APP_KEY` (len 51 in `.env.testing`). The roadmap H6 file list does not name them (see H6).

## 2. Baseline test run (before any change)

Command: `php artisan test --compact` in container `payment-exchange-app` (PHP 8.4.26). Run twice, identical result.

- Total 352 tests (JUnit `testcase` count), 959 assertions.
- **305 passed, 47 failed, 0 skipped.** Duration 381 s and 403 s.
- All 47 failures pre-exist (no code was changed). Grouped by cause:

| Count | Test class | Cause (first error line) |
|---|---|---|
| 5 | `Unit\ChangeNowProviderTest` (create_execution x3, get_deposit_instructions x2) | `ArgumentCountError`: `OrderService::__construct()` called with 1 argument (test line 533), needs 2 or more |
| 20 | `Unit\ChangellyProviderTest` (get_quote x6, get_execution_status 11 data sets, get_settlement_status x3) | `ProviderFatalException`: `hex2bin(): Hexadecimal input string must have an even length` (the test Changelly key config is not valid hex); two get_quote tests fail on the message assertion for the same reason |
| 13 | `Unit\OrderServiceTest` | `ArgumentCountError`: `OrderService::__construct()` called with 1 argument (test line 22) |
| 1 | `Feature\BackendArchitectureJobsTest::test_reconcile_wallet_balances_runs_without_error` | `ArgumentCountError`: `ReconcileWalletBalances::handle()` called with too few arguments |
| 1 | `Feature\ReferralSystemTest::test_user_registration_with_username_sets_referrer` | 500 instead of 201 (cause not investigated) |
| 3 | `Feature\SwapFailureTest` | 2x FK violation `provider_executions_provider_id_foreign` (provider id 1 absent in `liquidity_providers`), 1x `RoleDoesNotExist` (`admin`) |
| 2 | `Feature\SwapLifecycleTest` | FK violation `provider_executions_provider_id_foreign` |
| 1 | `Feature\SwapMinimalTest::test_b_order_service_direct` | `Quote::factory()` undefined |
| 1 | `Feature\WebhookTest::test_duplicate_webhook_returns_200_without_creating_second_record` | `SQLSTATE[25P02]` transaction aborted (the test triggers a unique violation inside the wrapping transaction) |

Sum: 5 + 20 + 13 + 1 + 1 + 3 + 2 + 1 + 1 = 47. Exact ids are in `m001-failed-names.txt`.
Relevant green baselines that H-items must keep green: `GuestLiveOrderTest` (all pass), `OutboxEventTest`, `LedgerServiceTest`, `TatumWebhookControllerTest`, `TatumBlockchainScannerTest`, `QuoteOrderFlowTest`, `ExchangeEstimateTest`, `TwoFactor*`.

Pre-existing failures near H-areas: `WebhookTest` (H3/H5 area) and `BackendArchitectureJobsTest` (reconcile job, not an H-item). The fixes must not be judged against these; they are unrelated to H1 to H9.

## 3. Defect re-verification

Legend: REPRODUCED = observed by running the real code in the test DB inside a rolled-back transaction (or a pure function), PARTIALLY = part of the roadmap claim holds, BLOCKED = needs a named open decision, GUEST = touches Guest Exchange.

### H1 normalize() (C-1): REPRODUCED
- `app/Services/WalletLedgerService.php:216-219`: `rtrim(rtrim($value,'0'),'.')`. Used by `debit()` at `:100`.
- Run: `'100'` returns `'1'`, `'1000'` returns `'1'`, `'10'` returns `'1'`, `'250'` returns `'25'`; `'100.00000000'`, `'100.50'`, `'250.50'` are correct.
- End to end (roadmap said NEEDS_VERIFICATION): `ExchangeService::createForUser` (`app/Services/ExchangeService.php:49,71`) passes the raw request string. Test DB: sell `amount=100` from a wallet of 1000 debited **1** (wallet 999). `amount=250.50` debited 250.50 correctly. `reject()` (`:131-137`) credits the full `amount` back, so reject of such a request mints 99 on a 100 sell.
- Not reachable via withdrawals: `WithdrawRequestController.php:120,322` pass the `decimal:8` cast (`'100.00000000'`), which survives. Other `debit` caller: `ExchangeService.php:174` uses the `decimal:8` cast (safe).
- Fix file is not a guest file. Behaviour effect: it changes `ExchangeService` sell debits for logged-in users. Guest-linked exchange requests have no `user_id`, so no debit path (`ExchangeService.php:129,161`). No GX-1 file change.
- Open decision: Q14 (remediation of under-debited customers) does not block the code fix; it blocks any adjustment.
- Likely files: `app/Services/WalletLedgerService.php`; tests: `tests/Unit/LedgerServiceTest.php` (new cases) and a feature test.

### H2 random rate drift (C-2): REPRODUCED, BLOCKED BY OPEN DECISION Q21 (and a schema conflict)
- `app/Services/ExchangeRateService.php:79-84`: `mt_rand(-50,50)/100000` drift applies whenever `$newRate === null`.
- It is reachable for more than the roadmap says: classic stablecoins (code comment `:45` says "do not overwrite") and custom gateway codes with `-` (`:66`) all fall through to the drift and are then written to `rate_to_base` and `conversion_rate` (`:86-89`). Not executed (needs a currency fixture and `syncRates()` would call external rate APIs); code-level only.
- No stale marker column exists: searched migrations for `stale|rate_updated|last_rate|rate_source`, no match; `Currency::$fillable` (`app/Models/Currency.php:13-22`) has none. `OperatorAlert` exists (used by `DetectStuckSwaps.php`, `ReconcileWalletBalances.php`). Roadmap says "No schema change" for all items, so the stale flag conflicts with that rule: needs owner ruling (a column, or cache/alert-only marker).
- Blocked by: **Q21** (keep last rate with stale flag vs block quotes) and the schema-change ruling. The pure deletion of the drift (keep previous rate, log/alert only) is possible without either, but that is a smaller scope than the roadmap's AT-H2-01 ("sets the stale flag").
- Likely files: `app/Services/ExchangeRateService.php`; possibly `app/Models/Currency.php` and a migration (not allowed by common rule); tests new.
- Guest: not a guest file. Guest live quotes use provider quotes; Currency rates feed classic flow. No guest file touched.

### H3 ltrim signature prefix (H-7): REPRODUCED (direction differs from the roadmap)
- `app/Http/Middleware/VerifyProviderWebhook.php:111`: `ltrim($candidate,'sha256=')` strips any leading characters from the set `{s,h,a,2,5,6,=}`.
- Run over 4000 HMAC-SHA256 hex digests: 1004 (25%) were altered, because a hex digest starting with `a`, `2`, `5` or `6` loses leading characters. Result: **valid signatures starting with those characters are rejected (401)**. The roadmap's "Behaviour change" column says valid signatures are accepted after the fix, which is right, but the current failure is a false reject (availability), not a signature bypass. Line `:112` (`preg_replace('/^sha256=/'...)`) is already the correct prefix removal but runs after the damage.
- Not run through HTTP (no provider route fixture); function-level reproduction.
- Guest relation: provider webhooks (`routes/api.php:69-72`) deliver status for orders, including guest live orders. Fix is in a shared middleware, not a guest file. Behaviour effect: previously dropped valid webhooks (about 1 in 4) will be accepted. Record: shared-infrastructure effect, not a guest file change.
- Likely files: `app/Http/Middleware/VerifyProviderWebhook.php`; tests new (table test AT-H3-01).

### H4 currency delete cascade (H-4): REPRODUCED
- `app/Http/Controllers/Api/Admin/CurrencyController.php:69-77`: `$currency->delete()` with no reference check.
- FKs with `cascadeOnDelete` on `currency_id`: `wallets` (`2026_07_29_101300_create_agio_core_tables.php:59`), `exchange_rate_history` (`:185`), `wallet_addresses`, `deposit_requests`, `withdraw_requests`, `ledger_accounts` (`2026_08_31_140000_create_ledger_tables.php:41`), `referral_rewards`. Others (`orders`, `quotes`, `exchange_requests`, `exchange_pairs`) have plain FKs and would fail with a database error (500) instead.
- Run: wallet with balance 500 and a pending withdraw request, `destroy()` returned HTTP 200 and both rows were gone.
- Likely files: `app/Http/Controllers/Api/Admin/CurrencyController.php`; tests new.
- Guest: guest orders reference currencies (`orders.sell_currency_id`), and FK is non-cascade, so today a delete of a guest-referenced currency errors. The reference check must include `orders`, `quotes`, `exchange_requests`, `exchange_pairs`, `referral_rewards`, `ledger_accounts` (roadmap lists wallet, ledger account, request, order only). Not a guest file change.

### H5 unsigned webhooks outside local/testing: PARTIALLY REPRODUCED
- Tatum: `app/Http/Controllers/Webhooks/TatumWebhookController.php:147-155`: empty `TATUM_WEBHOOK_SECRET` is rejected only if `app()->isProduction()` (APP_ENV exactly `production`); every other value (staging, qa, `local`) accepts unsigned. REPRODUCED by reading. Current `.env`: `APP_ENV=local`, secret empty. `.env.testing`: `APP_ENV=testing`, secret empty, so tests of the Tatum controller run unsigned and must keep working in `testing`.
- Provider middleware: roadmap cites `VerifyProviderWebhook.php:54`. Actual (`:48-58`): non-sandbox providers with no secret are already rejected (`verifySignature` returns false at `:90-94`). The unsigned path exists only for provider identifier `sandbox` when `PROVIDER_SANDBOX_ENABLED=true` and no secret, with no environment check. `.env` has `PROVIDER_SANDBOX_ENABLED=false`. So the provider part is PARTIALLY: the exposure is limited to the sandbox provider if someone enables it outside local/testing. Also `verifyTimestamp` (`:140`) already ties missing-timestamp acceptance to `local`/`testing`.
- Shares `VerifyProviderWebhook.php` with H3 (overlap).
- Guest: Tatum webhooks drive deposit detection for orders including guest live orders. Production is unchanged (already rejects). Staging without a secret would stop. Not a guest file.
- Likely files: `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Http/Middleware/VerifyProviderWebhook.php`; tests: new, `tests/Feature/Blockchain/TatumWebhookControllerTest.php` (must stay green).

### H6 committed secrets (H-11): REPRODUCED (operational, owner action)
- Tracked files with literal secret-like values (key name, line, length only): `.env.docker` (`APP_KEY` :3 len 51, `DB_PASSWORD` :28, `REDIS_PASSWORD` :50, `MAIL_PASSWORD` :58); `docker-compose.yml` (`POSTGRES_PASSWORD` :10,:30,:55, `DB_PASSWORD` :142, `REDIS_PASSWORD` :151); `docs/security_issues.md` (:18 DB password len 44, :101 password len 40); **not in the roadmap list:** `.env.testing` (`APP_KEY` :3, `DB_PASSWORD` :12, `TATUM_API_KEY` :26) and `.env.example` (`TATUM_API_KEY` :182 len 51, `MAIL_PASSWORD` :65, `GRAFANA_ADMIN_PASSWORD` :209). Which are real credentials vs dummies: NEEDS_VERIFICATION (owner).
- Agent does not perform H6 (owner rotation and history purge). Agent-only part possible: remove secret values from `docs/security_issues.md` (documentation file) after owner approval, and add a secret-scan test. Rotation and `git filter-repo` are owner actions.
- Files an agent fix could touch: `docs/security_issues.md`, possibly `.env.example` placeholders, `.env.testing`. `.env.docker`/`docker-compose.yml` edits are config changes and outside the code-only scope without approval.

### H7 request-row concurrency (H-1): REPRODUCED (stale instance, sequential)
- `WithdrawRequestController.php:99-105` reads status from the route-bound model before `DB::transaction`; the transaction locks only the wallet row (`:107-110`). Same pattern: `markProcessing :164`, `complete :197`, `reject :229-235`, `bulkAction :292-308` (list loaded outside the transaction; one `DB::transaction` with a per-item try/catch, `:305-345`). `DepositRequestController.php:96-102` (`confirm`), `:150` (`reject`), `:182-194` (`bulkAction`).
- Run (AT-H7-01 shape): two instances of one pending withdrawal (amount 100, wallet 1000), `approve()` called on both. Both returned HTTP 200, wallet ended at **800**, and **2** `wallet_transactions` rows exist for the request. Double debit confirmed. A true parallel-connection race was not run (needs the FE-QA harness); the stale-instance form is deterministic and is the same defect.
- Note: the same stale-instance race applies to `reject` after `approve` (refund twice); not run, same code shape.
- **Excluded (GX-1): `app/Services/ExchangeService.php` (`approve :106`, `reject :124`, `complete :156`) and `app/Http/Controllers/Api/Admin/ExchangeRequestController.php`. TOUCHES GUEST EXCHANGE: REQUIRES EXPLICIT OWNER AUTHORIZATION. Not changed, not proposed.** The same race stays open there.
- Likely files: `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`, `app/Http/Controllers/Api/Admin/DepositRequestController.php`; tests new (PostgreSQL, savepoint test AT-H7-04).
- Note: `WalletLedgerService::record` itself is correct on the wallet row; no change needed there.

### H8 activity-log PII and credentials (H-12): PARTIALLY REPRODUCED
- Storage defect REPRODUCED: `User.php:77-80`, `WithdrawRequest.php:45-48`, `DepositRequest.php:37-40` use `logFillable()->logOnlyDirty()`. `User::$fillable` includes `password`, `two_factor_secret`, `phone`, `address` (`:23-41`). Spatie does not skip `$hidden` (`vendor/.../LogsActivity.php:194` returns `getFillable()`). Run (test DB, rolled back): creating a user stored the `password` (bcrypt hash) and `two_factor_secret` values; the plain secret string appeared in the stored row. Withdraw/deposit models log `withdrawal_address`, `withdrawal_details`, `note`, `admin_notes` by code reading (fillable lists); not run.
- Roadmap claim "read endpoint returns `properties` unfiltered, exposing them" is **NOT reproduced as written**: installed `spatie/laravel-activitylog` is **5.1.0**, which stores model attribute changes in the `attribute_changes` column, and the `properties` column stayed empty (`[]`) in both the create and update rows I generated. `ActivityLogController::index` (`:14-25`) returns only `$a->properties`, so model-event credentials are **not exposed through that endpoint today**. They are stored in the DB column `attribute_changes`. Manual `withProperties` calls do land in `properties`: `Admin/SettingController.php:32` (`$data`, content NEEDS_VERIFICATION), `Admin/WalletController.php:75` (`amount`, `note`), `ReconciliationCasesController.php:144`, `TwoFactor*` (`ip`).
- Doc corrections needed before approval: (1) AT-H8-03 ("read endpoint masks credential keys in pre-existing rows") and the owner count query in H8 use `properties`; the credential data is in `attribute_changes`, so the query would return 0 and give false assurance. (2) The mask-at-read part should target whichever columns the endpoint exposes; today it exposes only `properties`. Whether to also expose `attribute_changes` is a product decision. (3) `remember_token` is not in fillable, so excluding it is a no-op.
- Open decision: Q13 (scrub existing rows) blocks only the scrub, not the allow-list. G3 approval of allow-list contents is needed.
- Side finding (not in scope, not fixed): `users.two_factor_secret` has no `encrypted` cast (`User.php:49-57`), so it is stored in plain text in `users` too. NEEDS_VERIFICATION with owner.
- Likely files: `app/Models/User.php`, `app/Models/WithdrawRequest.php`, `app/Models/DepositRequest.php`, `app/Http/Controllers/Api/Admin/ActivityLogController.php`; tests new.
- Guest: `GuestExchange` model has no `LogsActivity`. No guest file touched.

### H9 outbox relay (H-10): REPRODUCED (code reading; concurrency not executed)
- `app/Console/Commands/PublishOutboxEvents.php:24-31`: `lockForUpdate()` select runs inside a `DB::transaction` closure that returns the rows, so the lock is released at commit before publish (`:55`). No `SKIP LOCKED`. Two relays can select and publish the same rows.
- `:60-63`: success increments `attempts`, so the 5-attempt cap (`:26`) is consumed by successes too.
- `:54-80`: one batch publish; any NACK or exception fails all rows (`publishBatch`, `OutboxPublisherService.php:121-149`, sets one flag for the whole batch).
- `:26`: rows with `attempts >= 5` are filtered out forever with no alert or log (silent dead rows). `last_error` is only set on failure.
- `routes/console.php:84-87`: `withoutOverlapping(1)` with a 1-minute mutex expiry; a run longer than a minute can overlap (mitigation only for a single scheduler host).
- Executing a two-process race was not done (needs two connections and a broker); not needed to classify.
- Guest: guest live orders emit outbox events via `OrderService.php:126,184`; the relay is shared infrastructure. No guest file touched. Effect: duplicate publication risk is reduced.
- Likely files: `app/Console/Commands/PublishOutboxEvents.php`, `app/Services/OutboxPublisherService.php` (per-row result), `routes/console.php` (only if overlap change is wanted); tests new; `tests/Feature/OutboxEventTest.php` must stay green.

## 4. Classification summary

| Item | Classification | Blocked by / note |
|---|---|---|
| H1 | REPRODUCED (end to end via `ExchangeService::createForUser` sell: debit 1 for 100) | Q14 only for remediation |
| H2 | REPRODUCED in code; BLOCKED BY OPEN DECISION | Q21; plus "no schema change" conflict because no stale column exists |
| H3 | REPRODUCED (25% of valid digests altered; false rejects) | none |
| H4 | REPRODUCED (balance 500 wallet and withdraw request deleted, HTTP 200) | none |
| H5 | PARTIALLY (Tatum: any non-production env accepts unsigned; provider middleware: only `sandbox` provider when enabled) | none |
| H6 | REPRODUCED (tracked literals; owner action; extra files `.env.testing`, `.env.example`) | owner performs rotation/purge |
| H7 | REPRODUCED (double debit 800 and 2 transactions); exchange path TOUCHES GUEST EXCHANGE: REQUIRES EXPLICIT OWNER AUTHORIZATION (excluded) | GX-1 |
| H8 | PARTIALLY (secrets stored in `attribute_changes`: reproduced; endpoint exposure of them: NOT reproduced; doc test/query target the wrong column) | Q13 for the scrub only |
| H9 | REPRODUCED (code) | none |

No H-item requires changing a guest file. H3, H5 and H9 change shared infrastructure that guest live orders also use (webhook auth, outbox relay), and H7 leaves GX-1 open. Record these for the owner.

## 5. Files each fix would likely touch, grouping

| Hotfix | Production files | Test files (new unless noted) |
|---|---|---|
| H1 | `app/Services/WalletLedgerService.php` | `tests/Unit/LedgerServiceTest.php` (extend), feature test for sell debit |
| H2 | `app/Services/ExchangeRateService.php` (+ `Currency` model and migration only if a stale column is approved) | rate-sync test |
| H3 | `app/Http/Middleware/VerifyProviderWebhook.php` | webhook signature test |
| H4 | `app/Http/Controllers/Api/Admin/CurrencyController.php` | currency delete test |
| H5 | `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Http/Middleware/VerifyProviderWebhook.php` | env matrix test; keep `Blockchain/TatumWebhookControllerTest.php` green |
| H6 | `docs/security_issues.md` (agent); `.env.docker`, `docker-compose.yml`, `.env.testing`, `.env.example` and git history (owner) | secret-scan check |
| H7 | `Api/Admin/WithdrawRequestController.php`, `Api/Admin/DepositRequestController.php` | PostgreSQL concurrency tests |
| H8 | `app/Models/User.php`, `WithdrawRequest.php`, `DepositRequest.php`, `Api/Admin/ActivityLogController.php` | activity-log tests |
| H9 | `app/Console/Commands/PublishOutboxEvents.php`, `app/Services/OutboxPublisherService.php`, (`routes/console.php`) | outbox relay tests |

Groups (production files are disjoint across groups):

- **Group A, money and rates: H1, H2, H4.** Files: `WalletLedgerService.php`, `ExchangeRateService.php`, `CurrencyController.php`. No shared files. H2 is blocked by Q21, so A can start with H1 and H4. Overlap note: H1 and H7 both concern wallet debits (H7 relies on `WalletLedgerService` unchanged); H1 changes `normalize()` only, so order H1 before the H7 tests are written.
- **Group B, webhook security and secrets: H3, H5, H6.** H3 and H5 share `VerifyProviderWebhook.php` and must be done by the same worker in sequence (one PR or two ordered commits). H6 is owner action plus `docs/security_issues.md`.
- **Group C, concurrency, audit, relay: H7, H8, H9.** Production files are disjoint (controllers, models + `ActivityLogController`, outbox command/service). Overlaps: (a) H7 and H8 tests both create deposit/withdraw requests; H8 changes what activity rows hold, so H7 tests must not assert on log content; (b) H7 includes the exchange path only if GX-1 is authorized (excluded).

Cross-group overlaps: none in production files. Test-level: new tests only; shared fixtures (`tests/TestCase.php` helpers) are read-only for all groups. `WebhookTest` (existing failure) sits in the group B area and must not be counted as a regression.

## 6. Roadmap acceptance criteria and traceability per hotfix

Findings table (roadmap section 11.1): C-1 to H1 and FE-M01; C-2 to H2 and FE-M01; H-1 to H7 and FE-M04; H-4 to H4 and FE-M02; H-6 to H5 and FE-M06; H-7 to H3 and H5, FE-M06; H-10 to H9 and FE-M07; H-11 to H6 and FE-QA; H-12 to H8 and FE-M03.

| Hotfix | Acceptance tests (roadmap) | Traceability IDs (11.1) | Acceptance criteria |
|---|---|---|---|
| H1 | AT-H1-01, AT-H1-02 | AT-H1-01, AT-H1-02, AT-M01-01 | Unit: `'100'`, `'1000'`, `'0'`, `'100.50'`, `'100.00000000'` give the same numeric value, `'1e3'` rejected upstream. Feature: sell debit of 100 reduces wallet by 100; reject refunds exactly 100. |
| H2 | AT-H2-01, AT-H2-02 | AT-H2-01, AT-H2-02, AT-M01-04 | No rate source leaves `rate_to_base` unchanged and sets the stale flag; one alert per window. |
| H3 | AT-H3-01 | AT-H3-01 | Table test over many hex digests incl. leading `s,h,a,2,5,6,=`: valid accepted, altered rejected. |
| H4 | AT-H4-01, AT-H4-02 | AT-H4-01, AT-H4-02, AT-M02-10 | Referenced currency returns 409 and nothing is deleted; unreferenced currency is still deleted. |
| H5 | AT-H5-01 | AT-H5-01, AT-M06-04, AT-M06-06 (H-6); AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 (H-7) | One case per environment: unsigned rejected except `APP_ENV` exactly `local` or `testing`. |
| H6 | AT-H6-01, AT-H6-02 | AT-H6-01, AT-H6-02, AT-QA-02 | CI secret scan finds no tracked secret file or literal credential; owner attestation of rotation and purge filed in `docs/fintech/reviews/`. |
| H7 | AT-H7-01 to AT-H7-05 | AT-H7-01 to 05, AT-M04-11 | 01: two stale instances of one pending withdrawal, second approve fails, one debit and one `wallet_transactions` row. 02: double deposit confirm, one credit. 03: approve then reject with stale instance, no double refund. 04: bulk with one failing item on PostgreSQL, others applied, outer transaction not aborted, error reported as before. 05: guest regression, `GuestLiveOrderTest` green; `ExchangeService.php`, `Admin/ExchangeRequestController.php` and all guest files byte-identical to base commit (hash check). |
| H8 | AT-H8-01 to AT-H8-04 | AT-H8-01 to 04, AT-M03-03 | 01: User create/update writes none of the excluded keys. 02: withdraw/deposit create/update write no address, details or note. 03: read endpoint masks credential keys and addresses in pre-existing rows seeded by the test. 04: owner-run read-only count recorded (agent does not run it). **See section 3 H8: 03 and the owner query target `properties`, but credentials are in `attribute_changes`; correct before approval.** |
| H9 | AT-H9-01 to AT-H9-04 | AT-H9-01 to 04, AT-M07-01 to 04 | 01: two relay processes never publish a row twice (PostgreSQL, two connections). 02: success does not increment `attempts`, failure does. 03: row at the cap raises one alert and stays queryable. 04: mixed ACK/NACK: ACKed rows marked published, NACKed counted as failed. |

Regression gates for all items (roadmap section 4 and AT-QA-08): `GuestLiveOrderTest` green; guest files and `ExchangeService.php` / `Admin/ExchangeRequestController.php` byte-identical to base commit.

Human approval per item: owner written approval in the roadmap section 12 block plus a reviewer who did not write the code. Extra: H2 needs the Q21 answer (and a schema ruling); H1 finance owner decides Q14 for remediation; H3, H5 security reviewer (G3); H8 G3 approves the allow-list, Q13 for any scrub; H6 owner performs and attests; H9 G3 reviews alert content (no PII); H7 owner decides separately whether GX-1 is ever authorized.

Open decisions relevant to FE-M00.1: Q13 (H8 scrub), Q14 (H1 remediation), Q21 (H2). No Q blocks H1, H3, H4, H5, H7, H9 code changes.

## 7. Corrections the roadmap needs (documentation only, nothing edited)

1. H8 / AT-H8-03 / owner SQL: the data is in `attribute_changes` (spatie/laravel-activitylog 5.1.0), not `properties`; the read endpoint does not expose it today.
2. H3: describe the current effect as false rejects of valid signatures (about 25% of digests), not an acceptance bug.
3. H5: the provider middleware already rejects unsigned requests for non-sandbox providers; the open path is the `sandbox` provider only; Tatum accepts unsigned in every non-production environment.
4. H2: no stale column exists, which conflicts with the "no schema change" rule; fallback also overwrites admin-set stablecoin and gateway rates.
5. H1: reachable through `ExchangeService::createForUser` (verified). Not reachable through withdrawals.
6. H4: reference check list must include `orders`, `quotes`, `exchange_requests`, `exchange_pairs`, `referral_rewards`, `ledger_accounts`.
7. H6: add `.env.testing` and `.env.example` to the file list.
8. Baseline: 47 pre-existing test failures (unrelated to H1 to H9) mean "full suite green" cannot be the gate; use "no new failures versus `m001-failed-names.txt`".

## 8. State after this step

`git status`: only untracked `docs/fintech/` and `.agents/tasks/fintech-m00/` (this file and `m001-failed-names.txt`). No tracked file changed. The test database was only written inside rolled-back transactions.

