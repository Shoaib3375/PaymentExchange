# AGIO Private Send: Stage C Implementation Proposal (design only)

Date: 2026-12-13. Repo: `e:\laravel\payments\PaymentExchange`, branch `fintechEngineeringIntegration`, HEAD `b2c2dd6` (Phase 0 saw `03e905c`; the later commits are docs only per `git log`).
Mode: read-only. The only file written is this report. No code, migration, config or test was changed. No test or build command was run for this report; every command quoted below comes from `Makefile`, `phpunit.xml`, `frontend/package.json`, or `.github/workflows/deploy.yml` as read in Phase 0 and this step.

Labels: **VERIFIED** = I opened the file in this step. **PHASE0/CONTRACT** = taken from the two earlier reports. **ASSUMED** = inferred, needs confirmation. **OPEN** = owner decision (section 13).

---

## 0. Summary answer

1. **Shape.** Add one new module `app/Domain/PrivateSend/` (models, service, state machine, provider port + ChangeNOW adapter, compliance gate, redactor, jobs), a thin HTTP layer under `app/Http/{Controllers/Api,Middleware,Requests,Resources}/PrivateSend/`, one new service provider `app/Providers/PrivateSendServiceProvider.php`, one new route file `routes/private_send.php`, one new config file `config/private_send.php`, and five additive PostgreSQL migrations (`private_send_quotes`, `private_send_transfers`, `private_send_transfer_events`, `private_send_provider_events`, `private_send_reconciliation_records`). Public prefix: `/api/v1/private-send`.
2. **Existing files touched: one required, two optional.** Required: `bootstrap/providers.php` (3 lines, copy of the `ReconciliationServiceProvider` flag-gated precedent). Optional documentation only: `.env.example`. Deferred until owner approval: one nav link in `frontend/components/shared/UserSidebar.tsx` and/or `frontend/app/(marketing)/LandingNav.tsx`. **Not touched:** `routes/api.php`, `routes/console.php`, `AppServiceProvider`, `bootstrap/app.php`, `config/{providers,fintech,exchange,horizon,outbox_schemas,investigation_events,rabbitmq,cors}.php`, every Guest Exchange file. The things the brief expected in shared files are done from the new provider instead: rate limiters (`RateLimiter::for` in the provider's `boot()`), schedule (`callAfterResolving(Schedule::class, ...)`), Prometheus collector registration (`Prometheus::registerCollectorClasses` in the provider), routes (`loadRoutesFrom`).
3. **Three findings that change the design from Phase 0:**
   - `ScreeningGate::requiredFor()` returns PROCEED when the product is not listed in `fintech.compliance.sanctions.required_products` (empty by default, and that list lives in `config/fintech.php`, which I must not edit). Calling the existing gate would therefore **fail open**. Private Send needs its own always-required gate that calls the existing `SanctionsScreeningInterface` binding and treats the `null` driver as "unavailable".
   - `JurisdictionService::checkCountry()` falls back to wildcard rules (`country,*,*` then `*,*,*`). A wildcard allow row would silently allow Private Send. And `CheckJurisdiction::handleGuest` lets guests through when the country is unknown (`exchange.guest_unknown_country_policy` default `allow`, `TRUST_COUNTRY_HEADER=false` in `.env.example`). Private Send needs its own strict policy: an explicit `product='private_send'` allow row is required, an unknown country is denied.
   - `config/cors.php` has an explicit `allowed_headers` list that includes `X-Guest-Token` and `Idempotency-Key` but nothing new. A new `X-Private-Send-Token` header would break cross-origin preflight unless `config/cors.php` is edited. Default: reuse the already-allowed `X-Guest-Token` header name on the new routes only (no shared edit).
4. **Create path.** Intent row is committed first, then exactly one POST is sent by exactly one claimant (compare-and-set on `create_attempted_at`), no automatic retry. Any outcome without a definitive HTTP answer (timeout, connection error, 5xx, unparsable 2xx, process death) becomes `create_unknown` and goes to manual reconciliation. Only 4xx answers and 429 are treated as "provably not created".
5. **No principal accounting.** V1 posts nothing to `LedgerService`, `LedgerPostingService`, wallets or holds. A static architecture test enforces it.
6. **Production stays off by three independent layers:** env default `false`, a hard readiness guard inside the provider (refuses to register routes in `production` unless screening driver is not `null`, strict jurisdiction rows exist, data key set, mode `live`, and an explicit human attestation env is set), and per-request middleware that re-checks the same readiness.
7. **Biggest remaining blockers** (section 13): ChangeNOW status contract for PT ids unverified, no idempotency on create, compliance decisions (guests, sanctions vendor, XMR), and whether any event may reach `agio.investigation` (queue bound to `#`).

---

## 1. Module and file tree

### 1.1 New files (every one is new; none replaces existing code)

```
app/Domain/PrivateSend/
  PrivateSendFlags.php                    static: enabled(), mode(), createEnabled(), liveCreateEnabled(), guestsEnabled(), outboxEnabled(); the only place that reads config('private_send.*') flags
  PrivateSendReadiness.php                checklist (screening driver != null, strict jurisdiction rows, data key, hash key, mode, attestation); productionAllowed(); modeled on GuestReviewReadiness
  PrivateSendBootGuard.php                logs critical once per TTL (Cache::add) when flag on but readiness fails; modeled on GuestReviewBootGuard
  Contracts/PrivateSendProviderInterface.php    port: estimate(), create(), fetchStatus(), validateAddress()
  Providers/ChangeNowPrivateSendAdapter.php     real HTTP adapter (section 3)
  Providers/MockPrivateSendAdapter.php          deterministic fixture adapter; scenarios selected by amount/address suffix
  Providers/SandboxPrivateSendAdapter.php       composition: real estimate + validateAddress, mock create/status (no POST ever sent)
  Providers/PrivateSendProviderResolver.php     picks adapter from mode; enforces the live-create guard
  Providers/ChangeNowStatusMapper.php           the ONLY place that knows provider status strings and by-id field names
  Providers/ChangeNowErrorClassifier.php        HTTP/body -> ProviderErrorKind (section 3.4)
  Dto/{EstimateRequest,Estimate,CreateRequest,CreateResult,StatusSnapshot,ProviderCallOutcome}.php   readonly value objects; amounts are decimal strings
  Enums/{TransferState,QuoteStatus,ProviderErrorKind,NormalizedProviderStatus,ReconciliationKind}.php
  PrivateSendQuoteService.php             reverse quote, fee breakdown, TTL, ownership
  PrivateSendTransferService.php          create (intent-first), show, list; the only writer of transfers
  PrivateSendStateMachine.php             single transition map + apply() (row lock, event insert, optional outbox) like OrderService::transition
  PrivateSendStatusSynchronizer.php       one poll of one transfer: fetch, map, transition, reconcile
  PrivateSendPollScheduler.php            next_sync_at computation (cadence, jitter, backoff)
  PrivateSendComplianceGate.php           always-required gate: strict jurisdiction + sanctions via SanctionsScreeningInterface (section 6)
  PrivateSendJurisdictionPolicy.php       strict (country, product='private_send') lookup, no wildcard fallback
  PrivateSendAccessTokenService.php       mint 40-char token, sha256, hash_equals with dummy hash, uniform not-found
  PrivateSendAddressHasher.php            HMAC-SHA256 keyed hash + last4 (own key, HKDF context 'agio.private_send.address.v1')
  PrivateSendRedactor.php                 key-based and free-text address scrubbing (section 3.5)
  PrivateSendEventFactory.php             outbox envelope builder, same shape as OutboxEventFactory::envelope (that method is private static)
  PrivateSendCircuitBreaker.php           cache-backed, private to this module (never LiquidityProvider)
  PrivateSendReconciliationService.php    opens/dedupes/resolves reconciliation records
  Casts/PrivateSendEncrypted.php          Eloquent cast using a dedicated Encrypter key
  Exceptions/*.php                        PrivateSendException base with stable $code strings, QuoteExpired, QuoteAlreadyUsed, ComplianceDenied, ProviderUnavailable, CreateOutcomeUnknown
  Models/{PrivateSendQuote,PrivateSendTransfer,PrivateSendTransferEvent,PrivateSendProviderEvent,PrivateSendReconciliationRecord}.php   (events models throw on update/delete like OrderEvent, plus DB trigger)
  Jobs/PollPrivateSendTransfers.php       scheduled every minute: claims due rows, dispatches one job per transfer
  Jobs/SyncPrivateSendTransfer.php        one poll for one transfer (tries=1, timeout 30)
  Jobs/ExpirePrivateSendQuotes.php        active -> expired where expires_at < now()
  Jobs/ResolveStaleCreateIntents.php      create_requested with create_attempted_at older than 60 s -> create_unknown
  Jobs/DetectStuckPrivateSendTransfers.php  state-age thresholds -> reconciliation record + OperatorAlert
  Jobs/PrunePrivateSendSensitiveData.php  nulls *_enc columns after retention (no-op while retention is null)
  Metrics/PrivateSendMetricsCollector.php  Spatie\Prometheus\Collectors\Collector, pattern of app/Metrics/AppMetricsCollector.php
  Console/{ResolveCreateUnknownCommand,PrivateSendStatusCommand,PrivateSendReadinessCommand}.php   private-send:resolve-unknown, private-send:status, private-send:readiness

app/Providers/PrivateSendServiceProvider.php   binds resolver/port, defines limiters, loads routes, registers schedule + collector + commands, runs readiness. Registered only when flag on.
routes/private_send.php                        public + authenticated + admin route groups
config/private_send.php                        all settings (section 3.2, 5.7)

app/Http/Controllers/Api/PrivateSend/{AssetController,QuoteController,TransferController}.php
app/Http/Controllers/Admin/PrivateSend/{TransferController,ReconciliationController}.php   read-only
app/Http/Middleware/PrivateSend/{EnsurePrivateSendOperational,EnsurePrivateSendCreateEnabled,PrivateSendJurisdiction}.php
app/Http/Requests/PrivateSend/{QuoteRequest,CreateTransferRequest}.php
app/Http/Resources/PrivateSend/{QuoteResource,TransferResource,AssetResource,AdminTransferResource,ReconciliationRecordResource}.php

database/migrations/2027_07_01_00000{1..5}_create_private_send_*_table.php
database/seeders/PrivateSendPermissionsSeeder.php        permission view-private-send (new seeder; RolesAndPermissionsSeeder not edited)

tests/Unit/PrivateSend/*   tests/Feature/PrivateSend/*   tests/Unit/Architecture/PrivateSendIsolationTest.php   tests/Fixtures/private_send/changenow/*.json
.docker/monitoring/grafana/dashboards/private-send.json   .docker/monitoring/grafana/provisioning/alerting/private-send.yml   (new files)
docs/fintech/PRIVATE_SEND.md                                (verified contract, runbooks)

frontend/app/(marketing)/private-send/{layout.tsx,page.tsx,[id]/page.tsx}      public (guests + users), noindex
frontend/app/(app)/private-send/history/page.tsx                                authenticated list (the (app) layout redirects to /auth)
frontend/lib/privateSend/{api.ts,types.ts,tokenStore.ts,hooks.ts,format.ts}
frontend/components/private-send/{PrivateSendWizard,AssetAmountStep,FeeBreakdown,RecipientStep,PayinInstructions,TransferStatusTimeline,PrivacyNotice}.tsx
frontend/__tests__/privateSend/*.test.ts(x)
```

Naming follows what I verified: modules under `app/Domain/*` with `Models/` and `Jobs/` subfolders (`app/Domain/Monitoring/Models`, `.../Jobs/MonitoringEvaluateJob.php`), middleware subfolder per feature (`app/Http/Middleware/Investigation/`), controllers split per audience (`app/Http/Controllers/Api/Guest/`, `.../Admin/`), `Domain/GuestReview/GuestReviewTransitionMap` as the single transition map precedent.

### 1.2 Existing files that must be touched, with Guest Exchange impact

| # | File | Change | Guest Exchange impact and proof |
|---|---|---|---|
| 1 | `bootstrap/providers.php` (VERIFIED: array of 4 providers, plus `if (config('fintech.reconciliation.enabled', false)) { $providers[] = ReconciliationServiceProvider::class; }`) | Add `use App\Providers\PrivateSendServiceProvider;` and `if (config('private_send.enabled', false)) { $providers[] = PrivateSendServiceProvider::class; }` | With the flag false (default) the returned array is identical, so nothing new boots. Proof: a unit test requiring the file with the flag false and asserting the provider list equals the 4 existing classes; `git diff` shows only these lines; the guest regression suite (section 11.3) passes unchanged. With the flag true the provider adds routes under a new prefix and limiters with new names only. |
| 2 | `.env.example` (optional, docs) | Append the `AGIO_PRIVATE_SEND_*` block, all defaults off | Not read at runtime by any code path other than the new config. No behavior change. |
| 3 | `frontend/components/shared/UserSidebar.tsx` (NAV array) and/or `frontend/app/(marketing)/LandingNav.tsx` (`NAV_LINKS`) | One array entry each, rendered only when `NEXT_PUBLIC_PRIVATE_SEND_ENABLED === 'true'` | **Not done in V1 without approval.** `LandingNav` is on the landing page that hosts the guest wizard (`GuestExchangeWizard.tsx`). A Jest snapshot of nav output with the env unset must equal the current one. Default: no link; page reachable by URL only. |

Everything else the brief listed as a possible edit has a no-edit alternative (verified):

| Brief item | Where it would normally go | Chosen alternative |
|---|---|---|
| Routes registration | `routes/api.php` (53 KB, holds guest routes) | `routes/private_send.php`, loaded by the provider with `Route::middleware(['api','throttle:api','api.maintenance'])->prefix('api/v1/private-send')`. `bootstrap/app.php` uses `withRouting(api: routes/api.php)`, which adds the `api` prefix and group; a custom file must add both explicitly. Verified in step 4 with `php artisan route:list --path=private-send`. |
| Rate limiter definitions | `AppServiceProvider::boot` (limiters at lines 139-213, VERIFIED) | `RateLimiter::for(...)` in `PrivateSendServiceProvider::boot()`. Names are new, no collision. |
| Scheduler entries | `routes/console.php` | `$this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->job(new PollPrivateSendTransfers)->everyMinute()->withoutOverlapping(5))` in the provider. Same `withoutOverlapping` style as existing entries. |
| Prometheus collector | `AppServiceProvider::boot` calls `Prometheus::registerCollectorClasses([AppMetricsCollector::class])` | The provider registers its own collector class in `boot()`. |
| Horizon queue | `config/horizon.php` (production supervisors `critical`, `high`, `default`, `low`; VERIFIED) | No new queue. Jobs use `default` (poll, sync, create watchdog) and `low` (expiry, prune, stuck detection). Existing jobs set no queue and use `default`. |
| Outbox schema registry | `config/outbox_schemas.php` | Runtime `config()->set('outbox_schemas', array_merge(...))` in the provider's `register()` (not `mergeConfigFrom`, which does nothing when config is cached). Only matters for Laravel consumers (`ProcessOutboxEventJob` rejects unknown types). `PublishOutboxEvents` does not consult the registry (VERIFIED by grep: only `ProcessOutboxEventJob` calls `EventSchemaRegistry`). |
| CORS header | `config/cors.php` `allowed_headers` | Reuse `X-Guest-Token` (already allowed, VERIFIED). |
| Permissions | `RolesAndPermissionsSeeder` | New `PrivateSendPermissionsSeeder`. |
| Jurisdiction rows | Admin API `POST admin/compliance/jurisdiction-rules` (exists, VERIFIED in routes) | Data rows with `product='private_send'`, entered by compliance. No code change. Guest paths read rows of other products only (see 6.2). |

---

## 2. Migrations

General rules (precedent: `2027_04_01_000001_create_guest_review_case_tables.php`, VERIFIED): PostgreSQL only (`if (DB::getDriverName() !== 'pgsql') return;`), raw SQL via `DB::unprepared`, `CREATE TABLE IF NOT EXISTS`, `bigserial` PK plus public `uuid uuid NOT NULL UNIQUE DEFAULT gen_random_uuid()`, `timestamptz`, money `numeric(38,18)`, CHECK constraints for states, `ON DELETE RESTRICT` FKs, `down()` refuses to run when rows exist. Latest existing migration is `2027_06_02_000003_*`, so the new ones are `2027_07_01_000001..000005`. All five are additive: no ALTER, no index, no trigger on any existing table. No write to `orders`, `quotes`, `provider_executions`, `liquidity_providers`, `webhook_events`, `provider_api_logs`.

Encryption: columns suffixed `_enc` are `text`, written through `Casts/PrivateSendEncrypted` (AES-256 via `Illuminate\Encryption\Encrypter` with `AGIO_PRIVATE_SEND_DATA_KEY`, a base64 32-byte key). Precedent for field encryption is the `encrypted` cast on `GuestExchange.national_id_number` and `UserTwoFactor.secret` (VERIFIED), which use `APP_KEY`; the dedicated key limits blast radius and allows key-scoped erasure. In `local`/`testing` the cast may fall back to `APP_KEY`; in `production` readiness fails if the key is missing. Lookup and dedupe use HMAC hashes (`char(64)`) plus `last4`, precedent `guest_review_cases.refund_destination_hash/last4` and `SubjectHasher`. Models set `$hidden` on every `_enc` column, and Resources use an explicit whitelist.

### 2.1 `private_send_quotes` (migration 000001)

| Column | Type | Notes |
|---|---|---|
| id | bigserial PK | |
| uuid | uuid UNIQUE DEFAULT gen_random_uuid() | public id, route key |
| user_id | bigint NULL REFERENCES users(id) ON DELETE RESTRICT | null for guests |
| access_token_hash | char(64) NULL | sha256 of 40-char token, guests only |
| provider | varchar(32) NOT NULL | `changenow` |
| provider_mode | varchar(8) NOT NULL | `mock\|sandbox\|live`; a mock quote can never be consumed by a live adapter |
| asset_code | varchar(32) NOT NULL | AGIO code, e.g. `USDT` |
| network_code | varchar(32) NOT NULL | AGIO network, e.g. `TRX` |
| provider_ticker, provider_network | varchar(32) NOT NULL | v2 ticker/network sent to provider (`usdt`,`trx`); legacy tickers are rejected by provider |
| receive_amount | numeric(38,18) NOT NULL CHECK (> 0) | what the recipient gets |
| deposit_amount | numeric(38,18) NOT NULL CHECK (> 0) | what the sender must pay |
| fee_amount | numeric(38,18) GENERATED ALWAYS AS (deposit_amount - receive_amount) STORED | |
| fee_percent | numeric(12,6) NOT NULL | (fee/receive)*100, computed with bcmath |
| fee_level | varchar(8) NOT NULL CHECK IN ('ok','warning') | `block` quotes are not stored (422) |
| provider_rate_id | text NOT NULL | opaque, about 200 chars |
| provider_valid_until | timestamptz NOT NULL | |
| expires_at | timestamptz NOT NULL | `min(provider_valid_until, now()+120s) - margin` |
| warning_message | varchar(255) NULL | provider `warningMessage` (scrubbed) |
| status | varchar(12) NOT NULL DEFAULT 'active' CHECK IN ('active','consumed','expired') | |
| consumed_at | timestamptz NULL | |
| country_code | char(2) NULL | trusted country at quote time |
| jurisdiction_ref | varchar(64) NULL | id of the matched `jurisdiction_rules` row, no PII |
| ip_bucket_hash | char(64) NULL | HMAC of /24 or /48 (precedent `SubjectHasher::ipBucket`); raw IP never stored (`fintech.compliance...store_raw_ip=false` precedent) |
| created_at, updated_at | timestamptz NOT NULL DEFAULT now() | |

Constraints and indexes: `CHECK ((user_id IS NOT NULL) <> (access_token_hash IS NOT NULL))`; `CHECK (status <> 'consumed' OR consumed_at IS NOT NULL)`; index `(status, expires_at) WHERE status = 'active'`; index `(user_id, created_at DESC) WHERE user_id IS NOT NULL`. No recipient address is stored on a quote.

### 2.2 `private_send_transfers` (migration 000002)

| Column | Type | Notes |
|---|---|---|
| id, uuid | bigserial PK, uuid UNIQUE | |
| quote_id | bigint NOT NULL UNIQUE REFERENCES private_send_quotes(id) RESTRICT | one transfer per quote: the natural idempotency guard |
| user_id, access_token_hash | as on quotes, same XOR CHECK | token is copied from the quote so a replayed create needs no new secret |
| provider, provider_mode | varchar | |
| provider_transfer_id | varchar(64) NULL | set at create success |
| client_reference | uuid NOT NULL UNIQUE DEFAULT gen_random_uuid() | internal correlation only (provider has no field for it) |
| asset_code, network_code, provider_ticker, provider_network | varchar(32) | copied |
| receive_amount, deposit_amount | numeric(38,18) NOT NULL | copied from quote |
| provider_deposit_amount, provider_receive_amount | numeric(38,18) NULL | from create response; mismatch with quote opens `amount_mismatch` |
| fee_percent | numeric(12,6) | |
| recipient_address_enc | text NOT NULL | encrypted |
| recipient_extra_id_enc | text NULL | |
| recipient_hash | char(64) NOT NULL | HMAC(address, network) |
| recipient_last4 | varchar(4) NOT NULL | |
| refund_address_enc, refund_extra_id_enc, refund_hash | text/text/char(64) NULL | |
| payin_address_enc, payin_extra_id_enc | text NULL | provider-issued deposit address |
| payin_address_hash | char(64) NULL | partial UNIQUE index; a duplicate pay-in address across transfers is a provider anomaly -> reconciliation |
| payin_txid_enc, payout_txid_enc, refund_txid_enc | text NULL | on-chain hashes link sender to recipient, so stored encrypted and never logged |
| amount_received_observed, amount_paid_out_observed | numeric(38,18) NULL | provider `amountFrom`/`amountTo` (ASSUMED field names for PT) |
| state | varchar(24) NOT NULL CHECK IN (the 14 states in section 4) | |
| state_changed_at | timestamptz NOT NULL DEFAULT now() | |
| provider_status_raw | varchar(32) NULL | last raw status string |
| create_attempted_at | timestamptz NULL | set by the claim UPDATE; the at-most-once marker |
| create_completed_at | timestamptz NULL | |
| deposit_deadline_at | timestamptz NULL | AGIO display deadline, not a provider fact |
| jurisdiction_country | char(2) NULL | |
| compliance_decision | varchar(24) NOT NULL | `cleared` only (rows are created after a pass) |
| compliance_driver | varchar(32) NOT NULL | e.g. `vendor_x`; never `null` outside mock mode |
| compliance_ref | varchar(64) NULL | vendor reference |
| compliance_checked_at | timestamptz NOT NULL | |
| request_fingerprint | char(64) NOT NULL | HMAC(recipient_hash, extra_id, refund_hash) for replay-vs-conflict decision |
| ip_bucket_hash | char(64) NULL | |
| next_sync_at | timestamptz NULL | |
| sync_locked_until | timestamptz NULL | lease |
| sync_error_count | integer NOT NULL DEFAULT 0 | |
| last_synced_at | timestamptz NULL | |
| last_sync_error_kind | varchar(32) NULL | |
| needs_review | boolean NOT NULL DEFAULT false | |
| completed_at | timestamptz NULL | |
| created_at, updated_at | timestamptz | |

Constraints: `UNIQUE (provider, provider_mode, provider_transfer_id) WHERE provider_transfer_id IS NOT NULL`; `CHECK (state NOT IN ('awaiting_deposit','expired','deposit_detected','processing','provider_review','payout_pending','completed','failed','refund_pending','refunded','abandoned') OR (provider_transfer_id IS NOT NULL AND payin_address_enc IS NOT NULL))`; indexes `(user_id, created_at DESC) WHERE user_id IS NOT NULL`, `(next_sync_at) WHERE state IN (<pollable states>)`, `(state, state_changed_at)`, `(needs_review) WHERE needs_review`.

### 2.3 `private_send_transfer_events` (status history, append-only; migration 000003)

Columns: `id bigserial`, `transfer_id bigint NOT NULL REFERENCES private_send_transfers(id) RESTRICT`, `seq integer NOT NULL`, `from_state varchar(24) NULL`, `to_state varchar(24) NOT NULL`, `event_type varchar(32) NOT NULL` (`state_changed`, `create_intent`, `compliance_cleared`, `flag_set`, `operator_resolution`), `source varchar(12) NOT NULL CHECK IN ('internal','poll','operator','system')`, `provider_status_raw varchar(32) NULL`, `actor varchar(64) NULL` (e.g. `operator:<admin id>`), `reason_code varchar(64) NULL`, `evidence jsonb NULL` (redacted; no addresses, hashes, or txids), `dedupe_key char(64) NOT NULL`, `occurred_at timestamptz NOT NULL`, `recorded_at timestamptz NOT NULL DEFAULT now()`. `UNIQUE (transfer_id, seq)`, `UNIQUE (transfer_id, dedupe_key)` where `dedupe_key = HMAC(transfer_id | from | to | provider_status_raw)` so repeated identical poll observations do not add rows. Index `(transfer_id, seq)`.

Append-only trigger (precedent `guest_review_append_only()`, VERIFIED): the migration creates its own function `private_send_append_only()` (not the guest-owned one) raising `P0001`, and three triggers on this table: `BEFORE UPDATE`, `BEFORE DELETE` (row), `BEFORE TRUNCATE` (statement). The Eloquent model also throws on `updating`/`deleting` like `OrderEvent`.

### 2.4 `private_send_provider_events` (provider observations and call log; migration 000004)

Columns: `id`, `transfer_id bigint NULL FK`, `quote_id bigint NULL FK`, `operation varchar(24) CHECK IN ('estimate','create','status','validate_address')`, `provider_mode varchar(8)`, `http_status smallint NULL`, `outcome varchar(16) CHECK IN ('success','definitive_error','unknown','rate_limited','timeout','not_found','malformed')`, `error_kind varchar(32) NULL`, `latency_ms integer NULL`, `provider_status_raw varchar(32) NULL`, `redacted_request jsonb NULL`, `redacted_response jsonb NULL`, `response_hmac char(64) NULL` (HMAC of the raw body, keyed, so full addresses are not recoverable from a plain sha256), `request_id varchar(64) NULL` (X-Request-ID), `created_at timestamptz DEFAULT now()`. Same append-only triggers (function from 000003). Index `(transfer_id, id)`, `(operation, created_at)`.
Write policy to bound volume: always write for `create`, every error/non-success, and a `status` row only when the raw status changed or the response was anomalous. Successful estimates are not written (the quote row is the record). This table replaces use of the shared `provider_api_logs`: `ProviderApiLogger` writes there and resolves ids from `liquidity_providers`, and `ProviderResponseRedactor` has no address keys (VERIFIED: `SENSITIVE_BODY_KEYS` list contains none).

### 2.5 `private_send_reconciliation_records` (migration 000005)

Columns: `id`, `uuid`, `transfer_id bigint NOT NULL FK RESTRICT`, `kind varchar(32) CHECK IN ('create_unknown','status_not_found','status_unmapped','provider_regression','amount_mismatch','payout_evidence_missing','stale_no_progress','duplicate_payin_address','provider_auth_failure')`, `severity varchar(8) CHECK IN ('low','medium','high','critical')`, `status varchar(14) NOT NULL DEFAULT 'open' CHECK IN ('open','investigating','resolved','dismissed')`, `details jsonb NULL` (redacted), `opened_at`, `resolved_at NULL`, `resolved_by varchar(64) NULL`, `resolution_code varchar(48) NULL`, `resolution_note varchar(500) NULL` (validator rejects address-like strings), `provider_transfer_id_found varchar(64) NULL`, `created_at/updated_at`. Partial unique `(transfer_id, kind) WHERE status IN ('open','investigating')` dedupes repeated detection. Mutable (workflow table); every resolution also writes a `transfer_events` row with `source='operator'`. Deliberately not `reconciliation_cases` (shared M08 table behind `fintech.reconciliation.enabled`).

### 2.6 Rollback behavior

`down()` of each migration throws `RuntimeException` when its table has rows (precedent), otherwise drops in reverse order (`records`, `provider_events`, `transfer_events` + `private_send_append_only()` last, `transfers`, `quotes`). A code rollback leaves empty-or-populated tables in place and harmless. Data rollback is never automatic.

---

## 3. Provider interface and ChangeNOW adapter

### 3.1 Port (signatures only)

```
interface PrivateSendProviderInterface {
  identifier(): string;
  estimate(EstimateRequest): Estimate;              // GET  /v2/private-transfer/estimated-amount (idempotent, may retry)
  create(CreateRequest): CreateResult;              // POST /v2/private-transfer (single attempt, never retried)
  fetchStatus(string $providerTransferId): StatusSnapshot;   // GET /v2/exchange/by-id (ASSUMED for PT)
  validateAddress(string $ticker, string $address): bool|null;  // GET /v2/validate/address, off by default
}
```
`StatusSnapshot` carries `NormalizedProviderStatus`, the raw status string, observed amounts, `payinHash/payoutHash/refundHash`, and `found:false` for not-found. The state machine never sees a provider string. If ChangeNOW later confirms a different lookup contract, only `ChangeNowPrivateSendAdapter` and `ChangeNowStatusMapper` change.

Not used (and why): `LiquidityProviderInterface` (swap shaped, takes `Order`; VERIFIED), `ProviderAdapterFactory::ADAPTERS`, `LiquidityRouter`, `LiquidityProvider::recordFailure/recordSuccess` (shared circuit breaker), `ProviderHttpClient`/`ProviderApiLogger` (write shared `provider_api_logs`, resolve provider ids from `liquidity_providers`), `ProviderAdapterInterface` (no implementer exists). Read-only reuse: `config('providers.changenow.api_key')`, exceptions `ProviderException`/`ProviderFatalException` as base classes for adapter errors (optional), `App\Domain\Money\DecimalString` for decimal parsing.

### 3.2 Config keys (`config/private_send.php`, new file; `env()` only here, which also keeps `config:cache` correct)

```
enabled                  AGIO_PRIVATE_SEND_ENABLED=false
mode                     AGIO_PRIVATE_SEND_MODE=mock          mock|sandbox|live
create_enabled           AGIO_PRIVATE_SEND_CREATE_ENABLED=true   (kill switch for new quotes/creates; polling continues)
live_create_enabled      AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED=false   (second lock: no POST to ChangeNOW unless true)
live_create_allow_user_ids   AGIO_PRIVATE_SEND_LIVE_USER_ALLOWLIST=  (csv; empty = nobody in the first live test)
guests_enabled           AGIO_PRIVATE_SEND_GUESTS_ENABLED=false
outbox_enabled           AGIO_PRIVATE_SEND_OUTBOX_ENABLED=false
compliance_attested      AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED=false   (human attestation required in production)
data_key / hash_key      AGIO_PRIVATE_SEND_DATA_KEY / AGIO_PRIVATE_SEND_HASH_KEY
provider.base_url        https://api.changenow.io         (the existing adapter hard-codes https://api.changenow.io/v2 as a const; verified)
provider.api_key         env('CHANGENOW_API_KEY') via config('providers.changenow.api_key'), read at call time, never logged
provider.connect_timeout_s 3 ; provider.timeout_ms.estimate 8000 ; .create 15000 ; .status 10000 ; .validate 5000
provider.estimate_retries 2 (GET only, jittered 200-800 ms, only for 429/5xx/timeouts)
provider.max_calls_per_second 5   (self-imposed; provider allows 30/s and 1800/min per contract)
quote.provider_validity_seconds 120 ; quote.safety_margin_seconds 20 ; quote.fee_warn_percent 5 ; quote.fee_block_percent 15
transfer.deposit_window_hours 24 ; transfer.abandon_after_days 30 ; transfer.failed_grace_days 7
polling.*   (section 4.5)
assets      allow-list: code => [ticker, network, enabled, min_receive, max_receive, memo: none|optional|required, address_regex, display_name]
retention.sensitive_days null      (no purge until counsel decides)
```
The default `assets` list ships with only assets observed working in the contract (btc/btc, eth/eth, usdt/eth, usdt/trx, usdc/sol, sol/sol, ton/ton, xlm/xlm, xrp/xrp), **xmr disabled** pending compliance, and `min_receive` taken from observed "amountTo is too small" thresholds (btc 0.0001, usdt/trx 5). All values are ASSUMED until the owner confirms them.

### 3.3 Modes

| Mode | estimate | create | status | Real HTTP | Use |
|---|---|---|---|---|---|
| `mock` | fixtures | fixtures | fixtures | none | dev, CI, default |
| `sandbox` | real GET | **mock** | **mock** | GET estimate (and optional validate) only; a POST can never be issued | staging: realistic fees without risk. ChangeNOW has no sandbox (CONTRACT section 0 item 11), so "sandbox" is AGIO's name for this hybrid |
| `live` | real | real, but blocked unless `live_create_enabled` and (user in `live_create_allow_user_ids` or allowlist empty-means-nobody) and screening operational | real | all | production later |

`PrivateSendProviderResolver::resolve()` is the only place that can return the real adapter's `create`. A quote row stores `provider_mode`, and `TransferService::create` refuses a quote whose mode differs from the current mode, so a flag flip cannot send a mock transfer to live or the reverse.

### 3.4 HTTP behavior and error classification

Client: Laravel `Http::withHeaders(['x-changenow-api-key' => ...])->connectTimeout(3)->timeout(n)->acceptJson()`. No `retry()` on POST. Header redaction already happens by never logging headers.

| Observed/documented response | Applies to | `ProviderErrorKind` | Estimate | Create | Status |
|---|---|---|---|---|---|
| 200 JSON | all | `OK` | use | parse; need `id` and `payinAddress`, else `MALFORMED` | parse |
| 400 JSON `error:"BAD_PARAMS"`, message contains "too small" | estimate, create | `AMOUNT_TOO_SMALL` | 422 `PRIVATE_SEND_AMOUNT_TOO_SMALL` | definitive: `create_failed` | n/a |
| 400 `BAD_PARAMS`, "is not supported" | estimate, create | `ASSET_UNSUPPORTED` | 422 | definitive | n/a |
| 400 `BAD_PARAMS`, "is not valid ... address" | create | `RECIPIENT_INVALID` | n/a | definitive; message echoes the address, scrubbed | n/a |
| 400 `rate_id_not_found_or_expired` (swap-documented, ASSUMED for PT) | create | `RATE_EXPIRED` | n/a | definitive: quote stays `consumed`, user must re-quote | n/a |
| 400 with numeric `error: 404` (or message starts "Request failed with status 404") | status | `NOT_FOUND` (VERIFIED in contract section 4.3) | n/a | n/a | not an error: `found:false`; never fails the transfer; opens `status_not_found` after 3 consecutive hits or 10 minutes |
| 400 `not_valid_params` "Not valid ID" | status | `BAD_ID` | n/a | n/a | local bug; critical log; no transition |
| 401 text/plain `Unauthorized` | all | `AUTH` | 503 `PRIVATE_SEND_PROVIDER_UNAVAILABLE`, critical alert | definitive not-created, opens breaker | critical alert, `provider_auth_failure` record, polling backs off 15 min |
| 403 JSON `forbidden` ("made from another api key") or "not activated" | all | `FORBIDDEN` | as AUTH | as AUTH | as AUTH, never retry |
| 404 / 405 text/plain | all | `PATH_ERROR` | 503 + critical | **unknown** (cannot be sure what handled it) | critical |
| 429 | all | `RATE_LIMITED` (body and `Retry-After` format unverified) | retry up to 2 with `Retry-After` or 1 s | definitive not-created (provider refused before processing, ASSUMED); user can retry the same quote if still valid | back off `Retry-After` or 60 s |
| 5xx | all | `SERVER` | retry up to 2, then 503 | **unknown** | back off |
| ConnectionException (timeout, reset, DNS) | all | `TIMEOUT` | retry up to 2, then 503 | **unknown** | back off |
| 2xx but not JSON, or missing `id`/`payinAddress` | create, status | `MALFORMED` | 503 | **unknown** | no transition, `status_unmapped`-style record |

Parser rules from the contract: decide on HTTP status first and `error` second; `error` can be a string or an int; accept `text/plain` bodies; amounts arrive as decimal strings and are parsed with `DecimalString::parse` (no floats).

Create outcome rule, stated once: only an HTTP response with status 400 (excluding anything ambiguous above), 401, 403 or 429 proves no transfer exists. Everything else leaves the outcome unknown.

### 3.5 Redaction

`PrivateSendRedactor` is applied before anything leaves the module (logs, `provider_events`, Sentry context, outbox, exceptions):
1. Key-based on arrays/JSON: replace values for `address, payoutAddress, payinAddress, refundAddress, extraId, payinExtraId, payoutExtraId, refundExtraId, payinHash, payoutHash, refundHash, rateId, userId, x-changenow-api-key` with `{"hash":"<hmac prefix 12>","last4":"<last 4>"}` or `[REDACTED]`.
2. Free-text scrub of provider messages: replace every value from the in-flight request (recipient, refund, extra ids passed to the redactor's constructor) and every token matching address shapes (`0x[0-9a-fA-F]{40}`, bech32 `(bc1|tb1)[a-z0-9]{20,}`, base58 `[1-9A-HJ-NP-Za-km-z]{26,60}`, Stellar `G[A-Z2-7]{55}`, long alphanumerics >= 26 chars) with `[ADDR]`. This addresses the verified fact that provider error messages echo addresses (CONTRACT 4.2: `"bc1qz8...dwn is not valid ETH address"`).
3. Logs carry only `transfer_uuid`, `quote_uuid`, `state`, `error_kind`, `http_status`, `recipient_last4`. Never the URL with query, never headers, never raw bodies. Existing leak patterns not to copy: `ProvisionDepositAddress` logs the deposit address, `ScreeningService::screenWalletAddress` logs the full address (PHASE0).
4. Exceptions thrown out of the module carry `error_kind` and a scrubbed message only. A unit test feeds every fixture error body containing an address and asserts the address string appears nowhere in log output, `provider_events`, or the exception message.

Circuit breaker: `PrivateSendCircuitBreaker` counts consecutive `SERVER/TIMEOUT/AUTH/PATH_ERROR` outcomes in `Cache` under `private_send:breaker:*`, opens after 5 for 60 s (half-open probe), and only gates new quotes and creates (503 `PRIVATE_SEND_PROVIDER_UNAVAILABLE`). It is advisory because Redis is `allkeys-lru` (PHASE0 R10); correctness never depends on it. It does not touch `liquidity_providers`.

---

## 4. Lifecycle state machine

### 4.1 States (transfer)

| State | Meaning | Terminal | Polled |
|---|---|---|---|
| `create_requested` | Intent row committed; POST not yet answered | no | no (watchdog only) |
| `create_unknown` | POST outcome ambiguous; manual reconciliation | no | no (no provider id yet) |
| `create_failed` | Provider definitively refused create | **yes** | no |
| `awaiting_deposit` | Provider id and pay-in address known | no | yes |
| `expired` | AGIO deposit window elapsed (display state). A late deposit is still possible and may still be processed (swap rule, PT unknown) | no | yes, slow |
| `deposit_detected` | Provider saw the deposit (`confirming`) | no | yes |
| `processing` | `exchanging` | no | yes |
| `provider_review` | `verifying` (ChangeNOW AML/KYC hold) | no | yes |
| `payout_pending` | `sending` | no | yes |
| `completed` | `finished` read from `by-id` server-side | **yes** | no |
| `failed` | `failed`; may later become refunded, so polling continues for `failed_grace_days` | soft | yes, slow |
| `refund_pending` | reserved; no automatic path in V1 (refund endpoints gated, 401 for this key) | no | yes |
| `refunded` | `refunded` | **yes** | no |
| `abandoned` | no deposit for `abandon_after_days`; polling stops | **yes** | no |

Quote states: `active -> consumed | expired`. No cancel for transfers: no documented provider cancel API (CONTRACT section 10), so no cancel route.

### 4.2 Allowed transitions (single map in `PrivateSendStateMachine::TRANSITIONS`, every state has an idempotent self-edge as in `GuestReviewTransitionMap`)

| From | Allowed next | Trigger |
|---|---|---|
| create_requested | awaiting_deposit, create_failed, create_unknown | POST answer / watchdog |
| create_unknown | awaiting_deposit, create_failed | operator command only, with evidence |
| awaiting_deposit | expired, deposit_detected, processing, provider_review, payout_pending, completed, failed, refunded | poll (forward jumps allowed because polls can skip intermediate statuses) / clock |
| expired | deposit_detected, processing, provider_review, payout_pending, completed, failed, refunded, abandoned | poll / clock |
| deposit_detected | processing, provider_review, payout_pending, completed, failed, refunded | poll |
| processing | provider_review, payout_pending, completed, failed, refunded | poll |
| provider_review | processing, payout_pending, completed, failed, refunded | poll |
| payout_pending | completed, failed, refunded | poll |
| failed | refund_pending, refunded | poll / operator |
| refund_pending | refunded, failed | poll / operator |
| completed, refunded, create_failed, abandoned | (self only) | |

Any provider answer that implies a backward move (for example `finished` then `exchanging`) is **rejected**: no state change, `provider_regression` record, critical alert. `completed` is never reached from anything but a successful server-side `by-id` read showing `finished`. If `payoutHash` or `amountTo` is missing on `finished`, the transfer still moves to `completed` and a `payout_evidence_missing` record is opened (flag, not block).

### 4.3 Provider status to AGIO state

All rows are **ASSUMED for Private Transfers**. The status names are CONFIRMED (doc) for swaps only (CONTRACT section 5); no PT status was ever observed.

| Provider signal | AGIO state | Label |
|---|---|---|
| POST 200 with `id` + `payinAddress` | awaiting_deposit | CONFIRMED (doc: create response fields) |
| `new`, `waiting` | awaiting_deposit | ASSUMED |
| `confirming` | deposit_detected | ASSUMED |
| `exchanging` | processing | ASSUMED |
| `verifying` | provider_review | ASSUMED (meaning CONFIRMED for swaps: SumSub KYC link, valid 3 days; PT delivery of the link is OPEN) |
| `sending` | payout_pending | ASSUMED |
| `finished` | completed | ASSUMED |
| `failed` | failed | ASSUMED |
| `refunded` | refunded | ASSUMED |
| `expired`, `cancelled` (in the swap adapter, not in the official list) | **no transition**; `status_unmapped` record, `needs_review=true` | ASSUMED not to occur; deliberately not mapped to `failed` because a user may have deposited |
| any other string | no transition; `status_unmapped`; critical alert | n/a |
| by-id 400 + numeric 404 | no transition (`found:false`) | CONFIRMED shape (observed) |

AGIO-local transitions: `awaiting_deposit -> expired` at `deposit_deadline_at` (config, default 24 h); `expired -> abandoned` after `abandon_after_days` (default 30); `create_requested -> create_unknown` after 60 s without a recorded outcome.

### 4.4 `create_unknown` handling

1. Request path: after the claim UPDATE succeeds the controller makes the single POST (connect 3 s, read 15 s). Any outcome without a definitive HTTP answer calls `markCreateUnknown()`: state `create_unknown`, `private_send_reconciliation_records(kind='create_unknown', severity='critical')`, `OperatorAlert::critical('private_send.create_unknown', [transfer_uuid, asset, network, amount])`, **no address shown to the user**. The user sees 202-style body `{state:"create_unknown", message:"We could not confirm the transfer. Do not send funds. Support will contact you."}`. Because no provider id exists, nothing is polled.
2. Watchdog: `ResolveStaleCreateIntents` (every minute) moves `create_requested` rows with `create_attempted_at < now()-60s` and no completion to `create_unknown`. This covers a PHP worker that dies mid-POST.
3. Resolution only by `php artisan private-send:resolve-unknown {transfer_uuid} (--found-provider-id=<id> | --not-created) --reason=<code>`: with `--found-provider-id` the command calls `by-id`, copies `payinAddress`/amounts from the provider response (the operator never types an address), checks amounts against the quote, and moves to `awaiting_deposit`; with `--not-created` it moves to `create_failed` (operator must have confirmed with ChangeNOW support first). Writes `transfer_events(source='operator', actor='operator:<name>')` and closes the record. Requires two inputs to be explicit; refuses on any other state.
4. Automation is deferred until ChangeNOW answers contract questions Q3/Q4 (single-use `rateId`, `userId` on PT, listing via private key). V1 does not send `userId`.

### 4.5 Polling cadence, backoff, stale handling

`PollPrivateSendTransfers` (every minute, `withoutOverlapping(5)`): selects up to `polling.batch_size` (default 50) rows `WHERE next_sync_at <= now() AND state IN (pollable) AND (sync_locked_until IS NULL OR sync_locked_until < now()) ORDER BY next_sync_at FOR UPDATE SKIP LOCKED`, sets `sync_locked_until = now()+60s`, dispatches `SyncPrivateSendTransfer` per row (queue `default`). A shared limiter (`RateLimiter::attempt('private-send-provider', maxAttempts: 5 per second)`) keeps total GETs under the self-imposed budget, far below the documented 30/s and 1800/min.

| State | Interval after each poll (before jitter ±20%) |
|---|---|
| awaiting_deposit, age < 10 min | 30 s |
| awaiting_deposit, 10 min to 1 h | 60 s |
| awaiting_deposit, older | 5 min |
| deposit_detected, processing, payout_pending | 30 s, then 60 s after 15 min |
| provider_review | 5 min |
| refund_pending | 5 min |
| expired | 30 min |
| failed (grace) | 1 h |

Error backoff: `next_sync_at = now() + min(30 min, 60 s * 2^sync_error_count)` with jitter; reset on success. 429 uses `Retry-After` when present, else 60 s. `AUTH`/`FORBIDDEN` backs off 15 min and raises a critical alert (one per `OperatorAlert` dedup window of 5 min, VERIFIED).

Stale handling (`DetectStuckPrivateSendTransfers`, every 5 min, queue `low`), thresholds configurable and PLACEHOLDER pending owner: no successful sync for > 10 min on a pollable non-slow state -> `stale_no_progress` record + warning; `deposit_detected` > 60 min, `processing` > 6 h, `payout_pending` > 2 h, `provider_review` > 3 days -> `stale_no_progress` + alert; `create_unknown` open > 15 min -> critical re-alert. Alerts are never auto-resolved by state changes without a recorded resolution.

---

## 5. API

Base: `/api/v1/private-send` (replaces the earlier `private-transfers` naming). All routes sit inside `api`, `throttle:api`, `api.maintenance`, then `private-send.operational`. If the flag is off the provider is not registered, so every route is a plain 404, and nothing here exists.

### 5.1 Routes

| Method | Path | Auth | Middleware (after the common set) | Notes |
|---|---|---|---|---|
| GET | `/assets` | public | `throttle:private-send-assets` | enabled assets from config, with `min_receive`, `max_receive`, `memo` rule, fee thresholds, `quote_ttl_seconds`, `notice` text |
| POST | `/quote` | optional Sanctum (`$request->user('sanctum')`, as `QuoteController::store` does) | `private-send.create`, `private-send.jurisdiction`, `throttle:private-send-quote` | reverse quote |
| POST | `/transfers` | optional Sanctum; guests send `X-Guest-Token` | `private-send.create`, `private-send.jurisdiction`, `throttle:private-send-create` | create |
| GET | `/transfers/{uuid}` | owner: Sanctum user, or guest token header | `throttle:private-send-read` | uniform 404 for wrong owner or unknown id; works while `create_enabled=false` |
| GET | `/transfers` | `auth:sanctum` | `throttle:private-send-read` | owner list, cursor pagination, no guest listing (guest precedent: none) |
| (none) | cancel | not shipped | | no provider cancel API |
| GET | `/api/v1/admin/private-send/transfers`, `/{uuid}`, `/reconciliation` | `auth:sanctum`, `admin`, `can:view-private-send`, `throttle:admin` | | read-only, addresses masked to last4 + hash; no mutating admin action in V1 (resolution is the artisan command) |

### 5.2 Requests and responses (shapes only)

`POST /quote` body: `{ "asset": "USDT", "network": "TRX", "receive_amount": "100.00" }`. No recipient asset/network fields (same-asset only). Validation: asset+network must be enabled in config; `receive_amount` decimal string with scale <= 8 within asset min/max; strict decimal regex, not `numeric`.
201:
```
{ "id":"<uuid>", "asset":"USDT","network":"TRX",
  "receive_amount":"100.00000000","deposit_amount":"110.01336500",
  "fee":{"amount":"10.01336500","percent":"10.013365","level":"warning","warn_threshold_percent":"5","block_threshold_percent":"15"},
  "expires_at":"...Z","expires_in_seconds":95,"provider_warning":null,
  "access_token":"<40 chars, guests only, returned once>",
  "notice":"Private routing reduces on-chain linkability. It does not guarantee anonymity." }
```
`fee.level = block` never reaches storage: 422 `PRIVATE_SEND_FEE_TOO_HIGH` with the same `fee` block so the UI can explain (usdt/trx 5 costs 181% in the contract data).

`POST /transfers` body: `{ "quote_id":"<uuid>", "recipient_address":"...", "recipient_extra_id":null, "refund_address":null, "refund_extra_id":null, "acknowledge_fee":true, "acknowledge_terms":true }`. `acknowledge_fee` is required when `fee.level=warning`. Guests add header `X-Guest-Token: <token from the quote>`.
201 (new) or 200 (replay, identical fingerprint):
```
{ "id":"<uuid>","state":"awaiting_deposit","asset":"USDT","network":"TRX",
  "receive_amount":"...","deposit_amount":"...",
  "payin":{"address":"...","extra_id":null,"amount":"...","asset":"USDT","network":"TRX"},
  "recipient":{"last4":"1a2b"},"deposit_deadline_at":"...","state_changed_at":"...",
  "events":[{"state":"awaiting_deposit","at":"..."}],"notice":"..." }
```
For `create_unknown`: 202 with `state:"create_unknown"` and **no** `payin`. The full recipient address is never returned after creation.
`GET /transfers/{uuid}` returns the same resource with the current `state`, `provider_review` flag text ("provider verification in progress, contact support"), and a state timeline (rows from `transfer_events`, no evidence JSON).

### 5.3 Error codes (HTTP, stable `code` string like `JURISDICTION_BLOCKED` and `GUEST_DISABLED` already used in the repo)

| HTTP | code | When |
|---|---|---|
| 404 | (framework) | flag off (routes absent) |
| 503 | `PRIVATE_SEND_DISABLED` | `create_enabled=false` on create/quote routes |
| 503 | `PRIVATE_SEND_UNAVAILABLE` | readiness failed, or screening not operational |
| 503 | `PRIVATE_SEND_PROVIDER_UNAVAILABLE` | breaker open, provider AUTH/SERVER/TIMEOUT on estimate |
| 403 | `JURISDICTION_BLOCKED` | strict policy deny (same code as existing middleware so clients handle it) |
| 403 | `PRIVATE_SEND_GUESTS_DISABLED` | guest request while `guests_enabled=false` |
| 403 | `PRIVATE_SEND_COMPLIANCE_HOLD` | sanctions hit or screening unavailable (generic text, internal detail never shown; precedent `ScreeningDecision` "internal code only") |
| 422 | `PRIVATE_SEND_ASSET_UNSUPPORTED`, `PRIVATE_SEND_AMOUNT_TOO_SMALL`, `PRIVATE_SEND_AMOUNT_TOO_LARGE`, `PRIVATE_SEND_FEE_TOO_HIGH`, `PRIVATE_SEND_RECIPIENT_INVALID`, `PRIVATE_SEND_MEMO_REQUIRED`, `PRIVATE_SEND_FEE_NOT_ACKNOWLEDGED` | validation |
| 410 | `PRIVATE_SEND_QUOTE_EXPIRED` | quote past `expires_at` |
| 409 | `PRIVATE_SEND_QUOTE_ALREADY_USED` | quote consumed with a different fingerprint |
| 404 | `NOT_FOUND` | unknown quote/transfer or wrong owner or wrong token (identical body, constant-time compare with dummy hash as in `GuestOrderController::findGuestOrder`, VERIFIED) |
| 429 | (framework) | limiter |
| 502 | `PRIVATE_SEND_CREATE_REFUSED` | provider definitive 4xx on create; message generic ("The provider could not create this transfer"), detail only in `provider_events` |

Every error body also carries `request_id` from `X-Request-ID`, like `QuoteController` does.

### 5.4 Guest token flow

1. Guest `POST /quote` has no Sanctum token, so the service mints a 40-char `Str::random` token, stores only `sha256` in `private_send_quotes.access_token_hash`, returns the token once in the 201 body. Frontend keeps it in `sessionStorage` (precedent `frontend/lib/guestOrderStore.ts`, VERIFIED, own key `private-send-handles`).
2. `POST /transfers` requires `X-Guest-Token` matching the quote's hash (`hash_equals`, dummy hash when the quote is missing). The transfer copies `access_token_hash`.
3. `GET /transfers/{uuid}` with the same header. Same token for the whole lifecycle, so a lost create response can be recovered by replay with the same token (no secret to re-issue).
4. User-owned quotes carry `user_id` and no token. A guest token cannot read a user's transfer and the reverse (XOR check plus controller ownership test).
5. Header name: `X-Guest-Token` (already in `config/cors.php`). A dedicated name would require editing `config/cors.php`; flagged as OPEN decision 9.

### 5.5 Idempotency (works for guests; DB-backed; no Redis correctness dependency)

The existing middlewares cannot be used: `IdempotencyKey` reads `$request->user()->id` and caches in Redis (VERIFIED lines 46-47), `IdempotencyMiddleware` is also user-bound and off by default (PHASE0). Design:
- `private_send_transfers.quote_id` is UNIQUE. Server-derived identity = the quote.
- `request_fingerprint` stored; replay of the same quote with the same fingerprint returns the existing transfer (200). Different fingerprint returns 409 `PRIVATE_SEND_QUOTE_ALREADY_USED`.
- The `Idempotency-Key` header (already CORS-allowed) is accepted and ignored for correctness (documented); correctness does not depend on client behavior.
- Concurrency: step A (compliance, outside any lock). Step B: `DB::transaction`: `PrivateSendQuote::whereKey()->lockForUpdate()`; if a transfer already exists return it; check `status=active` and `now() < expires_at`; insert transfer `create_requested`; set quote `consumed`; insert `transfer_events(create_intent)`. The UNIQUE constraint is the backstop. Step C (after commit): claim `UPDATE private_send_transfers SET create_attempted_at = now() WHERE id=? AND create_attempted_at IS NULL AND state='create_requested'`; only the process whose UPDATE affects 1 row sends the POST. Step D: persist outcome in one transaction (transfer fields, state transition, event, provider event, optional outbox).
- Create is **synchronous** in the request. Alternatives considered: queued create returns 202 and the client polls. Rejected for V1 because a queue loss between commit and dispatch strands an intent, the user needs the address immediately, and the watchdog already covers process death. Trade-off: request holds up to about 18 s in the worst case.

### 5.6 Throttling (new named limiters, defined in `PrivateSendServiceProvider::boot()`, resolving the user with `$request->user('sanctum')` because the existing `quotes` limiter reads `$request->user()` on a route without `auth` middleware, so it cannot see a bearer token and treats everyone as an IP)

| Limiter | User | Guest |
|---|---|---|
| `private-send-assets` | 120/min by user id | 60/min by IP |
| `private-send-quote` | 20/min and 200/day | 6/min and 30/hour by IP (each call is a provider GET) |
| `private-send-create` | 10/hour | 3/hour by IP, plus 3/hour by `sha1(token)` |
| `private-send-read` | 120/min | 60/min by IP plus by `sha1(token)` |
Limiters return arrays of `Limit` objects (per-minute plus per-hour). Provider-side budget is a separate cache limiter (section 4.5).

### 5.7 Input safety

Recipient validation: AGIO-side per-asset regex from `config('private_send.assets')` and mandatory memo rule (`hasExternalId` data is not available per PT, so the memo rule is config); provider `/v2/validate/address` is **off by default** (`validate_with_provider=false`) so addresses are not disclosed to the provider before the user commits. Provider create returns a definitive 400 on a bad address (no transfer). Reject the deposit/pay-in address of another transfer as a recipient. Refund address uses the same rules.

---

## 6. Compliance integration

### 6.1 Order of operations (create path; quote path runs steps 1-4 only)

1. `PrivateSendFlags` + `PrivateSendReadiness::productionAllowed()` (middleware `EnsurePrivateSendOperational`). Fails -> 503 `PRIVATE_SEND_UNAVAILABLE`.
2. Guest check: `guests_enabled` must be true for token-based requests.
3. Strict jurisdiction (6.2).
4. Quote path ends here (provider GET). Create continues:
5. Recipient and refund validation, then sanctions screening (6.3), then the transaction in 5.5.
6. Provider POST only if `mode=live` implies `live_create_enabled` and screening was non-null and the user passes the allowlist.

### 6.2 Jurisdiction: what to reuse and what not

| Existing hook | Verified behavior | Use |
|---|---|---|
| `CheckJurisdiction` middleware (`jurisdiction:<product>`) | Users: `JurisdictionService::check` with `User->country`. Guests: country from `CF-IPCountry` only if `exchange.trust_country_header`; unknown country follows `exchange.guest_unknown_country_policy` (default `allow`). `.env.example` has `TRUST_COUNTRY_HEADER=false`. | **Not used as is.** Its guest default is fail-open. |
| `JurisdictionService::checkCountry($country,$product,$asset)` | Falls back across `(country,product,*)`, `(country,*,*)`, `('*',product,asset)`, `('*','*','*')`; no rule means deny | Not used for the decision, because a wildcard allow would allow Private Send. |
| `App\Models\JurisdictionRule` (read-only) | Fields used by the service: `country_code, product, asset_code, allowed, active, kyc_level_required, per_transaction_limit, manual_review_required, reason` | **Used directly** by `PrivateSendJurisdictionPolicy`: requires an active row with `product='private_send'` and `asset_code` equal to the asset or `*` for the exact country; no `*` country, no `*` product fallback. No row -> deny. `allowed=false` -> deny. `manual_review_required=true` -> deny (V1 has no review workflow). `kyc_level_required > 0` -> users need `kyc_status==='approved'` (same rule as private `resolveUserKycLevel`); guests -> deny. |
| Country source | | Users: `$user->country` (declared, weak; stated in the response notice that region checks are advisory until a geo provider exists). Guests: same header settings read from `config('exchange.*')` (read-only). If `trust_country_header=false`, guests have no country, so **guests are denied** (`JURISDICTION_BLOCKED`), regardless of `guest_unknown_country_policy`. `GeoLocationProviderInterface` is a null driver (PHASE0), so it adds nothing. |
| Rule rows | `jurisdiction_rules` rows for product `private_send` | Entered by compliance via the existing admin API. No row exists, so default is "nobody is allowed". |

Impact on Guest Exchange: none. Guest paths query other product keys; new rows are additive; `JurisdictionService::flushCache()` is already how admin edits propagate. Test: existing `CheckJurisdiction` tests and guest suite unchanged, plus a test showing a guest order passes with only `product='exchange'` rows present.

### 6.3 Sanctions and screening: fail closed

- Reuse the container binding `SanctionsScreeningInterface` (bound in `MonitoringServiceProvider` to `NullSanctionsScreening` by default; VERIFIED singleton, `driver()` returns `'null'`). This is the one place a vendor driver will be installed, so Private Send picks it up with no code change.
- Do **not** call `ScreeningGate::evaluate()` for the decision: it returns PROCEED for any product not in `fintech.compliance.sanctions.required_products`, and that list is empty and lives in a shared file (VERIFIED in `ScreeningGate::requiredFor`). `PrivateSendComplianceGate` re-implements the same fail-closed outcomes (exception, timeout, `not_screened`, `driver==='null'`, unknown status -> `PAUSE_SCREENING_UNAVAILABLE`; `hit` -> `PAUSE_SCREENING_HIT`) with "required" hard-coded true, and returns the existing `ScreeningDecision` value object (read-only reuse of `App\Domain\Compliance\ScreeningDecision`).
- Subject: `new ScreeningSubject(subjectId: quote uuid, addressHash: PrivateSendAddressHasher hash, assetCode, network, countryCode)`. **Gap (OPEN 6):** a real vendor needs the clear address, and the docblock on `ScreeningSubject` says no legally approved path to the clear address exists. Extending that class is a shared edit. Recommended: counsel decides; until then production readiness cannot pass, which is the intent.
- A pause is a **create refusal** (403 `PRIVATE_SEND_COMPLIANCE_HOLD`), not a created-then-held transfer, because V1 has no manual review workflow for private transfers and the guest-review module is guest-order-specific (not reusable without touching guest code).
- In `mock` and `sandbox` modes only, a `null` driver is allowed (tests and staging), and the transfer row stores `compliance_driver='null'`; the live create path refuses such rows.
- Monitoring rules (`app/Domain/Monitoring/*`) take `OrderSignals`, so they are order-shaped; not wired in V1 (recorded as a follow-up).
- Audit: `FinancialAuditWriter` is not called in V1 (flag `fintech.audit.enabled` default false; fail-closed 503 behavior when on couples Private Send availability to the audit stream; signature not examined here, UNVERIFIED). `private_send_transfer_events` is the V1 audit trail.

### 6.4 How the flag stays off in production

Layer 1: `AGIO_PRIVATE_SEND_ENABLED` default `false`; `bootstrap/providers.php` registers nothing when false. Layer 2 (inside the provider `register()`): if `app()->environment('production')`, require all of: `mode==='live'`, `SanctionsScreeningInterface` driver is not `'null'`, `AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED=true`, at least one active `jurisdiction_rules` row with `product='private_send'`, data key and hash key present. Otherwise the provider returns early (no routes, no schedule), `PrivateSendBootGuard` writes one critical log per 6 h, and `OperatorAlert::critical` fires. This is stricter than `GuestReviewBootGuard`, which only warns (VERIFIED). Layer 3: `EnsurePrivateSendOperational` re-checks the same readiness per request (cached for 30 s), so a binding change at runtime also closes the product. `php artisan private-send:readiness` prints the checklist for deploy review. CI deploy does not set the flag, and `.env.example` ships it `false`.

---

## 7. Jobs, queues, events

### 7.1 Queue choice

The repo uses Laravel Horizon on Redis for jobs (production supervisors `critical/high/default/low`, `.docker/supervisor/supervisord.conf` runs `laravel-horizon` and `laravel-scheduler`; `.env.docker` sets `QUEUE_CONNECTION=redis`, `.env.example` says `database`, so production env must be confirmed) and RabbitMQ only for outbound domain events via the outbox relay (`PublishOutboxEvents`, every minute). There is no Laravel RabbitMQ consumer. Therefore: **Horizon/Redis for all Private Send jobs, queues `default` and `low`, no new queue and no `config/horizon.php` edit**; RabbitMQ only through the existing outbox if events are approved. Jobs set `public int $tries = 1` for provider-touching jobs (precedent `SyncProviderStatuses`) because the scheduler re-dispatches; retry is by `next_sync_at`, not by queue retry, so a queue retry can never duplicate a POST. The POST is not queued at all.

| Job | Queue | Schedule | Notes |
|---|---|---|---|
| PollPrivateSendTransfers | default | every minute | claims rows with SKIP LOCKED + lease |
| SyncPrivateSendTransfer | default | dispatched | tries 1, timeout 30 |
| ResolveStaleCreateIntents | default | every minute | |
| ExpirePrivateSendQuotes | low | every minute | bulk UPDATE like `QuoteService::expireStaleQuotes` |
| DetectStuckPrivateSendTransfers | low | every 5 minutes | |
| PrunePrivateSendSensitiveData | low | daily | no-op while `retention.sensitive_days=null` |

Redis `allkeys-lru` can evict queue data (PHASE0 R10), so every job is a sweep over DB state and loses nothing if a dispatch is evicted.

### 7.2 Outbox events (OPEN decision 4; default OFF)

Names (existing style `entity.action`, e.g. `order.status_changed`): `private_send.transfer.created`, `private_send.transfer.state_changed`, `private_send.transfer.reconciliation_required`. Envelope identical to `OutboxEventFactory::envelope` (VERIFIED keys: `event_id, event_type, event_version, occurred_at, producer, correlation_id, causation_id, entity{type,id}, data`), `entity.type='private_send_transfer'`, written with `OutboxEvent::create([...])` in the same DB transaction as the transition. `data` carries only: transfer uuid, from/to state, asset, network, amounts as strings, `owner_type` (`user|guest`). No addresses, hashes, token, IP, or `user_id`. Guard: `AGIO_PRIVATE_SEND_OUTBOX_ENABLED=false` by default because the `agio.investigation` queue is bound to `#` and receives every type (PHASE0 R4), the investigation consumer's handling of unknown types was not traced, and `GuestExclusion` does not recognize private-send guests (R15). Relay retry/DLQ is the existing one: 5 attempts, `DEAD` status, `agio.dlx` and `agio.dead_letters` (PHASE0 section 10). Schema registration is done at runtime in the provider (7.1 table in 1.2).

DLQ/retry for the module's own work: failed jobs go to the standard `failed_jobs`; provider-state problems are not queue retries but reconciliation records with alerts.

---

## 8. Accounting

**V1 posts nothing.** AGIO never holds principal: the sender pays an external wallet to the provider-generated address, and the provider pays the recipient. Therefore: no `LedgerService::post`, no `LedgerPostingService::post`, no wallet row, no `balance_holds`, no `HoldService`. The v2 ledger is not called by any live flow and refuses guest references (VERIFIED in PHASE0 section 11); `fintech.ledger.reference_types` has no private-send entry and I do not add one. INV-GATE-1 forbids new financial operations before M09a governance anyway. Enforcement: `tests/Unit/Architecture/PrivateSendIsolationTest.php` fails if any class under `App\Domain\PrivateSend` or the HTTP layer references `LedgerService`, `LedgerPostingService`, `WalletLedgerService`, `HoldService`, `Order`, `Quote`, `ProviderAdapterFactory`, `LiquidityRouter`, `LiquidityProvider`, `ProviderApiLogger`, `ProviderHttpClient` (modeled on `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php`, VERIFIED to exist).

Records kept (operational evidence, not accounting): quotes with the provider's quoted `deposit_amount`/`receive_amount`/`fee_amount`; transfers with provider id, amounts, observed amounts, tx hashes (encrypted), compliance decision fields; append-only status history; redacted provider events; reconciliation records.

AGIO charges no fee of its own in V1. The deposit amount equals the provider's `fromAmount`. Any provider-side commission is in the provider's price (CONTRACT section 0 item 9) and is not visible to AGIO per transfer (no partner commission field documented).

### 8.1 Fee/revenue accounting options (separate; needs owner and accountant approval; nothing here is built)

| Option | What it is | Pros | Cons / needs |
|---|---|---|---|
| A. Statement register only (recommended default) | Table `private_send_revenue_statements` filled from the ChangeNOW partner statement; accountant books manually | zero touch of ledgers; works for guests; matches "design separately" | manual; needs ChangeNOW statement format (CONTRACT Q10) |
| B. Legacy `LedgerService` fee revenue | Post to `feeRevenueAccount` at completion | exists today | shared service, guest-excluded logic paths, best-effort failure handling; not appropriate |
| C. v2 ledger `private_send_fee` reference type | New whitelisted reference type, post once at settlement with deterministic idempotency key | proper double entry | edits `config/fintech.php` (shared), needs accountant G1/Q32 sign-off and INV-GATE-1, accounts are PROPOSED/disabled, guest handling decision (INV-GUEST-1 does not match a `private_send` reference with null user, so it needs an explicit rule) |
| D. AGIO surcharge | AGIO adds its own markup | | impossible without holding funds in V1 funding model; out of scope |

---

## 9. Observability

Metrics (new `PrivateSendMetricsCollector`, registered from the provider so they exist only while the flag is on; same `Prometheus::addGauge(...)->name(...)->label(...)->value(fn)` style as `AppMetricsCollector`, VERIFIED):
`private_send_transfers_by_state{state}`, `private_send_transfers_active`, `private_send_quotes_by_status{status}`, `private_send_create_unknown_open` (alert > 0), `private_send_reconciliation_open{kind,severity}`, `private_send_oldest_sync_age_seconds`, `private_send_provider_calls_total{operation,outcome}` and `private_send_provider_latency_ms_sum/_count{operation}` (cache counters, same pattern as `Cache::increment('metrics:idempotency:replays')`), `private_send_breaker_open`.
Alerts (via `OperatorAlert`, 5-minute dedup, Slack + Sentry as configured): critical for `create_unknown`, provider AUTH/FORBIDDEN, `provider_regression`, `status_unmapped`, readiness failure with flag on, `amount_mismatch`; warning for 429 bursts, stale polls, breaker open, fee-block spikes, jurisdiction denies spike. Grafana dashboard and alert rules as new files beside `wallet-holds-governance.*` (precedent). No Prometheus config edit: the existing scrape of `/prometheus` picks up new collectors.
Logs: JSON via existing `RequestId` and `LogContext` middleware (included automatically by the `api` group), module logs use channel default with the allowed keys in 3.5 only. Sentry breadcrumbs scrubbed by `PrivateSendRedactor`. Request IDs are stored on provider events (`X-Request-ID`).
Health: `HealthController` unchanged. `private-send:status` prints counts, oldest sync age, and open reconciliation records for on-call.

---

## 10. Frontend plan

Conventions verified: Next.js 14 App Router with route groups; `(app)/layout.tsx` redirects unauthenticated users to `/auth` (uses `useProfile`), so guest-capable pages cannot live in `(app)`; `frontend/middleware.ts` only guards a fixed `matcher` list that does not include `/private-send`, so no edit is needed; axios instance `http` in `frontend/lib/api/http.ts` (`withCredentials`, base URL from `NEXT_PUBLIC_API_BASE_URL`); react-query hooks (the existing `frontend/lib/hooks/index.ts` is monolithic, so new hooks live in a new file and `index.ts` is **not** edited); guest token pattern in `frontend/lib/guestOrderStore.ts`; Jest in `frontend/__tests__`; `npm run lint` is `next lint`, `npm test` is `jest`.

| Item | Path | Purpose |
|---|---|---|
| Public wizard page | `frontend/app/(marketing)/private-send/page.tsx` | asset+amount, fee breakdown, recipient, funding instructions; works for guests and users; shows "not available" on 404/503 |
| Status page | `frontend/app/(marketing)/private-send/[id]/page.tsx` | timeline, pay-in address with copy, countdown, states from section 4 |
| History | `frontend/app/(app)/private-send/history/page.tsx` | list for signed-in users, inside the existing authenticated shell |
| Metadata | `frontend/app/(marketing)/private-send/layout.tsx` | `robots: noindex`, no JSON-LD claims |
| API client | `frontend/lib/privateSend/api.ts` | `PrivateSendApi.{assets,quote,create,show,list}` using `http`; header `X-Guest-Token` |
| Types | `frontend/lib/privateSend/types.ts` | decimal fields typed as `string`, never `number` |
| Token store | `frontend/lib/privateSend/tokenStore.ts` | sessionStorage key `private-send-handles` (own key; does not import `guestOrderStore`) |
| Hooks | `frontend/lib/privateSend/hooks.ts` | `usePrivateSendAssets`, `useCreateQuote`, `useCreateTransfer`, `usePrivateSendTransfer(id)` with `refetchInterval` 5 s (awaiting), 10 s (active), none on terminal states |
| Components | `frontend/components/private-send/*` | wizard, fee breakdown (shows deposit, receive, fee amount, fee percent, warning style, blocks at threshold), recipient step with memo field when the asset requires it, pay-in instructions with exact amount and network warning, timeline, privacy notice |
| Tests | `frontend/__tests__/privateSend/*` | see 11.4 |

UX rules: single asset/network selector (no recipient asset/network selector); quote countdown from `expires_in_seconds` with automatic re-quote; fee warning with required acknowledgement checkbox; create button disabled until acknowledged; never display "anonymous", "untraceable" or similar; copy states routing is not a guarantee of anonymity; create_unknown screen says do not send funds; `provider_review` screen explains a provider verification and tells the user to contact support; no recipient address shown after submit except last4. Env flag `NEXT_PUBLIC_PRIVATE_SEND_ENABLED` only controls the optional nav link; page availability comes from the API.

Shared UI files that would need a one-line link (**flagged for approval, not planned for V1**): `frontend/components/shared/UserSidebar.tsx` (`NAV`), `frontend/app/(marketing)/LandingNav.tsx` (`NAV_LINKS`, on the landing page that hosts the guest wizard). No edit to `GuestExchangeWizard.tsx`, `guestOrderStore.ts`, `useGuestOrder.ts`, `frontend/lib/hooks/index.ts`, `frontend/middleware.ts`.

---

## 11. Test plan

### 11.1 Backend unit (`tests/Unit/PrivateSend`, `#[Group('private-send')]`)
State machine: every allowed edge, every denied edge, self-edges, terminal states, backward provider move rejected. `ChangeNowStatusMapper` against fixtures. `ChangeNowErrorClassifier` for every row of 3.4 including text/plain 401, numeric `error:404`, 429 with and without `Retry-After`. Adapter with `Http::fake()` and `Http::preventStrayRequests()` (precedent `tests/Unit/ChangeNowProviderTest.php` uses `Http::fake()`): estimate retries only GET; create performs exactly one request on timeout, 500, malformed 200, and on 400; headers never logged. Redactor: all fixture error bodies echoing addresses; assert no address in logs, `provider_events`, exception messages. Decimal math and fee percent with `DecimalString` edge cases (usdt/trx 5 -> 181%). Token service (hash, dummy-hash path). Hasher determinism and key separation from `fintech.monitoring.hash_key`. Poll scheduler cadence and jitter bounds. Quote TTL arithmetic. Readiness matrix. Jurisdiction policy: no row, wildcard-only row (must deny), explicit allow, `manual_review_required`, unknown country. Compliance gate: null driver, exception, `hit`, `clear`, `not_screened`, unknown status. Architecture test (8 above).

### 11.2 Backend feature (pgsql test DB `paymentexchange_test`, `DatabaseTransactions` like existing tests)
Quote then create for user and for guest (token flow); wrong token and other owner get identical 404; expired quote 410; duplicate create replay returns the same transfer and the fake records one POST; concurrent create (two simultaneous requests or a simulated lost race) results in one POST via the claim UPDATE; timeout, 5xx, process-death simulation (leave `create_requested`, run `ResolveStaleCreateIntents`) -> `create_unknown`, record opened, no address returned; resolve command both branches; poll: out-of-order statuses, repeated identical status adds no event, unmapped status, by-id 400/404 handling, 429 backoff, `finished` without payout evidence; abandon and expire clock transitions; append-only trigger rejects UPDATE/DELETE/TRUNCATE on events and provider events (assert SQLSTATE `P0001`); `down()` refuses with rows; flag off -> all routes 404, schedule has no Private Send job, collector absent; production readiness failures keep routes absent; outbox disabled writes zero `outbox_events` rows and enabled writes envelope without any address; rate limiter names resolve; admin endpoints require permission and mask addresses.

### 11.3 Guest Exchange regression proof (three independent proofs)
1. **Zero diff on guest paths.** CI/pre-merge command: `git diff --name-only <base>...HEAD` must contain none of the protected paths below (PHASE0 17.1, verified to exist where listed): `app/Http/Controllers/Api/Guest/*`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Services/{GuestLimitService,OrderManualReviewService,OrderService,QuoteService,JurisdictionService,FeeCalculator}.php`, `app/Domain/GuestReview/*`, `app/Jobs/{ProvisionDepositAddress,SyncProviderStatuses,ExpireQuotes,ExpireGuestAccount,ProcessWebhookEvent}.php`, `app/Exchange/**`, `app/Http/Middleware/{CheckJurisdiction,VerifyProviderWebhook,IdempotencyKey,IdempotencyMiddleware}.php`, `routes/api.php`, `routes/console.php`, `app/Providers/AppServiceProvider.php`, `bootstrap/app.php`, `config/{providers,exchange,fintech,horizon,cors,outbox_schemas,investigation_events,rabbitmq}.php`, `database/migrations/*` older than `2027_07_01_000001`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/*`, `frontend/middleware.ts`. The only allowed modified existing files: `bootstrap/providers.php`, `.env.example`.
2. **Existing guest suites unchanged and green** (record baseline counts on the base commit first, then compare; some may already fail): `php artisan test --group=guest-exchange-regression` (VERIFIED group on 15 files, including all of `tests/Feature/GuestExchange/*`, `tests/Feature/GuestReview/GuestReviewGuestFacingTest.php`, `tests/Feature/Monitoring/MonitoringGuestFlowIdenticalTest.php`, `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php`) plus named classes `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`, `tests/Feature/Phase2b2/GuestHoldIsolationTest.php`, `tests/Feature/GuestExchange/GuestGovernanceIsolationTest.php`, `tests/Feature/GuestExchange/GuestWalletHardeningIsolationTest.php`. Run each twice: flag false (default) and `AGIO_PRIVATE_SEND_ENABLED=true` with mode `mock`, because the provider only boots in the second case.
3. **New isolation tests** (`tests/Feature/PrivateSend/GuestExchangeIsolationTest.php`): row counts in `orders`, `quotes`, `order_events`, `provider_executions`, `provider_api_logs`, `webhook_events`, `outbox_events` (flag off) are unchanged after a full Private Send quote+create+poll cycle; `liquidity_providers.consecutive_failures` and `circuit_open` for ChangeNOW unchanged after forced provider failures; `GuestOrderController::store` rejects a Private Send quote uuid (404); `ProviderAdapterFactory::ADAPTERS` and `LiquidityRouter` unchanged (reflection); `Schedule` event list with flag false equals the list captured from `routes/console.php`; route list diff shows only `api/v1/private-send/*` and `api/v1/admin/private-send/*` added.

### 11.4 Frontend (Jest, `frontend/__tests__/privateSend/`)
API client header handling (`X-Guest-Token`), token store (sessionStorage, own key), fee breakdown thresholds and acknowledgement gating, quote countdown and re-quote, state timeline for all 14 states including `create_unknown` and `provider_review`, copy lint (a test that fails if rendered text contains "anonymous", "untraceable", "untrackable"), 404/503 availability screen, no recipient address after submit. Nav snapshot unchanged with env unset (only if the nav link is approved).

### 11.5 Commands (from repo files)
`php artisan test --group=private-send` ; `php artisan test --filter=PrivateSend` ; `php artisan test` (full) ; `./vendor/bin/pint --test` (Makefile `lint` runs `./vendor/bin/pint`) ; `cd frontend && npm test && npm run lint && npm run build` ; `php artisan migrate --pretend` and `php artisan migrate:rollback --step=5` on a scratch database ; `php artisan route:list --path=private-send` ; `php artisan private-send:readiness`.
No test uses the production key, no real HTTP call (`Http::preventStrayRequests()`), and fixtures under `tests/Fixtures/private_send/changenow/` are built from the verified contract responses (estimate 200 and 400, create 200 and 400 with echoed address from the doc sample, by-id 400 numeric 404, by-id 403, 401 text/plain) plus **clearly named synthetic** statuses `status_*_assumed.json` so nobody mistakes them for observed data.

---

## 12. Deployment, rollout, rollback

CI facts (VERIFIED in PHASE0 from `.github/workflows/deploy.yml`): push to `main` -> SSH, `git reset --hard origin/main`, `docker compose build --no-cache app`, `php artisan migrate --force`, `config:cache`, `route:cache`. No test gate. So the five migrations run in production on the first deploy that contains them, whatever the flag says.

Keeping migrations backward compatible: new tables only; no ALTER/INDEX/TRIGGER on existing tables (no lock on hot tables); `IF NOT EXISTS`; no data backfill; no dependence on app code; old code and new code both run against the schema; FK only to `users(id)`. Migrations are never conditional on the flag (a skipped migration would still be recorded as run). Pre-merge checks: `migrate --pretend` output reviewed, migrate then rollback on a staging copy (empty tables, so rollback succeeds), and `migrate:status`.

Keeping the flag off: `.env.example` ships `AGIO_PRIVATE_SEND_ENABLED=false`; the deploy writes `.env` from a GitHub secret and does not set the flag; env is read only inside `config/private_send.php`, so `config:cache` bakes the value; with the flag false at `route:cache` time the routes do not exist. Because routes and schedule are baked at deploy, **turning the flag on needs a rebuild of caches and a Horizon restart** (`php artisan config:cache && php artisan route:cache && php artisan horizon:terminate`; supervisor restarts it). Ship the migration PR first (flag off), then the code in a later PR, so the schema change is separated.

Rollout stages (each needs approval, section 15):
1. Merge dark: flag off. Verify routes absent, schedule unchanged, guest suites green.
2. Staging, `mock` mode, flag on: full flows via fixtures.
3. Staging, `sandbox` mode: real GET estimates only; confirm the fee data and `rateId` TTL over time.
4. One owner-approved real transfer at the minimum amount (CONTRACT section 14 item 9), `live` mode, `live_create_enabled=true`, allowlist of internal user ids, guests off, outside Guest Exchange code paths. Purpose: confirm create response, `by-id` fields for a PT id, status sequence. Update fixtures and `ChangeNowStatusMapper`, flip mapping labels from ASSUMED to CONFIRMED in `docs/fintech/PRIVATE_SEND.md`.
5. Production only after real screening is operational and compliance sign-off: registered users first, guests last.

Rollback: (a) stop new transfers without losing polling: `AGIO_PRIVATE_SEND_CREATE_ENABLED=false` + cache rebuild + `horizon:terminate`; quotes and creates return 503, reads and polling continue. (b) Full off (`AGIO_PRIVATE_SEND_ENABLED=false`) stops polling, so first check `php artisan private-send:status` shows zero active transfers or the owner accepts that in-flight transfers go unobserved. (c) Migrations are not rolled back while rows exist. (d) No ledger, wallet, hold or order rows exist, so there is nothing to reverse. (e) For a misbehaving provider: stop creation, keep polling, work the reconciliation records, give ChangeNOW the provider ids (refund/continue handling is manual support until verified). Optional runtime kill switch without redeploy via `SettingService::get('private_send_create_enabled', false)` is possible (the guest kill switch `guest_exchange_enabled` is the precedent, VERIFIED) but needs a settings row (data change); listed as OPEN 14.

---

## 13. Risks and open decisions (numbered; recommended default for each)

Risks (with mitigation in this design): R1 status contract for PT ids unverified (isolated behind `ChangeNowStatusMapper`, one live test in stage 4). R2 duplicate transfer on ambiguous create (claim UPDATE + no retry + `create_unknown`). R3 provider errors echo addresses (redactor, own provider events table). R4 `agio.investigation` bound to `#` (outbox off by default). R5 guest fail-open jurisdiction and screening gates (strict own policy and gate). R6 CORS header list (reuse `X-Guest-Token`). R7 Redis eviction (DB-backed correctness). R8 auto-migrate on push (additive only). R9 fees can exceed 100% of the amount (warn/block thresholds). R10 privacy product amplifies AML exposure (production disabled until compliance operational). R11 APP/data key loss makes `_enc` columns unreadable (key backup in secret manager, separate from APP_KEY; documented in runbook). R12 `Idempotency-Key` header exists but is not authoritative (documented).

Open decisions for the owner:

| # | Decision | Recommended default |
|---|---|---|
| 1 | Accept same-asset, same-network only for V1 (no recipient asset selector) | Yes |
| 2 | Accept "no auto-retry; ambiguous create goes to manual reconciliation" | Yes, until ChangeNOW confirms a lookup path |
| 3 | Operator resolution of `create_unknown`: artisan command vs admin write API with step-up | Artisan command in V1 |
| 4 | Publish `private_send.*` outbox events to `agio.events` / investigation consumer | Off. Decide with the investigation owner; opaque payloads only |
| 5 | Guests allowed at all, and when | Off (`guests_enabled=false`); registered users first; guests last, after counsel |
| 6 | Sanctions vendor, and whether the clear recipient address may be sent to it (requires extending shared `ScreeningSubject`) | Counsel decision; production blocked until done |
| 7 | Jurisdiction allow-list rows for `product='private_send'` and a geo source for users (declared country is weak) | Compliance enters rows; none = nobody allowed |
| 8 | XMR and other privacy coins | Disabled in config |
| 9 | Guest header name: reuse `X-Guest-Token` vs new header (needs `config/cors.php` edit) | Reuse `X-Guest-Token` |
| 10 | Fee thresholds: warn 5%, block 15% | As stated; owner may tighten |
| 11 | Per-asset min/max and per-transfer limits (config; `jurisdiction_rules.per_transaction_limit` unit is ambiguous) | Config limits; ignore rule limits in V1 |
| 12 | Refund address: optional but strongly encouraged; sender-address refund default has privacy impact and PT refund behavior is unknown | Optional field, UI explains |
| 13 | Encrypted recipient retention period and purge | Keep until terminal + counsel decision (`retention.sensitive_days=null`) |
| 14 | Runtime kill switch via `SettingService` (needs settings row) vs env + redeploy | Env first; add the setting only if wanted |
| 15 | Dedicated Horizon supervisor/queue for Private Send (edit `config/horizon.php`) | No; use `default` and `low` |
| 16 | Nav link in `UserSidebar.tsx` / `LandingNav.tsx` | Defer; URL only |
| 17 | Send `userId` to ChangeNOW on create/estimate for later lookup (enablement unverified; discloses an identifier) | No; ask ChangeNOW first |
| 18 | `x-forwarded-for` on PT create | Not sent (documented only for swap create) |
| 19 | Live test transfer approval, amount, asset, and funding wallet | Owner-approved minimum amount, internal account |
| 20 | Fee accounting option (section 8.1) | A: statement register, no ledger postings |
| 21 | Admin "reveal full recipient address" for support | Not in V1; hash + last4 only |
| 22 | Provider-side address validation call (`/v2/validate/address`) | Off (privacy) |
| 23 | `deposit_window_hours` (24) and `abandon_after_days` (30) while PT pay-in lifetime is unknown | As stated, PLACEHOLDER |
| 24 | Data key handling: dedicated `AGIO_PRIVATE_SEND_DATA_KEY` vs `APP_KEY` encrypter | Dedicated key, required in production |

---

## 14. Incremental implementation sequence (small reviewable steps)

Each step ends buildable and green. "Guest check" = the guest regression run from 11.3 item 2 with the flag false, unless stated.

| Step | Work | Files | Verification |
|---|---|---|---|
| 0 | Record baseline: run guest suites on base commit, save pass/fail counts and the protected-paths list | none (notes in task folder) | `php artisan test --group=guest-exchange-regression` result stored |
| 1 | Migrations 000001-000005 + models (events models immutable) | `database/migrations/2027_07_01_*`, `app/Domain/PrivateSend/Models/*` | `php artisan migrate`, `migrate:rollback --step=5` on an empty scratch DB, trigger tests, `down()` refuses with rows. **Approval gate A** (schema ships to prod on merge) |
| 2 | Config, flags, readiness, boot guard, provider skeleton (no routes), `bootstrap/providers.php` 3-line edit | `config/private_send.php`, `PrivateSendFlags`, `PrivateSendReadiness`, `PrivateSendBootGuard`, `PrivateSendServiceProvider`, `bootstrap/providers.php` | Unit: provider list unchanged with flag false; readiness matrix; guest check; `git diff --name-only` shows only allowed files. **Gate B** (touches shared bootstrap) |
| 3 | Pure domain pieces: enums, DTOs, state machine, poll scheduler, hasher, redactor, token service, encrypted cast | `app/Domain/PrivateSend/*` | `php artisan test --group=private-send` unit tests, architecture test |
| 4 | Provider port + mock adapter + fixtures + resolver | `Contracts`, `Providers/Mock*`, `Providers/PrivateSendProviderResolver`, `tests/Fixtures/...` | Unit tests with `Http::preventStrayRequests()`; no HTTP |
| 5 | ChangeNOW adapter (estimate, create, status), classifier, mapper, breaker, call logging to `provider_events` | `Providers/ChangeNow*`, `PrivateSendCircuitBreaker` | Unit tests with `Http::fake()` for every row of 3.4; address-leak test. **Gate C** (provider behavior) |
| 6 | Compliance gate and strict jurisdiction policy | `PrivateSendComplianceGate`, `PrivateSendJurisdictionPolicy` | Unit tests incl. wildcard-allow-only denies and null driver denies. **Gate D** (compliance) |
| 7 | Quote service + `QuoteController` + routes file + limiters + middleware | `PrivateSendQuoteService`, controllers, requests, resources, `routes/private_send.php` | Feature tests: quote user/guest, fee levels, throttles, flag-off 404, `route:list` diff. Guest check with flag on, mode mock |
| 8 | Transfer service create path (intent-first, claim, outcome persistence, `create_unknown`), `TransferController` create/show/list | `PrivateSendTransferService`, controllers | Feature tests: replay, concurrency, timeout/5xx/malformed, ownership 404s |
| 9 | Status synchronizer, poll jobs, schedule registration, expiry/stale/watchdog jobs | `Jobs/*`, `PrivateSendStatusSynchronizer`, provider `callAfterResolving` | Feature tests with fake clock; schedule list equals existing when flag off |
| 10 | Reconciliation service, artisan commands, read-only admin endpoints, permission seeder | `PrivateSendReconciliationService`, `Console/*`, admin controllers, seeder | Feature tests: resolve command both branches, admin masking, permission. **Gate E** (operator powers over provider-linked records) |
| 11 | Outbox event factory (disabled) | `PrivateSendEventFactory` | Tests: disabled writes zero rows; enabled envelope has no address. **Gate F** (event publishing to shared broker) before enabling |
| 12 | Metrics collector, alerts, Grafana files | `Metrics/*`, `.docker/monitoring/grafana/*` new files | Collector test; dashboard JSON validity; alert dry-run |
| 13 | Guest Exchange isolation tests | `tests/Feature/PrivateSend/GuestExchangeIsolationTest.php` | Section 11.3 item 3 passes; guest suites green flag false and flag true/mock |
| 14 | Frontend client, store, hooks, components, pages (no nav link) | `frontend/lib/privateSend/*`, `frontend/components/private-send/*`, `frontend/app/(marketing)/private-send/*`, `frontend/app/(app)/private-send/history/page.tsx` | `npm test`, `npm run lint`, `npm run build`; copy-lint test |
| 15 | Docs and runbook (`docs/fintech/PRIVATE_SEND.md`), `.env.example` block | docs, `.env.example` | review; readiness command output attached |
| 16 | Staging mock then sandbox rehearsal | none | checklist run, `private-send:status`, metrics visible. **Gate G** (staging enablement) |
| 17 | Owner-approved live minimum transfer | none | evidence stored; update fixtures/mapper labels. **Gate H** (real money, provider contract) |
| 18 | Production enablement for registered users, then guests | env only | **Gates I, J** |

---

## 15. Approval gates (explicit owner approval needed)

| Gate | Step | Why |
|---|---|---|
| A | 1 | Migrations auto-run in production on merge to `main`; permanent schema |
| B | 2 | Edit to shared `bootstrap/providers.php`; also approval of the isolation approach (new tables, new provider interface, new route file, flag-gated provider) |
| C | 5 | Provider behavior: first code that can send a real POST to ChangeNOW; mode and live-create locks |
| D | 6 | Compliance: jurisdiction rule policy, sanctions fail-closed semantics, use of `SanctionsScreeningInterface`, guest eligibility, XMR |
| E | 10 | Operator resolution of ambiguous provider transfers and admin visibility of recipient data |
| F | 11 | Publishing `private_send.*` to `agio.events` and the investigation consumer (shared broker, PHASE0 R4/R15) |
| G | 16 | Staging enablement with real provider GETs |
| H | 17 | Any real-money transfer, including the single minimum-amount test |
| I | 18 | Production enablement for registered users (needs real screening operational, compliance attestation, counsel sign-off) |
| J | 18 | Guest access in production |
| K | any | Any edit to a protected path in 11.3 item 1, a nav link (`UserSidebar.tsx`/`LandingNav.tsx`), `config/cors.php`, `config/horizon.php`, `config/fintech.php`, ledger reference types, or fee accounting option B/C |

---

## 16. Evidence (files opened in this step)

- `bootstrap/providers.php`, `bootstrap/app.php` (routing, middleware aliases, no extra route files), `app/Providers/ReconciliationServiceProvider.php`, `app/Providers/ComplianceServiceProvider.php`, `app/Providers/AppServiceProvider.php` lines 120-230 (limiters, Prometheus registration).
- `routes/api.php` (structure: `v1` + `throttle:api` + `api.maintenance`; guest routes at `guest/orders`; `jurisdiction` middleware on `quotes`, `guest/orders`, `orders`, `swap/quote`), `routes/console.php` (existing schedule style).
- `config/horizon.php` (queues), `config/cors.php` (explicit `allowed_headers`), `config/providers.php` `changenow` block, `config/fintech.php` (`compliance.fail_closed`, `required_products=[]`, `monitoring.hash_key`, ledger reference types), `config/exchange.php` (`trust_country_header`, `guest_unknown_country_policy`), `.env.example` / `.env.docker` (queue connection, `TRUST_COUNTRY_HEADER=false`), `config/outbox_schemas.php`, `config/investigation_events.php`.
- `app/Domain/Compliance/ScreeningGate.php`, `ScreeningDecision.php`, `app/Domain/Monitoring/Screening/{SanctionsScreeningInterface,ScreeningSubject,ScreeningResult}.php`, `app/Domain/Monitoring/SubjectHasher.php`, `app/Http/Middleware/CheckJurisdiction.php`, `app/Services/JurisdictionService.php`.
- `app/Services/Providers/{ProviderHttpClient,ProviderApiLogger,ProviderResponseRedactor,RetryPolicy}.php`, `app/Exceptions/Provider*.php`.
- `app/Services/OutboxEventFactory.php`, `app/Models/OutboxEvent.php`, `app/Services/Outbox/EventSchemaRegistry.php`, `app/Jobs/ProcessOutboxEventJob.php`, `app/Services/OrderService.php` (outbox insert), `app/Services/OperatorAlert.php`.
- `app/Http/Controllers/Api/QuoteController.php` (optional Sanctum via `user('sanctum')`), `app/Http/Controllers/Api/Guest/GuestOrderController.php` (token pattern), `app/Http/Middleware/IdempotencyKey.php`, `app/Services/SettingService.php`.
- `database/migrations/2027_04_01_000001_create_guest_review_case_tables.php` (raw SQL, trigger, `down()` guard), migration list (latest `2027_06_02_000003`), `app/Domain/GuestReview/{GuestReviewBootGuard,GuestReviewTransitionMap}.php`.
- `app/Metrics/AppMetricsCollector.php`, `.docker/monitoring/**` file list, `tests/**` file list for guest groups and architecture test, `phpunit.xml`, `Makefile`.
- Frontend: `frontend/middleware.ts`, `frontend/lib/api/http.ts`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/index.ts`, `frontend/app/(marketing)/layout.tsx`, `LandingNav.tsx`, `components/shared/UserSidebar.tsx`, `frontend/app/(app)/layout.tsx` (auth redirect), `frontend/package.json` scripts.

**UNVERIFIED in this step:** how production sets `QUEUE_CONNECTION`; the `FinancialAuditWriter` call signature; `ChangeNOW` PT status endpoint and statuses; 429 body/`Retry-After`; whether PT `rateId` is single-use; behavior of the investigation consumer for unknown event types; that a provider-loaded route file receives the `api` prefix and middleware exactly as `routes/api.php` does (step 7 verifies with `route:list` and a middleware-stack assertion); `jurisdiction_rules` column list beyond the fields read by `JurisdictionService`.

## 17. Conclusions and recommendations

1. Build Private Send as an isolated module that adds exactly one line-group to a shared file (`bootstrap/providers.php`), with every other integration point done from its own service provider. This keeps the Guest Exchange diff at zero and gives a mechanical proof (path diff, guest suites, isolation tests).
2. Do not reuse `ScreeningGate`, `CheckJurisdiction` or `JurisdictionService::checkCountry` as decision makers. Reuse the `SanctionsScreeningInterface` binding and read `jurisdiction_rules` strictly. Both existing gates fail open in their default configuration.
3. Treat the first live provider call as a gated, owner-approved experiment (step 17). Until then every status mapping is ASSUMED and lives in one class.
4. Keep accounting out of V1. Decide fee accounting separately (option A recommended).
5. Resolve open decisions 4, 5, 6, 7 and 19 before steps 11, 16, 17 and 18; steps 0 to 15 can proceed under gates A to F without any real-money exposure.
