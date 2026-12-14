# AGIO Private Send: implementation report (Stage C steps 0 to 15)

- Worktree: `e:/laravel/payments/PaymentExchange/.worktrees/private-send`
- Branch: `feature/private-send`, HEAD `d11e5ed`
- Base: `b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5` (branch `fintechEngineeringIntegration`)
- Review verdict (`review.md`, pass 2): APPROVED, with three LOW notes (section 8).
- State: 16 commits on the branch. Nothing was rebased, merged, fast-forwarded or pushed, and the worktree and branch are untouched, pending owner review.
- Scope: steps 0 to 15 only. Steps 16, 17 and 18 (staging, real-money test, production) are not implemented.

Sources: `brief.md`, `verification.md`, `baseline.md`, `regression-after.md`, `review.md`, `env-notes.md` (all in `.agents/tasks/private-send-run/`), plus `git diff --name-status` against the base SHA and `git log`.

## 1. Changed and added files

`git diff --name-status <base>` shows 191 files: 189 added (`A`) and 2 modified (`M`). The verification note reports 13,404 insertions and 0 deletions.

### Touched existing files (all of them)

| File | Change |
|---|---|
| `bootstrap/providers.php` | Adds a `use App\Providers\PrivateSendServiceProvider;` line and a block `if (config('private_send.enabled', false)) { $providers[] = PrivateSendServiceProvider::class; }`. It copies the existing flag-gated Reconciliation provider pattern. |
| `.env.example` | Appends names with safe defaults (section 3). No key values. |

No existing test, route file, config file, migration, nav file (`UserSidebar.tsx`, `LandingNav.tsx`), Guest Exchange file or ledger file is modified (`diffcheck.ps1` reported OK).

### Added files, by area

| Area | Paths |
|---|---|
| Domain module | `app/Domain/PrivateSend/**` (state machine, quote and transfer services, compliance gate, jurisdiction policy, redactor, hasher, token service, poll scheduler, reconciliation, readiness, boot guard, copy, flags, money, event factory, metrics collector) |
| Provider layer | `app/Domain/PrivateSend/Providers/` (ChangeNOW adapter, error classifier, status mapper, mock and sandbox adapters, live-create lock, resolver) |
| Jobs and commands | `app/Domain/PrivateSend/Jobs/` (7 jobs), `app/Domain/PrivateSend/Console/` (`private-send:readiness`, `private-send:status`, resolve-create-unknown command) |
| Models, DTOs, enums, exceptions | `app/Domain/PrivateSend/{Models,Dto,Enums,Exceptions,Contracts,Casts}/` |
| HTTP | `app/Http/Controllers/Api/PrivateSend/*` (4), `app/Http/Controllers/Admin/PrivateSend/AdminTransferController.php`, `app/Http/Middleware/PrivateSend/*` (3), `app/Http/Requests/PrivateSend/*` (2), `app/Http/Resources/PrivateSend/*` (5) |
| Wiring | `app/Providers/PrivateSendServiceProvider.php`, `config/private_send.php`, `routes/private_send.php`, `routes/private_send_admin.php`, `database/seeders/PrivateSendPermissionsSeeder.php` |
| Migrations | 5 files (section 2) |
| Monitoring | `.docker/monitoring/grafana/dashboards/private-send.json`, `.docker/monitoring/grafana/provisioning/alerting/private-send.yml` |
| Docs | `docs/fintech/PRIVATE_SEND.md`, `docs/fintech/private-send-api-contract.md` |
| Frontend | `frontend/app/(marketing)/private-send/{layout,page}.tsx`, `frontend/app/(marketing)/private-send/[id]/page.tsx`, `frontend/app/(app)/private-send/{layout,history/page}.tsx`, `frontend/components/private-send/*` (7), `frontend/lib/privateSend/*` (7), `frontend/__tests__/privateSend/*` (8 suites) |
| Backend tests | `tests/Feature/PrivateSend/*` (19), `tests/Unit/PrivateSend/*` (15), `tests/Unit/Architecture/PrivateSendIsolationTest.php`, `tests/Support/PrivateSend/*` (6), `tests/Fixtures/private_send/changenow/*` (21 fixtures; status fixtures are named `*_assumed`) |

Not committed: `phpunit.private-send.xml` is untracked in the worktree root (scratch-DB PHPUnit config). Keep it out of the branch.

### Commits (oldest first, base..HEAD)

```
1a24471 feat(private-send): add additive private send tables and models (step 1)
07dc7fc feat(private-send): add flag-gated config, readiness and provider skeleton (step 2)
1b94f4f feat(private-send): add state machine, redactor, hasher and token service (step 3)
2789fd0 feat(private-send): add provider port, mock/sandbox adapters and live-create lock (step 4)
7c27b5a feat(private-send): add ChangeNOW adapter, error classifier and status mapper (step 5)
c9fb2aa feat(private-send): add strict jurisdiction policy and fail-closed compliance gate (step 6)
801596a chore(private-send): pint formatting for jurisdiction test
8981079 feat(private-send): add quote API, routes, limiters and middleware (step 7)
0df98db feat(private-send): add intent-first transfer creation with create_unknown handling (step 8)
55337a5 feat(private-send): add status sync, polling jobs and schedule (step 9)
9ba6bad feat(private-send): add reconciliation, operator command and read-only admin API (step 10)
66555d8 feat(private-send): add disabled-by-default outbox event factory (step 11)
d81c9c6 feat(private-send): add metrics collector and monitoring dashboards (step 12)
b6352de test(private-send): add guest exchange isolation tests (step 13)
90f920a feat(private-send): add private send frontend with copy lint (step 14)
d11e5ed docs(private-send): add runbook, contract notes and env example (step 15)
```

Step 10 was amended once before anything was pushed (a test assertion for the admin route prefix). Step 0 produced no worktree change and has no commit.

## 2. Migrations

Five new, additive migrations. No existing table is altered.

1. `2027_07_01_000001_create_private_send_quotes_table.php`
2. `2027_07_01_000002_create_private_send_transfers_table.php`
3. `2027_07_01_000003_create_private_send_transfer_events_table.php`
4. `2027_07_01_000004_create_private_send_provider_events_table.php`
5. `2027_07_01_000005_create_private_send_reconciliation_records_table.php`

Per `verification.md` and `MigrationsTest`: append-only triggers raise SQLSTATE P0001, and `down()` refuses to run when rows exist.

Applied and rolled back only on the scratch DB `agio_private_send_scratch` (127.0.0.1:5436): `migrate:rollback --step=5` then `migrate`, all DONE. No other database was migrated and `migrate:fresh` was never used.

## 3. Config and env keys required (names only)

Defined in `config/private_send.php` and listed in `.env.example`. All have safe defaults, and the first four rows are the live-money locks.

| Key | Safe default / note |
|---|---|
| `AGIO_PRIVATE_SEND_ENABLED` | false |
| `AGIO_PRIVATE_SEND_MODE` | mock (`mock`, `sandbox` or `live`; anything else is treated as mock) |
| `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED` | false (extra lock for real POSTs) |
| `AGIO_PRIVATE_SEND_LIVE_USER_ALLOWLIST` | empty (nobody) |
| `AGIO_PRIVATE_SEND_CREATE_ENABLED` | true |
| `AGIO_PRIVATE_SEND_GUESTS_ENABLED` | false |
| `AGIO_PRIVATE_SEND_OUTBOX_ENABLED` | false |
| `AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED` | false |
| `AGIO_PRIVATE_SEND_DATA_KEY` | unset. Required outside local and testing: a dedicated base64 32-byte key, with no fallback to `APP_KEY`. |
| `AGIO_PRIVATE_SEND_HASH_KEY` | unset. Dedicated key, same rule. |
| `AGIO_PRIVATE_SEND_PROVIDER_BASE_URL` | the ChangeNOW API base URL |
| `AGIO_PRIVATE_SEND_STATUS_PATH` | `/v2/exchange/by-id` (ASSUMED for private transfer ids) |
| `AGIO_PRIVATE_SEND_STATUS_ID_PARAM` | `id` |
| `AGIO_PRIVATE_SEND_FORWARD_END_USER_IP` | false (open question for ChangeNOW) |

Existing key reused, not added: `CHANGENOW_API_KEY` through `config('providers.changenow.api_key')`. It is read at call time and sent only in a header.

Other rollout prerequisites (from `docs/fintech/PRIVATE_SEND.md`): `jurisdiction_rules` rows with `product='private_send'`, a sanctions screening vendor decision, and `php artisan db:seed --class=PrivateSendPermissionsSeeder` (creates `view-private-send`; not part of `DatabaseSeeder`).

## 4. Exact test commands and results

All commands ran with cwd = the worktree. Environment: PHP 8.4.12, PHPUnit 12.5.34, Node v22.19.0, Next 14.2.5. `phpunit.private-send.xml` points PHPUnit at the scratch DB. `php artisan test` was not used, because it would use `.env.testing` and the shared `paymentexchange_test` DB.

| Command | Result |
|---|---|
| `php -l` on each of the 138 new PHP files | no syntax errors |
| `./vendor/bin/pint --test` on the 138 new PHP files | PASS, 138 files |
| `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send` | OK, 276 tests, 2769 assertions |
| `php vendor/bin/phpunit -c phpunit.private-send.xml tests/Unit/Architecture/PrivateSendIsolationTest.php` | OK, 3 tests, 92 assertions |
| `php artisan route:list --json --env=testing` (flag off, then on) | 380 routes with the flag off, 388 with it on. The 8 added routes are all private-send, and none were removed. |
| `schedule:list` | 6 private-send entries with the flag on, 0 with it off |
| `cd frontend; npm test` | 21 suites, 218 tests, all passed (95 tests in 8 new suites) |
| `cd frontend; npx tsc --noEmit -p .` | exit 0 |
| `cd frontend; npx next lint --dir <each of the 5 new dirs>` | "No ESLint warnings or errors", exit 0 |
| `cd frontend; npx next build --no-lint` | exit 0; routes `/private-send`, `/private-send/[id]`, `/private-send/history` built |
| `cd frontend; npm run lint` | **exit 1** (15 errors, 43 warnings, all in files this branch does not touch; none in new files) |
| `cd frontend; npm run build` | **exit 1** (webpack compiles, then `next build` fails in its lint step on the same untouched files) |

Raw logs are in `.agents/tasks/private-send-run/`: `final-phpunit-raw.txt`, `lint-after-raw.txt`, `build-after-raw.txt`, `build-no-lint-raw.txt`, `migrate-scratch-raw.txt`, `readiness-output.txt`.

The `private-send:readiness` output (flag on, mock, scratch DB) shows `production_allowed=false`, as intended.

The two frontend failures are pre-existing only by inference (section 8, item 1). They are not a measured baseline.

## 5. What could not be tested, and why

- **Real ChangeNOW API** (estimate, create, status): forbidden by the brief and no key was used. Tests use `Http::preventStrayRequests()`, `Http::fake()` or the mock adapter, with the fake key `test-key-not-real`. The real private-transfer status path and status names are unverified (ASSUMED, labelled in code, docs and fixtures).
- **Horizon, pcntl and real queue workers**: not available locally (`composer install` used `--ignore-platform-req=ext-pcntl` and `ext-posix`). Jobs are tested by calling `handle()` and with `Queue::fake()`. No worker processed `SyncPrivateSendTransfer` from Redis.
- **Real sanctions vendor**: none is bound (null driver). Fail-closed paths are tested with fake drivers.
- **Grafana and Prometheus**: the dashboard JSON parses, and the alert YAML passed only a structural check (`symfony/yaml` is not installed). Neither was loaded into a running Grafana.
- **Production boot**: the `APP_ENV=production` readiness guard is covered by unit tests of the readiness class and the provider guard. A production environment was not booted.
- **Parallel creates**: two simultaneous creates were not run. Tests cover the sequential equivalents (replay, claimed intent, unclaimed intent). The design relies on a conditional UPDATE and a `FOR UPDATE` lock on the quote row.
- **Baseline frontend lint and build**: not run on the base commit, because that needs another tree or a second worktree.
- **Real end-to-end flows**: no staging, no real-money transfer (gates G and H).

## 6. Guest-regression evidence versus baseline

Baseline: commit `b2c2dd6`, flag off (`baseline.md`). Comparison: `regression-after.md`, `regression-after-flag-false-raw.txt`, `regression-after-flag-true-raw.txt`, and the final rerun in `final-phpunit-raw.txt`. All runs used the scratch DB and ran serially. An earlier baseline attempt deadlocked because of two overlapping runs of my own; the clean serial results are the ones reported.

| Suite | Baseline | Flag false | Flag true, mode mock | Final rerun (flag false) |
|---|---|---|---|---|
| group `guest-exchange-regression` (15 files) | 97 tests, 810 assertions, 53 notices, 1 skipped, OK | identical | identical | identical |
| `GuestLiveOrderTest` | 19 / 128, 18 notices, OK | identical | identical | identical |
| `Ledger/GuestRegressionTest` | 4 / 18, OK | identical | identical | identical |
| `Phase2b2/GuestHoldIsolationTest` | 4 / 28, OK | identical | identical | identical |

- Failures and errors: 0 in every run.
- The one skipped test is pre-existing: `GuestExchange\GuestNoRegistrationNoKycTest::test_legacy_guest_exchange_works_without_identity_document`. Its skip message says it was superseded by an owner decision.
- The flag-true run is shown to have booted the provider: with `AGIO_PRIVATE_SEND_ENABLED=true`, `RoutesFlagTest::test_flag_off_has_no_routes` fails, because the routes exist.
- `GuestExchangeIsolationTest` shows that a quote, create and poll-to-completion cycle changes no row in `orders`, `quotes`, `order_events`, `provider_executions`, `provider_api_logs`, `webhook_events`, `outbox_events`, `guest_exchanges`, the ledger tables or `reconciliation_cases`. It also checks that `liquidity_providers` is unchanged, that the guest order API refuses a Private Send quote id, that `ProviderAdapterFactory::ADAPTERS` is unchanged, and that no Guest or shared source file mentions Private Send.
- Protected-path diff: only the two `M` files in section 1 touch existing paths, and no protected pattern matched.

## 7. Safety properties and their tests (from `verification.md` section 2)

- A live POST needs mode=live, the extra lock and an allow-listed user. Tested by `ResolverLiveLockTest`, `CreateOutcomeTest` and `PrivateSendNoRealHttpTest`.
- Create is a single attempt and is never retried. An ambiguous result becomes `create_unknown`, shows no pay-in address, and is resolved only by the operator command (`CreateOutcomeTest`, `JobsTest`, `ResolveUnknownCommandTest`).
- An unknown provider status holds the transfer and alerts. A backward status is rejected as `provider_regression` (`SyncTest`).
- The API key is never in a URL, log, provider event or error (`ChangeNowAdapterTest`, `CreateOutcomeTest`, `SyncTest`).
- Addresses are encrypted at rest and redacted in logs and events. Admin and customer views show only the last four characters plus the hash (`TransferCreateTest`, `AdapterAddressLeakTest`, `RedactorTest`, `AdminEndpointsTest`, `TransferStatusView.test.tsx`).
- Money is handled as decimal strings, checked by a no-float scan in `PrivateSendIsolationTest`.
- UI copy makes no anonymity claim. `copyLint.test.ts` enforces this, and a mutation check with "Fully anonymous." made it fail before it was reverted.
- With the flag off there are no routes, no schedule entries and no metrics collector. The outbox is off by default and its payload carries no address or identity.

## 8. Known limitations and open questions

1. **Frontend `npm run lint` and `npm run build` exit 1.** The failing files are untouched by this branch, so the failures are inferred to exist at the base commit. This was not measured. The owner or CI should confirm on `main`, because CI may gate on `next build`. I did not fix those files (out of scope, and editing existing files was not allowed).
2. **Scratch config is untracked** (`phpunit.private-send.xml`). Do not commit it.
3. **Concurrency and worker paths are untested.** Cover them at gate G.
4. **ChangeNOW private-transfer status endpoint and status names are ASSUMED.** Whether the rate id is single-use, the 429 and `Retry-After` behavior, and whether to forward the end-user IP (`AGIO_PRIVATE_SEND_FORWARD_END_USER_IP`) are open questions for ChangeNOW.
5. **Sanctions screening is not production-ready.** `ScreeningSubject` was not extended, so the gate passes the address hash only (plan decision D16). `private-send:readiness` reports `production_allowed=false`. Counsel must resolve compliance decision 6 first.
6. **Jurisdiction rows are required.** The policy is strict: no row means deny, and wildcard country or product fallbacks are not used. Nothing is allowed until rows with `product='private_send'` exist.
7. **Same-asset transfers only**, with no auto-retry of create, per the recommended defaults for the 24 open decisions in proposal section 13. The owner said "start using best way" and these defaults were applied. They are not individually confirmed.
8. **Fee accounting is a statement register only** (option A). There are no ledger postings and no fee income entry.
9. **No nav link.** The new pages are `noindex`, reachable by URL only, and use no `NEXT_PUBLIC_*` flag.
10. **Steps 16 to 18 are not implemented.**

## 9. Deployment notes

- **Migrations run automatically on push to `main`.** The five migrations are additive (new tables only), so they will run even with the feature off. They are permanent schema (gate A). `down()` refuses when rows exist.
- **Leave the flag off at first deploy.** `AGIO_PRIVATE_SEND_ENABLED=false` means the provider is not registered, with no routes, no schedule and no collector. Keep `AGIO_PRIVATE_SEND_MODE=mock` and `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED=false`.
- **Do not copy values from the dev `.env`.** `AGIO_PRIVATE_SEND_DATA_KEY` and `AGIO_PRIVATE_SEND_HASH_KEY` must be generated and kept in the secret store, not in git.
- **Seeder** `PrivateSendPermissionsSeeder` must be run manually when enabling.
- **Frontend CI risk:** if CI runs `next build` with lint, it will fail on the pre-existing lint errors (section 8, item 1), independent of this branch.
- **Monitoring files** are added but unloaded; check Grafana provisioning on the first deploy.
- **Rollout order** (from the runbook): keys, jurisdiction rows, screening vendor decision, seeder, then staging with mock, then sandbox.

## 10. Rollback instructions

- **Fast, no code change:** set `AGIO_PRIVATE_SEND_ENABLED=false` and restart workers. Routes, schedule and collector disappear, and no existing path changes. For a live incident also set `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED=false` and `AGIO_PRIVATE_SEND_MODE=mock`.
- **Code rollback before merge:** do nothing. The branch has not been pushed or merged. To discard it, the owner can later remove the worktree and branch; I have not done so.
- **Code rollback after merge:** revert the merge commit, which restores `bootstrap/providers.php` and `.env.example` and removes the added files. The tables stay.
- **Schema rollback:** the tables are new and nothing else depends on them. Each `down()` refuses to drop a table that has rows, which is deliberate, so the audit trail is not destroyed. If the tables are empty, `php artisan migrate:rollback --step=5` drops them. Check that the last 5 batches are these 5 migrations before running it. If they hold rows, an owner decision on data retention comes first. Leaving the unused tables in place is harmless.
- Back up before any production schema rollback.

## 11. Pending approval gates (from proposal section 15)

| Gate | Step | Subject | Status |
|---|---|---|---|
| A | 1 | Migrations (auto-run on merge to `main`) | pending owner approval |
| B | 2 | The `bootstrap/providers.php` edit and the isolation approach | pending owner approval |
| C | 5 | First code that can POST to ChangeNOW (mode and live-create locks) | pending owner approval |
| D | 6 | Compliance: jurisdiction policy, fail-closed sanctions, XMR, guests | pending owner approval |
| E | 10 | Operator resolution of ambiguous transfers; admin view of recipient data | pending owner approval |
| F | 11 | Publishing `private_send.*` to `agio.events` (shared broker); off by default | pending owner approval |
| **G** | 16 | **Live/staging enablement with real provider GETs** | **pending; not started** |
| **H** | 17 | **Real-money test, including the single minimum-amount transfer** | **pending; not started** |
| **I** | 18 | **Production enablement for registered users** (needs real screening, compliance attestation, counsel sign-off) | **pending; not started** |
| **J** | 18 | **Guest access in production** | **pending; not started** |
| K | any | Edits to protected paths, nav links, `cors`, `horizon`, `fintech` config, ledger reference types | none made; any future one needs approval |
| Fee accounting | n/a | Option A (statement register) is what is built. Options B and C need gate K and a separate decision. | decision pending |

Gates A to F were not recorded as individually approved in the evidence I have. The owner's "start using best way" was treated as approval to implement steps 0 to 15 under the recommended defaults, but an explicit gate approval is not recorded. Treat A to F as pending until the owner confirms.
