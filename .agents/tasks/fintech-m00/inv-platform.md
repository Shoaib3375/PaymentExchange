# FE-M00 Investigation: Platform (authz, audit, tests, reconciliation, infra, frontend)

Scope: read-only. Repo `e:/laravel/payments/PaymentExchange`. No code, config or test was modified, nothing committed, and the test suite was **not run** (it needs the docker host `db`, and I did not start any service). Secret values were not printed; where a value exists it is marked `[REDACTED]`. Test counts below come from a regex over source files (`function test_`), so they are approximate.

Status vocabulary: IMPLEMENTED / PARTIALLY_IMPLEMENTED / MISSING / NEEDS_REFACTORING / NEEDS_VERIFICATION / NOT_APPLICABLE. Line numbers are as seen on 2026-11 working tree. "~" means approximate.

---

## 0. Unsafe patterns ranked by severity

| # | Sev | Pattern | Where |
|---|-----|---------|-------|
| 1 | CRITICAL | One flat `admin` gate guards every `/admin/*` route. No route checks a permission. Any admin can adjust any wallet balance, approve/bulk-approve withdrawals, force-complete orders, resolve reconciliation breaks and create other admins. | `routes/api.php:275`, `app/Http/Middleware/EnsureUserIsAdmin.php:15` |
| 2 | CRITICAL | Admin wallet adjustment is single-actor, single-step, with an optional note and no upper bound. It writes the balance directly. | `Admin/WalletController.php::adjust` (~L57-80), `routes/api.php:372`, `WalletLedgerService.php:112-121` |
| 3 | CRITICAL | Wallet balance is the source of truth, and the ledger is a best-effort side effect. Journal-entry failure is caught and only logged, so wallet and ledger can silently diverge. | `WalletLedgerService.php:74-83` (comment), `:208-213` (`catch \Throwable` -> `Log::error`) |
| 4 | HIGH | Withdrawal approval and bulk approval are one admin click. No second approver, no limit, no step-up auth. Funds are only debited on approval, and nothing is reserved at request time. Several pending requests can each pass the balance check. | `Admin/WithdrawRequestController.php:93-146` (approve), `:283-358` (bulk), `Api/WalletWithdrawalController.php:178-190` |
| 5 | HIGH | Ledger and money immutability is application-level only (Eloquent `updating/deleting` hooks). There is no DB trigger, REVOKE or constraint. Hooks do not fire for query-builder updates, raw SQL, or FK cascades. `ledger_postings` has `cascadeOnDelete` to both `journal_entries` and `ledger_accounts`, and `ledger_accounts` cascades from `currencies`. `wallet_transactions`, `orders`, `order_events`, `withdraw_requests` and `deposit_requests` also cascade from parents. | `database/migrations/2026_08_31_140000_create_ledger_tables.php:41,103,106,129`; `2026_07_29_101300_create_agio_core_tables.php:58-70`; `2026_08_31_120000_create_orders_and_order_events_tables.php:37,116`; `Models/LedgerPosting.php:52-57`; `Models/JournalEntry.php:61-65` |
| 6 | HIGH | `WalletTransaction` has no immutability hook at all, and wallet balance rows are updated in place (`$locked->update(['balance'=>...])`). | `Models/WalletTransaction.php` (no hook), `WalletLedgerService.php:59` |
| 7 | HIGH | Spatie activity log on `User` uses `logFillable()`. `password` and PII (`email`, `address`, `country`, ...) are in `$fillable`, so password hashes and PII are likely written into `activity_log.attribute_changes`. Any admin can read these through `GET /admin/activity-logs`, which returns `properties`. | `Models/User.php:24-36`, `:77-80`; `Admin/ActivityLogController.php` (NEEDS_VERIFICATION on actual rows) |
| 8 | HIGH | Secrets are committed. `.env.docker` is tracked and contains non-empty `APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD` and `MAIL_PASSWORD` values `[REDACTED]`. `docker-compose.yml` has literal `POSTGRES_PASSWORD` (L10, 30, 55), `DB_PASSWORD` (L142) and `REDIS_PASSWORD` (L151). `docs/security_issues.md` is tracked and quotes a plaintext DB credential. All of these need rotation, and git history needs a purge. | `.env.docker`, `docker-compose.yml`, `docs/security_issues.md` |
| 9 | HIGH | Unsigned webhooks are accepted when no secret is configured and the app is not in production. The provider path also skips verification for the sandbox provider with an empty secret. The deploy workflow uses the dev `docker-compose.yml` with no `-f docker-compose.prod.yml`, and compose defaults `APP_ENV=local`, `APP_DEBUG=true`. | `Webhooks/TatumWebhookController.php:149-156`, `Middleware/VerifyProviderWebhook.php:54`, `docker-compose.yml:~127-131`, `.github/workflows/deploy.yml` |
| 10 | HIGH | Idempotency is a Redis-cache feature. The key is optional. It is applied only to `swap/quote` and `orders` POST (`routes/api.php:213,218`), not to withdrawals, wallet funding, or any admin money action. The cached response is keyed by user + key only, with no request-fingerprint check, so the same key with a different body replays the old response. Cache flush or eviction (`allkeys-lru`) loses it. 4xx/5xx responses are not stored. | `Middleware/IdempotencyKey.php`, `docker-compose.yml:~71` |
| 11 | HIGH | Recovery action `force_complete` fabricates a settlement txid (`FORCE_<unix ts>`) when none is supplied. It is created and executed in one request by the same admin. `cancel` writes no audit entry. | `Admin/RecoveryActionsController.php:77-115`, `:254-275`, `:118-128` |
| 12 | HIGH | Sanctum tokens never expire (`'expiration' => null`). The browser token also falls back to `localStorage`. `VerifyInternalServiceToken` accepts any token with ability `service:internal` and sets it as the acting user. It never checks `expires_at` or that the owner is a dedicated service identity. | `config/sanctum.php`, `frontend/lib/api/http.ts:24-27`, `Middleware/VerifyInternalServiceToken.php` |
| 13 | MEDIUM | Reject on a withdrawal overwrites `approved_by/approved_at` with the rejecting admin, so history is lost. Refunds are typed `adjustment`. | `WithdrawRequestController.php:258-261`, `:243-251` |
| 14 | MEDIUM | `RoleController::storeAdmin` lets any admin create a new admin with any role. It mass-creates `is_admin=true`, and no activity-log entry is written for admin creation or role assignment. | `Admin/RoleController.php:35-60` |
| 15 | MEDIUM | Default seeded admin `admin@example.com` (password in seeder, `[REDACTED]`). Whether the seeder ran in production is NEEDS_VERIFICATION. | `database/seeders/DatabaseSeeder.php:277-289` |
| 16 | MEDIUM | Admin wallet adjust validates `amount` as `numeric` and casts to string. A JSON float can become `1.0E-5` and break `bcadd`. `bcadd` on a malformed string warns and returns `0`. | `Admin/WalletController.php::adjust`, `WalletLedgerService.php:49` |
| 17 | MEDIUM | Wallet `freeze`/`unfreeze` write no audit entry and need no reason. | `WalletController.php:38-49`, `WalletLedgerService.php:123-133` |
| 18 | MEDIUM | Deploy pipeline: no test, lint or build gate before deploy. `StrictHostKeyChecking=no`. `git reset --hard` on the server. `migrate --force` with no pre-migration backup. `npm run build \|\| true`. The health check only echoes a warning. The frontend container runs `npm run dev`. | `.github/workflows/deploy.yml` |
| 19 | MEDIUM | Supervisor runs `schedule:run` with `autorestart=true, startsecs=0`. `schedule:run` exits after one pass, so it restarts in a tight loop. `withoutOverlapping` masks this. `schedule:work` is the normal choice. NEEDS_VERIFICATION. | `.docker/supervisor/supervisord.conf` |
| 20 | MEDIUM | Prometheus declares `rule_files`, but no alert-rule file or Alertmanager exists in git. The only operational alerting is `OperatorAlert` (Slack and Sentry) plus two healthchecks.io pings. No alert covers a reconciliation job that fails to run. | `.docker/monitoring/prometheus/prometheus.yml:9`, `docker-compose.monitoring.yml`, `routes/console.php` |
| 21 | MEDIUM | Dev compose publishes DB (5436/5434/5435), Redis and RabbitMQ management ports. RabbitMQ falls back to `agio/agio_secret`. The dev Redis command has no `--requirepass`. Grafana falls back to user `admin`. | `docker-compose.yml`, `docker-compose.monitoring.yml:79-80` |
| 22 | LOW | Dashboard casts `sum(amount)` to `(float)` and uses `number_format($wallet->balance, 2)`. Display only, but it is float on money. | `Admin/DashboardController.php:30,115` |
| 23 | LOW | The frontend uses `parseFloat`/`Number`/`toFixed` for money display and form handling (see section 7). | `frontend/app/(admin)/admin/withdraw-requests/page.tsx:139-140,218-220` |
| 24 | LOW | The Changelly unit test embeds an RSA private key fixture. Confirm it is a throwaway. | `tests/Unit/ChangellyProviderTest.php:44` |

---

## 1. Roles, permissions, authorization

### Requested roles vs. what exists

| Role | Status | Evidence |
|------|--------|----------|
| Super Admin | PARTIALLY_IMPLEMENTED | Only the string `super-admin` appears in `EnsureUserIsAdmin.php:15` (`hasAnyRole(['admin','super-admin'])`). No seeder or migration creates that role. |
| Finance Admin | MISSING | |
| Treasury Operator | MISSING | |
| Compliance Officer | MISSING | `Admin/ComplianceController` (jurisdiction rules, risk cases, screening) sits behind the generic admin gate. |
| Reconciliation Operator | MISSING | Reconciliation routes (`routes/api.php:323-340`) sit behind the generic admin gate. |
| Withdrawal Approver | MISSING | |
| Auditor (read-only) | MISSING | No read-only admin. `GET /admin/activity-logs` is visible to all admins. |
| Support Operator | MISSING | Support ticket routes are under the generic admin gate. |
| Service Account | PARTIALLY_IMPLEMENTED | Sanctum token with ability `service:internal`, issued by `Console/Commands/IssueInternalServiceToken.php`, verified by `Middleware/VerifyInternalServiceToken.php`, scoped to `/internal/investigation/v1/*` (`routes/api.php:~490-512`, read-only GETs). No expiry check or owner-type check, so NEEDS_VERIFICATION. |

### Mechanism
- `spatie/laravel-permission` is installed (`config/permission.php`, migration `2026_07_29_101203_create_permission_tables.php`, `HasRoles` on `User`).
- Seeded: roles `admin` and `customer`, and 9 permissions (`manage_users, manage_currencies, manage_exchanges, manage_wallets, manage_settings, manage_kyc, manage_support, manage_roles, manage_logs`). All are synced onto `admin` (`database/seeders/DatabaseSeeder.php:25-44`).
- **No code enforces any permission.** A search of `app/`, `routes/` and `bootstrap/` for `hasPermissionTo`, `->can(`, `authorize(`, `Gate::`, `can:`, `permission:` or `role:` finds only: the Horizon gate, `EnsureUserIsAdmin`, the service-token ability check, and FormRequests that return `authorize()=true`. `ExchangePairRequest.php:22` says explicitly "gate is handled by the 'admin' middleware".
- There are no Laravel Policies (`app/Policies` does not exist).
- `is_admin` boolean on `users` is a parallel, unaudited privilege flag. It is not in `$fillable` now (`User.php`; `docs/security_issues.md` H-1 appears stale), but `RoleController::storeAdmin` sets it directly.
- Horizon: `HorizonServiceProvider.php:64-67` allows any `is_admin` user.
- `api.maintenance`, `jurisdiction`, `idempotency`, `webhook.provider`, `stream.token` and `auth.internal` aliases are in `bootstrap/app.php` (L36-38).

### Admin surface that moves money or state (all gated only by `admin`)
`wallets/{wallet}/adjust|freeze|unfreeze` (L370-372), `withdraw-requests/*` incl. `bulk-action` (L477-485), `deposit-requests/{id}/confirm|reject|bulk-action`, `orders/{order}/refund|mark-refunded|fail|cancel|retry-payout|resume-from-hold|mark-payout-verified|clear-risk` (L359-366), `recovery-actions` (`force_complete`), `reconciliation/items/{id}/resolve`, `reconciliation/cases/*`, `referrals/manual-reward`, `settings`, `liquidity-providers/*`, `admins` (create admin), `files/{disk}/{path}`.

### Maker-checker / break-glass / permission history
| Feature | Status | Evidence |
|---------|--------|----------|
| Maker-checker (generic approval workflow) | MISSING | No approvals table or model. `RecoveryAction` has `requested_by` but executes immediately in the same request (`RecoveryActionsController.php:101-112`). |
| Segregation of duties | MISSING | Nothing prevents one admin from requesting, approving and completing. Withdrawals are naturally requester != approver (customer vs admin), but `approve`, `mark-processing` and `complete` can all be done by the same admin. |
| Dual approval thresholds / limits | MISSING | No amount limit in `WithdrawRequestController` or `WalletController`. |
| Step-up auth (2FA) for admin money actions | MISSING / NEEDS_VERIFICATION | 2FA exists for users (`Services/Security/TwoFactor/*`, `TwoFactorController`), but no admin route requires a fresh challenge. |
| Break-glass access | MISSING | No code or docs. |
| Permission/role change history | MISSING | `assignRole` in `RoleController` and the seeder is not logged. Spatie logs no role events. |

---

## 2. Audit logging

| Property | Status | Evidence |
|----------|--------|----------|
| Generic audit table | PARTIALLY_IMPLEMENTED | `spatie/laravel-activitylog` (`config/activitylog.php`, migration `2026_07_29_101204_create_activity_log_table.php`, with `properties` and `attribute_changes` JSON). |
| Coverage of admin money actions | PARTIALLY_IMPLEMENTED | `activity()` calls exist for wallet adjust, settings update, referral actions, KYC approve/reject, subscription payment methods, reconciliation case resolve/escalate/investigate, and 2FA events (found by grep). **Not found** for withdrawal approve/reject/complete, deposit confirm, wallet freeze/unfreeze, order refund/fail/cancel (these rely on `OrderEvent`), admin creation, role assignment, or `RecoveryAction` cancel. NEEDS_VERIFICATION per controller. |
| Actor | IMPLEMENTED | `causedBy($request->user())`. `OrderEvent` has `actor_type/actor_id` (`Models/OrderEvent.php`). `journal_entries` has `actor_type/actor_id` (ledger migration L89-90). |
| Before/after values | PARTIALLY_IMPLEMENTED | Only for `User` through `logFillable()->logOnlyDirty()`. Manual `activity()` calls store the request, not the prior state. The adjust entry stores amount and note, not before/after balance. (`WalletTransaction.balance_after` has it.) |
| Correlation / request IDs | PARTIALLY_IMPLEMENTED | `RequestId` middleware sets an ID and `LogContext` adds `user_id` to the log context (`bootstrap/app.php:46-49`). No migration has a `request_id` or `correlation_id` column, so audit rows, journal entries and outbox events cannot be joined to a request. |
| Hash chain / tamper evidence | MISSING | A search of migrations and app code finds no hash chain, signature or `prev_hash`. `activity_log` is an ordinary mutable table. `clean_after_days=365` is configured, and no scheduled prune was found in `routes/console.php`. |
| Immutable event streams | PARTIALLY_IMPLEMENTED | `OrderEvent` (model hook, `OrderEvent.php:55-62`), `LedgerPosting` (`:52-57`), `JournalEntry` once posted (`:61-65`). All app-layer only (see #5). |
| PII separation | MISSING | `activity_log.properties` and `attribute_changes` hold raw PII/credentials hashes (see #7). `InternalInvestigationController` returns `email`, `ip_address`, `user_agent`, device and login attempts (L62, L72, L267, L275) to the Python service. No masking layer. |
| Audit-log read access | NEEDS_REFACTORING | All admins can read all logs. No Auditor role. |

---

## 3. Existing tests (inventory, not executed)

Config: `phpunit.xml` has suites Unit and Feature and forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`. `tests/TestCase.php` uses `DatabaseTransactions` (not `RefreshDatabase`) and has a hard guard that refuses to run against DB `paymentexchange`. `.env.testing` points at host `db` (docker). Running needs the docker DB with the `paymentexchange_test` schema already migrated, so I did not run it (NEEDS_VERIFICATION that the suite is green).

Approx. 119 Feature and 188 Unit test methods in 30 files.

| Area | Files (approx. tests) | What it asserts | Verdict |
|------|-----------------------|-----------------|---------|
| Money / arithmetic | none (no `Money` class exists). `QuoteServiceTest` (17), `FeeCalculator` has no test file | Quote math inside quote tests | MISSING dedicated tests |
| Ledger | `Unit/LedgerServiceTest.php` (11) | Balanced entry, unbalanced rejected (`LogicException` "does not balance"), posting immutable via Eloquent `update()`, `computeBalance`, negative-balance rejection, idempotency (1 mention) | PARTIALLY_IMPLEMENTED. Real financial assertions, but it exercises the Eloquent hook only, not DB-level immutability. |
| Wallet | `BackendArchitectureJobsTest` (7, 1 mention of `WalletLedgerService`/adjust), `ReferralSystemTest` (6, wallet credit) | Mostly job wiring | MISSING for adjust, freeze, withdraw reserve, wallet-vs-ledger parity |
| Withdrawal/deposit | `OutboxEventTest` (6) mentions withdrawal events only | Outbox row creation | MISSING for approve/reject/refund balance effects |
| Idempotency | `SwapLifecycleTest` (7 mentions), `OrderServiceTest` (3), `WebhookTest`, `TatumWebhookControllerTest`, `GuestLiveOrderTest`, `QuoteServiceTest`, `LedgerServiceTest` | Duplicate transition/webhook handling | PARTIALLY_IMPLEMENTED. The `IdempotencyKey` middleware has no dedicated test. |
| Workflow / state machine | `OrderServiceTest` (13), `SwapLifecycleTest` (5, 52 assertions), `SwapFailureTest` (7, 39 assertions), `QuoteOrderFlowTest` (24), `GuestLiveOrderTest` (19) | Status transitions, order events, failure/refund paths | IMPLEMENTED for the swap order flow (best-covered area) |
| Reconciliation | `SwapFailureTest` (24 "reconcil" mentions), `BackendArchitectureJobsTest` (3), `SwapLifecycleTest` (1) | Swap-reconciliation cases tied to order failures | PARTIALLY_IMPLEMENTED. No tests for `ReconciliationService` scopes or `ReconcileWalletBalances`. |
| Webhooks | `WebhookTest` (7), `Blockchain/TatumWebhookControllerTest` (11) | Signature, dedupe, ignore irrelevant | IMPLEMENTED (basic) |
| Blockchain scanner | `Unit/Blockchain/*` (45) | Normalisation | IMPLEMENTED |
| Providers | `ChangeNow`, `Changelly`, `SimpleSwap` provider tests, `MultiProviderRouterTest`, `ProviderAdapterFactoryTest` (~90) | HTTP stubbed (`tests/Concerns/StubsLiveProviders.php`) | IMPLEMENTED (stubs live only in tests) |
| Governance / authz | none | `makeAdmin()` is used to reach admin endpoints. A search for 403/`assertForbidden` finds only jurisdiction blocks. **No test that a non-admin gets 403 on `/admin/*`**, and no maker-checker tests. | MISSING |
| Concurrency | none | `DatabaseTransactions` on one connection also makes real races hard to test. No test mentions `lockForUpdate`, parallel or race. | MISSING |
| Property / fuzz / fault-injection | none | `NormalizedTransactionTest` has 2 incidental hits only | MISSING |
| 2FA | `TwoFactor/*` (21) | Enrollment, login, security | IMPLEMENTED |
| Jurisdiction | `JurisdictionServiceTest` (11) | | IMPLEMENTED |
| Frontend (jest) | `frontend/__tests__/` 10 files (address/asset, authStore, CurrencyPicker, http, middleware, nativeCoin, QuoteWizardParts, StatusStamp, useDebouncedValue) | UI utilities | No finance/admin page tests |
| Load | `tests/stress/*.js, *.ps1` (k6-style scenarios: admin, auth, guest_exchange, profile, public, quotes) | Throughput, not correctness | NOT a correctness suite |
| CI | `.github/workflows/deploy.yml` only | No test job | MISSING |

---

## 4. Reconciliation code (existence only, internals NEEDS_VERIFICATION)

| Item | Where | Notes |
|------|-------|-------|
| Orchestrator | `app/Services/ReconciliationService.php` (368 lines), `Jobs/ReconcileWalletBalances.php` | Per the job docblock, 5 scopes: `wallet_balance`, `ledger_invariant`, `order_ledger`, `provider_exposure`, `webhook_events`. Daily 00:00 for `Carbon::yesterday()` (`routes/console.php`), `tries=1`, `timeout=300`. Calls `OperatorAlert->critical` when breaks > 0 with a 1-hour dedup. |
| Swap reconciliation | `Services/SwapReconciliationService.php` (476), `Jobs/RunSwapReconciliation.php` (every 5 min), `Jobs/DetectStuckSwaps.php` | Payout missing, status mismatch, deposit mismatch, stale settlement (per schedule comment) |
| Blockchain | `Jobs/Blockchain/ReconcileBlockchainDeposits.php` (273, every 10 min), `ScanPendingBlockchainDeposits` (every 2 min), `Jobs/SyncProviderStatuses` (every minute) | |
| Models/tables | `ReconciliationRun`, `ReconciliationItem`, `ReconciliationCase`, `RecoveryAction` | migrations `2026_08_31_160000`, `2026_09_29_000005`, `…000007`, `…000008` |
| Admin API | `Admin/ReconciliationController` (runs, items, resolve, treasury), `ReconciliationCasesController` (resolve/escalate/investigate), `RecoveryActionsController` | `routes/api.php:323-340,~400-404` |
| Resolve semantics | `Models/ReconciliationItem.php:64-72`, `ReconciliationCase.php:150-162` | Sets status, notes, `resolved_by`. Does **not** itself change balances (consistent with rule 12). Single actor, no second reviewer. |
| External statements (bank, chain, provider balance) vs internal | NEEDS_VERIFICATION | `provider_exposure` and `ReconcileBlockchainDeposits` exist. I did not confirm comparison against provider-reported balances or custody statements. |
| Tests | see section 3 | essentially none for the service |
| Alert on missed run | MISSING | Only `SyncProviderStatuses` and `ScanPendingBlockchainDeposits` ping healthchecks.io (`routes/console.php`). The daily reconciliation has no dead-man switch. |

---

## 5. Infrastructure, deployment, observability

### Docker / compose
- `docker-compose.yml`: services `db` (postgres:16-alpine primary), `db-replica-1/2` (streaming replicas, `.docker/postgres/*`), `redis:7-alpine` (AOF on, `allkeys-lru`), `rabbitmq:3.13-management`, `app` (php-fpm, nginx, Horizon and scheduler in one container via supervisor), `mailpit`, `frontend` (`npm run dev`). Source bind-mounted `./:/app`.
- `Dockerfile`, `Dockerfile.postgres`, `init-db.sh`, `pg_hba.conf` exist at repo root (not reviewed in detail).
- `docker-compose.prod.yml` overrides `APP_DEBUG=false`, `APP_ENV=production`, Redis `--requirepass`, resource limits, and sets an **NFS** driver for a volume named `db_data` that the base compose does not define (base uses `db_primary_data`). NEEDS_VERIFICATION that this file is ever used.
- Read replicas: `DB_READ_HOST_1/2` are set, and `sticky=true` is in `config/database.php`. Read-after-write across requests and replica lag on balance/limit checks are NEEDS_VERIFICATION. The code uses `lockForUpdate()` inside transactions, which runs on the write connection.
- Two deployment paths exist: GitHub Actions + docker compose (`.github/workflows/deploy.yml`) and Ansible (`ansible/` roles for php, postgresql, redis, supervisor, nginx, frontend; `DEPLOYMENT.md`). Which one is live is NEEDS_VERIFICATION.

### Nginx
`.docker/nginx/app.conf`: listens on 8000, no TLS, no HSTS or CSP, no rate limiting, `X-XSS-Protection` (deprecated). It still proxies `/@vite` to localhost:5173 (dev leftover). The Ansible template `ansible/roles/nginx/templates/paymentexchange.conf.j2` was not reviewed (NEEDS_VERIFICATION).

### Queue workers / scheduler
- Horizon (`config/horizon.php`) supervisors `critical` (3), `high` (2), `default` (2) and `low`, in `supervisord.conf`, `stopwaitsecs=3600`. Admin-gated dashboard (see #12 above).
- Scheduler jobs in `routes/console.php`: rates every 5 min, `ExpireQuotes` every minute, `SyncProviderStatuses` every minute, `RunSwapReconciliation` and `DetectStuckSwaps` every 5 min, blockchain scan every 2 min, blockchain reconcile every 10 min, daily wallet/ledger reconciliation at 00:00, `app:publish-outbox-events` every minute with a 100-row limit.
- Outbox: `OutboxEvent` + `PublishOutboxEvents` + `OutboxPublisherService` (RabbitMQ topology declares a DLX and `agio.dead_letters`). Delivery is at-least-once with a `attempts` column. Details are owned by the messaging investigator.

### Observability / alerting / runbooks
| Item | Status | Evidence |
|------|--------|----------|
| Metrics | IMPLEMENTED | `app/Metrics/AppMetricsCollector.php`, `config/prometheus.php`, `RequestMetrics` middleware, postgres/redis exporters in `docker-compose.monitoring.yml` |
| Dashboards | IMPLEMENTED | `.docker/monitoring/grafana/dashboards/paymentexchange.json` |

Consistency pass note: the gap analysis (O.1) classifies metrics and dashboards PARTIALLY_IMPLEMENTED. No test references the collector, and no financial-invariant metric exists.
| Logs | IMPLEMENTED | JSON to stderr, Promtail to Loki (`.docker/monitoring/promtail`, `loki`) |
| Error tracking | IMPLEMENTED / NEEDS_VERIFICATION | Sentry (`config/sentry.php`, `OperatorAlert` uses `\Sentry\withScope`). `send_default_pii` was not checked. |
| Alert rules | MISSING | See #20 |
| Operator alert | IMPLEMENTED | `Services/OperatorAlert.php`: log + Sentry + Slack, with atomic-add dedup (`:81-90`) |
| Dead-man switches | PARTIALLY_IMPLEMENTED | 2 of ~12 scheduled jobs |
| Runbooks | MISSING | `docs/` holds Docker guides, fix write-ups, `docs/investigation/*` and `docs/AGIO-backend-architecture.md`, with no incident/recovery runbook. `DEPLOYMENT.md` covers deploy only. |
| Secrets in logs | No direct hit | A search of `Log::*` calls in `app/` for payload/token/secret/headers found no logging of secret values. Logged: provider id, contract address, IP, `$e->getMessage()`. Raw webhook bodies are stored in `webhook_events` (by design). The activity-log PII issue (#7) is the real leak path. Exception messages from HTTP clients may embed URLs or keys, NEEDS_VERIFICATION. |
| Repo artefacts | NEEDS_VERIFICATION | `backup.sql` (2.9 MB, gitignored via `backup*.sql`, present on disk, may contain production data). `liqudityPaymentExchange` (840 KB, **tracked**, content unknown). `.phpunit.result.cache` on disk. |

---

## 6. Secrets and config hygiene (values not printed)
- Tracked with values: `.env.docker` (4 secret keys non-empty), `docker-compose.yml` (5 literal passwords), `docs/security_issues.md` (quotes a credential). `.env`, `.env.production` and `backup*.sql` are gitignored.
- Provider keys in compose use `${VAR:-}` with empty defaults (good).
- `APP_URL` defaults to an ngrok host in compose (dev leftover).
- `deploy.yml` writes `PRODUCTION_ENV` secret to the server with `echo "${{ secrets.PRODUCTION_ENV }}"`. Shell quoting of `$` or quotes in values is a risk, NEEDS_VERIFICATION.

---

## 7. Next.js frontend (`frontend/`)

- Next 14.2.5, React 18, axios, TanStack Query, zustand (`authStore`), jest. No decimal/BigNumber library in `package.json`.
- Structure: route groups `(admin)`, `(app)`, `(marketing)`, `auth`, plus `api/admin-file/route.ts`. Libraries in `lib/api/{http,index,twoFactor}.ts`, `lib/api/admin/index.ts` (310 lines), `lib/hooks/index.ts` (639), `lib/types.ts` (851).
- Admin pages (all under `app/(admin)/admin/`): dashboard, operations, users, currencies, networks, exchanges, exchange-pairs, quotes, orders, transactions, providers, webhooks, **reconciliation** (+ `cases`), **recovery-actions**, **blockchain-deposits**, **blockchain-payouts**, compliance, kyc, **wallets**, wallet-addresses, **deposit-requests**, **withdraw-requests**, payments, subscriptions (+catalog, management, payment-methods), reports, support, referrals, notifications, settings, **roles**, logs. Nav list is in `app/(admin)/layout.tsx`, one flat list for everyone.
- Auth gating:
  - `middleware.ts` only checks that an `auth_token` cookie exists. It does not validate the token or the role. The matcher covers `/admin/*`.
  - `app/(admin)/layout.tsx:119` redirects when `!isAdmin` after `useProfile()`. This is UI-only. The backend `admin` middleware is the real gate. No per-role menu, no permission-aware UI.
  - The token is set as an HttpOnly cookie by the backend (`AuthController.php:276-291`, Secure only in production). `http.ts:24-27` also stores it in `localStorage` as a fallback, which is readable by XSS. Tokens do not expire server-side (#12).
- API client: axios with `withCredentials: true` (`http.ts:55-56`). **No `X-Idempotency-Key` is sent** from the admin withdraw/wallet pages (a search of those pages finds no idempotency use). Admin withdraw approve and bulk approve use no confirmation step beyond a button (`withdraw-requests/page.tsx:79-82,105,165,291`).
- Money handling:
  - Positive: API returns decimals as strings, and types treat amounts as strings (`parseFloat(w.amount)` on a string).
  - Unsafe: `parseFloat`/`Number`/`toFixed`/`Math.round` hit counts: `QuoteExchangeWizard.tsx` 22, `admin/currencies/page.tsx` 19, `GuestExchangeWizard.tsx` 13, `CoinsTable.tsx` 11, `subscription-payments/page.tsx` 10, `AuthenticatedExchangeWizard.tsx` 10, `withdrawal/page.tsx` 8, `admin/withdraw-requests/page.tsx` 5 (`:139-140` `Number(...).toFixed(2)`, `:218-220` `parseFloat(...).toLocaleString()`). Display formatting through `toLocaleString` can round or drop precision for 8-18 decimal assets. The user-facing `withdrawal/page.tsx` and wizards need review to confirm that the amount sent to the API is the original user string. NEEDS_VERIFICATION.
- Finance dashboards: `reports` (backend `ReportController` uses SQL `SUM(amount)` grouped by date and status), `dashboard` (`DashboardController::stats`, with the float cast at `:30`), `reconciliation` and `cases`, `operations`. No ledger browser, trial balance, or approval inbox exists.

---

## 8. Feature inventory for this scope

| Feature | Status |
|---------|--------|
| Role model (Spatie) | PARTIALLY_IMPLEMENTED (installed, 2 roles, permissions seeded but never enforced) |
| Fine-grained financial access control | MISSING |
| Maker-checker / four-eyes | MISSING |
| Segregation of duties | MISSING |
| Break-glass | MISSING |
| Permission-change history | MISSING |
| Service accounts | PARTIALLY_IMPLEMENTED |
| Activity/audit log | PARTIALLY_IMPLEMENTED (NEEDS_REFACTORING for PII, coverage, correlation) |
| Hash-chained or tamper-evident audit | MISSING |
| Append-only DB enforcement | MISSING (app-level hooks only) |
| Reconciliation framework | PARTIALLY_IMPLEMENTED |
| Reconciliation against external statements | NEEDS_VERIFICATION |
| Reconciliation tests | MISSING |
| Idempotency (HTTP layer) | PARTIALLY_IMPLEMENTED (Redis only, 2 routes) |
| Crash-recovery / retry tooling | PARTIALLY_IMPLEMENTED (`RecoveryAction`, `DetectStuckSwaps`) |
| Monitoring dashboards | IMPLEMENTED |
| Alert rules / Alertmanager | MISSING |
| Runbooks | MISSING |
| CI test gate | MISSING |
| Frontend money safety | NEEDS_REFACTORING |
| Frontend role-aware admin UI | MISSING |
| Python investigation service access | IMPLEMENTED (internal token-gated GET API), with PII exposure noted |

---

## 9. Recommended handling in the roadmap (inputs for FE-M00 gap analysis)

1. Add real permissions and map the roles above onto `Spatie` permissions, with route-level `permission:` middleware or Policies. Remove the default `is_admin` bypass and write an audit entry for every role grant.
2. Add a generic `approval_requests` workflow (maker, checker, payload hash, expiry, thresholds). First consumers: wallet adjust, withdrawal approval/bulk, recovery `force_complete`, reconciliation item/case resolution, admin creation.
3. Make the ledger the system of record. Fail the wallet write when journal posting fails, or move to an outbox with a mandatory parity check. Add DB-level immutability (trigger or REVOKE UPDATE/DELETE) for `ledger_postings`, `journal_entries`, `wallet_transactions`, `order_events`, and replace the cascades with `restrictOnDelete`.
4. Add a reservation (`frozen_balance`/hold) at withdrawal request time. The columns exist on `wallets`.
5. Move idempotency into a DB table with request-hash comparison, and require the key on all money-moving POSTs including admin ones.
6. Audit: exclude secrets and PII from `LogsActivity` (`logOnly` allowlist), add request/correlation IDs, add a hash chain, and cover the missing admin actions.
7. CI: add a test job and a gate before deploy. Add negative-authorization tests, concurrency tests against a real PG connection (without wrapping transactions), and property tests for money.
8. Infra: rotate and purge the committed credentials. Add Prometheus rules and Alertmanager. Add dead-man pings for reconciliation. Use a prod compose override in deploy. Fix the scheduler (`schedule:work`). Add runbooks.
9. Frontend: add a decimal-string utility and remove `parseFloat` on amounts. Send idempotency keys for money actions. Add role-aware navigation after backend permissions exist.

## 10. Not verified (explicit)
- Test-suite pass/fail (not run).
- Contents of `liqudityPaymentExchange` and `backup.sql`.
- Whether the seeded default admin exists in any live environment.
- Which deployment path (Ansible or GitHub Actions) is live, and the Ansible nginx template.
- Contents of `activity_log` rows (PII/hash exposure is inferred from model config).
- `ReconciliationService` check logic and whether any external-statement comparison exists.
- `send_default_pii` in Sentry config, admin 2FA enforcement, service-token expiry handling, and per-controller audit coverage.
