# AGIO Private Send: Phase 0 Architecture Discovery

Status: read-only discovery. No application file was modified. Branch inspected: `fintechEngineeringIntegration` (HEAD `03e905c`; `Dockerfile` already had uncommitted changes before this work and untracked files exist under `.agents/tasks/fintech-m00/`).
Scope of evidence: `e:\laravel\payments\PaymentExchange` (Laravel), sibling `agio-investigation` (Python) and `agio-sentinel` (TypeScript). Items I did not open are marked **NOT TRACED**. Anything about ChangeNOW Private Transfers behaviour is **UNVERIFIED** unless a source is given.

---

## 0. Summary

1. **Nothing for Private Send exists yet.** A search of `app`, `routes`, `config`, `database`, `tests`, `docs`, `.agents`, `frontend/{app,lib,components,__tests__}`, `agio-investigation/{app,docs}` and `agio-sentinel/{src,tasks.md}` for `private transfer`, `private send` (any separator) returned 0 hits. It is a greenfield capability.
2. **Architecture:** a Laravel 13 monolith (PHP ^8.4) organised by technical type (`app/Services`, `app/Jobs`, `app/Exchange`, `app/Http/...`) with a newer `app/Domain/*` area (Ledger, Compliance, GuestReview, Money, Audit, Monitoring, Investigation). Not microservices. A Python investigation service and a TS serverless sentinel consume events from it. A new `app/Domain/PrivateTransfer` module fits the existing pattern.
3. **The ChangeNOW adapter is not reusable for Private Send as is.** `App\Exchange\Providers\ChangeNowProvider` implements `LiquidityProviderInterface`, whose methods take an `Order` and are swap-shaped. It also has no retry layer and shares circuit-breaker state with Guest Exchange routing. Private Send needs its own provider interface and adapter that read the existing API key from config but never touch `ProviderAdapterFactory`, `LiquidityRouter` or `LiquidityProvider::recordFailure()`.
4. **Guest Exchange is entangled with generic tables.** Guest live orders are rows in `orders` (`user_id IS NULL`) and ownerless rows in `quotes`. `GuestOrderController::store` accepts **any** ownerless quote UUID for live pairs. So Private Send quotes must never be stored in `quotes`, and transfers must never be stored in `orders`.
5. **Ledger: Private Send must post nothing in the first release.** The v2 ledger (`LedgerPostingService`) is shadow-only, flag-off, "not called by any live flow", rejects guest references, and has no `private_transfer` reference type. The legacy `LedgerService` only posts for registered users' swap orders and skips guests. In an external-wallet-to-provider-address flow AGIO never holds the customer's funds, so there is nothing to post except possible fee/revenue-share, which needs an accountant decision. INV-GATE-1 also forbids any new financial operation before governance (M09a) is signed off.
6. **Compliance is a launch blocker, not a plumbing task.** Sanctions screening is a null driver (`NullSanctionsScreening`), `ScreeningService` is an `internal_stub`, the fail-closed `ScreeningGate` is off with an empty `required_products` list, and `fintech.monitoring.jurisdiction.policy` is empty. Only `jurisdiction_rules` (DB, default-deny when no rule matches) is a working control. A privacy-routing product cannot go live for guests or users on this posture without counsel and owner sign-off.
7. **Provider activation is unknown.** `CHANGENOW_API_KEY` is present and non-empty in the local `.env` (value not read or printed) and `CHANGENOW_WEBHOOK_SECRET` is empty. Nothing in the repo can show whether Private Transfers is enabled for that key. A public press release says partners must request activation and that the same API key is used (secondary source, see section 24).
8. **Biggest design hazards to avoid copying:** `ProvisionDepositAddress` makes the non-idempotent provider create call before any durable local state (audit finding H-8); both idempotency middlewares dereference `$request->user()` and cannot serve guests; provider API logs and `raw_response` columns would store recipient addresses because `ProviderResponseRedactor` has no address keys.

Recommendation: proceed to Phase 1 (provider verification) and the owner-approval items in section 18 before any code. A concrete file/DB/API outline is in sections 15 to 17.

---

## 1. Repo layout and service boundaries (Q1)

| Component | Evidence | Notes |
|---|---|---|
| Laravel monolith | `composer.json`: `php ^8.4`, `laravel/framework ^13.8`, `laravel/horizon ^5.50`, `laravel/sanctum ^4.3`, `php-amqplib 3.7`, `predis ^3.5`, `sentry-laravel`, `spatie/laravel-permission`, `spatie/laravel-activitylog`, `spatie/laravel-prometheus`; dev: `phpunit ^12.5.12`, `laravel/pint` | No Pest. |
| Code layout | `app/{Console,Contracts,DTOs,Domain,Exceptions,Exchange,Http,Jobs,Listeners,Metrics,Models,Policies,Providers,Services,Support}` | `docs/fintech/FINTECH_ENGINEERING_AUDIT.md` section 1: "organised by technical type", no modules folder. `app/Domain/*` is the newer, stricter area. |
| Providers registered | `bootstrap/providers.php`: `AppServiceProvider`, `AuditServiceProvider`, `MonitoringServiceProvider`, `ComplianceServiceProvider` (+ `ReconciliationServiceProvider` only if `fintech.reconciliation.enabled`); `bootstrap/app.php` also adds `HorizonServiceProvider` | Precedent for a flag-gated provider. |
| Docker (dev) | `docker-compose.yml`: `db` (postgres:16) + `db-replica-1/2`, `redis:7-alpine` (`--maxmemory 256mb --maxmemory-policy allkeys-lru --appendonly yes`), `rabbitmq:3.13-management-alpine`, `app`, `mailpit`, `frontend` (`npm run dev`) | One `app` container. |
| Process model | `.docker/supervisor/supervisord.conf`: `php-fpm`, `nginx`, `laravel-horizon`, `laravel-scheduler` (`artisan schedule:run`) in one container | No dedicated outbox or consumer workers. The outbox relay is a scheduled command. |
| Queues | `config/horizon.php`: redis supervisors `critical`(3), `high`(2), `default`(2), `low`(1) | `config/queue.php` default is `database`; production queue connection is set by env (not verified). |
| Frontend | `frontend/` Next.js `14.2.5`, React 18, `@tanstack/react-query`, `zustand`, axios, jest. Route groups `(admin)`, `(app)`, `(auth)`, `(marketing)` | Jest tests in `frontend/__tests__`. |
| `agio-investigation` | Python FastAPI service. `README.md`: consumes RabbitMQ events, pulls evidence from Laravel's internal read-only API, own DB `agio_investigation` | Never mutates financial state (INV-AGIO-1). |
| `agio-sentinel` | TS serverless (`serverless.yml`, DynamoDB, SQS, EventBridge); `tasks.md` M04 says it receives outbox events from PaymentExchange | How Laravel feeds it is **NOT TRACED** in this repo. |
| CI/CD | `.github/workflows/deploy.yml` only: on push to `main`, SSH deploy, `git reset --hard origin/main`, `docker compose build --no-cache app`, `php artisan migrate --force`, `config:cache`, `route:cache` | **No test or lint workflow exists.** Migrations run automatically on every deploy. |
| Makefile | targets `up`, `migrate`, `test`, `lint`, `format`, `health`, etc. | Recipes not opened. |

---

## 2. Existing ChangeNOW adapter, auth, config, retry, timeout, errors (Q2)

File: `app/Exchange/Providers/ChangeNowProvider.php` (class `ChangeNowProvider implements LiquidityProviderInterface`, `IDENTIFIER = 'changenow'`).

- **Base URL / endpoints (hard-coded const `BASE_URL = 'https://api.changenow.io/v2'`):** `GET /exchange/estimated-amount`, `POST /exchange`, `GET /exchange/by-id`, `GET /exchange/currencies`. No `/private-transfer` path exists in code.
- **Auth:** header `x-changenow-api-key` from `config('providers.changenow.api_key')`; missing key throws `ProviderFatalException`.
- **Config (`config/providers.php`, `changenow` block):** `enabled` (`CHANGENOW_ENABLED`), `api_key`, `webhook_secret`, `webhook_header` (`X-Signature`), `webhook_algo` (`hmac_sha256`), `fixed_rate` (`CHANGENOW_FIXED_RATE`), `quote_ttl_seconds` (30), `timeout_ms` (10000), `max_unsettled`, `capabilities.{lookup_by_client_reference, webhooks_enabled, fixed_rate_supported}`. Local `.env` presence only (not values): `CHANGENOW_ENABLED`, `CHANGENOW_API_KEY`, `CHANGENOW_FIXED_RATE`, `CHANGENOW_QUOTE_TTL`, `CHANGENOW_MAX_UNSETTLED_EXPOSURE` are set; `CHANGENOW_WEBHOOK_SECRET` is empty.
- **Timeout:** `Http::withHeaders(...)->timeout(timeout_ms/1000)`. No `connectTimeout`.
- **Retry:** none in the adapter. `ProviderHttpClient` and `RetryPolicy` (`app/Services/Providers/`) implement full-jitter backoff, 429 `Retry-After` handling, and a non-idempotent operation list (`createExecution`, `createTransaction`, `cancelExecution`, `requestCancellation`, `lockQuote`), but no production class references `ProviderHttpClient` (search of `app/` finds only its own file and docblocks; `ProviderExecutionGuardTest`/`HttpFaultTest` mention it). So the "resilient" client is built but not wired to any adapter.
- **Errors:** `assertSuccess()`: connection error -> `ProviderException`; 4xx except 429 -> `ProviderFatalException`; 429 and 5xx -> `ProviderException`. Exceptions in `app/Exceptions/Provider*.php`.
- **Status map (swap flow only):** `ChangeNowProvider::PROVIDER_STATUS_MAP`: `new|waiting|confirming|exchanging|verifying -> pending`, `sending -> settlement_pending`, `finished -> completed`, `failed|refunded|expired -> failed`, `cancelled -> cancelled`. These are the **swap** API statuses. Do not assume Private Transfers uses the same set.
- **Cancel:** `cancelExecution` returns `cancelled=false` and logs; the code comment says ChangeNOW has no public cancel API (for swaps).
- **Logging gaps relevant to privacy:** `ProvisionDepositAddress` logs the deposit address (`address={$depositAddress}`); `ProviderExecution.raw_response` stores the provider response; `ProviderApiLogger` -> `ProviderResponseRedactor` redacts keys/headers named like api keys/tokens/secrets but its key lists (`SENSITIVE_BODY_KEYS`, `SENSITIVE_URL_PARAMS`) contain **no address keys**, so `address`, `refundAddress`, payout addresses would be stored in `provider_api_logs.request_body_redacted`/`response_body_redacted`.
- **Shared circuit breaker:** `LiquidityProvider::recordFailure()` (`app/Models/LiquidityProvider.php`) increments `consecutive_failures` and opens `circuit_open` at `providers.circuit_breaker.failure_threshold` (default 5). `Order`-flow routability (`isRoutable`, `scopeRoutable`) reads that row. If Private Send reported failures through this model it could take ChangeNOW out of routing for Guest Exchange.

## 3. Provider abstraction (Q3)

- `app/Contracts/LiquidityProviderInterface.php`: `identifier, getCurrencies, getPairs, getQuote(array), lockQuote, createExecution(Order), getExecutionStatus, getDepositInstructions(Order), getSettlementStatus, cancelExecution, isAvailable, findExecutionByClientReference, supportsClientReferenceLookup`. Implementations: `ChangeNowProvider`, `SimpleSwapProvider`, `ChangellyProvider`, `FixedFloatProvider`, `SandboxProvider` (all in `app/Exchange/Providers/`).
- `app/Exchange/ProviderAdapterFactory.php`: static `ADAPTERS` map identifier -> class; `makeForProvider(LiquidityProvider)` requires `status in (approved, production)`; sandbox refused in production.
- `app/Exchange/LiquidityRouter.php`, `QuoteEngine.php`, `ProviderCapabilityRegistry.php`: routing, circuit checks, exposure limits (`withinExposureLimit`), execution (`executeOrder`), status sync (`syncExecutionStatus`).
- `app/Services/Providers/Contracts/ProviderAdapterInterface.php` (M06 contract with `createQuote/getQuote/createTransaction/getTransaction/verifyTransaction/getSettlementStatus/requestCancellation`, returns `App\DTOs\ProviderResponse`): **no class implements it** (search of `app/` for `implements ProviderAdapterInterface` finds none; `LiquidityProviderSource` mentions it in a TODO).
- **SimpleSwap** (`SimpleSwapProvider`): `BASE_URL https://api.simpleswap.io/v3`, `x-api-key` header plus `api_key` query param, same `Http` + `timeout_ms` approach, same exceptions.

Implication: do not add Private Send to `ADAPTERS` (that map feeds the guest/user swap path). Define a separate contract (section 15).

## 4. Exchange transaction models, statuses, transitions, event history (Q4)

- `app/Models/Order.php`: `STATUSES` (17), `TERMINAL_STATUSES = [completed, failed, refunded]`, `HOLD_STATUSES`, `MONITORABLE_STATUSES`, and the central `TRANSITIONS` map with `canTransitionTo()`. Public id = `uuid` (route key). Money columns `decimal:8` casts. `guest_token_hash` hidden.
- Statuses: `awaiting_deposit, deposit_detected, deposit_confirmed, risk_review, provider_execution_pending, provider_executed, settlement_pending, completed, failed, cancelled, refund_pending, refunded, provider_hold, amount_mismatch, reconciliation_required, payout_pending, payout_verified`. Note `failed -> refund_pending` and `cancelled -> refund_pending` are allowed, so "failed" is not strictly terminal in practice.
- `app/Services/OrderService.php::transition()`: `DB::transaction`, `Order::whereKey()->lockForUpdate()`, `canTransitionTo()` check, `OrderEvent` insert, `OutboxEvent` (`order.status_changed`) insert, all in one transaction.
- `app/Models/OrderEvent.php`: append-only enforced only by Eloquent hooks (`updating`/`deleting` throw `LogicException`); raw SQL can still alter rows. Fields: `from_status, to_status, actor_type, actor_id, reason, metadata(json)`.
- `app/Models/ProviderExecution.php` (`order_id, provider_id, provider_execution_id, status, intent_state, client_reference, raw_response, settlement_txid ...`) records provider-side executions; INV-PROV-1 columns `intent_state`/`client_reference` were added by M06 migrations (`2026_12_10_000007_add_m06_columns_to_provider_executions_table.php`).
- Polling: `Order::monitorable()` scope + `app/Jobs/SyncProviderStatuses.php` (scheduled every minute) read only `orders`. Private transfers in their own table will not be polled by it.

## 5. Quote/rate storage and expiry (Q5)

- `app/Models/Quote.php` (`quotes`): `uuid`, nullable `user_id` (migration `2026_11_14_000001_make_quotes_user_id_nullable.php`), amounts `decimal:8`, `provider_quote_id`, `selected_provider_id`, `provider_quotes_snapshot`, `status` (`pending|accepted|expired|cancelled`), `expires_at`.
- `app/Services/QuoteService.php`: `requestQuote` (TTL from `exchange.quote_ttl_seconds`/`DEFAULT_QUOTE_TTL_SECONDS`, 30s), `acceptQuote` (row `lockForUpdate`, single acceptance), `expireStaleQuotes` (bulk `UPDATE ... WHERE status='pending' AND expires_at < now()`).
- `app/Jobs/ExpireQuotes.php` runs every minute (`routes/console.php`). It only touches `quotes`.
- `app/Services/QuoteRevalidationService.php` re-checks expiry and rate tolerance (`exchange.quote_revalidation.tolerance_percent`) at order creation.
- ChangeNOW quote: `getQuote` sends `fromCurrency/toCurrency/fromAmount/flow/type` and uses `rateId` from the response as `provider_quote_id` when present, otherwise a hash. The local TTL (30s) is a config guess, not a provider-verified expiry.
- `app/Domain/Money/Fx/RateSnapshotRecorder` and `fintech.rate_snapshots.enabled` exist (flag default off).

Implication: Private Send needs its own `private_transfer_quotes` table and its own expiry job.

## 6. Guest ownership / access-token patterns (Q6, read-only)

`app/Http/Controllers/Api/Guest/GuestOrderController.php`:
- Create: possession of the ownerless quote UUID (`Quote::where('uuid')`, rejects `user_id !== null`), requires live currencies and `selected_provider_id`, kill switch `SettingService::get('guest_exchange_enabled')`, USD cap via `GuestLimitService` (`min(provider.no_kyc_limit_usd, exchange.guest_max_order_usd)`), server-derived idempotency key `'guest-'.$quote->uuid`.
- Token: `Str::random(40)` returned once, only `sha256` stored in `orders.guest_token_hash`; read/cancel via header `X-Guest-Token`; `hash_equals` with a dummy hash when the order does not exist; identical 404 for wrong token or unknown order; no listing endpoint.
- Country: `CheckJurisdiction::handleGuest` trusts `CF-IPCountry` only if `exchange.trust_country_header`; unknown country follows `exchange.guest_unknown_country_policy` (default `allow`).
- Legacy flow (`guest_exchanges`, `GuestExchangeController`, `GuestExchange` with `encrypted` cast on `national_id_number`) is separate.

Pattern to replicate (not reuse the code): high-entropy per-transfer token, store only a hash, constant-time compare, uniform 404. Guest USD caps and `no_kyc_limit_usd` come from `LiquidityProvider`, a shared table; Private Send needs its own limits config.

## 7. Authentication and authorization (Q7)

- Sanctum bearer tokens (`auth:sanctum`); optional-auth routes resolve `$request->user('sanctum')` inside the controller (see `QuoteController`, `CheckJurisdiction`).
- Admin: `EnsureUserIsAdmin` (`admin` alias; `is_admin` or Spatie role `admin|super-admin|super_admin`), plus Spatie permissions via `can:` (e.g. `view-reconciliation`, `view-monitoring`, `view-audit-log`). `app/Policies` has only `WithdrawalApprovalPolicy`; one `Gate::define` found in providers.
- Governance middleware (no-ops until `fintech.governance.enforce`): `governed.can`, `step-up`.
- Internal service API: `VerifyInternalServiceToken` (`auth.internal`; Sanctum token with ability `service:internal`) and the `investigation.*` middleware set under `routes/api.php` `internal/investigation/v1`.
- 2FA: `TwoFactorController`, `StepUpAuthMiddleware`.

## 8. API versioning, validation, resources, rate limiting, idempotency (Q8)

- Prefix `routes/api.php`: `Route::prefix('v1')->middleware(['throttle:api'])`; inner group `api.maintenance` (`CheckMaintenanceMode`); public / `auth:sanctum` / `admin` sub-groups; guests under `guest/...`.
- Global `api` group middleware (`bootstrap/app.php`): `RequestMetrics`, `RequestId`, `RestrictInvestigationTokenScope` (prepended), `LogContext`, `DbReplicaLogger` (appended). JSON errors for `api/*`.
- Validation: inline `$request->validate([...])` in controllers (e.g. `GuestOrderController::store`); only 4 files under `app/Http/Requests`.
- Resources: `app/Http/Resources` (36 files), e.g. `OrderResource` reused by guest and user endpoints.
- Named limiters (`AppServiceProvider::boot`): `api` (600/min user, 120/min IP), `ref-data`, `quotes` (30/min user, 10/min IP), `auth`, `guest-order-create` (10/hour/IP), `guest-order-read` (120/min/IP), `guest-exchange` (20/hour/IP), `admin`, `sse`, `tatum-webhook`, `2fa-verify`, `investigation`.
- Idempotency: (a) `IdempotencyKey` (`idempotency` alias; cache-based; header `X-Idempotency-Key`; keyed by `$request->user()->id` so it **fails for guests**; Redis is `allkeys-lru`, so keys can be evicted, audit finding H-9); (b) `IdempotencyMiddleware` + `IdempotencyService` (`fintech.idempotency` alias; DB-backed; flag `fintech.idempotency.enabled` default false; also dereferences `Auth::user()`); (c) order-level DB key `orders.idempotency_key` (guest: `guest-{quote uuid}`).
- Jurisdiction middleware: `CheckJurisdiction` takes a product parameter (`jurisdiction:<product>`, default `exchange`).

## 9. PostgreSQL migration and model conventions (Q9)

- ~116 migrations in `database/migrations`, date-prefixed; Schema Builder for 2026 migrations, raw `DB::unprepared` SQL (pgsql only, guarded by `DB::getDriverName()`) for the 2027 fintech tables (`2027_04_01_000001_create_guest_review_case_tables.php`).
- IDs: `bigint` PK (`$table->id()` / `bigserial`) plus a public `uuid` column (`orders`, `quotes`, `guest_review_cases`); route key is `uuid` (`Order::getRouteKeyName`). ULID is not used for these entities. `webhook_events`, `outbox_events` use `event_id` UUIDs.
- Money: legacy `decimal(30,8)` (`orders`, `blockchain_payouts`); newer `numeric(38,18)` (`guest_review_cases.refund_amount`). Model casts `decimal:8`. Helper value objects exist: `app/Domain/Money/{Money,DecimalString,AssetId,RoundingPolicy}`; bcmath is used in adapters.
- Timestamps: `timestamps()` (timestamp) in older tables; `timestamptz` in 2027 tables. `now()` app side.
- Append-only: Eloquent hooks (`OrderEvent`) and, stronger, a PG trigger function (`guest_review_append_only()` raising `P0001`) in the guest-review migration.
- Encryption: `encrypted` cast on `GuestExchange.national_id_number`, `UserTwoFactor.secret`. Address handling precedent: keyed hash (`char(64)`) plus `last4` (`guest_review_cases.refund_destination_hash/last4`), and `ScreeningSubject->addressHash` using `fintech.monitoring.hash_key`.
- Foreign keys: used (`orders.user_id`, `quote_id`, currency/network FKs). Ledger references use `(reference_type, reference_id)` with a config whitelist instead of FKs.
- Down-migration safety: guest-review migration's `down()` refuses to run when rows exist.
- Models for domain modules live beside the domain (`app/Domain/GuestReview/Models/*`).

## 10. RabbitMQ, outbox, consumers (Q10)

- Config `config/rabbitmq.php`: vhost `agio`, exchange `agio.events` (topic), `agio.dlx` (direct), `agio.retry` (topic), queues `agio.investigation` (bound `#`, DLX = `agio.dlx`), `agio.dead_letters` (bound `#` on dlx), `agio.retry.60s` (TTL 60000 -> back to `agio.events`). Topology is declared in code by `app/Services/OutboxPublisherService.php::declareTopology()` on each connect.
- Publisher: `OutboxPublisherService::publish/publishBatch`; routing key = envelope `event_type`; persistent delivery; publisher confirms; `message_id = event_id`.
- Relay: `app/Console/Commands/PublishOutboxEvents.php` (`app:publish-outbox-events`, every minute, `withoutOverlapping`): `FOR UPDATE SKIP LOCKED` batch of `config('outbox.relay.batch_size')=100`, marks `PUBLISHED`, per-row retry with `attempts`/`retry_count`, `MAX_ATTEMPTS = 5`, dead-lettering to status `DEAD` plus `system.dead_letter_detected` event, `OperatorAlert` on capped rows. Commands `fintech:outbox-status`, `fintech:detect-stuck-outbox`, `ReplayOutboxEvents` exist.
- Outbox table (`OutboxEvent` fillable): `event_id, event_type, aggregate_type, aggregate_id, schema_version, correlation_id, causation_id, payload, status, retry_count, max_retries, last_error, scheduled_at, published_at, replay_of, attempts`.
- Envelope: `OutboxEventFactory::envelope(...)` (`event_id, event_type, event_version, occurred_at, producer, correlation_id, causation_id, entity{type,id}, data`). Some writers still emit "legacy_raw" payloads (`config/investigation_events.php`).
- Schema registry: `config/outbox_schemas.php` + `app/Services/Outbox/EventSchemaRegistry.php` (event types and compatible versions). Consumer dedupe helper: `ConsumerIdempotencyGuard` (`processed_outbox_events`, unique `(event_id, consumer_name)`).
- Consumers: **no Laravel RabbitMQ consumer exists**; `agio-investigation` is the consumer. `config/investigation_events.php` documents a dedicated `agio.investigation.events.v1` queue, but that file says nothing reads it at runtime. The existing `agio.investigation` queue is bound to `#`, so **every** event type published to `agio.events` reaches it, including any new `private_transfer.*` events.
- Guest filter in contract: consumers drop `order.*` messages with null `user_id`; `excluded_event_types` lists personal-data events not to publish.

## 11. Ledger: exact current accounting treatment (Q11)

Two engines coexist (`docs/fintech/FINTECH_ENGINEERING_AUDIT.md` section 1):

**A. Legacy `app/Services/LedgerService.php` (live, best effort)**
- `post(referenceType, referenceId, ..., lines)`: balanced journal in `DB::transaction`, rows in `journal_entries` / `ledger_postings`; account helpers `customerAssetAccount`, `platformTreasuryAccount`, `feeRevenueAccount`, `providerReceivableAccount(providerId, currencyId)`, `suspenseAccount`, `refundLiabilityAccount`; `placeHold/releaseHold/consumeHold` for `balance_holds`; `reverse`, `verifyGlobalBalance`.
- Called from `OrderService::markDepositConfirmed` (`recordOrderSellLeg`: DR customer asset, CR fee revenue and CR provider receivable) and `OrderService::complete` (`recordOrderBuyLeg`: DR provider receivable, CR customer asset). Both are wrapped in `try/catch` that only logs failures, so a ledger failure does not roll back the order. **Guest orders (`user_id` null) skip both legs** ("non-custodial provider flow, no customer ledger account").
- `WalletLedgerService` mirrors wallet movements into the ledger (failures logged, not rolled back).

**B. v2 `app/Domain/Ledger/LedgerPostingService.php` (shadow)**
- Docblock: "Not called by any live flow." Entry points `post`, `reverse`, `correct`, `adjustDifference`; every call runs `LedgerFlags::assertEnabled()` (`fintech.ledger.enabled`, default false), validates the reference, idempotency key with content hash, locks (original journal, open period `FOR SHARE`, accounts ascending by id), per-asset balance and non-negative checks, `pending -> posted` via DB trigger, audit evidence and outbox event.
- Guest protection: `validateReference` throws `GuestFlowNotPostableException` for any reference type containing "guest" or an `orders` row with `user_id` null. Reference types are whitelisted in `config/fintech.php` `ledger.reference_types` (`deposit_request, withdraw_request, order, provider_execution, opening_balance, asset_reclass, adjustment, fx_conversion, ledger_period`). No `private_transfer` entry.
- Chart of accounts and mappings are `PROPOSED`, synced as `enabled=false` until a human enables them (`config/fintech.php` comments: pending owner, accountant G1/Q32 and independent review G2).
- Holds: `HoldService` / `balance_holds` are off-ledger reservations tied to wallets (INV-HOLD-1). They do not apply to an external-wallet deposit.
- Reconciliation: `app/Services/Reconciliation/*` (sources include `LedgerSource`, `ProviderApiLogSource`, `WebhookEventSource`, `GuestOrderSource`; `LiquidityProviderSource` is an unimplemented TODO), `ReconciliationService`, `SwapReconciliationService`, `RunSwapReconciliation` job, `ReconciliationCase` model, `fintech:reconcile` commands (flag `fintech.reconciliation.enabled`, default false). `SeverityClassifier` has guest rules (`guest_completed_without_payout`).

**Documented intended accounting for Private Send (proposal, needs accountant sign-off, not implemented):**
1. Funding is an external on-chain deposit straight to a provider-generated address. AGIO never credits a customer balance, so there is no `USER_LIABILITY`/customer-asset movement and no hold or reserve.
2. First release posts **no** journal entries. State and evidence live in `private_transfers` and `private_transfer_events`.
3. If AGIO earns a margin or revenue share from ChangeNOW, recognition (account, timing, asset, who approves) is an open accounting question; do not invent a `FEE_REVENUE` posting rule. When approved, post at settlement, once, through the approved ledger entry point, with a deterministic idempotency key per transfer and a whitelisted reference type added by an owner-approved change.
4. Guests can never be ledger-posted (INV-GUEST-1 covers references containing "guest" and null-user orders). A `private_transfer` reference with a null user would not trip those string checks, so a guest posting rule would need an explicit, owner-approved decision rather than falling through.

## 12. Compliance, sanctions, AML, fraud, jurisdiction (Q12)

| Control | Where | Actual state |
|---|---|---|
| Jurisdiction rules | `JurisdictionService`, `jurisdiction_rules` table, `CheckJurisdiction` (`jurisdiction[:product]`) on `quotes`, `guest/orders`, `orders`, `swap/quote` | Working. Most-specific rule wins; **no matching rule means deny** (`checkCountry`). Guest country requires `TRUST_COUNTRY_HEADER=true`; otherwise unknown country is allowed (default policy `allow`). Rules for a `private_transfer` product do not exist yet. |
| Sanctions (monitoring) | `SanctionsScreeningInterface`, bound in `MonitoringServiceProvider`; default `NullSanctionsScreening` | No screening. The class comment says so explicitly. `fintech.monitoring.sanctions.provider = 'null'`. Result is "recorded for human review only". |
| Fail-closed gate | `app/Domain/Compliance/ScreeningGate.php`, `OrderScreeningPause` (used in `ProvisionDepositAddress` for **guest orders only**) | Off: `fintech.compliance.fail_closed.enabled=false`, `sanctions.required_products=[]`. When required, the null driver yields `PAUSE_SCREENING_UNAVAILABLE`. Only `PRODUCT_GUEST_ORDER = 'guest_order'` is defined. |
| KYC/AML stub | `app/Services/ScreeningService.php` | `internal_stub` results; `screenWalletAddress` logs the full address. Used by `ProcessKycDocument` and an admin endpoint. |
| Monitoring rules | `app/Domain/Monitoring/*`, `fintech.monitoring.rules` (velocity, address reuse, cancel, stall, jurisdiction, sanctions) | Shadow, detect-only, `fintech.monitoring.enabled=false`; jurisdiction policy empty. |
| Fraud / geo | `FraudSignalProviderInterface` -> `NullFraudSignalProvider`; `GeoLocationProviderInterface` -> `NullGeoLocationProvider` | Null drivers. |
| Readiness | `fintech.compliance.readiness_required`, `fintech:compliance-integrations-status` command, `GuestReviewReadiness`/`GuestReviewBootGuard` (warn only) | Pattern for a Private Send readiness guard. |
| Manual review | `OrderManualReviewService` + `Domain/GuestReview` (guest orders; flag-gated) | Guest-specific. Not reusable for private transfers without touching guest code. |
| Limits | `exchange.max_order_amount`, `max_daily_volume`, `max_customer_exposure`; guest cap `GuestLimitService` | Swap-specific. |

Conclusion: the repo has plumbing but **no operational sanctions/AML/fraud control** for a new product. `docs/fintech/COMPLIANCE_INTEGRATIONS.md` (design) is referenced by code; I did not read it.

## 13. Provider status polling and webhook verification (Q13)

- Polling: `SyncProviderStatuses` (`routes/console.php`, every minute, `withoutOverlapping`), `DetectStuckSwaps` (5 min), `RunSwapReconciliation` (5 min), `ReconcileProviderExecution` job (INV-PROV-1 path using `findExecutionByClientReference`).
- Webhook route: `POST /api/v1/webhooks/providers/{provider}` -> `WebhookController::receive` guarded by `VerifyProviderWebhook` (`webhook.provider`): active `LiquidityProvider` row required, optional IP allowlist (`providers.ip_allowlist.enabled` default false), HMAC-SHA256 or RSA signature with per-provider header, 300s timestamp tolerance, raw body persisted in `webhook_events` with unique `(provider_id, provider_event_id)` (pre-check, not catch), then `ProcessWebhookEvent` job. `ProcessWebhookEvent` resolves `ProviderExecution`/`Order` by `provider_execution_id`, `deposit_address` or `order_id`; an unknown id is marked ignored, an unmatched deposit goes to `unmatched_deposits`.
- Tatum: `POST /api/v1/webhooks/tatum/{network}` with `webhook.timestamp`, `webhook.ip_allowlist:tatum` and HMAC check in `TatumWebhookController`; `BlockchainScannerManager`, `ScanPendingBlockchainDeposits` and `ReconcileBlockchainDeposits` jobs provide on-chain deposit detection for the swap flow.
- ChangeNOW webhooks: `providers.changenow.capabilities.webhooks_enabled` is env-driven (default false) and `CHANGENOW_WEBHOOK_SECRET` is empty locally. Whether ChangeNOW offers signed webhooks for Private Transfers is **UNVERIFIED**.

Implication: do not reuse `webhooks/providers/changenow` for private transfers. It would be matched against the swap `ProviderExecution`/`Order` tables, and `VerifyProviderWebhook` is tied to the shared `liquidity_providers` row. Start with polling only.

## 14. Audit, secrets, observability, alerting (Q14)

- Financial audit: `app/Domain/Audit/FinancialAuditWriter` (hash-chained `financial_audit_entries`, advisory lock per stream, fail-closed with `AuditUnavailableException` when `fintech.audit.enabled`; flag default false), `FinancialAuditRedactionService`, Observers for assets/rates/deposits/withdrawals. Spatie activitylog is on `User` (audit finding H-12: PII/credential logging risk).
- Secrets: env -> `config/*.php`; `.env.docker` and `docs/security_issues.md` are tracked in git and `docker-compose.yml` has literal DB passwords (audit finding H-11). Production `.env` is written from a GitHub secret by `deploy.yml`. Provider key redaction: `ProviderResponseRedactor`.
- Logging: JSON logs to stderr via supervisor -> Promtail/Loki (`.docker/monitoring`); `RequestId`, `LogContext` middlewares; Sentry (`sentry-laravel`).
- Metrics: `spatie/laravel-prometheus`, `app/Metrics/AppMetricsCollector.php` (orders by status/provider, quotes by status...). Grafana dashboards/alerts in `.docker/monitoring/grafana`.
- Alerts: `app/Services/OperatorAlert.php` (log + Slack webhook if configured + Sentry, with 5-minute dedup); `HealthController` (`/api/v1/health`: DB, Redis, queue, provider circuit states).
- Admin visibility: admin routes for `webhook-events`, `reconciliation*`, `monitoring`, `audit-log`, `ledger`.
- Investigation read API: `routes/api.php` `internal/investigation/v1` (`InternalInvestigationController`, `GuestExclusion` filters rows tied to guest orders).

## 15. Tests, CI, deployment, feature flags (Q15)

- Tests: PHPUnit 12 (`phpunit.xml`; suites Unit and Feature; Feature excludes `tests/Feature/Ledger/Concurrency`). Env forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`, no log/Slack. Feature tests use `DatabaseTransactions`; provider tests use `Http::fake()` (`tests/Unit/ChangeNowProviderTest.php`). `#[Group('...')]` attributes for milestones. Counts: `tests/Feature` 184 files, `tests/Unit` 36, `tests/stress` 11. Frontend: Jest (`frontend/__tests__`), ESLint via `next lint`.
- Guest regression suite (must stay green): `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/GuestExchange/*` (e.g. `GuestGovernanceIsolationTest`, `GuestWalletHardeningIsolationTest`), `tests/Feature/Ledger/GuestRegressionTest.php`, `tests/Feature/Phase2b2/GuestHoldIsolationTest.php`, `tests/Feature/GuestReview/*`, `tests/Feature/GuestLegacySunset/*`.
- Lint/format: `laravel/pint` (`make lint`, `make format`). Pint was run in prior milestones (`closeout-postpint-rerun.txt`).
- Deployment: see section 1 (push to `main` runs migrations with `--force`; no test gate). A Private Send migration therefore ships to production on the next deploy of `main`.
- Feature flags: env/config booleans (`config/fintech.php`: ledger, audit, idempotency, holds, reconciliation, monitoring, compliance.fail_closed, `guest.manual_review`), DB settings via `SettingService` (`guest_exchange_enabled`, public settings), per-provider `liquidity_providers.active/status`, `CheckMaintenanceMode`. Convention: every new financial feature defaults OFF and is shadow-first.

## 16. Existing references to private transfer / private send (Q16)

None (see section 0, item 1). `GuestExclusion`/`GuestFlowNotPostableException` match strings containing `guest` only; a new reference type named `private_transfer` would not match them.

## 17. Files that could affect Guest Exchange (avoid) and reusable components (Q17)

### 17.1 Protected: do not modify (from `docs/fintech/FINTECH_ENGINEERING_AUDIT.md` 0.1 plus code reading)

- **Guest feature A (legacy):** `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, `app/Http/Middleware/DeprecateLegacyGuestExchange.php`, `exchange_requests`, `Admin/KycController::guestDocuments`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`.
- **Guest feature B (live orders):** `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, `app/Services/OrderManualReviewService.php`, `app/Domain/GuestReview/*`, migration `2026_11_20_000001_add_guest_support_to_orders_table.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `tests/Feature/GuestLiveOrderTest.php`.
- **Shared with guests (any change must be behaviour-preserving or needs owner authorization GX-1..GX-5):** `app/Services/OrderService.php`, `app/Jobs/ProvisionDepositAddress.php`, `app/Exchange/LiquidityRouter.php`, `app/Exchange/ProviderAdapterFactory.php`, `app/Exchange/Providers/*` (incl. `ChangeNowProvider`), `app/Services/QuoteService.php`, `app/Services/FeeCalculator.php`, `app/Http/Middleware/CheckJurisdiction.php`, `app/Services/JurisdictionService.php` (shared rules table), `app/Models/{Order,OrderEvent,Quote,ProviderExecution,LiquidityProvider,Currency}`, the `orders`, `quotes`, `order_events`, `provider_executions`, `liquidity_providers`, `webhook_events` tables, `app/Http/Controllers/Api/WebhookController.php`, `app/Http/Middleware/VerifyProviderWebhook.php`, `app/Jobs/{SyncProviderStatuses,ProcessWebhookEvent,ExpireQuotes}.php`, `app/Services/OutboxEventFactory.php`, `PublishOutboxEvents`, `OutboxPublisherService`, `config/providers.php`, `config/exchange.php`, `config/outbox_schemas.php`, `config/investigation_events.php`.
- **Shared infra files where an additive edit is possible but should be avoided or reviewed:** `routes/api.php` (holds the guest routes), `app/Providers/AppServiceProvider.php` (rate limiters), `bootstrap/app.php` (middleware aliases), `routes/console.php` (schedule), `config/fintech.php`, `config/rabbitmq.php`, `ProviderResponseRedactor`.

### 17.2 Reusable without changing behaviour

| Reuse | How | Condition |
|---|---|---|
| `config('providers.changenow.api_key')`, `timeout_ms` | Read-only config access from a new adapter | Do not edit `config/providers.php`; add a new `config/private_transfers.php`. |
| `Illuminate\Support\Facades\Http` + patterns from `ProviderHttpClient`/`RetryPolicy` | New adapter can call `ProviderHttpClient` (never wired before, so no guest impact) with operations named so `RetryPolicy` treats create as non-idempotent | Add new operation names via subclass/composition, not by editing `RetryPolicy`. |
| `ProviderException`, `ProviderFatalException`, `ProviderExecutionAmbiguousException` | Exception taxonomy | Read-only reuse. |
| `App\Domain\Money\{Money,DecimalString,AssetId}` | Exact decimal math | Read-only reuse. |
| `JurisdictionService` + `CheckJurisdiction` with `jurisdiction:private_transfer` | New `jurisdiction_rules` rows for product `private_transfer`; default-deny when absent | Data-only addition; confirm compliance owns the rule rows. |
| `ScreeningGate` / `SanctionsScreeningInterface` | New product constant evaluated by new service | Class is `final` with a `PRODUCT_GUEST_ORDER` const; add a call from new code, no edit to the class. |
| `FinancialAuditWriter`, `FinancialAuditEntry` | Audit evidence (no PII in `afterState`) | Flag `fintech.audit.enabled` governs. |
| Outbox: `OutboxEvent::create` + new envelope builder | Event publishing in same DB transaction | New builder class; register new types in a new schema file/entry (`config/outbox_schemas.php` is shared, see risks). |
| `OperatorAlert`, `Log`, Sentry, Prometheus collector pattern | Alerts and metrics | New collector, do not edit `AppMetricsCollector` unless reviewed. |
| `ConsumerIdempotencyGuard` | Dedupe for any future consumer | Read-only reuse. |
| Spatie permissions + `can:` gates | New permissions (`view-private-transfers` etc.) via a new seeder | Do not edit `RolesAndPermissionsSeeder` in place without review. |
| `hash_equals`/sha256 token pattern, keyed hash + last4 for addresses | Copy the pattern into new classes | No shared code touched. |
| Pgsql append-only trigger pattern | New function `private_transfer_append_only()` | Do not reuse `guest_review_append_only()` (guest-owned). |
| Next.js: `frontend/lib/api/http.ts`, react-query, zustand | New `frontend/app/(app)/private-send`, `(marketing)` pages, `frontend/lib/privateTransfers/*` | Do not edit guest hooks/stores. |

---

## 18. Sequence diagrams (existing flows)

### 18.1 Swap order: quote -> create -> status -> ledger (registered user path; guest differs where marked)

```mermaid
sequenceDiagram
    autonumber
    participant C as Client
    participant API as routes/api.php (jurisdiction, throttle)
    participant QS as QuoteService / LiquidityRouter
    participant OS as OrderService
    participant J as ProvisionDepositAddress (dispatch_sync)
    participant CN as ChangeNowProvider (api.changenow.io/v2)
    participant DB as PostgreSQL
    participant OB as outbox_events
    participant SY as SyncProviderStatuses (every minute)
    participant LG as LedgerService (legacy)

    C->>API: POST /v1/quotes
    API->>QS: requestQuote (status pending, expires_at +30s)
    QS->>CN: GET /exchange/estimated-amount
    QS->>DB: insert quotes
    C->>API: accept quote / POST /v1/orders (or POST /v1/guest/orders)
    API->>OS: createFromQuote (revalidate quote)
    OS->>DB: tx: insert orders + order_events + outbox order.created
    OS->>J: dispatch_sync(order id)
    J->>CN: POST /exchange (createExecution, not retried)
    J->>CN: GET /exchange/by-id (payinAddress)
    J->>DB: orders.deposit_address, provider_executions
    Note over J,DB: Provider create happens before durable intent row (audit H-8)
    C-->>C: sends funds on-chain to deposit_address
    DB-->>OS: Tatum webhook / scanner -> markDepositDetected / markDepositConfirmed
    OS->>DB: transition(): lock order, canTransitionTo, order_events, outbox order.status_changed
    OS->>LG: recordOrderSellLeg (user_id set only; guest skipped; failure only logged)
    SY->>CN: GET /exchange/by-id (monitorable orders)
    SY->>OS: provider_executed / settlement_pending / payout_pending ...
    OS->>OS: payout verification (VerifyPayout, PayoutVerificationService: NOT TRACED)
    OS->>DB: complete(): status completed
    OS->>LG: recordOrderBuyLeg (user_id set only)
```

### 18.2 Event publication

```mermaid
sequenceDiagram
    participant S as Service (inside DB tx)
    participant OB as outbox_events
    participant R as PublishOutboxEvents (scheduled, every minute)
    participant MQ as RabbitMQ agio.events (topic)
    participant Q as agio.investigation (bind #)
    participant INV as agio-investigation (Python)
    S->>OB: insert event (same tx as business change)
    R->>OB: SELECT ... FOR UPDATE SKIP LOCKED (batch 100)
    R->>MQ: publishBatch (confirms), routing key = event_type
    MQ->>Q: every event (binding #)
    Q->>INV: consume (dedupe on event_id; drops guest order.* with null user_id)
    R->>OB: mark PUBLISHED, or attempts+1 / DEAD + system.dead_letter_detected
```

---

## 19. Reusable components, isolation, risks, gaps

### 19.1 Reusable (summary): see 17.2.

### 19.2 Must stay isolated
- `quotes`, `orders`, `order_events`, `provider_executions`, `webhook_events`, `liquidity_providers` tables and their jobs: Private Send must have its own tables, jobs, and polling.
- Circuit breaker state on `liquidity_providers` (`recordFailure/recordSuccess`): Private Send must not call these.
- `webhooks/providers/{provider}` route and `VerifyProviderWebhook`.
- `ProviderAdapterFactory::ADAPTERS`, `LiquidityRouter`, `QuoteEngine`: no Private Send registration.
- Ledger whitelists (`fintech.ledger.reference_types`) and chart of accounts: no change without owner and accountant approval.
- `GuestExclusion` and the investigation internal API: Private Send data must not be exposed there until explicitly designed.

### 19.3 Risks and conflicts

| # | Risk | Evidence | Mitigation |
|---|---|---|---|
| R1 | Guest quote consumption: any ownerless `quotes` row for live pairs is accepted by `GuestOrderController::store` | `app/Http/Controllers/Api/Guest/GuestOrderController.php` | Separate `private_transfer_quotes` table. |
| R2 | Circuit-breaker coupling opens ChangeNOW for guests | `LiquidityProvider::recordFailure` | Private Send keeps its own failure counters and alerts. |
| R3 | `ExpireQuotes` / `SyncProviderStatuses` scope only swap tables; stuck private transfers would be invisible | `routes/console.php`, `Order::monitorable` | New scheduled sync and expiry jobs; new stuck-transfer detector. |
| R4 | RabbitMQ binding `#` forwards every new event type to the investigation queue; the investigation consumer behaviour for unknown types was not verified (no explicit handling found by search) | `config/rabbitmq.php`, `OutboxPublisherService::declareTopology` | Publish no recipient addresses or guest identifiers; use opaque ids; coordinate with investigation repo before enabling events. |
| R5 | Recipient/payout addresses in logs and DB JSON (`ProvisionDepositAddress` log line, `ScreeningService::screenWalletAddress` log, `provider_api_logs`, `provider_executions.raw_response`, `OrderEvent.metadata`) | files cited in section 2 | New redactor with address keys, never log addresses, store keyed hash + last4 plus encrypted full value only if provider contract requires it. |
| R6 | Compliance controls are null/stub; privacy routing amplifies AML exposure | section 12 | Block go-live behind readiness guard and counsel sign-off. |
| R7 | Idempotency middlewares need an authenticated user | `IdempotencyKey`, `IdempotencyMiddleware` | DB unique constraints keyed on quote id and server-derived keys; accept client key only as an additional unique `(owner_scope, key)`. |
| R8 | Non-idempotent create before durable state (H-8) | `ProvisionDepositAddress`, audit finding H-8 | Persist intent row (`CREATING`, client reference) and commit first; ambiguous outcomes go to reconciliation, never blind retry (INV-PROV-1). |
| R9 | Migrations auto-run on push to `main`, no test gate | `.github/workflows/deploy.yml` | Additive, reversible migrations; ship behind flag OFF; add CI test job (separate ask). |
| R10 | Redis `allkeys-lru` can evict queue/idempotency keys | `docker-compose.yml` (redis command), finding H-9 | Do not depend on Redis for correctness; DB is the source of truth. |
| R11 | Outbox relay is at-least-once with ~60s latency floor; consumers must dedupe on `event_id` | `PublishOutboxEvents` | Events are informational only. |
| R12 | Shared config files (`config/outbox_schemas.php`, `config/fintech.php`, `routes/api.php`, `AppServiceProvider`) are protected-adjacent; edits trigger review burden | section 17.1 | Prefer new files and a new service provider; any shared edit listed explicitly for owner approval. |
| R13 | Existing ChangeNOW `fixed_rate`/`flow` options are swap parameters | `ChangeNowProvider` | Do not carry over; follow only verified Private Transfers contract. |
| R14 | Frontend routing under `(marketing)` includes guest wizard; shared layout/nav edits could change guest UX | `frontend/app/(marketing)` | Add separate routes; avoid editing guest components. |
| R15 | `GuestExclusion` only protects the investigation API for `orders`-based guests; private-transfer guests (null `user_id`) are outside that exclusion | `app/Domain/Investigation/GuestExclusion.php` | Decide explicitly whether private-transfer guest data may ever reach investigation; default no. |
| R16 | Regulatory/commercial: ChangeNOW agreement may restrict guest use, jurisdictions, or privacy-product marketing | Unknown | Section 21 questions; owner/counsel review. |

### 19.4 Missing information (open questions, not assumptions)
1. Private Transfers activation for AGIO's key; supported assets/networks; contract (paths, fields, statuses, errors); limits; quote/`rateId` expiry; pay-in address validity; under/over-payment; refund/failed-payout handling; polling guidance; webhook existence and signing; sandbox. All **UNVERIFIED**.
2. Whether `ChangeNOW` charges/shares revenue on Private Transfers and how AGIO should book it (accountant decision).
3. Counsel position on guest access to a privacy-enhancing product, jurisdiction allow-list, and which sanctions vendor/driver will be used (`ScreeningGate` required products).
4. Production environment values (`CHANGENOW_*`, `TRUST_COUNTRY_HEADER`, `QUEUE_CONNECTION`, `FINTECH_*` flags). I only inspected the local `.env` presence of `CHANGENOW_*` keys.
5. How the investigation consumer and `agio-sentinel` handle unknown event types (code not traced).
6. Contents of `docs/fintech/COMPLIANCE_INTEGRATIONS.md`, `DOUBLE_ENTRY_LEDGER.md` (read only via grep), `EVENT_CONTRACTS.md`.
7. Payout verification flow (`VerifyPayout`, `PayoutVerificationService`) and `ExecuteProviderOrder`: not traced.
8. Real contents of the `liquidity_providers` row for ChangeNOW (no DB access was used).

---

## 20. Proposed files to add or modify (high level, no code)

**Add (new, isolated):**
- `app/Domain/PrivateTransfer/` : `Contracts/PrivateTransferProviderInterface`, `Providers/ChangeNowPrivateTransferProvider`, `PrivateTransferQuoteService`, `PrivateTransferService` (create, intent-first), `PrivateTransferStateMachine` (central transition map), `PrivateTransferStatusSynchronizer`, `PrivateTransferAccessTokenService` (guest token hash), `PrivateTransferComplianceGate` (jurisdiction + `ScreeningGate`, fail closed), `PrivateTransferRedactor`, `PrivateTransferEvents` (outbox envelope builder), `PrivateTransferFlags` + `PrivateTransferReadiness`/boot guard, `Models/{PrivateTransferQuote,PrivateTransfer,PrivateTransferEvent}`, exceptions.
- `app/Http/Controllers/Api/PrivateTransfer/PrivateTransferController.php`, Form Requests, `app/Http/Resources/PrivateTransfer*Resource.php` (no recipient address in responses beyond last4).
- `app/Jobs/PrivateTransfer/{SyncPrivateTransferStatuses,ExpirePrivateTransferQuotes,DetectStuckPrivateTransfers,ReconcilePrivateTransferExecution}.php` (new queue name, e.g. `private-transfers`, added to a Horizon supervisor only when approved).
- `app/Providers/PrivateTransferServiceProvider.php` (rate limiters, route file load, schedule registration) registered flag-gated like `ReconciliationServiceProvider`; `routes/private_transfers.php`.
- `config/private_transfers.php` (flag default false, provider key source `providers.changenow.api_key`, per-asset allow-list, min/max, TTLs, guest caps, polling interval).
- Migrations: three tables (below), plus DB triggers for append-only events. Additive and reversible (refuse `down()` when rows exist, as in guest review).
- Tests under `tests/Feature/PrivateTransfer/*` and `tests/Unit/PrivateTransfer/*`, including a guest-isolation test modelled on `GuestGovernanceIsolationTest`.
- Frontend: `frontend/app/(app)/private-send/*`, public quote/create page, `frontend/lib/privateTransfers/*` hooks and store (guest token in memory/session storage per existing `guestOrderStore` pattern, not shared), jest tests.
- Docs: `docs/fintech/PRIVATE_TRANSFERS.md` with the verified provider contract (Phase 1 output).

**Modify (each needs owner review; all additive):**
- `bootstrap/providers.php`: register the new provider (flag-gated).
- `config/outbox_schemas.php` and `config/investigation_events.php`: register `private_transfer.*` types only if events are approved (alternatively a new file merged by a new provider, no edit to shared files).
- `config/horizon.php`: a supervisor entry for the new queue.
- Permission seeder (new, separate seeder) for admin views.

**Do not modify:** anything in 17.1 "Protected".

## 21. Database and API design proposal (outline)

### Tables (PostgreSQL, pgsql-only migrations, bigserial `id` + public `uuid`, `timestamptz`, money `numeric(38,18)` handled as strings)
- `private_transfer_quotes`: `id, uuid, user_id NULL FK users, guest_session_hash NULL, provider, asset_code, network, recipient_asset_code, recipient_network, requested_amount, provider_send_amount, provider_receive_amount, provider_rate_id NULL, provider_quote_ref NULL, expires_at, status (active|consumed|expired|rejected), compliance_decision_ref NULL, country NULL, created_at, updated_at`. Index `(status, expires_at)`, `(user_id)`. Check: exactly one of `user_id`/`guest_session_hash` set.
- `private_transfers`: `id, uuid, user_id NULL, guest_token_hash NULL (char 64), quote_id UNIQUE FK, provider, provider_transaction_id NULL, client_reference uuid UNIQUE, intent_state (creating|created|unknown|failed_before_send), asset/network columns, send_amount, receive_amount, payin_address (encrypted cast), payin_extra_id NULL, recipient_hash char(64), recipient_last4, recipient_encrypted (only if provider contract needs resend/support), provider_status_raw, status (normalized), payin_txid NULL, payout_txid NULL, compliance_decision_ref, risk_hold bool, last_synced_at, next_sync_at, completed_at, created_at, updated_at`. Unique `(provider, provider_transaction_id)` (partial, where not null); indexes `(user_id, created_at)`, `(status, next_sync_at)`. Keyed hash uses a new key (not `fintech.monitoring.hash_key`).
- `private_transfer_events` (append-only via trigger): `id, transfer_id FK, from_status, to_status, provider_status_raw, source (internal|poll|webhook|admin), provider_event_ref NULL, payload_hash char(64), redacted_evidence jsonb NULL, occurred_at, recorded_at`. Unique `(transfer_id, payload_hash, to_status)` to dedupe repeated provider observations.
- No FK or column added to `orders`, `quotes`, `provider_executions`, `guest_*` tables.

### State machine (proposal; provider statuses must be mapped only after Phase 1 verification)
`QUOTED -> CREATING -> AWAITING_DEPOSIT -> DEPOSIT_DETECTED -> CONFIRMING -> PROCESSING -> COMPLETED`; side states `REVIEWING` (provider/compliance hold), `UNKNOWN_PROVIDER_STATE` (ambiguous create or stale status, reconciliation case), `EXPIRED`, `FAILED`, `REFUND_PENDING`, `REFUNDED`, `REJECTED`. Single transition map class, row lock + event insert in one transaction (pattern: `OrderService::transition`). `COMPLETED` only from a verified provider final status plus payout evidence rule decided in Phase 1. No automatic refund transitions until the provider refund flow is verified and accounting approves.

### API (versioned under `/api/v1`, new route file, inside `api.maintenance`)
| Route | Auth | Middleware (proposal) |
|---|---|---|
| `GET /private-transfers/assets` | public | `throttle:ref-data`, feature flag gate |
| `POST /private-transfers/quote` | public/optional Sanctum | `jurisdiction:private_transfer`, new limiter `private-transfer-quote` |
| `POST /private-transfers` | public/optional Sanctum | `jurisdiction:private_transfer`, new limiter `private-transfer-create` (strict), compliance gate, server-derived idempotency from quote id |
| `GET /private-transfers/{uuid}` | owner: Sanctum user or `X-Private-Transfer-Token` | new read limiter; uniform 404 |
| `GET /private-transfers` | `auth:sanctum` | owner scope |
| `POST /private-transfers/{uuid}/cancel` | not shipped | until provider cancel is verified |
| admin read-only list/show | `admin` + `can:view-private-transfers` | read-only; no mutate actions in v1 |

Response rules: no provider credentials, no full recipient address after creation, no claims of anonymity ("privacy-enhanced routing; does not guarantee anonymity" in UI copy and API `notice` field).

### Compliance order of operations
1. Feature flag + readiness guard. 2. `jurisdiction:private_transfer` (default-deny, rows seeded by compliance). 3. Sanctions/address screening on recipient (fail closed; null driver means no go-live). 4. Provider quote. 5. Persist quote. 6. On create: re-validate ownership, expiry, jurisdiction and screening, persist intent row, call provider once, persist result, publish opaque outbox event. 7. Hold (`REVIEWING`) never auto-releases.

## 22. Test plan
- Unit: state machine (all allowed/denied transitions, terminal states, duplicate events), adapter with `Http::fake` (success, 4xx fatal, 429, 5xx, timeout, malformed JSON, ambiguous create), redactor (no address/key in logs or `provider_api_logs`), decimal math, token hash/compare, quote expiry boundaries.
- Feature (pgsql test DB, `DatabaseTransactions`): quote->create happy path for user and guest; ownership (other user/other token gets 404); expired/consumed quote; duplicate create returns same transfer (unique quote id) and calls provider once; concurrent create (two processes) creates one provider call; ambiguous create becomes `unknown` and is not retried; sync job idempotence and out-of-order statuses; stuck detection; jurisdiction deny; screening fail-closed; flag off returns 404/503 and schedules nothing; outbox event contains no address.
- Isolation tests (guest): new tests proving `GuestLiveOrderTest`-style flows unchanged: guest order creation does not accept a private-transfer quote id; `quotes`/`orders` row counts unchanged by private-transfer calls; `LiquidityProvider` circuit state unchanged after private-transfer provider failures; `ExpireQuotes`/`SyncProviderStatuses` untouched. Run existing suites: `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/GuestExchange`, `tests/Feature/Ledger/GuestRegressionTest.php`, `tests/Feature/GuestReview`, `tests/Feature/Phase2b2/GuestHoldIsolationTest.php`.
- Static: a test asserting no new class under `App\Domain\PrivateTransfer` imports `LedgerPostingService`/`LedgerService` while the ledger decision is open.
- Provider sandbox: only if ChangeNOW provides one; otherwise recorded-fixture contract tests built from verified docs. No production-key calls in tests (`Http::preventStrayRequests()`).
- Frontend: jest tests for quote/create/status states and for not rendering "anonymous/untraceable" language.
- Commands (from repo config; not run in this discovery): `php artisan test --filter PrivateTransfer`, `php artisan test` (full), `vendor/bin/pint --test`, `cd frontend && npm test && npm run lint`.

## 23. Rollback strategy
1. Feature flag `PRIVATE_TRANSFERS_ENABLED=false` (default): routes return 404/503, jobs no-op, no schedule entries active.
2. Per-capability switches: quotes only, creation only, guests only (separate flags) so creation can be stopped while status reads continue for in-flight transfers.
3. In-flight transfers keep being polled while creation is off. Do not drop the sync job on rollback.
4. Migrations are additive and independent of existing tables; `down()` refuses while rows exist. A code rollback leaves tables in place and harmless.
5. No ledger postings, no wallet or hold changes, so there is no accounting reversal to perform.
6. Because `deploy.yml` auto-migrates on push to `main`, ship migrations in a PR that is merged only after review, with the flag off.
7. If the provider misbehaves: stop creation, keep polling, open reconciliation cases for stale transfers, contact ChangeNOW with provider transaction ids (refund/continue handling is a manual support process until verified).

## 24. ChangeNOW activation and API questions (for Phase 1, to be answered in writing)

Sources found (secondary, not a contract):
- ChangeNOW press release on u.today (private transfers via API, partners request activation, same API key, same fees/compliance framework): https://u.today/press-releases/changenow-enables-private-crypto-transfers-for-partners-via-api
- ChangeNOW support article on integration/transactions (swap refund and continue endpoints, endpoint enablement on request): https://support.changenow.io/hc/en-us/articles/22686695418396-Integration-Transaction-management-and-troubleshooting
- ChangeNOW support article on API setup (mentions a Private API key limited to `v2/exchanges`; unclear whether it relates to Private Transfers): https://support.changenow.io/hc/en-us/articles/22686553746204-Integration-API-setup-and-customization
- ChangeNOW private transfers marketing page: https://changenow.io/de/private-transfers
Content above was rephrased and not treated as verified. The official API documentation for Private Transfers was not located in this step.

Questions to put to ChangeNOW:
1. Is Private Transfers enabled for AGIO's existing API key (and which key type: public or "Private API key")? If not, what is the activation process and lead time?
2. Official documentation URL for the Private Transfers endpoints, versioning and changelog. Confirm base URL, auth header, paths for estimate, create, status, and any refund/continue/cancel actions. (`/v2/private-transfer/estimated-amount` and `/v2/private-transfer` in the brief are unverified starting points.)
3. Supported assets and networks for sending and receiving; is it same-asset only; does every swap-supported asset qualify; how to list them via API; how often does the list change?
4. Quote and `rateId` model: fixed vs floating, expiry, how long a created transfer's rate is held, and what happens after expiry.
5. Minimum and maximum amounts (per asset, per transfer, daily), and per-partner limits.
6. Pay-in address: validity window, reuse behaviour, expiry, memo/tag rules.
7. Underpayment, overpayment, late deposit, wrong-asset deposit handling, and who initiates refunds.
8. Status endpoint: exact status names and meanings, terminal vs non-terminal, polling interval and rate limits (HTTP 429 behaviour, `Retry-After`).
9. Webhooks: availability for this account, event types, signature scheme and header, timestamp/replay rules, source IPs, retry schedule.
10. Failed payout and refund procedure, refund address requirement, timelines, and API support for refund/continue/cancel.
11. Does the create call support a client reference or idempotency key, and can a transfer be looked up by it (needed for INV-PROV-1 reconciliation after an ambiguous response)?
12. Is guest (unregistered, no-KYC) end-user usage permitted under AGIO's partner agreement, and what end-user data must AGIO collect or pass?
13. Fees, spread, partner margin and revenue share for Private Transfers; how they appear in API responses and statements; settlement and reporting for accounting.
14. KYB, onboarding, prohibited jurisdictions and prohibited user types; marketing/copy restrictions for a privacy product; AML screening and holds performed by ChangeNOW and how holds are surfaced in status.
15. Sandbox or test environment, test keys, and safe testing guidance if none exists.
16. Data retention and what ChangeNOW stores about the recipient and sender; any support for data-deletion requests.
17. SLA, incident/status page, and escalation contact for stuck transfers.

## 25. Owner decisions needed before Phase 2 coding
1. Written approval of the isolation approach in section 20/21 (new tables, new provider interface, new route file, flag-gated provider), and of every item listed under "Modify".
2. Counsel/compliance decision on guest access, jurisdiction allow-list rows for product `private_transfer`, and a real sanctions/screening driver (without it, creation must stay disabled).
3. Accountant decision on revenue-share/fee booking and whether any ledger posting is ever wanted.
4. Whether private-transfer events may be published to `agio.events` (and to the investigation consumer), and in what redacted form.
5. Confirmation that ChangeNOW Private Transfers activation and agreement terms permit the intended use.

## 26. Verification of this report
Cited repository paths (89 backticked file references) were checked for existence after writing. All existing-code paths resolved. The only unresolved names are the new files proposed in section 20 and files in sibling repos or the workflow folder (`deploy.yml`, `serverless.yml`, `tasks.md`), which were opened directly earlier. Statements about ChangeNOW Private Transfers behaviour were not verified against official API documentation.
