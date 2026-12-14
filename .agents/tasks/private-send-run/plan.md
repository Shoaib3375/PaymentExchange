# Private Send Implementation Plan (proposal section 14, steps 0 to 15)

Source of truth: `brief.md`, `private-send-stage-c-proposal.md` (called "P" below, section numbers are P's), `private-send-api-contract.md` (+ Addendum a-f), `baseline.md`, `env-notes.md`.
Decision on workflow shape: the work is one tightly coupled module, so it is NOT split into FEAT artifacts. The existing implement-and-review loop runs this plan.

## 0. Ground rules for the implementer

- WT = `e:/laravel/payments/PaymentExchange/.worktrees/private-send` (branch `feature/private-send`, base `b2c2dd6`). Every command runs with cwd = WT, or `git -C WT`. Relative paths land in the main working tree, which another workflow is editing: never touch it.
- Never: push, merge, rebase, stash, reset, checkout, `--no-verify`, edit existing tests, run migrations on any DB except `agio_private_send_scratch`, run steps 16-18.
- PHP test command: `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send` (never `php artisan test`: it would use `.env.testing` and the shared `paymentexchange_test` DB). Never commit `phpunit.private-send.xml`.
- Artisan on scratch DB (set first in each shell): `$env:DB_HOST='127.0.0.1'; $env:DB_PORT='5436'; $env:DB_DATABASE='agio_private_send_scratch'` then `php artisan <cmd> --env=testing --force`.
- Run PHPUnit runs serially, never concurrently (deadlock seen in baseline).
- Horizon/pcntl commands cannot run locally. Report as "not run".
- Money: decimal strings only, `App\Domain\Money\DecimalString::parse()` (returns Brick `BigDecimal`; rejects floats/ints). No `float`, no `(float)`, no `round()` on money. `Phase2b1NoFloatMoneyTest` in `tests/Unit/Architecture` is the precedent for a no-float scan; the new isolation test should include a similar scan of `app/Domain/PrivateSend`.
- Style: PHPUnit attributes `#[Group('private-send')]`; new tests only. Every new PHP file: `php -l` then `./vendor/bin/pint <file...>` (the Makefile runs bare `./vendor/bin/pint`; run it only on new files so no existing file is reformatted), final `./vendor/bin/pint --test` over the new paths.
- Patterns to copy (read before use): `bootstrap/providers.php` (flag-gated `ReconciliationServiceProvider` block), `database/migrations/2027_04_01_000001_create_guest_review_case_tables.php` (pgsql-only raw SQL, `IF NOT EXISTS`, bigserial + uuid, `down()` refuses with rows), `app/Domain/GuestReview/GuestReviewTransitionMap`, `GuestReviewReadiness`, `GuestReviewBootGuard`, `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php`, `tests/Unit/ChangeNowProviderTest.php`, `app/Metrics/AppMetricsCollector.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/api/http.ts`.
- Latest existing migration is `2027_06_02_000003_*`; new ones are `2027_07_01_000001..000005`.

## 1. Allowed existing-file edits (the complete list)

| File | Edit | Step |
|---|---|---|
| `WT/bootstrap/providers.php` | add `use App\Providers\PrivateSendServiceProvider;` and the 3-line `if (config('private_send.enabled', false)) { $providers[] = PrivateSendServiceProvider::class; }` after the Reconciliation block | 2 |
| `WT/.env.example` | append `AGIO_PRIVATE_SEND_*` block, all defaults off/empty | 15 |

No other existing file is modified. In particular: frontend `lib/hooks/index.ts`, `middleware.ts`, `GuestExchangeWizard.tsx`, `guestOrderStore.ts` are not edited. `.gitignore`/`.git/info/exclude` unchanged.

## 2. Protected-paths list (diff check)

Run after every step and at the end:

```
git -C WT diff --name-only b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5...HEAD
```
Every output path must be either new (`git diff --name-status` shows `A`) or one of the two allowed edits above (`M`). Zero output may match any of:

```
app/Http/Controllers/Api/Guest/
app/Models/GuestExchange.php
app/Http/Resources/GuestExchangeResource.php
app/Services/GuestLimitService.php  app/Services/OrderManualReviewService.php  app/Services/OrderService.php
app/Services/QuoteService.php  app/Services/JurisdictionService.php  app/Services/FeeCalculator.php
app/Domain/GuestReview/
app/Jobs/ProvisionDepositAddress.php  SyncProviderStatuses.php  ExpireQuotes.php  ExpireGuestAccount.php  ProcessWebhookEvent.php
app/Exchange/
app/Http/Middleware/CheckJurisdiction.php  VerifyProviderWebhook.php  IdempotencyKey.php  IdempotencyMiddleware.php
routes/api.php  routes/console.php
app/Providers/AppServiceProvider.php  bootstrap/app.php
config/providers.php  config/exchange.php  config/fintech.php  config/horizon.php  config/cors.php
config/outbox_schemas.php  config/investigation_events.php  config/rabbitmq.php
database/migrations/ files older than 2027_07_01_000001 (any M/D/R status)
frontend/app/(marketing)/GuestExchangeWizard.tsx  frontend/lib/guestOrderStore.ts  frontend/lib/hooks/
frontend/middleware.ts  frontend/components/shared/UserSidebar.tsx  frontend/app/(marketing)/LandingNav.tsx
any ledger reference type (config/fintech.php ledger.reference_types, app/Domain/Ledger*, app/Services/Ledger*)
tests/ files that already exist at base (status M/D/R)
```
Add a PowerShell helper `.agents/tasks/private-send-run/diffcheck.ps1` (outside the worktree, not committed) that fails if any non-`A` path other than the two allowed ones appears, or any protected pattern matches. Use it in every step's verification as `diffcheck`.

## 3. Decision points (ambiguities, with recommendation)

D1. Test DB: proposal says `paymentexchange_test`; env-notes forbids it. **Use scratch DB via `phpunit.private-send.xml`.** Document in the report.
D2. Status endpoint: config `private_send.provider.status_path`, default `/v2/exchange/by-id`, header auth, key never in URL (Addendum a). Add config `status_id_param` default `id` (query param). The v1 path-key URL is not implemented; a unit test asserts the adapter never puts the key in a URL (`Http::assertSent` on request URL).
D3. `x-forwarded-for` on create: config `private_send.provider.forward_end_user_ip` default `false`, documented open question (Addendum c). Unit test: header absent by default, present with the option on and an IP given. IP is never stored or logged.
D4. Live-create lock, exact rule (applies in the resolver AND again inside the adapter's `create()` as a defense in depth): a real POST is possible only if `mode==='live'` AND `live_create_enabled===true` (`AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED`, default false) AND `create_enabled` AND flag `enabled` AND compliance driver is not `null` AND (user id in `live_create_allow_user_ids`; empty list = nobody; guests never in live). `sandbox` and `mock` physically cannot construct the real `create` path (the Sandbox adapter has no reference to the real adapter's `create`). The `Http` facade is not touched by mock/sandbox create. Test matrix with `Http::preventStrayRequests()` + `Http::fake()` + `Http::assertNothingSent()` for every combination that must not POST.
D5. Mode validation: unknown `AGIO_PRIVATE_SEND_MODE` value falls back to `mock` (safest) and readiness reports it. Recommended over throwing.
D6. Production readiness guard: implement as P 6.4 (provider `register()` returns early in production unless all conditions hold). Recommended: yes, since the brief requires production off by default.
D7. Provider sandbox mode `validateAddress`: off (decision 22).
D8. `userId` not sent to ChangeNOW (decision 17, Addendum f). Config `send_user_id=false` is NOT added (YAGNI); the DTO has no field.
D9. Timestamps of the new migrations are fixed at `2027_07_01_00000N` (matches P). Recommendation: keep.
D10. Outbox events: `PrivateSendEventFactory` is built, disabled by default, no runtime schema registration is wired unless the flag is on. Registration via `config()->set` in the provider `register()` (not `mergeConfigFrom`). Recommended per P 1.2.
D11. Create is synchronous in the request (P 5.5). Keep.
D12. Admin permission seeder `PrivateSendPermissionsSeeder` is created but NOT run on any DB beyond scratch; do not add it to `DatabaseSeeder` (existing file).
D13. Scheduling and limiters live in the provider (`callAfterResolving(Schedule::class, ...)`, `RateLimiter::for`). Because the provider is only registered with the flag on, flag-off route:list and schedule:list must be identical to base.
D14. Frontend nav link: not added (decision 16). `NEXT_PUBLIC_PRIVATE_SEND_ENABLED` is not used by any shared file.
D15. Status-mapper unknown/`expired`/`cancelled` statuses: no transition, `status_unmapped` record, critical alert (P 4.3). Never map to `completed`.
D16. `ScreeningSubject` extension is not done (shared edit). Gate passes the address hash only; production readiness can therefore never pass until counsel resolves decision 6. Recommended: leave as designed.
D17. If a step's design assumption turns out wrong in the real code (class missing, signature differs), prefer adapting the new code over touching existing code; if impossible, stop and call `send_message` with severity warning.

## 4. Test strategy (applies to every step)

- No test may reach the network. Every PrivateSend test class (unit and feature) calls `Http::preventStrayRequests()` in `setUp()` through a shared trait `tests/Support/PrivateSend/PreventsRealHttp.php` (new file) that also sets `config(['private_send.provider.api_key' => 'test-key-not-real'])`. Tests that exercise the adapter use `Http::fake([...])` with fixtures from `tests/Fixtures/private_send/changenow/`.
- A test (`PrivateSendNoRealHttpTest`) asserts: with mode `mock` and `sandbox`, a full create flow calls `Http::assertNothingSent()` for POST; with mode `live` and any lock missing, `Http::assertNothingSent()`.
- Config in tests set via `config([...])`, never via real env.
- Feature tests use `DatabaseTransactions` on the scratch DB (precedent: existing tests). Tests touching the append-only trigger use SQLSTATE `P0001` assertions.
- API key value is never printed in logs/reports; fixtures contain no real key.

---

## 5. Checklist

- [ ] **Step 0. Baseline and protected-path capture (no code).**
  Baseline already recorded in `baseline.md` (124 tests, 984 assertions, 0 failures, 1 skipped). Work: write `diffcheck.ps1` in the task folder (see section 2) and run it on the clean tree (expect pass, no diff). Re-run `php vendor/bin/phpunit -c phpunit.private-send.xml --group guest-exchange-regression --display-skipped` once to capture the skipped test name, append to `baseline.md`. Do not commit (no worktree files change).
  Files: `.agents/tasks/private-send-run/diffcheck.ps1`, `.agents/tasks/private-send-run/baseline.md` (append).
  Verify: `diffcheck` exits 0; group run shows 97 tests OK.
  Commit: none.

- [ ] **Step 1. Migrations 000001-000005 and models.**
  Create five additive pgsql-only migrations per P section 2 (quotes, transfers, transfer_events, provider_events, reconciliation_records), with CHECK constraints for states, `numeric(38,18)` money, `_enc` text columns, hash char(64)+last4 columns, unique `quote_id`, append-only triggers on `transfer_events` and `provider_events` (reject UPDATE/DELETE/TRUNCATE, SQLSTATE P0001), FKs only to `users(id)` with RESTRICT, `down()` refuses with rows then drops in reverse. Create models (events models throw on update/delete like `OrderEvent`; `$hidden` on every `_enc`), the `PrivateSendEncrypted` cast (dedicated key from `config('private_send.data_key')`, falls back to `APP_KEY` only in local/testing). Config key is needed here, so create a minimal `config/private_send.php` early ONLY if the cast reads it; otherwise cast takes the key via constructor argument and step 2 supplies the config.
  Files (all under WT): `database/migrations/2027_07_01_000001_create_private_send_quotes_table.php`, `..._000002_create_private_send_transfers_table.php`, `..._000003_create_private_send_transfer_events_table.php`, `..._000004_create_private_send_provider_events_table.php`, `..._000005_create_private_send_reconciliation_records_table.php`, `app/Domain/PrivateSend/Models/{PrivateSendQuote,PrivateSendTransfer,PrivateSendTransferEvent,PrivateSendProviderEvent,PrivateSendReconciliationRecord}.php`, `app/Domain/PrivateSend/Casts/PrivateSendEncrypted.php`, `tests/Feature/PrivateSend/MigrationsTest.php`, `tests/Feature/PrivateSend/ModelsTest.php`.
  Verify (cwd WT, scratch env vars set): `php -l` each file; `php artisan migrate --env=testing --force` (applies 5); `php artisan migrate:rollback --step=5 --env=testing --force` (rolls back clean on empty tables); `php artisan migrate --env=testing --force` again; `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send` (trigger tests, `down()` refuses with rows, encrypted columns not in `toArray()`); `diffcheck`. Do not use `migrate:fresh`.
  Commit: `feat(private-send): add additive private send tables and models (step 1)`

- [ ] **Step 2. Config, flags, readiness, boot guard, provider skeleton, bootstrap edit.**
  Create `config/private_send.php` per P 3.2 with ALL defaults safe: `enabled=false` (`AGIO_PRIVATE_SEND_ENABLED`), `mode='mock'`, `create_enabled=true`, `live_create_enabled=false`, `live_create_allow_user_ids=[]`, `guests_enabled=false`, `outbox_enabled=false`, `compliance_attested=false`, `provider.status_path='/v2/exchange/by-id'`, `provider.forward_end_user_ip=false`, `provider.validate_with_provider=false`, fee warn 5 / block 15, `assets` allow-list with XMR disabled, `retention.sensitive_days=null`. `env()` appears only in this file. Create `PrivateSendFlags` (only reader of flags; normalizes unknown mode to `mock`, D5), `PrivateSendReadiness`, `PrivateSendBootGuard`, `PrivateSendServiceProvider` (skeleton: production guard per D6, no routes yet), `PrivateSendReadinessCommand` (`private-send:readiness`). Make the 3-line edit to `bootstrap/providers.php`.
  Files: `config/private_send.php`, `app/Domain/PrivateSend/{PrivateSendFlags,PrivateSendReadiness,PrivateSendBootGuard}.php`, `app/Providers/PrivateSendServiceProvider.php`, `app/Domain/PrivateSend/Console/PrivateSendReadinessCommand.php`, `tests/Unit/PrivateSend/{ConfigDefaultsTest,FlagsTest,ReadinessTest,BootstrapProvidersTest}.php`; edit `bootstrap/providers.php`.
  Verify: pint; `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send` (defaults: enabled false, mode mock, live_create false, guests false; unknown mode -> mock; `require bootstrap/providers.php` with flag false returns exactly the 4 base classes; production-without-attestation does not register); `php artisan route:list --env=testing` unchanged; guest regression group (flag false) equals baseline (97 OK); `diffcheck` shows only `bootstrap/providers.php` as `M`.
  Commit: `feat(private-send): add flag-gated config, readiness and provider skeleton (step 2)`

- [ ] **Step 3. Pure domain pieces.**
  Enums (`TransferState` 14 states, `QuoteStatus`, `ProviderErrorKind`, `NormalizedProviderStatus`, `ReconciliationKind`), readonly DTOs (decimal strings only), `PrivateSendStateMachine` with a single `TRANSITIONS` map per P 4.2 (self-edges, backward rejection), `PrivateSendPollScheduler` (P 4.5 cadence, jitter ±20%, backoff), `PrivateSendAddressHasher` (HMAC-SHA256, own key, HKDF context `agio.private_send.address.v1`, last4), `PrivateSendRedactor` (key-based + free-text address scrubbing, never emits keys/addresses), `PrivateSendAccessTokenService` (40-char token, sha256, `hash_equals` with dummy hash), exceptions with stable `$code`, `PrivateSendIsolationTest` (architecture, P 8: forbids references to `LedgerService`, `LedgerPostingService`, `WalletLedgerService`, `HoldService`, `Order`, `Quote`, `ProviderAdapterFactory`, `LiquidityRouter`, `LiquidityProvider`, `ProviderApiLogger`, `ProviderHttpClient`; plus no-float scan).
  Files: `app/Domain/PrivateSend/{Enums,Dto,Exceptions}/*`, `app/Domain/PrivateSend/{PrivateSendStateMachine,PrivateSendPollScheduler,PrivateSendAddressHasher,PrivateSendRedactor,PrivateSendAccessTokenService}.php`, `tests/Unit/PrivateSend/*`, `tests/Unit/Architecture/PrivateSendIsolationTest.php`.
  Verify: pint; private-send group passes (every allowed/denied edge, terminal states, redaction of fixture strings, token dummy-hash path, scheduler bounds); `diffcheck`.
  Commit: `feat(private-send): add state machine, redactor, hasher and token service (step 3)`

- [ ] **Step 4. Provider port, mock adapter, fixtures, resolver (live lock lives here).**
  Create `PrivateSendProviderInterface`, `MockPrivateSendAdapter` (deterministic, scenario by amount/address suffix), `SandboxPrivateSendAdapter` (composition: real estimate via injected `ChangeNowPrivateSendAdapter` only for GET; create/status are mock; it holds no reference allowing POST), `PrivateSendProviderResolver` enforcing D4, `PreventsRealHttp` trait, fixtures `tests/Fixtures/private_send/changenow/*.json` (estimate 200/400, create 200/400-with-echoed-address, by-id 400 numeric 404, by-id 403, 401 text/plain `Unauthorized` as `.txt`, plus synthetic `status_*_assumed.json`). For this step the real adapter may be an abstract-ready stub class `ChangeNowPrivateSendAdapter` whose methods throw `LogicException('implemented in step 5')`; the resolver tests prove locks without it.
  Files: `app/Domain/PrivateSend/Contracts/PrivateSendProviderInterface.php`, `app/Domain/PrivateSend/Providers/{MockPrivateSendAdapter,SandboxPrivateSendAdapter,PrivateSendProviderResolver,ChangeNowPrivateSendAdapter}.php`, `tests/Support/PrivateSend/PreventsRealHttp.php`, `tests/Fixtures/private_send/changenow/*`, `tests/Unit/PrivateSend/{MockAdapterTest,ResolverLiveLockTest}.php`.
  Verify: pint; private-send group passes; `ResolverLiveLockTest` matrix (mode x live_create x create_enabled x user allowlist x driver null x guest) shows only the single all-conditions-met cell resolves to the real adapter's create; mock and sandbox never call `Http`; `diffcheck`.
  Commit: `feat(private-send): add provider port, mock/sandbox adapters and live-create lock (step 4)`
  Gate C is at step 5; record "pending" in report.

- [ ] **Step 5. ChangeNOW adapter, classifier, mapper, breaker, call logging.**
  Implement the real adapter: `Http::withHeaders(['x-changenow-api-key' => <read at call time from config('providers.changenow.api_key')>])->connectTimeout(3)->timeout(n)->acceptJson()`; estimate GET retries (2, only 429/5xx/timeout); create single attempt, never `retry()`, re-checks the D4 lock internally (throws before any HTTP if locked); status via configurable `status_path` (D2); `x-forwarded-for` only if the D3 option is on; `validateAddress` returns null when disabled. `ChangeNowErrorClassifier` covers every row of P 3.4 (text/plain 401, numeric `error:404`, 429 with/without `Retry-After`; decide on HTTP status first). `ChangeNowStatusMapper` labels every mapping ASSUMED in docblock; unknown -> `unmapped`, never completed (D15). `PrivateSendCircuitBreaker` (cache only). Provider-call logging to `private_send_provider_events` through the redactor (never headers, never raw bodies with addresses). Amounts parsed via `DecimalString::parse`.
  Files: `app/Domain/PrivateSend/Providers/{ChangeNowPrivateSendAdapter,ChangeNowErrorClassifier,ChangeNowStatusMapper}.php`, `app/Domain/PrivateSend/PrivateSendCircuitBreaker.php`, `tests/Unit/PrivateSend/{ChangeNowAdapterTest,ErrorClassifierTest,StatusMapperTest,AdapterAddressLeakTest,CircuitBreakerTest}.php`.
  Verify: pint; private-send group passes with `Http::preventStrayRequests()` + `Http::fake()` (create issues exactly one request on timeout/500/malformed 200/400; never in non-live; estimate retries bounded; API key not in URL, logs, provider_events, or exception messages; echoed address scrubbed); `diffcheck`.
  Commit: `feat(private-send): add ChangeNOW adapter, error classifier and status mapper (step 5)`

- [ ] **Step 6. Compliance gate and strict jurisdiction policy.**
  `PrivateSendJurisdictionPolicy` (P 6.2: exact country row with `product='private_send'`, asset or `*`; no wildcard country/product fallback; `allowed=false`, `manual_review_required=true`, guests without trusted country -> deny; `kyc_level_required>0` needs approved KYC, guests deny). Reads `App\Models\JurisdictionRule` only. `PrivateSendComplianceGate` (P 6.3: always required; exception/timeout/`not_screened`/unknown/`null` driver -> pause; `hit` -> pause; null driver allowed only in mock/sandbox and stored as `compliance_driver='null'`; live path refuses it). Uses `SanctionsScreeningInterface`, `ScreeningSubject` with hash only, returns existing `ScreeningDecision`. Read the real signatures before coding (D17).
  Files: `app/Domain/PrivateSend/{PrivateSendJurisdictionPolicy,PrivateSendComplianceGate}.php`, `tests/Feature/PrivateSend/{JurisdictionPolicyTest,ComplianceGateTest}.php`.
  Verify: pint; private-send group passes (no row = deny; wildcard-allow-only = deny; explicit allow = allow; unknown country = deny; every gate branch); `diffcheck`.
  Commit: `feat(private-send): add strict jurisdiction policy and fail-closed compliance gate (step 6)`

- [ ] **Step 7. Quote service, quote/assets controllers, routes file, limiters, middleware.**
  `PrivateSendQuoteService` (reverse quote via provider estimate, fee % via `DecimalString`/bcmath, `warn`/`block` levels, TTL = provider validity 120 s minus safety 20 s, `provider_mode` stored, guest token minted once), `AssetController`, `QuoteController`, `QuoteRequest` (strict decimal regex, scale <= 8), resources, middleware `EnsurePrivateSendOperational`, `EnsurePrivateSendCreateEnabled`, `PrivateSendJurisdiction`. `routes/private_send.php` loaded by the provider with `Route::middleware(['api','throttle:api','api.maintenance'])->prefix('api/v1/private-send')`; admin routes prefix `api/v1/admin/private-send` added in step 10. Provider `boot()` defines limiters from P 5.6 (resolve user via `$request->user('sanctum')`). Middleware aliases are registered from the provider (do not edit `bootstrap/app.php`); confirm `api.maintenance` alias exists first.
  Files: `app/Domain/PrivateSend/PrivateSendQuoteService.php`, `app/Http/Controllers/Api/PrivateSend/{AssetController,QuoteController}.php`, `app/Http/Middleware/PrivateSend/*`, `app/Http/Requests/PrivateSend/QuoteRequest.php`, `app/Http/Resources/PrivateSend/{QuoteResource,AssetResource}.php`, `routes/private_send.php`, update `app/Providers/PrivateSendServiceProvider.php`, `tests/Feature/PrivateSend/{QuoteApiTest,RoutesFlagTest}.php`.
  Verify: pint; private-send group passes (user and guest quote, fee block -> 422 `PRIVATE_SEND_FEE_TOO_HIGH`, guests disabled -> 403, jurisdiction deny, flag-off all routes 404); `php artisan route:list --path=private-send --env=testing` with flag unset shows zero routes, and with `AGIO_PRIVATE_SEND_ENABLED=true` shows only `api/v1/private-send/*`; guest regression group re-run with flag false (97 OK) and flag true + mode mock (compare to baseline); `diffcheck`.
  Commit: `feat(private-send): add quote API, routes, limiters and middleware (step 7)`

- [ ] **Step 8. Transfer create path (intent-first, claim, outcome, create_unknown) and controller.**
  `PrivateSendTransferService::create` per P 5.5 (A compliance, B lock+insert intent in one transaction, C claim UPDATE on `create_attempted_at`, D persist outcome), fingerprint replay (200) vs conflict (409), refuses quote whose `provider_mode` differs from current mode, recipient/refund validation (regex per asset, memo rule, reject own pay-in address), encrypted recipient/pay-in storage plus hash+last4. `TransferController` (create/show/list), `CreateTransferRequest`, `TransferResource` (last4 only, no payin on `create_unknown`, 202). Guest token flow with uniform 404 and constant-time compare.
  Files: `app/Domain/PrivateSend/PrivateSendTransferService.php`, `app/Http/Controllers/Api/PrivateSend/TransferController.php`, `app/Http/Requests/PrivateSend/CreateTransferRequest.php`, `app/Http/Resources/PrivateSend/TransferResource.php`, update `routes/private_send.php`, `tests/Feature/PrivateSend/{TransferCreateTest,TransferOwnershipTest,CreateOutcomeTest}.php`.
  Verify: pint; private-send group passes (replay returns same transfer and fake records exactly one POST in a live-locks-satisfied test; lost race -> one POST; timeout/5xx/malformed -> `create_unknown` and no address returned; 4xx -> `create_failed`; wrong owner = unknown id body; no address in logs, `provider_events`, or responses); `Http::assertNothingSent()` proof for mock/sandbox/live-with-missing-lock; `diffcheck`.
  Commit: `feat(private-send): add intent-first transfer creation with create_unknown handling (step 8)`

- [ ] **Step 9. Status synchronizer, poll jobs, schedule, expiry/stale/watchdog jobs.**
  `PrivateSendStatusSynchronizer`, `PollPrivateSendTransfers` (SKIP LOCKED + lease), `SyncPrivateSendTransfer` (`tries=1`, timeout 30, queue `default`), `ExpirePrivateSendQuotes` (`low`), `ResolveStaleCreateIntents` (`default`), `DetectStuckPrivateSendTransfers` (`low`), `PrunePrivateSendSensitiveData` (no-op while retention null). Register schedule in the provider via `callAfterResolving(Schedule::class, ...)` with `withoutOverlapping`. No `config/horizon.php` edit, no new queue name.
  Files: `app/Domain/PrivateSend/{PrivateSendStatusSynchronizer}.php`, `app/Domain/PrivateSend/Jobs/*`, update provider, `tests/Feature/PrivateSend/{SyncTest,JobsTest,ScheduleTest}.php`.
  Verify: pint; private-send group passes (out-of-order statuses, identical status adds no event, unmapped status holds + alert, backward move rejected + `provider_regression`, by-id numeric 404 -> found:false, 429 backoff, `finished` -> completed only from a server-side read, expiry/abandon clock using `Carbon::setTestNow`); schedule list with flag false equals base (assert via `Schedule` events); `diffcheck`.
  Commit: `feat(private-send): add status sync, polling jobs and schedule (step 9)`

- [ ] **Step 10. Reconciliation, artisan commands, read-only admin endpoints, permission seeder.**
  `PrivateSendReconciliationService`, `ResolveCreateUnknownCommand` (`private-send:resolve-unknown {uuid} (--found-provider-id= | --not-created) --reason=`; requires explicit input; refuses other states; copies pay-in from provider response; writes operator event), `PrivateSendStatusCommand`, admin controllers (read-only, addresses masked to last4+hash, `can:view-private-send`), resources, `PrivateSendPermissionsSeeder` (D12). Register commands in the provider.
  Files: `app/Domain/PrivateSend/{PrivateSendReconciliationService}.php`, `app/Domain/PrivateSend/Console/{ResolveCreateUnknownCommand,PrivateSendStatusCommand}.php`, `app/Http/Controllers/Admin/PrivateSend/*`, `app/Http/Resources/PrivateSend/{AdminTransferResource,ReconciliationRecordResource}.php`, `database/seeders/PrivateSendPermissionsSeeder.php`, update provider and routes, `tests/Feature/PrivateSend/{ResolveUnknownCommandTest,AdminEndpointsTest}.php`.
  Verify: pint; private-send group passes (both resolve branches, refusal on wrong state, admin permission required, masking); `diffcheck`. Gate E recorded pending.
  Commit: `feat(private-send): add reconciliation, operator command and read-only admin API (step 10)`

- [ ] **Step 11. Outbox event factory (disabled).**
  `PrivateSendEventFactory` with the same envelope keys as `OutboxEventFactory::envelope`; invoked from the state machine only when `PrivateSendFlags::outboxEnabled()`; payload has no address/hash/token/IP/user_id (D10).
  Files: `app/Domain/PrivateSend/PrivateSendEventFactory.php`, update `PrivateSendStateMachine`, `tests/Feature/PrivateSend/OutboxTest.php`.
  Verify: pint; private-send group passes (disabled -> zero `outbox_events` rows; enabled -> envelope without any address); `diffcheck`. Gate F pending.
  Commit: `feat(private-send): add disabled-by-default outbox event factory (step 11)`

- [ ] **Step 12. Metrics, alerts, Grafana files.**
  `PrivateSendMetricsCollector` registered from the provider (pattern `AppMetricsCollector`), new Grafana dashboard JSON and alert yml beside `wallet-holds-governance.*`. No Prometheus config edit.
  Files: `app/Domain/PrivateSend/Metrics/PrivateSendMetricsCollector.php`, `.docker/monitoring/grafana/dashboards/private-send.json`, `.docker/monitoring/grafana/provisioning/alerting/private-send.yml`, `tests/Feature/PrivateSend/MetricsTest.php`.
  Verify: pint; private-send group passes; dashboard JSON parses (`php -r "json_decode(file_get_contents(...), false, 512, JSON_THROW_ON_ERROR);"`); alert yml parses; collector absent when flag off; `diffcheck`.
  Commit: `feat(private-send): add metrics collector and monitoring dashboards (step 12)`

- [ ] **Step 13. Guest Exchange isolation tests and full regression comparison.**
  Write `tests/Feature/PrivateSend/GuestExchangeIsolationTest.php` per P 11.3 item 3 (row counts for `orders`, `quotes`, `order_events`, `provider_executions`, `provider_api_logs`, `webhook_events`, `outbox_events` unchanged after a full quote+create+poll cycle; ChangeNOW `liquidity_providers` circuit fields unchanged; guest order store rejects a Private Send quote uuid; `ProviderAdapterFactory::ADAPTERS` unchanged via reflection; flag-false Schedule list equals base; route diff only private-send prefixes). Run the full comparison.
  Files: `tests/Feature/PrivateSend/GuestExchangeIsolationTest.php`.
  Verify, serially: (a) `AGIO_PRIVATE_SEND_ENABLED=false`: `--group guest-exchange-regression`, `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`, `tests/Feature/Phase2b2/GuestHoldIsolationTest.php` must equal baseline (97/19/4/4, 0 failures); (b) same with `AGIO_PRIVATE_SEND_ENABLED=true` and `AGIO_PRIVATE_SEND_MODE=mock`; (c) `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send` all pass; (d) `diffcheck` full list; (e) `migrate`/`migrate:rollback --step=5` on scratch DB. Write the comparison table into `.agents/tasks/private-send-run/regression-after.md`.
  Commit: `test(private-send): add guest exchange isolation tests (step 13)`

- [ ] **Step 14. Frontend.**
  Create client, types (decimals as `string`), tokenStore (sessionStorage key `private-send-handles`, does not import `guestOrderStore`), hooks (react-query; refetch 5 s awaiting, 10 s active, none terminal), components (wizard, fee breakdown with ack checkbox and block threshold, recipient step with memo, pay-in instructions, timeline for all 14 states incl. `create_unknown` "do not send funds" and `provider_review`, privacy notice stating no anonymity guarantee), pages under `(marketing)/private-send/{layout,page,[id]/page}.tsx` (noindex) and `(app)/private-send/history/page.tsx`. No nav link. Jest tests incl. copy lint test failing on `anonymous`, `untraceable`, `untrackable` in rendered text and in the source copy files (regex test; allow the sentence "does not guarantee anonymity" by checking claims only via an explicit allow-list of that exact string).
  Files (under `WT/frontend/`): `lib/privateSend/{api,types,tokenStore,hooks,format}.ts`, `components/private-send/*.tsx`, `app/(marketing)/private-send/*`, `app/(app)/private-send/history/page.tsx`, `__tests__/privateSend/*.test.ts(x)`.
  Verify (cwd `WT/frontend`): `npm test`, `npm run lint`, `npm run build`, all green; existing frontend tests unchanged and passing; `diffcheck` (no protected frontend path).
  Commit: `feat(private-send): add private send frontend with copy lint (step 14)`

- [ ] **Step 15. Docs, runbook, `.env.example`.**
  Write `docs/fintech/PRIVATE_SEND.md` (verified contract vs ASSUMED labels incl. Addendum a-f, modes, live-create lock, runbooks for create_unknown, rollback, deployment notes: migrations auto-run on push to main, keep additive, flag off). Append the `AGIO_PRIVATE_SEND_*` block to `.env.example` (names, defaults off; no key values; includes `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED=false`). Copy the contract addendum into `WT/docs/fintech/private-send-api-contract.md` only if the repo tracks docs of that kind (it does: `docs/fintech/`); confirm the addendum is already in the source contract file.
  Files: `docs/fintech/PRIVATE_SEND.md`, `docs/fintech/private-send-api-contract.md`, `.env.example` (edit).
  Verify: `php artisan private-send:readiness --env=testing` output captured to `.agents/tasks/private-send-run/readiness-output.txt`; `./vendor/bin/pint --test` over new PHP; full private-send group plus guest regression flag-false rerun; `diffcheck` (only `bootstrap/providers.php` and `.env.example` as `M`).
  Commit: `docs(private-send): add runbook, contract notes and env example (step 15)`

## 6. Final verification (done by loop's last implementer iteration; reviewer re-checks)

1. `git -C WT status --short` clean except untracked `phpunit.private-send.xml`; `git -C WT log --oneline b2c2dd6..HEAD` shows one commit per step 1-15 (+ fixes).
2. `diffcheck` passes; list every touched existing file in the report (expected: `bootstrap/providers.php`, `.env.example`).
3. All test commands from steps 13-15 pass; record exact commands and counts.
4. Report written to `e:/laravel/payments/PaymentExchange/.agents/tasks/private-send-implementation-report.md` with the sections required by the brief; gates A-K pending list (G live/staging, H real-money, I/J production, fee accounting). No rebase, merge or push.

## 7. Hard-stop conditions

Stop and send a warning message instead of proceeding if: a fix would require editing a protected path; a real HTTP request to ChangeNOW would be needed; any migration would run on a non-scratch DB; a guest regression result differs from baseline; a finding can only be fixed by changing user-visible behavior.
