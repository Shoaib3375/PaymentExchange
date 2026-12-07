# Risk monitoring inventory (Part A, read-only)

- Starting HEAD: `e2a5da3340b900f71ab9c5b552d1c2958fe8b78b` (see `monitoring-base-sha.txt`), branch `fintechEngineeringIntegration`, nothing pushed.
- Method: code read and grep only. No tests were run, no database was queried. Anything not proven by a file read is marked NEEDS_VERIFICATION.
- Paths are relative to `e:/laravel/payments/PaymentExchange` unless stated. This file makes no AML, sanctions or regulatory compliance claim. It lists code that exists.
- Binding requirement: `docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md` (no mandatory registration, KYC or document upload by default; any change that could block, delay or add a step to a guest exchange needs the owner's written approval).

## 0. Summary of what exists today

| Control | Guests | Registered users | Evidence |
|---|---|---|---|
| USD order cap | YES (live flow only) | no | `GuestLimitService` |
| Provider no-KYC limit | YES, as one input to the cap | no | `liquidity_providers.no_kyc_limit_usd` |
| Country allow/deny | YES, but inactive by default (header untrusted, unknown = allow) | YES (user.country, default-deny when no rule) | `CheckJurisdiction`, `JurisdictionService` |
| Sanctions screening | NONE | STUB (always `clear`) | `ScreeningService` |
| Velocity / structuring / fraud rules | NONE found | NONE found | grep (section 5) |
| KYC | none by design (live flow) | `users.kyc_status`, `kyc_documents`, admin review | section 6 |
| Risk case queue | NONE for guests (`risk_cases.user_id` NOT NULL) | `risk_cases` + admin API | section 7 |
| Reconciliation cases | YES, includes guest orders (detection only) | YES | sections 8, 9 |
| Audit trail FE-M03 | NONE for guests (by design) | deposit/withdraw/config/role only | section 10 |
| Investigation API | guests EXCLUDED | included | section 11 |
| Monitoring config (`fintech.monitoring.*`) | does not exist | does not exist | grep of `config`, `app`, `routes` |

## 1. GuestLimitService (USD cap, guest live orders)

- `app/Services/GuestLimitService.php:33` `limitUsd(?LiquidityProvider)`: cap = min(`exchange.guest_max_order_usd` (default 5000, `:35`), `provider.no_kyc_limit_usd` (`:40`)). Result is a 2-decimal string.
- `:22` `USD_PEGGED` = USDT, USDC, DAI, BUSD, TUSD, FDUSD valued 1:1. `:52` `amountUsd(Quote)` values other assets through `QuoteEngine` to `USDT-TRC20` with a 30 s cache; returns null when it cannot value.
- Caller: `app/Http/Controllers/Api/Guest/GuestOrderController.php:87-103`: null amount returns `GUEST_LIMIT_UNVERIFIABLE`, over cap returns `GUEST_LIMIT_EXCEEDED` (422, no order created). This is an enforcement point that exists today. Monitoring must not change it.
- Nothing aggregates guest volume over time: the cap is per order only. No per-address, per-IP or per-day cumulative guest limit exists (NEEDS_VERIFICATION beyond the files read).

## 2. liquidity_providers.no_kyc_limit_usd and restricted_countries

- Columns added by `database/migrations/2026_10_14_100000_add_market_profile_fields_to_liquidity_providers.php:33-37` (`no_kyc_limit_usd decimal(12,2) null`, `restricted_countries json null`). Model: `app/Models/LiquidityProvider.php:62-63` fillable, `:82-83` casts.
- Seed values: `database/seeders/LiquidityProviderSeeder.php:91,141` (2000.00, 2500.00) and `MarketProviderProfileSeeder.php:66,156` (3000.00, 2000.00). These are seed data, not legal limits. Their source is NEEDS_VERIFICATION.
- `no_kyc_limit_usd` is read in `GuestLimitService.php:40` only (grep of `app/`).
- `restricted_countries` is DISPLAY ONLY: the only reader is `app/Services/MarketService.php:775` (public market profile). No code compares a guest or user country with it. Seeds list e.g. `USA`, `IRN`, `PRK` in alpha-3 form, while `jurisdiction_rules.country_code` is alpha-2: formats differ (NEEDS_VERIFICATION whether any consumer normalizes).

## 3. Jurisdiction middleware, tables, seeder

- Middleware alias `jurisdiction` -> `app/Http/Middleware/CheckJurisdiction.php`. Routes using it: `POST quotes` (`routes/api.php:147`), `POST guest/orders` (`:161`), authenticated `quotes/{quote}/accept` (`:213`), `swap/quote` (`:217`), `orders` (`:222`).
- Registered user path: `CheckJurisdiction.php:36-60` -> `JurisdictionService::check` (`:38`), which denies when `users.country` is empty (`JurisdictionService.php:46`).
- Guest path: `handleGuest` (`CheckJurisdiction.php:67`). Country comes from header `exchange.guest_country_header` (default `CF-IPCountry`) only when `exchange.trust_country_header` is true (`:70`, default false). Unknown country follows `exchange.guest_unknown_country_policy` (`:78`, default `allow`; `deny` returns 403 `JURISDICTION_BLOCKED`). `kyc_level_required` and amount limits of the rule are ignored for guests (docblock `:57-62`). When allowed with a known country the request carries attributes `guest_country` and `jurisdiction` (`:99-100`); `GuestOrderController.php:129` stores `created_from_country`.
- Rule lookup: `JurisdictionService::checkCountry` (`:61`): most specific wins (country+product+asset, then country+product, country, then `*` variants). No matching rule = default-deny (`:73`). Rules cached 300 s under `jurisdiction_rules_all` (`:187`).
- Table `jurisdiction_rules`: `database/migrations/2026_08_31_170000_create_compliance_tables.php:27-65`. Columns: `country_code(2)`, `customer_type`, `product`, `asset_code`, `allowed`, `kyc_level_required`, `daily_limit`, `monthly_limit`, `per_transaction_limit`, `manual_review_required`, `reason`, `active`. Unique key `jurisdiction_rules_unique`.
- Seeder `database/seeders/JurisdictionSeeder.php`: default `*` rule allow with KYC level 1 and 5000 limits (`:30-42`), and deny rules for `CU, IR, KP, SY, RU` (`:55`) with the comment "example entries. Verify current sanctions lists before production" (`:41`). The file header (`:10-19`) calls them placeholder rules requiring legal opinion. Whether this seeder runs in any deployed environment: NEEDS_VERIFICATION (`DatabaseSeeder` not read).
- `manual_review_required` on a rule is returned by the service but no reader acts on it (NEEDS_VERIFICATION; no consumer found in the files read).
- Admin API to edit rules: `routes/api.php:368-370`, `app/Http/Controllers/Api/Admin/ComplianceController.php:31,45,67`.

## 4. Throttles

`app/Providers/AppServiceProvider.php`:

| Limiter | Limit | Key | Line |
|---|---|---|---|
| `quotes` | 30/min user, 10/min guest | user id or IP | `:162-167` |
| `guest-order-create` | 10/hour | `guest-order:`+IP | `:175-177` |
| `guest-order-read` | 120/min | `guest-order-read:`+IP | `:178-180` |
| `guest-exchange` (legacy) | 20/hour | IP | `:183-185` |
| `api` | 600/min user, 120/min guest | user or IP | `:133-138` |
| `tatum-webhook` | 300/min | IP | `:201` |
| `auth`, `2fa-verify` | 10/min | IP | `:169, :207` |
| `investigation` | config `fintech.investigation.rate_limit_per_minute` (300) | token or IP | `:140-144` |

These are abuse limits keyed on raw IP (shared NAT and VPN weaken them). They are rate limits, not risk controls.

## 5. Sanctions / blocked-country / fraud / velocity code

- Sanctions: only `app/Services/ScreeningService.php`. `screenUserSanctions` (`:71`) and `screenWalletAddress` (`:100`) both take a `User` and call `stubScreeningResult` (`:162`), which always returns `clear`, score 0 (`:165`). Provider label `internal_stub`. So registered users are not actually screened and guests cannot be passed in (the signature needs `User`). The class docblock states the stub intent (`:14-18`).
- Callers: `ProcessKycDocument` job (`app/Jobs/ProcessKycDocument.php`, stub documented at `:17-18`), admin `ComplianceController::screenUser` (`:154`). No automatic call on order, deposit or withdrawal was found (NEEDS_VERIFICATION, grep only).
- Address blacklist / watchlist / OFAC lists in code: none found. Only the seed comments mention OFAC/UN (`JurisdictionSeeder.php:16,40`) and provider marketing text in seeders (`MarketProviderProfileSeeder.php:64` "Real-time blacklist filter" describes the provider, not this platform).
- Velocity, structuring, fraud-score code: none found by grep for `velocity|structuring|sanction|blocked_countr|address_blacklist` over `app/{Services,Jobs,Http,Models,Exchange,Domain}`. `orders.risk_status` exists (`OrderService.php:119` sets `pending`; admin filter `Admin/OrderController.php:48`; read in `InternalInvestigationController.php:95`) but no code writes any value other than `pending` from what was read (NEEDS_VERIFICATION).
- Existing weak signals already stored on guest orders: `created_from_ip` (raw IP, `OrderService.php:112`), `created_from_country` (`:117`), `destination_address`, `refund_address`, `guest_email` (PII), `guest_token_hash`.
- Third-party systems: `agio-sentinel` has two user-velocity heuristics and is not connected (section 12).

## 6. KYC tables and levels (registered users)

- `users.kyc_status` enum `none|pending|approved|rejected` (`database/migrations/0001_01_01_000000_create_users_table.php:22`). `JurisdictionService::resolveUserKycLevel` (`:224`) maps `approved` to level 1, anything else 0. There are no levels above 1 in code (the table allows 0-3).
- `kyc_documents` table: `database/migrations/2026_07_29_101300_create_agio_core_tables.php:127`; model `app/Models/KycDocument.php`.
- User routes `routes/api.php:231-235` (`kyc/documents`). Admin: `kyc`, `kyc/guest-documents` (legacy flow documents), `kyc/{doc}/approve|reject` (`:402-405`), `Admin/KycController`. `ProcessKycDocument` job screens documents with the stub.
- `SettingService` flag `kyc_required_before_exchange` read in `app/Services/ExchangeService.php:43` for logged-in users only.
- Legacy guest flow `POST guest/exchange` collects name, national id number, email and an id document (deprecated; see `docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md`). Out of scope for monitoring and must not be extended.

## 7. Compliance admin controllers and pages

- Routes `routes/api.php:366-377` (prefix `compliance`): `jurisdiction-rules` (GET/POST/PATCH), `risk-cases` (GET list, GET one, PATCH), `screening-results` (GET), `screen-user/{user}` (POST). Controller `app/Http/Controllers/Api/Admin/ComplianceController.php` (methods at `:31,45,67,89,106`, `screenUser :154`).
- `risk_cases`: `2026_08_31_170000_create_compliance_tables.php:70-104`. `user_id` is NOT NULL with FK to `users` (`:75`), `order_id` nullable, `severity` enum low..critical, `status` enum open|investigating|customer_contacted|escalated|cleared|rejected, `reviewer_id`, `notes`. Model `app/Models/RiskCase.php` (`user_id` required). Outbox event `risk_case.opened` is written by `ScreeningService::openRiskCase` (`:129-156`).
- Consequence for this design: a guest transaction (no user) cannot be stored in `risk_cases` without a schema change. `screening_results.subject_id` is an unsigned bigint (`:114`), `subject_type` a string.
- Frontend admin compliance pages: NEEDS_VERIFICATION (frontend not inspected in this step).

## 8. Reconciliation case types and SeverityClassifier

- Table `reconciliation_cases` (`2026_09_29_000005_create_reconciliation_cases_table.php`), extended by `2027_01_10_000003_extend_reconciliation_cases_for_m08.php` (owner, SLA, evidence json, source refs), `2027_01_10_000004_make_reconciliation_cases_order_id_nullable.php`, `2027_01_22_000001_extend_reconciliation_cases_status_check.php`, `2027_02_02_000001_add_guest_reconciliation_case_types.php`. `case_type` is a PostgreSQL CHECK constraint `reconciliation_cases_case_type_check` that has to be rewritten by migration for each new type (`2027_02_02_000001...php:22`). A partial unique index limits open guest cases per `(case_type, internal_ref)` (`:56`).
- Model `app/Models/ReconciliationCase.php`: 12 base types (`:45-56`), 6 guest types (`:59-64`), statuses incl. `awaiting_provider|awaiting_approval|rejected|escalated` (`:76-79`), transition map with self-edges (`:111`), idempotent `openOrCreate(orderId, caseType, ...)` keyed on `order_id` (`:345`). Fields `owner_id`, `sla_due_at`, `escalated_at`, `evidence`, `assigned_to`, `resolution` exist (`fillable`).
- `app/Services/Reconciliation/SeverityClassifier.php`: severity = max(case-type rule, run-type floor, amount rule). Hard floor `high` for `WALLET_BALANCE` and `LEDGER_INTEGRITY` (`:60`). Amounts normalized to USD via `AssetUsdRateResolver` or per-asset thresholds; unnormalizable amounts are bumped one level, capped at high. Config `config/fintech.php:163-205`: `default` high (`FINTECH_RECONCILIATION_SEVERITY_DEFAULT`), thresholds 1000 / 10000 USD.
- Admin API: `docs/fintech/openapi/admin-reconciliation-v1.yaml`. Dashboard counts include guest cases (per `GUEST-MANUAL-REVIEW-AND-RECONCILIATION-REPORT.md`).
- Guest reconciliation: `app/Services/Reconciliation/GuestOrderReconciliationService.php` + `Sources/GuestOrderSource.php`, commands `fintech:guest-reconcile`, `fintech:guest-reconciliation-report`, flag `fintech.reconciliation.enabled` (default false, `config/fintech.php:122`). Not scheduled.
- Fit for monitoring cases: order-centric (`order_id` key in `openOrCreate`), case types are reconciliation discrepancies (state mismatches), and the investigation API plus admin dashboard already surface them. See architecture doc section "Case table choice".

## 9. Order, deposit, payout and webhook tables (signal sources)

| Table | Migration | Relevant columns / facts |
|---|---|---|
| `orders` | `2026_08_31_120000_create_orders_and_order_events_tables.php`; guest columns `2026_11_20_000001_add_guest_support_to_orders_table.php`; `created_from_ip` `2026_11_12_000001...` | uuid, `user_id` (null = guest), sell/buy currency and network ids, amounts (decimal), `destination_address`, `deposit_address`, `provider_id`, `provider_execution_id`, `status`, `risk_status`, `created_from_ip`, `created_from_country(2)`, `guest_email`, `refund_address`, `guest_token_hash`; manual-review columns (`2027_02_01_000001`) |
| `order_events` | same | append-only status log, written by `OrderService::recordEvent` (`OrderService.php:672`) |
| `blockchain_deposits` | `2026_09_29_000003...` + `2026_11_12_000002` (adds `from_address`) + `2026_12_10_000004` | actual on-chain amount, `deposit_address`, tx_hash, unique `(tx_hash, network_identifier)` |
| `blockchain_payouts` | `2026_09_29_000004...` + `2026_12_10_000005` | `expected_address` snapshot, unique `(tx_hash, network_identifier)` (`:106`) |
| `unmatched_deposits` | `2026_12_10_000003...` | `deposit_address`, `received_amount`, `declared_amount`, `reason` |
| `webhook_events` | `2026_08_31_150000...` + `2026_11_30_064633` + `2026_12_10_000002` | uuid, `provider_event_id` (idempotency), raw payload |
| `provider_responses` | `2026_12_10_000001...` | append-only evidence of provider calls, `order_id`, direction outbound/inbound |
| `outbox_events` | `2026_10_18_181524...` + `2026_12_11_000001` | `event_type`, payload, relay status |
| `reconciliation_cases` | section 8 | |

Observable on guest orders without touching guest files: `Order` model row events (created, updated), `OrderEvent` rows, `OutboxEvent` rows, `BlockchainDeposit`, `WebhookEvent`, `UnmatchedDeposit`, `ReconciliationCase`. Where each is created: `OrderService.php:97-137` (order + outbox `order.created` inside a transaction), `OrderService.php:159-196` (transition + outbox `order.status_changed`), `Webhooks/TatumWebhookController.php:108-191`, `Jobs/ProcessWebhookEvent.php`, `Jobs/RecordBlockchainDeposit.php`. There is no `Order` observer registered today (`app/Providers/*` observe calls: only `AuditServiceProvider.php:41-54` for WithdrawRequest, DepositRequest, Currency, AssetNetwork, Network).
Caveat: the `order.created` outbox payload carries `user_id`, amounts, currency codes, `provider_id`, status, but NOT addresses, IP or country (`app/Services/OutboxEventFactory.php:29-44`). Address and IP signals must be read from the `orders` row, not the outbox.

## 10. FE-M03 audit

- Table `financial_audit_entries` (`database/migrations/2026_11_24_000002_create_financial_audit_entries_table.php`): hash chain per `stream_id` (`UNIQUE (stream_id, sequence)`), `prev_hash`, `entry_hash`, free `entity_type` / `entity_id varchar(64)`, `before_state` / `after_state` jsonb, `source_ip varchar(45)`, `actor_id`, `reason`. Immutability by BEFORE UPDATE / DELETE / TRUNCATE triggers (`:121-137`). PostgreSQL only.
- Sole writer `app/Domain/Audit/FinancialAuditWriter.php`: returns 0 without writing when `fintech.audit.enabled` is false (`:53`, default false at `config/fintech.php:62`). Advisory lock per stream. No entity-type allow-list and no guest check in the writer itself. `FinancialAuditEntry` DTO default stream `default:YYYY-MM`.
- The guest guard lives in the observers: `DepositRequestAuditObserver.php:34` and `WithdrawRequestAuditObserver` skip `user_id IS NULL`. Observers registered in `app/Providers/AuditServiceProvider.php:41-54`. Nothing audits `Order`.
- Guard test: `tests/Feature/GuestExchange/GuestReconciliationGuardsTest.php:97-107` asserts no `financial_audit_entries` row has `entity_id` equal to a guest order id and that audit observers do not reference guest orders.
- Investigation API reads this table: `Api/Internal/Investigation/AuditEventController.php:30-32` excludes `action` like `%guest%` and guest references via `GuestExclusion::byReference`. Any monitoring stream written into `financial_audit_entries` is therefore readable by the investigation API unless it is excluded by naming. That is a privacy and policy exposure (guest rows must stay out of the investigation API per the requirement doc).
- Other audit facts: PII details go in `audit_pii_details` (writer `writePiiDetail`); retention config `config/fintech.php:61-70` (2555 days, 365 days PII) PROPOSED values requiring legal review.

## 11. FE-M11 investigation API

- Config `config/fintech.php:330`: `fintech.investigation.enabled` default false; while false the routes answer 503. Route group `routes/api.php:597` (`internal/investigation/v1`), plus the older group `:567-589` (`users/{id}/compliance`, `risk-cases/{uuid}`, `orders/{uuid}`...). Read-only (GET), service token with exactly ability `service:investigation:read` (`EnsureInvestigationServiceIdentity`), throttle `investigation`, opaque ids keyed by `fintech.investigation.opaque_id_key` (`:342`).
- Controllers: `app/Http/Controllers/Api/Internal/Investigation/*` (Approval, Audit, LedgerJournal, Outbox, PermissionChange, ProviderRecord, ReconciliationCase, ReconciliationRun, WalletHold, WalletMovement, WebhookEvidence, Workflow). Contracts: `docs/fintech/investigation/` (`EVENT_CONTRACTS.md`, `schemas/v1/*.json`), OpenAPI `docs/fintech/openapi/investigation-v1.yaml`.
- Guest exclusion: `app/Domain/Investigation/GuestExclusion.php` (by order id, by reference, by `%guest%` type/action). A new monitoring record family would need either its own explicit exclusion or must not be exposed. Exposing guest-linked monitoring data would need the owner's explicit authorization.
- Existing event contracts and what AGIO can already consume are in `docs/fintech/AGIO_FINANCIAL_INVESTIGATION.md` and `AGIO_RULE_HANDOFF.md` (14 deterministic rule categories; none is a sanctions, AML or fraud rule).

## 12. AGIO and Sentinel status

- `docs/fintech/AGIO_SENTINEL_VERIFICATION.md`: `agio-sentinel` (TypeScript, Lambda, DynamoDB) is PARTIALLY_IMPLEMENTED as code, no verified deployment, not connected to PaymentExchange: no publisher (row 20 MISSING), event format incompatible (row 21 MISSING), rule inputs hard-coded (row 6 MISSING), admin API unauthenticated (row 13), not a git repository (row 25). Two velocity heuristics only (row 5). Do not assume Sentinel exists.
- `agio-investigation` (Python): deterministic rules, read-only GET client, LLM off by default (`AGIO_SENTINEL_VERIFICATION.md` section 3). Guest records excluded by API.
- Non-authoritative boundary (`AGIO_RULE_HANDOFF.md` header): findings go to humans, never block or freeze.

## 13. Outbox event types (`config/outbox_schemas.php`)

Registered types (all `current_version` 1.0): `order.created` (`:22`), `order.status_changed` (`:28`), `withdrawal.submitted|approved|rejected`, `kyc.approved|rejected`, `risk_case.opened` (`:67`), `user.login.succeeded|failed`, `deposit.detected|confirmed|mismatch`, `payout.verified`, `ledger.journal.posted|reversed|adjusted`, `ledger.period.closed`, `workflow.dead_lettered`, `system.dead_letter_detected`, `wallet.hold_placed|released|consumed`, `wallet.balance_changed`, `provider.execution.status_changed`, `webhook.received|rejected`, `reconciliation.case_opened`, `reconciliation.run.completed`, `reconciliation.case.critical`, `adjustment.requested|approved`, `config.changed`, `permission.changed`. No monitoring event type exists. A new type (for example `monitoring.risk_event.recorded`) would need a registry entry and, if AGIO is to consume it, a schema in `docs/fintech/investigation/schemas/v1/` plus the guest exclusion decision above. Guest-flow outbox rows (`order.created` for a guest has `user_id` null) are excluded from the investigation outbox endpoint by `GuestExclusion`.

## 14. Guest-protection guards that any monitoring work must keep green

- `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php`: scans `app/Http/Controllers/Api/Guest/*.php`, `GuestExchangeResource.php`, `GuestLimitService.php`, `GuestExchange.php`, `ExpireGuestAccount.php` (`:29-33`) and forbids references to approval, step-up, hold, workflow, ledger and `Kyc*` classes (`FORBIDDEN_PATTERNS :40`). Monitoring code must live in non-guest-named files outside this list and must not be called from them.
- `tests/Feature/GuestExchange/GuestWalletHardeningIsolationTest.php`, `GuestNoRegistrationNoKycTest.php`, `GuestGovernanceIsolationTest.php`, `GuestLedgerBoundaryWithFlagsTest.php`, `GuestReconciliationGuardsTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`, `tests/Feature/Investigation/*` guest exclusions. All must pass unchanged.
- Guest files NOT to edit: `app/Http/Controllers/Api/Guest/*`, `GuestLimitService`, `CheckJurisdiction`, `OrderService` order creation rules, provider adapters under `app/Exchange/Providers/`, `ProvisionDepositAddress`, `TatumWebhookController`.

## 15. Gaps relative to the owner's seven areas (facts only)

1. Sanctions screening: stub only, user-only API, no guest or address screening interface.
2. AML monitoring: no cumulative or velocity logic anywhere.
3. Fraud detection: no rules; raw IP stored on orders; rate limits only.
4. Provider-specific limits: `no_kyc_limit_usd` is enforced per order at guest order creation; approaching-limit patterns (several orders just under the limit) are not observed.
5. Escalation: `risk_cases` is user-bound; reconciliation cases are order-bound; no case family for guest risk signals.
6. Jurisdiction: middleware works but guest country detection is off by default (header untrusted) so `created_from_country` is usually null; `restricted_countries` per provider is display only; rules are seeded placeholders.
7. Audit: guest records are deliberately outside FE-M03; `financial_audit_entries` is flag-gated and readable by the investigation API.

## 16. NEEDS_VERIFICATION list

- Whether `JurisdictionSeeder`, `LiquidityProviderSeeder` and `MarketProviderProfileSeeder` run in any deployed environment and the real values there.
- Real `.env` values (`TRUST_COUNTRY_HEADER`, `GUEST_MAX_ORDER_USD`, flags). Not read.
- Any consumer of `jurisdiction_rules.manual_review_required` or of `orders.risk_status` values other than `pending`.
- Frontend compliance admin pages and what they call.
- Whether provider adapters under `app/Exchange/Providers/` surface verification-required responses (prior report: none emit `verification_required`).
- Behavior against live provider data (only fixture tests exist per `GUEST-MANUAL-REVIEW-AND-RECONCILIATION-REPORT.md`).
- `DatabaseSeeder` contents and the `.env.docker` values (not touched).
- Legacy tables `guest_exchanges` / `exchange_requests` have no reconciliation scope (prior finding, not re-verified).
