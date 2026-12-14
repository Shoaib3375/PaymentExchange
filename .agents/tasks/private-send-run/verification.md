# Verification note: AGIO Private Send, steps 0 to 15

Worktree: `e:/laravel/payments/PaymentExchange/.worktrees/private-send`, branch `feature/private-send`, HEAD `d11e5ed`, base `b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5` (from `base-sha.txt`).
All PHP commands ran with cwd = worktree, PHP 8.4.12, PHPUnit 12.5.34. Frontend: Node v22.19.0, Next 14.2.5.
Database: only the scratch DB `agio_private_send_scratch` (127.0.0.1:5436). The shared `paymentexchange_test` and any real database were never used.
No real ChangeNOW call was made: every test uses `Http::preventStrayRequests()`, `Http::fake()` or the mock adapter, and a fake key (`test-key-not-real`). The real key was never read, printed or stored.
`phpunit.private-send.xml` (scratch DB, uncommitted) is used instead of `php artisan test`, which would use `.env.testing` and the shared test DB.

Two commits are not "one per step" by design: step 0 (no worktree change) has no commit; commit `801596a` is a pint fix to the step 6 test.
Later fix-ups were folded into the step commit with `git commit --amend` (step 10 only: a test assertion for the admin route prefix; nothing was pushed).

## 1. PHP: syntax and style

| Command | Result |
|---|---|
| `php -l` on each of the 138 new PHP files (`git diff --name-only <base> HEAD --diff-filter=A`, `*.php`) | no syntax errors |
| `./vendor/bin/pint --test <the 138 new files>` | PASS, 138 files |

Pint was run only on new files, so no existing file was reformatted (`bootstrap/providers.php` was not touched by pint).

## 2. PHPUnit group private-send and architecture test

```
php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send
OK (276 tests, 2769 assertions)

php vendor/bin/phpunit -c phpunit.private-send.xml tests/Unit/Architecture/PrivateSendIsolationTest.php
OK (3 tests, 92 assertions)    # forbids references to ledger, wallet, hold, Order, Quote, provider-factory and shared provider classes; no-float scan of app/Domain/PrivateSend
```

Raw: `final-phpunit-raw.txt`. Test files by step: migrations and models (1), config and flags (2), pure domain (3), mock adapter and live lock (4), adapter, classifier, mapper, breaker (5), jurisdiction and compliance gate (6), `QuoteApiTest`, `RoutesFlagTest` (7), `TransferCreateTest`, `TransferOwnershipTest`, `CreateOutcomeTest`, `PrivateSendNoRealHttpTest` (8), `SyncTest`, `JobsTest`, `ScheduleTest` (9), `ResolveUnknownCommandTest`, `AdminEndpointsTest` (10), `OutboxTest` (11), `MetricsTest` (12), `GuestExchangeIsolationTest` (13).

Brief requirements and where they are proven:

| Requirement | Evidence |
|---|---|
| No live POST unless mode=live AND the extra lock AND an allow-listed user | `ResolverLiveLockTest` (matrix), `CreateOutcomeTest::test_locked_live_create_never_posts_and_writes_no_transfer`, `PrivateSendNoRealHttpTest` (mock sends nothing, sandbox only GET, live without lock no POST) |
| Create is a single attempt, never retried | `CreateOutcomeTest` (timeout, 500, malformed 200: exactly one POST, replay posts nothing) |
| Ambiguous create becomes `create_unknown`, no address shown, resolved only by the command | `TransferCreateTest`, `CreateOutcomeTest`, `JobsTest` (watchdog), `ResolveUnknownCommandTest` (both branches, refusals) |
| Unknown provider status holds, alerts, never completes | `SyncTest::test_an_unmapped_status_holds_the_transfer_and_alerts_and_never_completes` |
| Backward answer rejected as `provider_regression` | `SyncTest::test_a_backward_answer_is_rejected...` |
| ChangeNOW key never in a URL, log, provider event or error | `ChangeNowAdapterTest` (URL and header assertions), `CreateOutcomeTest::test_neither_key_nor_addresses_reach_any_log_line`, `SyncTest` (header only, events hold no key). This closes the LOW review finding. |
| Addresses encrypted at rest, never logged, redacted in errors and provider events | `TransferCreateTest` (raw column does not contain the address, response and event tables checked), `AdapterAddressLeakTest`, `RedactorTest`, `CreateOutcomeTest` (echoed address in provider 400 body is scrubbed) |
| Recipient only as last four plus hash in admin and customer views | `AdminEndpointsTest`, `TransferStatusView.test.tsx` |
| Money as decimal strings | `PrivateSendIsolationTest` no-float scan, `format.test.ts` (no float helpers), quote and transfer tests |
| No anonymity claim in UI copy | `frontend/__tests__/privateSend/copyLint.test.ts` (scans all Private Send sources and the copy module; a mutation check with "Fully anonymous." in `PrivacyNotice.tsx` made it fail, then it was reverted), backend notice asserted in `QuoteApiTest` |
| Outbox events off, no address or identity in the payload | `OutboxTest` |
| Flag off: no routes, no schedule, no collector | `RoutesFlagTest`, `ScheduleTest`, `MetricsTest`, route:list below |

## 3. Guest Exchange regression versus baseline

Baseline: `baseline.md` (commit b2c2dd6, flag off). Comparison: `regression-after.md`, raw logs `regression-after-flag-false-raw.txt`, `regression-after-flag-true-raw.txt`, and the final rerun in `final-phpunit-raw.txt`.

| Suite | Baseline | Flag false | Flag true, mode mock | Final rerun (flag false) |
|---|---|---|---|---|
| group `guest-exchange-regression` | 97 / 810 / 53 notices / 1 skipped, OK | same | same | same |
| `GuestLiveOrderTest` | 19 / 128 / 18 notices, OK | same | same | same |
| `Ledger/GuestRegressionTest` | 4 / 18, OK | same | same | same |
| `Phase2b2/GuestHoldIsolationTest` | 4 / 28, OK | same | same | same |

Identical in every run. The one skipped test is the pre-existing `GuestNoRegistrationNoKycTest::test_legacy_guest_exchange_works_without_identity_document`. The flag-true run was proven effective: with `AGIO_PRIVATE_SEND_ENABLED=true` in the process, `RoutesFlagTest::test_flag_off_has_no_routes` fails (routes exist).
`GuestExchangeIsolationTest` also shows a full quote, create and poll-to-completion cycle changes no row in `orders`, `quotes`, `order_events`, `provider_executions`, `provider_api_logs`, `webhook_events`, `outbox_events`, `guest_exchanges`, ledger tables or `reconciliation_cases`, and leaves `liquidity_providers` identical; the guest order API refuses a Private Send quote id; `ProviderAdapterFactory::ADAPTERS` is unchanged; no Guest Exchange or shared source file mentions Private Send.

## 4. Protected-path diff check

```
git -C <worktree> diff --name-status b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5...HEAD
```
191 files changed, 13404 insertions, **0 deletions**. Every path is `A` (added) except two `M`:

- `bootstrap/providers.php` (`use` line plus the flag-gated 3-line block)
- `.env.example` (23 lines appended: names with safe defaults, no key values)

`diffcheck.ps1` (kept outside the worktree) reports OK: no modified, deleted or renamed existing path other than those two, and no path matching any protected pattern (Guest controllers, `GuestExchange` model, guest services, `app/Domain/GuestReview/`, `app/Exchange/`, shared jobs and middleware, `routes/api.php`, `routes/console.php`, `AppServiceProvider`, `bootstrap/app.php`, `config/providers.php`, `exchange.php`, `fintech.php`, `horizon.php`, `cors.php`, outbox and investigation configs, older migrations, existing tests, `GuestExchangeWizard.tsx`, `guestOrderStore.ts`, `lib/hooks/`, `middleware.ts`, `UserSidebar.tsx`, `LandingNav.tsx`, ledger code). No existing test was modified.

### Touched existing files

1. `bootstrap/providers.php`
2. `.env.example`

## 5. Migrations on the scratch DB

`php artisan migrate:rollback --step=5 --env=testing --force` rolled back `2027_07_01_000005` down to `000001` (all DONE), then `php artisan migrate --env=testing --force` applied the five again (all DONE). Env: `DB_HOST=127.0.0.1 DB_PORT=5436 DB_DATABASE=agio_private_send_scratch`. Raw: `migrate-scratch-raw.txt`. `MigrationsTest` covers the append-only triggers (SQLSTATE P0001) and that `down()` refuses with rows. `migrate:fresh` was never used. No other database was migrated.

## 6. route:list with the flag on versus off

`php artisan route:list --json --env=testing`: flag off 380 routes, flag on 388. The 8 added routes, none removed:

```
GET|HEAD api/v1/admin/private-send/reconciliation
GET|HEAD api/v1/admin/private-send/transfers
GET|HEAD api/v1/admin/private-send/transfers/{uuid}
GET|HEAD api/v1/private-send/assets
POST     api/v1/private-send/quote
POST     api/v1/private-send/transfers
GET|HEAD api/v1/private-send/transfers
GET|HEAD api/v1/private-send/transfers/{uuid}
```
With the flag off there are zero private-send routes. `schedule:list` shows 6 private-send entries with the flag on and 0 with it off. `php artisan private-send:readiness` output (flag on, mock, scratch DB) is in `readiness-output.txt`: `production_allowed=false`, as intended.

## 7. Frontend (cwd `.worktrees/private-send/frontend`)

| Command | Result |
|---|---|
| `npm test` | 21 suites, 218 tests, all passed (95 tests in the 8 new `__tests__/privateSend` suites; the existing 13 suites unchanged and passing) |
| `npm run lint` | **exit 1, pre-existing.** 15 errors and 43 warnings, all in files this branch does not touch (admin pages, `AuthenticatedExchangeWizard.tsx`, market tables and so on: 14 `react/no-unescaped-entities` errors and 1 `rules-of-hooks` error, plus `<img>` and hook-deps warnings). Zero messages in any new file. `npx next lint --dir` on all five new directories: "No ESLint warnings or errors", exit 0. Raw: `lint-after-raw.txt`. |
| `npm run build` | **exit 1, pre-existing.** Webpack compiles ("Compiled successfully"), then `next build` fails in its lint step on the same untouched files. I did not fix them (out of scope; editing existing files is not allowed). Raw: `build-after-raw.txt`. |
| `npx next build --no-lint` | exit 0. Types valid, 82 static pages generated, routes built: `/private-send`, `/private-send/[id]`, `/private-send/history`. The server-side `getCurrencies` and `getPartners` fetch errors in the log come from existing marketing pages that call `http://app:8000` (not reachable here) and are caught by them. Raw: `build-no-lint-raw.txt`. |
| `npx tsc --noEmit -p .` | exit 0 |

I could not run the baseline `npm run lint` and `npm run build` on the base commit without touching another tree or creating a second worktree. The claim that both failures pre-exist rests on this: the failing files are all unchanged by this branch (diff shows only added frontend files), so they fail the same way at the base commit.

The new pages have no nav link, `robots: noindex`, no `NEXT_PUBLIC_*` flag, and read the same API base as the rest of the app.

## 8. What could not be run, and why

- Horizon, `pcntl` and real queue workers: not available on this machine. Jobs are tested by calling `handle()` and with `Queue::fake()`; schedule registration is tested through the `Schedule` instance. Not run: an actual worker processing `SyncPrivateSendTransfer` from Redis.
- Any call to the real ChangeNOW API (estimate, create, status): forbidden by the brief. The adapter is tested against fixtures with faked HTTP only, so the real status path and status names for private transfers remain unverified (ASSUMED, labelled in code and docs).
- A real sanctions vendor: none is bound (the null driver). Fail-closed paths are tested with fake drivers.
- Grafana and Prometheus: the dashboard JSON and alert YAML parse (JSON strictly, YAML by a structural check; `symfony/yaml` is not installed so a full YAML parse was not possible), but they were not loaded into a running Grafana.
- Production/staging behaviour (`APP_ENV=production` readiness guard) is covered by unit tests of the readiness class and the provider guard, not by booting a production environment.
- `npm run lint` and `npm run build` pass criteria: see section 7 (pre-existing failures).
- Concurrency of two real simultaneous creates: the claim is a conditional UPDATE and the quote row is locked `FOR UPDATE`; tests exercise the sequential equivalents (replay, claimed intent, unclaimed intent), not two parallel PHP processes.

## 9. Review findings addressed

| Finding | Status |
|---|---|
| HIGH: verification.md missing | This file. |
| HIGH: steps 7 to 15 not implemented | Implemented and committed one commit per step. |
| MEDIUM: brief requirements unverifiable | See the table in section 2. |
| LOW: key handling in the adapter | Covered, see section 2. The adapter reads `config('providers.changenow.api_key')` at call time and sends it only in a header. |

Items that need a product decision were not changed. None arose.
