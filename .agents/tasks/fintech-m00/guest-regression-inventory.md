# Guest Exchange regression inventory (STEP 0, inspection only)

- Starting HEAD SHA: `40d77ab6ac2a83504970d11c3b9fc9b9562738ed` (branch `fintechEngineeringIntegration`)
- No code was changed in this step. Only this file was written.
- Binding requirement: `docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md` (read first). Guest Exchange is PROTECTED; any behavior change needs the owner's written approval.
- This file makes no claim of AML, sanctions or regulatory compliance. Section 4 only lists code that exists.
- Paths are relative to `e:/laravel/payments/PaymentExchange`. Anything not run or not read is marked NEEDS_VERIFICATION. No tests were executed in this step.

## 1. Two distinct guest flows exist

| | Legacy document-based flow | Live (provider-backed) flow |
|---|---|---|
| Controller | `app/Http/Controllers/Api/Guest/GuestExchangeController.php` | `app/Http/Controllers/Api/Guest/GuestOrderController.php` |
| Routes (`routes/api.php` ~L149-166) | `POST guest/exchange`, `GET guest/exchange/{reference}`, `POST guest/exchange/{reference}/proof`, all under `throttle:guest-exchange` | `POST guest/orders` (`jurisdiction`, `throttle:guest-order-create`), `GET guest/orders/{order}` and `POST guest/orders/{order}/cancel` (`throttle:guest-order-read`) |
| Quote entry | none | `POST quotes` (public; `jurisdiction`, `throttle:quotes`; `QuoteController` resolves optional Bearer via `$request->user('sanctum')`, null for guests) |
| Storage | `guest_exchanges` table (`App\Models\GuestExchange`) plus `exchange_requests` row with `guest_exchange_id` | `orders` row with `user_id` NULL, `guest_token_hash`, `guest_email` (`OrderService::createFromQuote(null, ...)`) |
| Auth | none | create: unguessable single-use quote UUID (quote must have `user_id` NULL). read/cancel: `X-Guest-Token` header (sha256 stored). Mismatch returns an identical 404 |

Route prefix is `/api/v1/...` (tests call `/api/v1/guest/...`).

### Important fact about the legacy flow (flag for owner, not changed)
`GuestExchangeController::store` validation REQUIRES `full_name`, `national_id_number`, `email` and an `id_document` file (jpg/jpeg/png/pdf/webp, max 10MB). It stores the document in `storage` disk `local` under `guest-kyc/`. It also refuses BDT pairs (422 "Please create an account"). `wants_account` optionally creates a `users` row (`status=pending_activation`, `kyc_status=pending`, role `customer`) with a temporary password hashed into `guest_exchanges.temp_password_hash` and a 12h `password_reset_deadline`. `App\Jobs\ExpireGuestAccount` expires unpaid ones and suspends the pending user.
So the legacy flow today collects identity data and documents; the live flow (`guest/orders`) does not. The product requirement says "no mandatory registration, KYC or document upload by default". Whether the legacy flow conflicts with it is an owner decision (NEEDS_VERIFICATION which flow the frontend currently uses). Tests and code written in this programme must not change either flow.

Admin side: `app/Http/Controllers/Api/Admin/KycController.php::guestDocuments` (`GET admin/kyc/guest-documents`) lists legacy guest ID documents. `Admin/ExchangeRequestController` loads `guestExchange`. `Admin/CurrencyController` references `guest_exchanges.give_currency_id/receive_currency_id` in a usage check. `Admin/SettingController` allows `guest_exchange_enabled` and `kyc_required_before_exchange`.

Other guest code: `app/Http/Resources/GuestExchangeResource.php`, `app/Services/ReferenceGenerator.php` (references unique across `exchange_requests` and `guest_exchanges`), `app/Http/Resources/QuoteResource.php` (guest cap fields `guest_limit_usd`, `amount_usd` for ownerless quotes), `OrderResource` (`is_guest`), `app/Models/Order.php` (`isGuest()`, `guest_token_hash` hidden), `app/Services/QuoteService.php::acceptQuote(null, ...)`, `app/Services/OrderService.php` (L245 and L410: skips sell-leg and buy-leg ledger for guest orders), `app/Jobs/ProcessWebhookEvent.php` (guest orders follow the same webhook path), `app/Http/Middleware/IdempotencyMiddleware.php` (comment: guest unaffected), `app/Exchange/Providers/ChangeNowProvider.php` and `SimpleSwapProvider.php` (send guest refund address when present).

## 2. Guards added by fintech work (protected behavior; must keep passing)

| Guard | Location | Existing test |
|---|---|---|
| Ledger rejects reference types containing "guest" (`GuestFlowNotPostableException`) and `orders` rows with `user_id` NULL | `app/Domain/Ledger/LedgerPostingService.php` `validateReference` (~L433-455) | `tests/Feature/Ledger/GuestRegressionTest.php` (3 real tests; 4th is only a `file exists` check) |
| Ledger reference allow-list has no guest type | `config('fintech.ledger.reference_types')` | same file |
| Ledger domain isolated from holds, wallet models, guest exchange | static check | `tests/Unit/Architecture/NoDirectBalanceUpdateTest.php::test_ledger_domain_is_isolated_from_holds_wallet_models_and_guest_exchange` |
| HoldService rejects `reference_type = 'guest_exchange'` with `GuestExchangeHoldException` | `app/Services/Fintech/HoldService.php` ~L442; `app/Exceptions/Fintech/GuestExchangeHoldException.php` | `tests/Unit/Fintech/HoldServiceReserveTest.php::test_guest_exchange_reference_type_throws_exception` |
| WithdrawRequest / DepositRequest audit observers skip `user_id IS NULL` | `app/Domain/Audit/Observers/WithdrawRequestAuditObserver.php` L33, `DepositRequestAuditObserver.php` L33; registered in `app/Providers/AuditServiceProvider.php` | `tests/Feature/Audit/AuditObserverTest.php::test_guest_order_does_not_create_audit_entry` (L318) |
| WorkflowEngine rejects type `GuestExchange` | `app/Services/Fintech/WorkflowEngine.php` L65; `WorkflowTypeRegistry::GUEST_EXCHANGE` | `tests/Feature/Fintech/WorkflowEngineTest.php::test_guest_exchange_type_rejected` (L330) |
| Investigation API excludes guest rows | `app/Domain/Investigation/GuestExclusion.php` (`byOrderId`, `byReference`, type/action/event_type `not like '%guest%'`), used by Audit, Approval, LedgerJournal, Outbox, ProviderRecord, ReconciliationCase, WalletHold, WalletMovement, WebhookEvidence, Workflow controllers under `app/Http/Controllers/Api/Internal/Investigation/` | `tests/Feature/Investigation/InvestigationEndpointsTest.php` (list, by-id, filters, L48/75/92), `InvestigationArchitectureTest.php` L111, `InvestigationContractTest`, `InvestigationFixtures` |
| Reconciliation: `WalletBalanceSource` excludes wallets with `user_id` NULL | `app/Services/Reconciliation/Sources/WalletBalanceSource.php` L52 | none specific found (NEEDS_VERIFICATION) |
| Reconciliation: other sources (`LocalPaymentSource`, `ProviderApiLogSource`, `WebhookEventSource`, `BlockchainDepositSource`, etc.) | `app/Services/Reconciliation/Sources/` | no guest filter found by grep in the Reconciliation dir; whether guest orders enter provider/webhook sources is NEEDS_VERIFICATION |
| Ledger shadow compare ignores guest orders (read-only command) | `app/Console/Commands/LedgerShadowCompare.php` | none found |
| Governance does not touch guest routes | n/a | `tests/Feature/Governance/ApprovalRequestApiTest.php::test_guest_exchange_routes_unaffected` (L313; only asserts status not 404/500 on empty POST, weak) |
| Reconciliation static check | n/a | `tests/Feature/Fintech/Reconciliation/ReconciliationEngineTest.php::test_guest_exchange_regression_code_not_touched` (L746; class_exists plus string checks; asserts routes text, weak) |
| `?status=` filter reverted from `ExchangeRequestController::index` | `app/Http/Controllers/Api/ExchangeRequestController.php` | `tests/Feature/ExchangeRequestIndexTest.php` (guest-linked converted row returned to owner, null-user guest rows never returned, status query currently ignored); `ExchangeRequestStatusFilterGuestLinkedTest.php` is skipped by design in `setUp()` via `markTestSkipped`. Detail: `docs/fintech/milestone-reports/COMMIT-354b8da-INVESTIGATION.md` |

## 3. Existing guest tests

| File | Covers | Notes |
|---|---|---|
| `tests/Feature/GuestLiveOrderTest.php` | Live flow end to end (19 tests): create without token/KYC, read with `X-Guest-Token`, identical 404s, quote reuse 409/expired 422, USD cap at/over `no_kyc_limit_usd`, platform cap wins, unvaluable amount fails closed, country header trusted/untrusted, unknown country policy, logged-in endpoints still auth, classic pair rejected, kill switch (`guest_exchange_enabled`), cancel needs token, 11th create throttled, deposit confirmation writes no ledger rows (`LedgerPosting`), admin list includes guest order, email/refund address reach adapter, invalid email | Uses `StubsLiveProviders`, `Http::preventStrayRequests()`, `Cache::flush()`, `RateLimiter::clear`, `allowAllJurisdictions()` |
| `tests/Feature/Ledger/GuestRegressionTest.php` | Ledger boundary (see section 2) | extends `LedgerTestCase` |
| `tests/Feature/ExchangeRequestIndexTest.php` | Guest-linked rows in `GET exchange-requests` | creates `GuestExchange` rows directly with NOT NULL legacy columns (comment says values only satisfy schema) |
| `tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php` | Future `?status=` contract | skipped by design; do not unskip without owner approval |
| `tests/Feature/QuoteOrderFlowTest.php` | `test_guest_quote_has_public_provider_quotes_but_no_snapshot` (L345), `test_guest_sees_populated_sanitized_provider_quotes_without_snapshot` (L496) | |
| `tests/Feature/BackendArchitectureJobsTest.php` | `test_expire_guest_account_process` (L116) for `ExpireGuestAccount` | |
| `tests/Feature/Assets/AssetRegistryTest.php` | mentions guest (not inspected in detail) | NEEDS_VERIFICATION |
| `tests/Unit/Outbox/InvestigationEventContractTest.php` | mentions guest (not inspected in detail) | NEEDS_VERIFICATION |
| `tests/Feature/Fintech/Reconciliation/ReconciliationEngineTest.php`, `Governance/ApprovalRequestApiTest.php` | static/weak guest checks (section 2) | |
| `tests/stress/scenarios/guest_exchange.js` | load scenario, not a PHPUnit test | not run |

### Coverage gaps relevant to the owner's request (candidates for new tests, not written)
- No automated test of the legacy `POST guest/exchange` happy path or validation (only an empty-body route-reachability check in `ApprovalRequestApiTest`).
- No test that guest flows work with `fintech.governance.enforce`, `step_up.enabled`, `wallet.holds_enabled`, `ledger.enabled`, `audit.enabled`, `reconciliation.enabled`, `investigation.enabled` all set to ON. Every existing guest test runs with defaults (all false, see section 6).
- No test that a guest order never creates `approval_requests`, `wallet_holds`, `workflow` rows or `audit` entries when the flags are ON.
- No test that guest creation is not blocked by the withdrawal governance gate.
- No reconciliation run test that proves guest orders create no `ReconciliationCase` (NEEDS_VERIFICATION whether any source reads guest orders).

## 4. Controls that exist today for guest transactions (facts only)

- KYC / identity, live flow: none required. Controller docblock: "no account, no token, no KYC". `jurisdiction` middleware (`app/Http/Middleware/CheckJurisdiction.php::handleGuest`) deliberately ignores `kyc_level_required` and rule amount limits for guests.
- KYC / identity, legacy flow: name, national ID number, email and ID document upload are required fields (see section 1).
- Global switch: `SettingService` `guest_exchange_enabled` (default true) disables both `guest/exchange` and `guest/orders` with 403 (`GUEST_DISABLED` on live flow). `kyc_required_before_exchange` (default false) is read only in `app/Services/ExchangeService.php` L43 for logged-in users.
- USD cap (live flow): `app/Services/GuestLimitService.php`. cap = min(`liquidity_providers.no_kyc_limit_usd`, `config('exchange.guest_max_order_usd')`, default 5000 via `GUEST_MAX_ORDER_USD` or `MAX_ORDER_AMOUNT`). Pegged stablecoins (USDT, USDC, DAI, BUSD, TUSD, FDUSD) valued 1:1; others valued through `QuoteEngine` to `USDT-TRC20` with a 30s cache. Fails closed (`GUEST_LIMIT_UNVERIFIABLE`) when it cannot value. Over cap returns `GUEST_LIMIT_EXCEEDED` with message "Amounts above $X need verification. Create an account or reduce the amount."
- Jurisdiction (country allow/deny): `exchange.trust_country_header` default false (`TRUST_COUNTRY_HEADER`), header `CF-IPCountry`, `exchange.guest_unknown_country_policy` default `allow` (`deny` returns `JURISDICTION_BLOCKED`). With the header untrusted the country is unknown, so by default no country check applies to guests. Rules come from `JurisdictionService::checkCountry`, seeded by `database/seeders/JurisdictionSeeder.php`.
- Rate limits (`app/Providers/AppServiceProvider.php` ~L129-181): `guest-order-create` 10/hour per IP, `guest-order-read` 120/min per IP, `guest-exchange` 20/hour per IP (L180), `quotes` and `ref-data` shared with users.
- Quote single-use, expiry and rate revalidation: `QuoteService::acceptQuote`, `OrderService::createFromQuote`. Idempotency key server-derived `guest-<quote uuid>`.
- Captured on guest orders: `created_from_ip`, `created_from_country`, optional `guest_email`, `refund_address`.
- Sanctions screening: none found in `app/` by this inspection (NEEDS_VERIFICATION; only grep of guest terms was done, no search for sanctions/OFAC/screening).
- Fraud / transaction monitoring on guest orders: none specific found (NEEDS_VERIFICATION). Audit observers deliberately skip guest rows, the ledger rejects guest flows, and the investigation API excludes them, so fintech controls built so far do not monitor guest transactions. This is a gap relative to requirement rule 5; which controls apply is an owner / compliance decision per the requirement doc (FE-M14 scope). No statement is made here that any control is compliant.
- Provider-specific verification: `liquidity_providers.no_kyc_limit_usd` is the only per-provider verification hook found. The live flow takes the provider chosen on the quote (no silent provider switching). No code path was found that handles a provider demanding extra verification for one transaction beyond returning `GUEST_LIMIT_EXCEEDED` (NEEDS_VERIFICATION in provider adapters under `app/Exchange/Providers/`).

## 5. Test helpers, stubs, seeding, auth

- `tests/TestCase.php`: `use DatabaseTransactions` on connection `pgsql` (each test rolled back, no `RefreshDatabase`); refuses to run if `DB_DATABASE=paymentexchange`; phpunit forces `paymentexchange_test`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`. Run inside Docker: `docker exec payment-exchange-app php artisan test --testsuite=Feature` (container `payment-exchange-app` is running per `docker ps`).
- Helpers in `TestCase`: `makeUser()` (creates `customer` role; defaults active, kyc approved, country US), `makeAdmin()`, `makeOrGetTestProvider()`, `makeStablecoins()` (USDT, USDC), `makeTrc20Network()`, `linkAssetNetwork()`, `allowAllJurisdictions()` (creates permissive `JurisdictionRule`).
- `tests/Concerns/StubsLiveProviders.php`: `setUpLivePairWithProviders(array $amountsByProvider, array $noKycLimits = [])` marks USDT/USDC `source=live`, creates `LiquidityProvider` rows (production, active, circuit closed, optional `no_kyc_limit_usd`), and binds a mocked `ProviderAdapterFactory` with anonymous adapters (`getQuote`, `createExecution`, `getDepositInstructions` returning `TStubDeposit<id>Addr`). `$this->executedOrders` records `createExecution` calls. No HTTP.
- Guest authentication in tests: none for guests. Create: `postJson('/api/v1/quotes', [...])` unauthenticated, then `postJson('/api/v1/guest/orders', ['quote_id' => ..., 'destination_address' => ...])`. Read/cancel: header `X-Guest-Token`. `GuestLiveOrderTest::flushHeaders()` resets headers between calls. Logged-in tests use `actingAs($user, 'sanctum')`.
- Legacy guest rows are built directly with `GuestExchange::create([...])` (columns: reference, give/receive_currency_id, amount, receiving_address, receiving_account_name, full_name, national_id_number, id_document_path, email, wants_account, temp_password_hash, password_reset_deadline, converted_user_id, status); see `ExchangeRequestIndexTest::makeGuestLinked`.
- Factories (`database/factories`): Currency, LiquidityProvider, Network, Order, ProviderExecution, Quote, ReconciliationCase/Run/Snapshot, User. No GuestExchange factory. Seeders (`database/seeders`): Database, Governance, InvestigationServiceAccount, Jurisdiction, LiquidityProvider, MarketProviderProfile, Network, RolesAndPermissions, SubscriptionCatalog.
- Flag toggling in tests: use `config([...])` at test level (NEEDS_VERIFICATION which existing tests do so for the flags below).

## 6. Config keys (`config/fintech.php` unless noted); all defaults OFF

| Key | Env | Default |
|---|---|---|
| `fintech.governance.enforce` | `FINTECH_GOVERNANCE_ENFORCE` | false |
| `fintech.governance.signed_off` | `FINTECH_GOVERNANCE_SIGNED_OFF` | false |
| `fintech.governance.step_up.enabled` | `FINTECH_GOVERNANCE_STEP_UP_ENABLED` | false (window 900s; required actions approve-withdrawal, adjust-wallet-balance, emergency-override) |
| `fintech.governance.large_withdrawal_threshold` | `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD` | 10000 (USD). Also `maker_checker.large_withdrawal_threshold` 10000 (`FINTECH_MC_WITHDRAWAL_THRESHOLD`) |
| `fintech.wallet.holds_enabled` | `FINTECH_WALLET_HOLDS_ENABLED` | false (config comment: enable only after M09a governance gate) |
| `fintech.ledger.enabled` | `FINTECH_LEDGER_ENABLED` | false (`authoritative` false) |
| `fintech.audit.enabled` | `FINTECH_AUDIT_ENABLED` | false |
| `fintech.reconciliation.enabled` | `FINTECH_RECONCILIATION_ENABLED` | false (`severity.default` high) |
| `fintech.investigation.enabled` | `FINTECH_INVESTIGATION_ENABLED` | false |
| `exchange.guest_max_order_usd` | `GUEST_MAX_ORDER_USD` | 5000 |
| `exchange.trust_country_header` | `TRUST_COUNTRY_HEADER` | false |
| `exchange.guest_country_header` / `guest_unknown_country_policy` | `GUEST_COUNTRY_HEADER` / `GUEST_UNKNOWN_COUNTRY_POLICY` | `CF-IPCountry` / `allow` |

Also off by default: `fintech.workflows.enabled`, `fintech.idempotency.enabled`, `fintech.rate_snapshots.enabled`.
Note: the actual values in `.env` / the container were not read (NEEDS_VERIFICATION); the table lists code defaults.

### Investigation service-token mechanism
- Gate: `fintech.investigation.enabled` false makes every route under `/api/internal/investigation/v1/` answer 503 (config comment); route group at `routes/api.php` ~L593-596 with ability `service:investigation:read`, and the global `AuditInvestigationRequest` middleware.
- Token issue: `php artisan fintech:investigation-issue-token` (`app/Console/Commands/Fintech/InvestigationIssueToken.php`): read-only Sanctum token, ability `service:investigation:read`, `--expires-days` (default `token_ttl_days` 30, max 365), service user email `fintech.investigation.service_email` (default `service-investigation-read@internal.agio`; seeded by `InvestigationServiceAccountSeeder`).
- Identity check: `app/Http/Middleware/Investigation/EnsureInvestigationServiceIdentity.php` requires the token abilities to equal exactly `['service:investigation:read']` (rejects wildcard and SPA TransientToken, 403 `INVESTIGATION_TOKEN_SCOPE`). Domain helper `app/Domain/Investigation/InvestigationServiceIdentity.php`. Opaque ids keyed by `fintech.investigation.opaque_id_key` (falls back to app key). Another command exists: `app/Console/Commands/IssueInternalServiceToken.php` (purpose NEEDS_VERIFICATION).
- Test fixtures: `tests/Feature/Investigation/InvestigationFixtures.php`.

## 7. Working tree at start
Untracked files only (review/plan notes under `.agents/tasks/`, `docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md`). No tracked file was modified by this step.
