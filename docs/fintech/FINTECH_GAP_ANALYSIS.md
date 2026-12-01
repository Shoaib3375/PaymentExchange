# FINTECH Gap Analysis (FE-M00, document 2 of 4)

Status: AUDIT ONLY. REVISION 2. DRAFT FOR OWNER REVIEW AND WRITTEN APPROVAL. No application code, migration, config or test was changed. The test suite was not run.

Companion documents: `FINTECH_ENGINEERING_AUDIT.md` (findings C-1..L-6, 57 in total), `FINTECH_ARCHITECTURE.md`, `FINTECH_IMPLEMENTATION_ROADMAP.md` (master revision log, traceability, decisions register, acceptance-test registry). Stop gate: nothing is implemented, and FE-M01 is not started, until the project owner gives written approval.

## Revision log (revision 2, owner review 2026-11-16)

Source for every row: `owner review 2026-11-16`. This log lists only the sections of THIS document. The Roadmap carries the master log (RL-01..RL-21).

| Correction | Source | Sections changed | Summary |
|---|---|---|---|
| 1. Reconcile Gap Analysis and Roadmap | owner review 2026-11-16 | 0 (pointer), 0.3 (new), 2 (every entry), 3, 4.2 (new) | Every entry now ends with a `Milestone and acceptance` line. Section 4.2 maps every critical and no-regret finding to a milestone and AT IDs. Counts aligned with the Roadmap (158 rows, 57 findings). |
| 2. FE-M00.1 covers request-row concurrency, activity-log PII, outbox relay | owner review 2026-11-16 | 1 (M03, M04, M07 rows), 2 (entries 3.3, 4.3, 7.3), 4 | Hotfixes H7 (rows 4.3), H8 (row 3.3), H9 (row 7.3) added next to H1-H6. Item 4.3 split into H7 (deposit and withdraw controllers) and M04 (full). |
| 3. M09a mandatory before new financial operations | owner review 2026-11-16 | 1 (M09 rows), 2 (entries 9.3, 9.4-9.12, 9.15), 2.0 (S-5 text), 4 | M09a minimum controls stated on 9.3, 9.10, 9.15. INV-GATE-1 stated. Dependency order starts with M09a. |
| 4. Provider execution safety invariant | owner review 2026-11-16 | 1 (M06 row 6.17), 2 (new entry 6.17, pointers on 5.11, 6.7), 2.0 (S-7) | INV-PROV-1: reconcile with the original provider before any retry or failover. Fault-injection test AT-PROV-04. |
| 5. Canonical asset identity and pooled USDT | owner review 2026-11-16 | 1 (rows 1.12, 1.13), 2 (entries 1.2, 1.3 rewritten, 1.12, 1.13 new) | One `currencies` row per `asset_key`; `asset_networks` is trusted metadata; staged non-destructive reclass of pooled USDT. |
| 6. Hold accounting | owner review 2026-11-16 | 1 (rows 4.1, 4.2, 4.5), 2 (entries 4.1, 4.2 rewritten, 4.5 new, 2.2, 2.4 text), 2.0 (S-6) | Holds are off-ledger encumbrances. `Available = L - H`. Settle posts and consumes in one transaction. `frozen_balance` is not used (D-01). |
| 7. Treasury and custody | owner review 2026-11-16 | 1 (M12 rows 12.1-12.6), 2 (M12 entries), 2.0 (S-8), 2 (8.3 pointer) | Seven balance classes, proof-of-reserves check, external statement reconciliation. |
| 8. BDT/MFS settlement scope | owner review 2026-11-16 | 1 (M13 rows 13.1-13.7), 2 (M13 entries) | Adapters, references, idempotency, state machine, reversals, matching, outage recovery. Manual proof flow stays. |
| 9. Fraud, AML and compliance scope | owner review 2026-11-16 | 1 (M14 rows 14.1-14.8), 2 (M14 entries) | Separate scope with LEGAL items needing counsel (G4). AGIO boundary stated. |
| 10. Measurable non-functional targets | owner review 2026-11-16 | 1 (NFR rows N.1-N.8), 2 (NFR entries) | NFR-01..NFR-08 proposed values, owner approval Q29. |
| 11. Resolve contradictions and decided options | owner review 2026-11-16 | 4 (decisions list replaced), 2 (entries 1.2, 1.3, 4.1, 4.2, 11.19) | Q15 closed as D-01. Q6 closed as D-08. `frozen_balance` alternative and "Do not add an assets table" contradiction removed. |
| 12. AGIO non-authoritative | owner review 2026-11-16 | 1 (rows 11.19, 11.24), 2 (entries 11.19 rewritten, 11.24 new) | INV-AGIO-1 with five-layer enforcement and tests AT-M09a-11, AT-M11-07, AT-M11-09. |
| Protected module (owner instruction) | owner review 2026-11-16 | 0.2 (new) | Guest Exchange is protected. Items GX-1..GX-5 need explicit owner authorization and are not proposed. |
| Consistency fixes | owner review 2026-11-16 | 0.1 (#20-#27), 1 (row 9.15 status change), 2 (entry 5.5 risk text), 3, 4.1 (Q34 added to the open list), 11.24 wording | Spot checks added, 9.15 changed NEEDS_VERIFICATION to PARTIALLY_IMPLEMENTED, counts refreshed (+34 rows). |

## 0. How to read this document

- Paths are relative to `e:/laravel/payments/PaymentExchange` unless prefixed `P:` (= `e:/laravel/payments/agio-investigation`).
- Evidence levels: **V** = I opened the source in this step and confirmed it. **I** = taken from the investigation notes in `.agents/tasks/fintech-m00/` (`inv-money.md`, `inv-platform.md`, `inv-providers.md`, `inv-agio.md`) and not re-opened. Any claim that rests on inference or on running code is marked NEEDS_VERIFICATION.
- Status values: IMPLEMENTED, PARTIALLY_IMPLEMENTED, MISSING, NEEDS_REFACTORING, NEEDS_VERIFICATION, NOT_APPLICABLE. A status is IMPLEMENTED only where the implementation and a test were both found.
- "Reuse" means: extend the named existing table or class. No gap proposes a table for a concept that already has one.
- Constraint from the master instruction that shapes every migration strategy: never edit posted ledger rows, never fix a discrepancy by updating a balance, never break an existing API contract without a migration plan. Where an existing implementation is unsafe, the entry gives a migration path (shadow, compare, cut over) and not a replacement.

- **Per-item template (revision 2).** Every requirement added or touched in revision 2 states eight fields, in this order: (1) Current implementation status, (2) Target behaviour, (3) Existing components to reuse, (4) Required changes, (5) Dependencies, (6) Risks, (7) Tests and acceptance criteria (AT IDs), (8) Human approval requirements. The 124 entries that existed before revision 2 keep their original field names (Current, Missing, Files, Tables, DB changes, Depends on, Risks, Solution, Tests), which map onto the eight fields as: Current = 1, Solution = 2 and 4, Files and Tables = 3, Depends on = 5, Risks = 6, Tests = 7. They gain one last line, `Milestone and acceptance`, which supplies field 7 (AT IDs) and field 8 (approval). Entries added in revision 2 (34 rows) use the eight labels directly.
- **Traceability pointer.** The Roadmap (section 11, "Traceability") owns the table finding ID -> milestone -> acceptance tests, and the acceptance-test registry (192 IDs, `AT-<scope>-<nn>`). This document references those IDs and does not redefine them. Every inventory row carries a milestone and an AT reference (section 0.3 states the rule), so no row and no finding is an orphan.
- **Decided versus open.** Decided items are cited as D-01..D-16 and open items as Q1..Q34 (Roadmap section 9, decisions register: 16 decided, 32 open). Q6 and Q15 are closed.
- **Unverified details.** Anything not read in source in this revision is marked NEEDS_VERIFICATION. No secret value appears in this document. No legal conclusion is asserted: items that depend on law or licensing are marked LEGAL and go to counsel (gate G4).

### 0.1 Claims re-verified in this step (spot checks)

| # | Claim | Result | Evidence |
|---|-------|--------|----------|
| 1 | `WalletLedgerService::normalize()` strips trailing zeros from integer strings | Confirmed. `rtrim(rtrim($value,'0'),'.')` on `'100'` yields `'1'`. `debit()` calls it and `ExchangeService` passes the request string. | `app/Services/WalletLedgerService.php:100,216-218`; `app/Services/ExchangeService.php:71` |
| 2 | Random drift written into live rates | Confirmed. `mt_rand(-50,50)/100000` applied when no source rate is found, then saved to `rate_to_base` and `conversion_rate`. | `app/Services/ExchangeRateService.php:78-90` |
| 3 | Ledger failure swallowed in wallet bridge | Confirmed (`catch (\Throwable` at line 209). | `app/Services/WalletLedgerService.php:209` |
| 4 | Wallet row is locked in `record()` | Confirmed. | `app/Services/WalletLedgerService.php:46` |
| 5 | `ltrim($candidate,'sha256=')` treats the argument as a character list | Confirmed at line 111. | `app/Http/Middleware/VerifyProviderWebhook.php:111` |
| 6 | Outbox relay locks rows in a transaction that ends before publishing; `attempts` also increments on success; rows with `attempts >= 5` are skipped | Confirmed (lines 26, 29, 62, 72). | `app/Console/Commands/PublishOutboxEvents.php` |
| 7 | Tatum HMAC is SHA-512 hex over the raw body; unsigned accepted outside production | Confirmed (lines 149, 167). Mismatch with Tatum's scheme stays NEEDS_VERIFICATION. | `app/Http/Controllers/Webhooks/TatumWebhookController.php` |
| 8 | One flat admin gate | Confirmed. `is_admin` or role `admin`/`super-admin`. | `app/Http/Middleware/EnsureUserIsAdmin.php:15` |
| 9 | Ledger posting immutability is Eloquent-only | Confirmed (`updating`/`deleting` hooks). Nothing at DB level was found. | `app/Models/LedgerPosting.php:52-57` |
| 10 | Currency delete is unguarded | Confirmed (`$currency->delete()`). | `app/Http/Controllers/Api/Admin/CurrencyController.php:72` |
| 11 | Deposit job compares amount only | Confirmed. `networkIdentifier` and `currencyCode` are stored, only `sell_amount` is compared. | `app/Jobs/RecordBlockchainDeposit.php:70-110` |
| 12 | Webhook with no amount is treated as a full-amount deposit | Confirmed (`$receivedAmount = (string) $order->sell_amount`). | `app/Jobs/ProcessWebhookEvent.php:225` |
| 13 | Float parse of on-chain amount | Confirmed. | `app/Services/Blockchain/TatumBlockchainScanner.php:527` |
| 14 | Idempotency middleware is registered on two routes only | Confirmed. | `routes/api.php:213,218` |
| 15 | No Laravel Policies, no permission checks | Confirmed: `app/Policies` absent. Only `VerifyInternalServiceToken` and `HorizonServiceProvider` use `can`/`Gate`-style checks. | `app/` grep |
| 16 | **Correction to `inv-money.md` item 12:** `brick/money ^0.14.0` IS in `composer.json` and installed in `vendor/brick/money`, but no file under `app/`, `tests/`, `config/` or `database/` imports `Brick\`. It is an unused dependency. | New finding | `composer.json`, grep |
| 17 | Python rule engine swallows analyzer exceptions and de-duplicates by `finding_code` | Confirmed (`except Exception` line 110; code-set dedup lines 125-155). | `P:app/investigation/rules/engine.py` |
| 18 | LLM provider defaults to `disabled`; retention deletes processed inbox rows and old investigations | Confirmed. | `P:app/core/config.py`, `P:app/workers/retention.py` |
| 19 | "AGIO Sentinel" component | Not found as a named component in either repo. Re-searched in the consistency pass: a case-insensitive `sentinel` search of both repos (excluding `vendor`, `node_modules`, `.venv` site-packages and build caches) finds only an infinite-scroll `sentinelRef` in `frontend/components/shared/CurrencyPicker.tsx:70` and similar UI code. NEEDS_VERIFICATION with the owner. | `inv-agio.md`, search |

Added in revision 2 (read in source in this revision, evidence level V; race and runtime outcomes were not executed and stay NEEDS_VERIFICATION):

| # | Claim | Result | Evidence |
|---|-------|--------|----------|
| 20 | Request status is checked before the transaction; only the wallet row is locked | Confirmed for deposit confirm/reject/bulk, withdraw approve/process/complete/reject/bulk and `ExchangeService` approve/reject/complete. Bulk withdraw catches exceptions inside the transaction (aborted-transaction hazard on PostgreSQL). Race outcome not run. | `app/Http/Controllers/Api/Admin/DepositRequestController.php:96,102,150,194`; `Admin/WithdrawRequestController.php:99,105,109,164,197,229,235,240,305,308`; `app/Services/ExchangeService.php:106,124,128,156,160` |
| 21 | Activity log writes every fillable attribute; admin read returns raw `properties` | Confirmed in code. `User::$fillable` contains `password` and `two_factor_secret`; `WithdrawRequest` and `DepositRequest` log all fillable fields. Stored rows not read: NEEDS_VERIFICATION. | `app/Models/User.php:21,23-42,78-80`; `app/Models/WithdrawRequest.php:45-49`; `app/Models/DepositRequest.php:37-41`; `app/Http/Controllers/Api/Admin/ActivityLogController.php`; `routes/api.php:411` |
| 22 | Outbox relay defects (extends #6) | Confirmed seven defects: lock released before publish, `attempts` counts successes, silent stop at 5, all-or-nothing batch, `created_at`-only ordering, 60 s floor, random `event_id` and null `causation_id`. | `app/Console/Commands/PublishOutboxEvents.php:21-76`; `routes/console.php:84-87`; `app/Services/OutboxEventFactory.php:289-295` |
| 23 | Provider create is called before any local intent row and without a client reference | Confirmed. Retry re-posts. Orders without a selected provider fall back to the first routable provider. `LiquidityRouter::executeOrder` has no production caller found. Reproduction not run. | `app/Jobs/ProvisionDepositAddress.php:37,68-90,127`; `app/Services/OrderService.php:137-146`; `app/Exchange/LiquidityRouter.php:188-250,343-373`; `app/Exchange/Providers/ChangeNowProvider.php:215-266,353,482-490` |
| 24 | Holds are off-ledger encumbrances with no partial amount | Confirmed. `placeHold` posts nothing; `consume()` and `release()` flip status only; available = ledger balance minus active holds. Only tests call `placeHold`. | `app/Services/LedgerService.php:149-195`; `app/Models/LedgerAccount.php:98-112`; `app/Models/BalanceHold.php:57-66`; `tests/Unit/LedgerServiceTest.php:171,175,191` |
| 25 | BDT/MFS settlement is manual only | Confirmed. bKash and Nagad are static merchant numbers plus proof upload and admin approval. No adapter, webhook route, statement import or TrxID uniqueness. Rocket is not referenced. | `database/seeders/DatabaseSeeder.php:56-70`; `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php`; `app/Http/Controllers/Api/ExchangeRequestController.php:66`; `app/Models/ExchangeRequest.php:13` |
| 26 | Screening is an internal stub; 2FA challenge has no freshness marker | Confirmed. `stubScreeningResult` always returns `clear`. `POST auth/2fa/challenge` returns `verified_at` and stores no server-side freshness; no middleware consumes it. | `app/Services/ScreeningService.php:54,81,110,162-167`; `app/Jobs/ProcessKycDocument.php:17-18`; `app/Http/Controllers/Api/TwoFactorController.php:275-310` |
| 27 | AGIO access is GET-only on the Laravel side; credential is a normal Sanctum token | Confirmed. 20 GET routes under `internal/investigation/v1`. The token ability is checked by `VerifyInternalServiceToken` only; abilities are not enforced on ordinary `auth:sanctum` routes and expiry is not checked. Python uses GET calls only. Reach of the token onto user routes: NEEDS_VERIFICATION by test. | `routes/api.php:493-516`; `app/Http/Middleware/VerifyInternalServiceToken.php`; `app/Console/Commands/IssueInternalServiceToken.php:17-28`; `P:app/integrations/laravel/client.py`; `P:app/core/config.py:27` |

Also verified in this revision: `app/Policies` does not exist (directory check), which confirms claim 15.

Not re-verified here and carried over as **I**: every table/column/cascade claim in the migration review, the frontend `parseFloat` counts, the test inventory counts, circuit-breaker details, RabbitMQ topology, and the Python rule list.

### 0.2 Protected modules

> **Guest Exchange is an existing, implemented feature and is PROTECTED.** Its limitations are intentionally set by provider capabilities. No gap, solution or milestone in this document modifies, refactors, replaces or extends it. Every fintech change must preserve its behaviour (INV-GUEST-1). Any change that touches it requires explicit authorization from the project owner and is flagged `REQUIRES EXPLICIT OWNER AUTHORIZATION`. None is proposed by default.

Two features share the name. Both are protected (paths verified in revision 2):

| Part | Files |
|---|---|
| A. Legacy manual guest exchange (`guest_exchanges` + `exchange_requests.guest_exchange_id`) | `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, routes `routes/api.php:147-151`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, admin `kyc/guest-documents` (`Admin/KycController::guestDocuments`) |
| B. Guest live orders (provider-backed, no account) | `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, routes `routes/api.php:153-161`, `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `tests/Feature/GuestLiveOrderTest.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `tests/stress/scenarios/guest_exchange.js` |

**Shared files** (may change only in behaviour-preserving ways, each with a guest regression test): `OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, provider adapters, `QuoteService`, `ExchangeService` approve/reject/complete, `exchange_requests`, `FeeCalculator`, `CheckJurisdiction`, the outbox, `orders`, `payment_methods`.

**Behaviours to preserve** (from `.agents/tasks/guest-live-exchange/report.md`, not re-run here): guest limits come from provider `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD`; no ledger legs for `user_id NULL` orders (non-custodial); server-derived idempotency key `guest-{quote uuid}`; single-use quote UUID plus per-order token; throttles `guest-order-create` and `guest-order-read`; kill switch `guest_exchange_enabled`. Regression suite: `tests/Feature/GuestLiveOrderTest.php` (19 tests per that report, not re-run in this revision).

**Register of items that REQUIRE EXPLICIT OWNER AUTHORIZATION** (none is proposed; listed so the boundary is visible):

| ID | Item | Gap rows affected | Default |
|---|---|---|---|
| GX-1 | Request-row locking inside `ExchangeService::approve/reject/complete` and `Admin/ExchangeRequestController` (they also approve guest-linked `exchange_requests`) | 4.3 | NOT proposed. H7 covers deposit and withdraw controllers only. |
| GX-2 | Any change to `ProvisionDepositAddress`, `OrderService::createFromQuote`, `LiquidityRouter::executeOrder` or adapter `createExecution` that alters guest-visible behaviour (INV-PROV-1 scope for `user_id IS NULL`) | 5.11, 6.3, 6.7, 6.17 | Behaviour-preserving only. Flag `fintech.provider.reconcile_first` excludes `user_id IS NULL` orders until the owner authorizes it. |
| GX-3 | Changes to `exchange_requests`, `payment_methods`, `FeeCalculator` for MFS or treasury | 13.x, 12.x | NOT proposed. M13 uses new tables and a new service. |
| GX-4 | Changes to `CheckJurisdiction`, `GuestLimitService` caps, guest KYC document handling, or extending compliance rules to guests | 14.x, 9.x | NOT proposed. Admin guest-document review is re-permissioned only, with the same visible behaviour for authorized roles. |
| GX-5 | Asset registry changes that rename codes or deactivate live-synced `currencies` rows used by guest quotes | 1.2, 1.3, 1.12, 1.13 | Additive columns only. |

### 0.3 Milestone and acceptance rule for every row

Rule by row prefix: 1.x -> FE-M01; 2.x -> FE-M02; 3.x -> FE-M03; 4.x -> FE-M04; 5.x -> FE-M05; 6.x -> FE-M06; 7.x -> FE-M07; 8.x -> FE-M08; 9.1, 9.2, 9.13, 9.14 -> FE-M09b; 9.3-9.12 and 9.15 -> FE-M09a (roles beyond the minimal set are completed in M09b); 10.x -> FE-M10; 11.x -> FE-M11; 12.x -> FE-M12; 13.x -> FE-M13; 14.x -> FE-M14; T.x, O.x and N.x -> FE-QA (N.x carries NFR-01..NFR-08 and AT-NFR-*). Exceptions (hotfix first, then milestone) are in section 4.2. Acceptance test IDs follow `AT-<scope>-<nn>` and are defined in the Roadmap registry. The FE-M09a hard gate (INV-GATE-1) applies to every milestone whose flag newly moves, reserves, posts, approves, adjusts or pays out money.

---

## 1. Feature inventory

Status counts are given in section 3. Row IDs are used by the gap entries in section 2. Rows added in revision 2 are marked **(new)**.

### M01 Money and asset foundation

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 1.1 | Money value object (amount + asset + precision, add/sub/mul/div/compare/round/serialize, asset-mismatch rejection) | MISSING | No `Money` class (`app/Support/Money.php` absent). Money is strings plus `bcmath` scale 8 throughout (`app/Services/LedgerService.php`, `FeeCalculator.php`, `QuoteEngine.php`). `brick/money` is declared in `composer.json` and unused (V). |
| 1.2 | Asset registry (type, symbol, network, contract, decimals, limits, enable flags, confirmation policy, status, metadata). Canonical model: one `currencies` row per `asset_key`; `asset_networks` is its trusted metadata (D-08; see 1.12) | PARTIALLY_IMPLEMENTED | `currencies` + `networks` + `asset_networks` exist (`database/migrations/2026_08_31_100000_create_networks_and_asset_networks_tables.php`). `currencies.type` only `fiat/crypto/stablecoin`; no native/wrapped/bridged; no metadata JSON; decimals and minimums are duplicated between `currencies` and `asset_networks`; confirmation policy is split between `networks.required_confirmations` and `config/exchange.php` (I). |
| 1.3 | Network-specific tokens distinct (USDT on Tron/ETH/BSC/Polygon/Solana are different assets; INV-ASSET-2; pooled balance resolution is 1.13) | NEEDS_REFACTORING | Two models. Seeded: one `USDT` row plus `asset_networks`, but wallets, ledger accounts and quotes key on `currency_id` alone, so networks pool (`wallets` unique `(user_id,currency_id)`). Synced: separate `USDT-TRC20` style `currencies` rows (`app/Jobs/SyncChangeNowCurrencies.php`, `SyncSimpleSwapCurrencies.php`), code truncated to 30 chars (I). |
| 1.4 | Network coverage: Bitcoin, Ethereum, Tron, BSC, Polygon, Solana | PARTIALLY_IMPLEMENTED | Scanner supports BTC, ETH, TRON, BSC, POLYGON/MATIC, SOLANA (`app/Services/Blockchain/TatumBlockchainScanner.php:41-53`, I). `NetworkSeeder` seeds only TRC20, ERC20, BEP20, SOL (`database/seeders/NetworkSeeder.php`, I). Network spelling differs between `networks.identifier` and `blockchain_deposits.network_identifier` (I). |
| 1.5 | Precision validated against trusted asset metadata | MISSING | `QuoteService::validateAmount` checks min/max only; `normalizeAmount` pads to 8 dp and never rejects extra digits (`app/Services/QuoteService.php:321,439`, I). Scanner takes decimals from the webhook payload first (`TatumBlockchainScanner.php:213`, I). |
| 1.6 | FX direction, bid/ask, mid-market, provider rate, executable quote, spread | MISSING | One `conversion_rate` per currency plus admin percent tweaks (`app/Services/FeeCalculator.php:57`, I). Swap quotes carry `rate`, `fee_amount`, `provider_fee`, `platform_fee`, `customer_output` (`quotes` migrations, I) but no bid/ask/mid/spread. |
| 1.7 | Quote expiry | IMPLEMENTED | `quotes.expires_at`, TTL from `config/exchange.php`, `app/Jobs/ExpireQuotes.php` scheduled every minute (`routes/console.php:33`, V), accept under row lock (`QuoteService.php:223`, I). Tests (V): `tests/Unit/QuoteServiceTest.php` `test_accept_quote_rejects_expired_quote` (:245) and `test_expire_stale_quotes_bulk_marks_expired` (:305), `tests/Feature/QuoteOrderFlowTest.php` `test_cannot_accept_expired_quote_via_api` (:109), `tests/Feature/GuestLiveOrderTest.php:135`. |
| 1.8 | Rate snapshot persisted per executed exchange | PARTIALLY_IMPLEMENTED | Swap flow: quote fields plus `provider_quotes.raw_response` (`app/Exchange/QuoteEngine.php:606-621`, I). Snapshot write is in a `try/catch` that only logs. Legacy `exchange_requests` stores a bare `rate`. No rate timestamp, source id or snapshot FK on `orders`/`exchange_requests`. |
| 1.9 | Integrity of the rate source (no invented rates) | NEEDS_REFACTORING | Random drift fallback (V, `ExchangeRateService.php:78-90`). History snapshot reads `getOriginal()` after `update()` so it is mostly empty (I, NEEDS_VERIFICATION by running the job). |
| 1.10 | Rounding policies HALF_UP, HALF_EVEN, FLOOR, CEILING by operation and asset; residual recording | MISSING | Truncating `bcmul/bcdiv(...,8)` everywhere; Postgres `decimal(30,8)` rounds on insert while PHP truncates (I). No policy table, no residual record. |
| 1.11 | Decimal-string API serialization | PARTIALLY_IMPLEMENTED | Eloquent returns decimals as strings, frontend types are strings (I). Counter-examples cast to float: `ExchangeCalculateController.php:35,45,47`, `Admin/DashboardController.php:30,115`, `Api/SettingController.php:17` (I). Frontend uses `parseFloat/Number/toFixed` on amounts in 8+ files (I). |
| 1.12 | **(new)** Canonical asset identity (`asset_key`, native sentinel, wrapped/bridged link, decimals source of truth) | PARTIALLY_IMPLEMENTED | `asset_networks` has `contract_address`, `decimals` and unique `(currency_id, network_id)`. No `asset_key`, no unique contract, no asset type beyond `fiat/crypto/stablecoin` (V `database/migrations/2026_08_31_100000_create_networks_and_asset_networks_tables.php`; `2026_07_29_101300_create_agio_core_tables.php:11-38`). |
| 1.13 | **(new)** Pooled multi-network balance resolution (balances keyed by canonical asset; non-destructive reclass) | MISSING | `wallets` unique `(user_id, currency_id)`, no network column (V `2026_07_29_101300_create_agio_core_tables.php:68-79`). Data volume of pooled USDT: NEEDS_VERIFICATION (read-only audit queries S0, section 2 entry 1.13). |

### M02 Ledger

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 2.1 | Chart of accounts | PARTIALLY_IMPLEMENTED | `ledger_accounts` with `owner_type`, `account_type` set (`database/migrations/2026_08_31_140000_create_ledger_tables.php`, `app/Models/LedgerAccount.php`). No normal-balance side, no hierarchy/parent, no unique `(owner_type, owner_id, currency_id, account_type)`, no FX clearing account (I). |
| 2.2 | General ledger + sub-ledgers | PARTIALLY_IMPLEMENTED | `journal_entries` + `ledger_postings` form the GL. Customer sub-ledger is `wallets` + `wallet_transactions`, which is the source of truth and the ledger is a side effect (`WalletLedgerService.php:74-83`, I). No sub-ledger-to-GL control account check. |
| 2.3 | Journal/entry/posting immutability | NEEDS_REFACTORING | Eloquent hooks on `LedgerPosting` (V) and posted `JournalEntry` (I). No trigger, REVOKE or CHECK. `ledger_postings` cascades from `journal_entries` and `ledger_accounts`; `ledger_accounts` cascades from `currencies` (I, migration lines 41,103,106,129). `WalletTransaction` has no hook (I). |
| 2.4 | Centralized `LedgerPostingService` | PARTIALLY_IMPLEMENTED | `app/Services/LedgerService.php::post()` (V line 48) is the intended single entry, but wallet writes bypass it, post failures are swallowed (`WalletLedgerService.php:209`, `OrderService.php` I), `post()` takes no idempotency key, and the negative-balance check runs without a lock (I). |
| 2.5 | Reversals and adjustments | PARTIALLY_IMPLEMENTED | `LedgerService::reverse()` (V line 111) mirrors an entry and refuses a second reversal (I). Not used by withdrawal refund (posts `adjustment`, I). No approval, no `reversed_by/at`, reversing a reversal not prevented (I). Admin adjustment is a direct wallet write (`Admin/WalletController.php::adjust`, I). |
| 2.6 | Accounting periods and close | MISSING | No table or code (I). |
| 2.7 | Trial balance command | PARTIALLY_IMPLEMENTED | `LedgerService::verifyGlobalBalance()` and `ReconciliationService::reconcileLedgerInvariant` run daily via `app/Jobs/ReconcileWalletBalances.php` (`routes/console.php:34`, V). No artisan command, no per-account trial balance report, no as-of date. |

### M03 Audit

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 3.1 | Audit trail with actor, before/after, correlation ID | PARTIALLY_IMPLEMENTED | `spatie/laravel-activitylog` (`config/activitylog.php`); actor via `causedBy`; before/after only for `User` via `logFillable()` (I). `RequestId` middleware exists but no table stores a request or correlation id (I). Not logged: withdrawal approve/reject/complete, deposit confirm, freeze/unfreeze, admin creation, role assignment, recovery cancel (I, NEEDS_VERIFICATION per controller). |
| 3.2 | Hash-chain tamper evidence | MISSING | No `prev_hash` or signature in migrations or code (I; V grep of migrations for `prev_hash|hash_chain` found nothing). |
| 3.3 | PII separation in audit and evidence. Hotfix H8 (allow-list and read-time masking) then FE-M03 (full) | MISSING | `User` uses `logFillable()` and `$fillable` includes `password` and `two_factor_secret`, so credentials and PII can land in `activity_log` (V `app/Models/User.php:21,23-42,78-80`). `WithdrawRequest` and `DepositRequest` also log all fillable fields, including addresses and free text (V `app/Models/WithdrawRequest.php:45-49`, `app/Models/DepositRequest.php:37-41`). `GET /admin/activity-logs` returns `properties` unfiltered to any admin (V `Admin/ActivityLogController.php`, `routes/api.php:411`). Stored row content: NEEDS_VERIFICATION. `InternalInvestigationController` returns email, IP, user-agent (I). Outbox `user.login.failed` carries the attempted email (I). |

### M04 Wallet

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 4.1 | total / reserved / available balance (`Reserved` = sum of remaining active holds, computed; `Available = L - H`; `frozen_balance` not used, D-01) | MISSING | Only `balance` is used. `frozen_balance` and `pending_balance` exist and nothing reads or writes them (I; V `app/Models/Wallet.php:12,19`). |
| 4.2 | Reservation lifecycle (holds are off-ledger encumbrances: states `active`, `partially_consumed`, `consumed`, `released`, `expired`; reserve posts nothing, settle posts once) | MISSING | `balance_holds` + `LedgerService::placeHold/releaseHold/consumeHold` exist (V `app/Services/LedgerService.php:149-195`) but only tests call them, and the status set is `active/released/consumed` with no partial amount (V `2026_08_31_140000_create_ledger_tables.php:125-141`). Withdrawals reserve nothing (`WalletWithdrawalController.php:178-190`, I). |
| 4.3 | Row locking (request rows). Hotfix H7 for deposit and withdraw controllers; full set in FE-M04 | PARTIALLY_IMPLEMENTED | Wallet row locked in `record()` (V). Request rows are status-checked before the transaction and are not locked (V): `Admin/DepositRequestController.php:96,102,150,194`, `Admin/WithdrawRequestController.php:99,105,164,197,229,235,305,308`, `ExchangeService.php:106,124,156` (the last file also approves guest-linked rows: GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION). Order rows are locked (`OrderService.php:170`, I). No concurrency tests. |
| 4.4 | Overdraft / negative balance handling | PARTIALLY_IMPLEMENTED | Negative result rejected in `record()` (I), no DB CHECK, frozen wallet blocks debits only, `normalize()` bug can under-debit (V). Ledger negative guard is unlocked (I). |
| 4.5 | **(new)** Hold accounting model and available-balance invariant (off-ledger encumbrance, partial consumption, atomic settle) | PARTIALLY_IMPLEMENTED | `LedgerService::placeHold`, `LedgerAccount::computeAvailableBalance` and `BalanceHold` exist and encode an off-ledger model (V `app/Services/LedgerService.php:149-195`, `app/Models/LedgerAccount.php:98-112`, `app/Models/BalanceHold.php:57-66`). Unused in production (only `tests/Unit/LedgerServiceTest.php:171,175,191` call it). No partial amount, no expiry, no unique reference, no atomic settle. |

### M05 Idempotency and workflows

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 5.1 | Idempotency framework (scoped keys, request fingerprint, durable) | NEEDS_REFACTORING | `app/Http/Middleware/IdempotencyKey.php` is cache-only (Redis with `allkeys-lru`), key optional, scoped to user+key only, no body fingerprint, 4xx/5xx not stored, applied to `quotes` and `orders` POST only (V `routes/api.php:213,218`; rest I). DB uniques exist for `orders.idempotency_key`, `exchange_requests.idempotency_key`, `webhook_events (provider_id, provider_event_id)`, `blockchain_deposits/payouts (tx_hash, network_identifier)` (I). |
| 5.2 | Workflow: blockchain deposit | NEEDS_REFACTORING | `app/Jobs/RecordBlockchainDeposit.php` (V): amount-only check, payload-trusted confirmations, unbounded self-requeue (I). |
| 5.3 | Workflow: blockchain withdrawal / payout | NEEDS_REFACTORING | `app/Jobs/VerifyPayout.php`, `app/Services/PayoutVerificationService.php`: verification data comes from the provider's own status call; confirmations default to 1 (I). |
| 5.4 | Workflow: fiat deposit | NEEDS_REFACTORING | `deposit_requests`, `Admin/DepositRequestController::confirm`: race, user-declared amount, no unique `transaction_hash` (I). |
| 5.5 | Workflow: fiat withdrawal (and crypto withdrawal request) | NEEDS_REFACTORING | `withdraw_requests`: no reservation, no idempotency key, approve/complete/reject by any admin, reject after `processing` refunds (I). |
| 5.6 | Workflow: crypto-to-crypto exchange (swap order) | IMPLEMENTED | `Order::TRANSITIONS`, `OrderService::transition` locks the order, writes `order_events` and an outbox row in one transaction (I). Tests: `tests/Unit/OrderServiceTest.php`, `tests/Feature/SwapLifecycleTest.php`, `SwapFailureTest.php`, `QuoteOrderFlowTest.php` (V file names; counts I). Its ledger legs are tracked under 2.4 and 5.11. |
| 5.7 | Workflow: fiat-to-crypto / crypto-to-fiat | NEEDS_REFACTORING | Served by legacy `exchange_requests` (`app/Services/ExchangeService.php`): sell debits at creation, buy debits only at completion; no row locks; no tests (I). Whether fiat legs also flow through the swap path: NEEDS_VERIFICATION. |
| 5.8 | Workflow: internal transfer | NOT_APPLICABLE | No user-to-user transfer feature found (I). Revisit if treasury-to-treasury or provider-account moves are added (see 11.17). |
| 5.9 | Workflow: provider settlement | PARTIALLY_IMPLEMENTED | `settlement_pending` -> `VerifyPayout` -> `complete()`. No settlement record against an expected provider statement (I). |
| 5.10 | Workflow: refund | PARTIALLY_IMPLEMENTED | Order refund changes status only (`OrderService.php:473-500`, I). Wallet refund is an `adjustment` credit. No refund record, ledger entry or payout evidence. |
| 5.11 | Crash recovery and resumability (intent row and `unknown` state; INV-PROV-1 is 6.17) | PARTIALLY_IMPLEMENTED | `recovery_actions`, `DetectStuckSwaps`, `RunSwapReconciliation`, `ReconcileBlockchainDeposits` (scheduled, V `routes/console.php:58-84`). Provisioning calls the provider before persisting intent (`app/Jobs/ProvisionDepositAddress.php:90-135`, I). `force_complete` can fabricate a txid (I). Jobs live in Redis with eviction (I). |

### M06 Providers and webhooks

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 6.1 | Provider adapter standardization | PARTIALLY_IMPLEMENTED | `app/Exchange/Providers/*`, `ProviderAdapterFactory`, `MultiProviderRouter`; unknown-status mapping differs by path (`LiquidityRouter::normalizeProviderStatus` vs `ChangeNowProvider::mapStatus`, I). Per-adapter webhook and create-call details not reviewed (NEEDS_VERIFICATION). Tests stub HTTP (`tests/Concerns/StubsLiveProviders.php`). |
| 6.2 | HTTP timeouts | PARTIALLY_IMPLEMENTED | `->timeout()` in `ChangellyProvider.php:455`, `ChangeNowProvider.php:480,506`, `FixedFloatProvider.php:547`, `SimpleSwapProvider.php:446,471` (V, under `app/Exchange/Providers/`). No separate connect timeout. No test asserts a timeout: `ChangellyProviderTest.php:287` and `ChangeNowProviderTest.php:501` only throw `ConnectionException` (V). |
| 6.3 | Retries, backoff, jitter | MISSING | No `->retry(` under `app/`; job-level fixed backoff only (I). |
| 6.4 | Circuit breaker | PARTIALLY_IMPLEMENTED | State on `liquidity_providers` (`app/Models/LiquidityProvider.php:153-250`): non-atomic counter, no half-open probe, writes inside a scope, counts business errors (I). |
| 6.5 | Request/response evidence | PARTIALLY_IMPLEMENTED | Responses stored (`provider_executions.raw_response`, `provider_quotes.raw_response`, `webhook_events.raw_body`); overwritten on status change; requests, HTTP status, latency not stored (I). |
| 6.6 | Redaction | MISSING | No redacting log processor in `config/logging.php`; SimpleSwap key is a query parameter that can appear in exception URLs (I, NEEDS_VERIFICATION). |
| 6.7 | Idempotent provider writes (see 6.17 for INV-PROV-1) | MISSING | `createExecution` is a non-idempotent POST executed before intent is persisted, with no client reference (V `app/Jobs/ProvisionDepositAddress.php:90,127`, `app/Exchange/Providers/ChangeNowProvider.php:215-266`). |
| 6.8 | Webhook raw capture | PARTIALLY_IMPLEMENTED | Providers: `webhook_events.raw_body` (I). Tatum: no capture (`TatumWebhookController.php`, V). |
| 6.9 | Webhook signature verification | NEEDS_REFACTORING | `VerifyProviderWebhook` has the `ltrim` defect (V line 111), one generic scheme for all providers, secrets only for two providers in `config/providers.php` (I). Tatum scheme may mismatch (NEEDS_VERIFICATION). Unsigned accepted in non-production when no secret (V). |
| 6.10 | Timestamp / replay protection | PARTIALLY_IMPLEMENTED | Header timestamp is not covered by the HMAC; `replay_window_seconds` in `config/providers.php:157` is unused (I). Replay is blocked only by the unique event key. |
| 6.11 | Durable persist + dedupe | IMPLEMENTED (providers) | `webhook_events` unique `(provider_id, provider_event_id)`; test `tests/Feature/WebhookTest.php`. Tatum path is covered by 6.8. |
| 6.12 | Fast ack + async processing | IMPLEMENTED | `app/Http/Controllers/Api/WebhookController.php` persists, dispatches `ProcessWebhookEvent` (line 90) and returns 200 (line 95) (V). Tests: `tests/Feature/WebhookTest.php` `test_webhook_accepted_with_valid_signature` (200) and `test_webhook_persists_raw_body_before_processing` (V); no test asserts the dispatch. A crash between insert and dispatch leaves a `received` row with no sweeper (NEEDS_VERIFICATION). |
| 6.13 | Authoritative status verification before state change | MISSING | Deposit and payout facts are taken from payloads or provider status calls; no independent chain lookup (V `ProcessWebhookEvent.php:225`, `RecordBlockchainDeposit.php`; rest I). |
| 6.14 | Ledger effects from webhooks | MISSING | Webhook handlers change order state only; no journal posting tied to the webhook event (I). |
| 6.15 | Webhook explorer and replay | PARTIALLY_IMPLEMENTED | Admin route `POST admin/webhook-events/{id}/retry` (`Admin/WebhookEventController.php:67-81`), frontend `app/(admin)/admin/webhooks`. No reason, no permission split, no maker-checker, no replay-diff (I). |
| 6.16 | Mock/sandbox code kept out of production | NEEDS_VERIFICATION | `SandboxProvider` is in the factory; `MarketService` has hard-coded demo values; `scripts/fix-providers.php` unread (I). |
| 6.17 | **(new)** Provider execution safety (INV-PROV-1): an unknown or ambiguous execution is reconciled with the ORIGINAL provider before any retry or failover | NEEDS_REFACTORING | The live path calls `createExecution` before any local intent row, with no client reference. A timeout after the provider created the transaction leaves no local record, and the retry re-posts (V `app/Jobs/ProvisionDepositAddress.php:37,78,90,127`, `app/Services/OrderService.php:137-146`). Orders without a selected provider fall back to the first routable provider (V `ProvisionDepositAddress.php:78`, `app/Exchange/LiquidityRouter.php:366`). Quoted orders cannot fail over (V `ProvisionDepositAddress.php:68-75`, `LiquidityRouter.php:361`). Reproduction not run: NEEDS_VERIFICATION. |

### M07 Outbox and messaging

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 7.1 | Outbox write side (same transaction as business change) | PARTIALLY_IMPLEMENTED | Correct in `OrderService::transition`; login events are best-effort in `try/catch`; other call sites unverified (I). Only 10 event types are emitted; ledger, wallet, webhook, reconciliation, adjustment events are not (I). |
| 7.2 | Outbox fields: event id, type, aggregate id, schema version, correlation id, retry, status, last error | PARTIALLY_IMPLEMENTED | Table has `event_id`, `event_type`, `payload`, `published_at`, `attempts`, `last_error` (`database/migrations/2026_10_18_181524_create_outbox_events_table.php`). Aggregate id, version, correlation id live only in JSON; correlation id is random per event; row `event_id` differs from `payload.event_id` (I). |
| 7.3 | Relay. Hotfix H9 (minimal, no schema change) then FE-M07 (complete) | NEEDS_REFACTORING | See 0.1 #6 and #22 (seven defects: lock released before publish, `attempts` counts successes, silent stop at 5, all-or-nothing batch, `created_at`-only ordering, 60 s floor, random `event_id`). `withoutOverlapping(1)` only (V `app/Console/Commands/PublishOutboxEvents.php:21-76`, `routes/console.php:84-87`). |
| 7.4 | DLQ (DB level) and failed state | MISSING | Rows with `attempts >= 5` are silently never selected (V line 26). RabbitMQ `agio.dlx` and `agio.dead_letters` exist (I). |
| 7.5 | Consumer dedupe | PARTIALLY_IMPLEMENTED | `P:app/database/repositories/event_inbox_repository.py` inserts if not exists (I). The dedupe key versus the row id mismatch is NEEDS_VERIFICATION. Laravel itself has no consumers. |
| 7.6 | Replay | MISSING | No replay command or API (I). |
| 7.7 | Outbox monitoring | MISSING | No metric for unpublished count, oldest age, failed rows (I). |
| 7.8 | Broker durability and routing | NEEDS_VERIFICATION | Publisher confirms present; `mandatory` flag and persistent delivery mode not confirmed; single classic-queue broker (I). |

### M08 Reconciliation

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 8.1 | Reconciliation engine | PARTIALLY_IMPLEMENTED | `app/Services/ReconciliationService.php` (5 scopes per job docblock), `SwapReconciliationService.php`, `ReconcileBlockchainDeposits.php`, scheduled (V `routes/console.php:34,58,78`). Scope internals not read (NEEDS_VERIFICATION). `expected_value/actual_value` stored as strings. Wallet-vs-ledger parity is not checked: wallet check compares `wallets.balance` to `SUM(wallet_transactions.amount)` (I). |
| 8.2 | Reconciliation cases / break workflow | PARTIALLY_IMPLEMENTED | `reconciliation_cases`, `recovery_actions`, admin controllers; resolve changes status only (consistent with rule 12) but needs one admin, no checker (I). |
| 8.3 | Reconciliation against external statements (provider balance, custody, bank, MFS). Treasury scope is 12.x, MFS statement matching is 13.6 | NEEDS_VERIFICATION | `provider_exposure` scope exists; comparison with provider-reported balances not confirmed. `provider_accounts.current_balance` writers not found (I). |
| 8.4 | Reconciliation tests | MISSING | No test asserts the result of any `ReconciliationService` scope. `tests/Feature/BackendArchitectureJobsTest.php:154-160` runs `ReconcileWalletBalances` and asserts only `true` (V). Swap cases are in `SwapFailureTest` (I). |

### M09 Governance

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 9.1 | Maker-checker framework | MISSING | No approvals table or model (I; V no `approval_request` in migrations). |
| 9.2 | Segregation of duties | MISSING | Same admin can approve, process, complete, adjust (I). |
| 9.3 | Fine-grained permissions enforced (FE-M09a minimum control; mandatory gate, INV-GATE-1) | MISSING | 9 permissions seeded, none enforced (V no `hasPermissionTo`/`can:`/Policies in `app/`; `app/Policies` directory does not exist, re-checked in revision 2). |
| 9.4 | Role: Super Admin | PARTIALLY_IMPLEMENTED | String `super-admin` is accepted by `EnsureUserIsAdmin` (V) but no seeder creates it (I). |
| 9.5 | Role: Finance Admin | MISSING | (I) |
| 9.6 | Role: Treasury Operator | MISSING | (I) |
| 9.7 | Role: Compliance Officer | MISSING | Compliance routes sit under the generic admin gate (I). |
| 9.8 | Role: Reconciliation Operator | MISSING | (I) |
| 9.9 | Role: Withdrawal Approver | MISSING | (I) |
| 9.10 | Role: Auditor (FE-M09a minimum control: read-only, PII masked, access logged) | MISSING | No read-only admin; every admin reads all activity logs (I). |
| 9.11 | Role: Support Operator | MISSING | (I) |
| 9.12 | Role: Service Account | PARTIALLY_IMPLEMENTED | Sanctum token ability `service:internal` (`app/Http/Middleware/VerifyInternalServiceToken.php`, `app/Console/Commands/IssueInternalServiceToken.php`); no expiry, backed by a normal `users` row (I). |
| 9.13 | Break-glass access | MISSING | (I) |
| 9.14 | Permission / role change history | MISSING | `RoleController::storeAdmin` and `assignRole` are not logged (I). |
| 9.15 | Step-up auth for money actions (FE-M09a minimum control) | PARTIALLY_IMPLEMENTED (changed from NEEDS_VERIFICATION in revision 2) | `POST auth/2fa/challenge` verifies a TOTP with replay protection (`last_used_step`) and returns `verified_at`, but stores no server-side freshness marker, and no admin route or middleware requires it (V `app/Http/Controllers/Api/TwoFactorController.php:275-310`; no `challenge`/`2fa` reference in `app/Http/Middleware`). Tests exist for enrolment and login: `tests/Feature/TwoFactor/*` (not run: pass status NEEDS_VERIFICATION). Whether admin accounts must enrol: NEEDS_VERIFICATION. |

### M10 Dashboards (existing Next.js frontend)

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 10.1 | Finance dashboard | PARTIALLY_IMPLEMENTED | `frontend/app/(admin)/admin/dashboard`, `reports`, `operations` (V dir listing). Backend uses float casts (`Admin/DashboardController.php:30`, I). No fee revenue, treasury or FX P&L views. |
| 10.2 | Ledger dashboard (journals, trial balance, account drill-down) | MISSING | No page; backend has no ledger browse endpoint outside the internal API (I). |
| 10.3 | Wallet dashboard | PARTIALLY_IMPLEMENTED | `frontend/app/(admin)/admin/wallets` exists; no reserved/available view (4.1). |
| 10.4 | Reconciliation dashboard | PARTIALLY_IMPLEMENTED | `reconciliation` (+ `cases`), `recovery-actions` pages exist (V dir listing). Internals NEEDS_VERIFICATION. |
| 10.5 | Governance dashboard (approvals inbox, role history, break-glass log) | MISSING | `roles` page only; navigation is one flat list for all admins (I). |

### M11 AGIO integration

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 11.1 | Read-only financial evidence feeds | PARTIALLY_IMPLEMENTED | 20 GET routes under `/api/internal/investigation/v1` (`routes/api.php:491-516`, `app/Http/Controllers/Api/Internal/InternalInvestigationController.php`). Missing feeds: wallet movements, reservations, webhooks, reconciliation runs, global duplicates, treasury, approvals, adjustments, config history (I). Raw model responses may leak fields (NEEDS_VERIFICATION). Python access is GET only (I). |
| 11.2 | Rule: unbalanced journals | PARTIALLY_IMPLEMENTED | `LEDGER_POSTING_IMBALANCE`, per order only, tolerance 1e-8 (`P:app/investigation/rules/ledger_analyzer.py:118`, I). |
| 11.3 | Rule: duplicate postings | MISSING | (I) |
| 11.4 | Rule: duplicate provider transactions | MISSING | Only repeated-failure rule (I). |
| 11.5 | Rule: duplicate webhooks | MISSING | No webhook feed (I). |
| 11.6 | Rule: missing ledger entries | PARTIALLY_IMPLEMENTED | Completed orders only (`LEDGER_MISSING_JOURNAL`, I). |
| 11.7 | Rule: projection drift (wallet vs ledger) | MISSING | `wallet` evidence is loaded but unused (I). |
| 11.8 | Rule: negative balances | MISSING | (I) |
| 11.9 | Rule: orphan reservations | MISSING | No reservation feed (I). |
| 11.10 | Rule: stalled workflows | PARTIALLY_IMPLEMENTED | Time-based order and provider rules; event-triggered only, no sweeper (I, NEEDS_VERIFICATION). |
| 11.11 | Rule: unverified provider status | PARTIALLY_IMPLEMENTED | `PROVIDER_*` rules read provider snapshot, not an independent check (I). |
| 11.12 | Rule: amount / asset / network mismatch | PARTIALLY_IMPLEMENTED | Amount mismatch implemented (`BLOCKCHAIN_DEPOSIT_UNDERPAID/OVERPAID`, `ORDER_AMOUNT_MISMATCH`, `PROVIDER_EXECUTION_AMOUNT_MISMATCH`, I). Asset/network comparison absent. |
| 11.13 | Rule: delayed settlements | PARTIALLY_IMPLEMENTED | `settlement_pending` in stuck set (I). |
| 11.14 | Rule: unauthorized adjustments | MISSING | No adjustment feed. |
| 11.15 | Rule: maker-checker violations | MISSING | `approved_by` is in the withdrawal event but no rule compares (I). Depends on 9.1. |
| 11.16 | Rule: config changes | MISSING | No event or endpoint. |
| 11.17 | Rule: unexplained treasury movements | MISSING | No treasury feed. |
| 11.18 | Rule engine fail-closed behaviour and finding de-duplication | NEEDS_REFACTORING | Analyzer exceptions logged and swallowed; orchestrator proceeds with empty findings; dedup by `finding_code` drops a second finding of the same type (V `P:.../engine.py:110,125-155`; `orchestrator.py:129` I). |
| 11.19 | Findings written back to Laravel cases through ONE narrow ingest endpoint that can only insert a `reconciliation_cases` row of type `agio_finding`; reviewer identity (INV-AGIO-1) | MISSING | No Laravel route accepts findings today. `request-review` and feedback are local to the Python DB; single shared `ADMIN_API_KEY` (V `P:app/api/dependencies.py:56-60`; I). |
| 11.20 | LLM strictly non-authoritative | IMPLEMENTED | Disabled by default (V `P:app/core/config.py`); findings come only from `RuleEngine`; LLM writes a versioned report only; sanitizer in `prompt_builder.py` (I). Tests: `P:tests/test_llm.py` (48 per grep, not run). Residual gaps (ungrounded facts kept, PII/address redaction) are in 11.21. |
| 11.21 | RAG reports | MISSING | No embedding or retrieval code; README marks it future (I). Grounding and redaction of LLM output: NEEDS_REFACTORING before enabling OpenAI. |
| 11.22 | Evidence retention | NEEDS_REFACTORING | Retention worker deletes completed investigations after 90 days (V `P:app/workers/retention.py`). Evidence hash is stored but never re-verified (I). |
| 11.23 | "AGIO Sentinel" component | NEEDS_VERIFICATION | Not found by name (I, `inv-agio.md` section 1). Owner question Q1. |
| 11.24 | **(new)** AGIO non-authoritative enforcement (INV-AGIO-1): no write path to financial state | PARTIALLY_IMPLEMENTED | Laravel side: 20 GET-only routes under `internal/investigation/v1` (V `routes/api.php:493-516`). Python side: GET-only client, no Laravel DB URL in its config (V `P:app/integrations/laravel/client.py`, `P:app/core/config.py:27`). Missing: dedicated non-user principal, ability enforcement and expiry on the token (V `app/Http/Middleware/VerifyInternalServiceToken.php`, `app/Console/Commands/IssueInternalServiceToken.php:17-28`), route-introspection test, broker consume-only permission (NEEDS_VERIFICATION). |

### M12 Treasury and custody

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 12.1 | **(new)** Customer liabilities by asset with sub-ledger-to-GL control | PARTIALLY_IMPLEMENTED | `customer_liability` account type and the `wallets` projection exist (V `database/migrations/2026_08_31_140000_create_ledger_tables.php:31-62`). No control-account parity check, no proof-of-reserves check. |
| 12.2 | **(new)** Treasury wallet inventory (hot/warm/cold) and custody policy | MISSING | Only `wallet_addresses` exists and it holds customer deposit addresses (V `database/migrations/2026_08_27_161622_create_wallet_addresses_table.php`). Key custody facts are not in code: NEEDS_VERIFICATION (Q31). |
| 12.3 | **(new)** Provider (prefunded) balances | NEEDS_VERIFICATION | `provider_accounts` exists; its writers were not found (I). |
| 12.4 | **(new)** Bank and MFS settlement account balances | MISSING | No model or table (V grep, E7/E13 evidence). |
| 12.5 | **(new)** Funds in transit and settlement receivable/payable | PARTIALLY_IMPLEMENTED | Account types `provider_receivable` and `provider_payable` exist (V migration above). No `funds_in_transit` type; swap legs are swallowed on failure (I, see 2.4). |
| 12.6 | **(new)** Suspense and unmatched-funds handling | PARTIALLY_IMPLEMENTED | `suspense` account type and `LedgerService::suspenseAccount` helper exist (V `app/Services/LedgerService.php:217-269`). Late deposits to cancelled orders are dropped, not parked (finding M-11). |

### M13 BDT/MFS settlement

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 13.1 | **(new)** MFS provider adapters (bKash, Nagad, Rocket or an aggregator) | MISSING | No API integration. Matches for `bkash`/`nagad` are static merchant numbers and enums only (V `database/seeders/DatabaseSeeder.php:56-70`). Rocket is not referenced. Provider choice is Q24. |
| 13.2 | **(new)** Transaction references for MFS payments | PARTIALLY_IMPLEMENTED | `exchange_requests.transaction_reference` is a nullable string with no unique index (V `database/migrations/2026_08_15_000000_add_transaction_fields_to_exchange_requests.php:15`). `transaction_ref` is in `ExchangeRequest::$fillable` (V `app/Models/ExchangeRequest.php:13`) but no migration creating that column was found: NEEDS_VERIFICATION. |
| 13.3 | **(new)** MFS idempotency | MISSING | No client reference, no idempotency key on the manual flow. |
| 13.4 | **(new)** MFS status state machine | PARTIALLY_IMPLEMENTED | Manual statuses only: `pending/approved/completed/rejected` on `exchange_requests`, `pending/processing/completed/rejected` on subscription orders (V migrations `2026_08_06_141240_create_subscription_orders_table.php`). No provider-driven states, no events table. |
| 13.5 | **(new)** MFS reversals and refunds | MISSING | None. Order refund is status-only (see 5.10). |
| 13.6 | **(new)** MFS settlement matching against statements | MISSING | No statement import, no matching (see 8.3). |
| 13.7 | **(new)** MFS outage recovery and manual fallback | MISSING | The manual proof-upload flow is the only path today and it is not an automated recovery (V `app/Http/Controllers/Api/ExchangeRequestController.php:66`). It must stay unchanged (GX-3). |

### M14 Fraud, AML and compliance

Items marked LEGAL need legal or business decisions and counsel (gate G4). No legal conclusion is asserted here.

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| 14.1 | **(new)** KYC onboarding and document review (LEGAL: documents, tiers, retention; Q10, Q26) | PARTIALLY_IMPLEMENTED | `KycController`, `Admin/KycController` (approve/reject set `users.kyc_status`), `ProcessKycDocument` (V `routes/api.php:227-229,378-381`; `app/Jobs/ProcessKycDocument.php`). No tests found referencing `KycDocument`. Guest KYC documents belong to Guest Exchange (protected). |
| 14.2 | **(new)** Sanctions and address screening with a real provider (LEGAL: lists, vendor; Q27) | MISSING | `ScreeningService` writes `provider = 'internal_stub'` and always returns `clear` with score `0.00` (V `app/Services/ScreeningService.php:54,81,110,162-167`). |
| 14.3 | **(new)** Transaction monitoring rules (velocity, structuring-like patterns) (BUSINESS/LEGAL: thresholds) | MISSING | No code found (V case-insensitive search of `app/`, `config/`, `routes/`, `database/`). |
| 14.4 | **(new)** Travel Rule data capture and exchange (LEGAL: applicability, thresholds; Q28) | MISSING | No code found. Possible capture point `withdraw_requests.withdrawal_details` (json): NEEDS_VERIFICATION. |
| 14.5 | **(new)** Risk limits (per user, tier, asset, jurisdiction, velocity) (BUSINESS: values) | PARTIALLY_IMPLEMENTED | `JurisdictionService::assertTransactionLimit`, `assertKycLevel`, currency daily limit columns (V `app/Services/JurisdictionService.php:105,122`). Enforcement scope of `ExchangeService::validateLimits` NEEDS_VERIFICATION. Guest caps are protected. |
| 14.6 | **(new)** Suspicious-activity escalation and case workflow (LEGAL: filing duty, timelines, tipping-off rules) | PARTIALLY_IMPLEMENTED | `RiskCase` list, review and resolve exist (V `routes/api.php:342-351`, `Admin/ComplianceController.php`). No escalation levels, no four-eyes closure, no tests found. External filing is outside the system. |
| 14.7 | **(new)** Compliance evidence retention (LEGAL: periods per jurisdiction; Q10) | MISSING | No policy or job found. AGIO deletes completed investigations after 90 days (V `P:app/workers/retention.py`). `activity_log` `clean_after_days = 365` (V `config/activitylog.php`). |
| 14.8 | **(new)** Jurisdiction and geo controls | PARTIALLY_IMPLEMENTED | `JurisdictionService`, `CheckJurisdiction` middleware, `JurisdictionRule`, test `tests/Unit/JurisdictionServiceTest.php` (V). Rule content is business and legal owned. `CheckJurisdiction` is shared with Guest Exchange (protected). |

### Non-functional targets (NFR)

All target values are PROPOSED and need owner approval (Q29). Baseline for every row is NEEDS_VERIFICATION unless stated. Evidence: `app/Metrics/AppMetricsCollector.php` registers gauges only (V), no backup or WAL configuration was found (V grep over non-vendor config, scripts and docs).

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| N.1 | **(new)** Transaction throughput target (NFR-01) | NEEDS_VERIFICATION | `tests/stress/scenarios/*.js` exist (V `guest_exchange.js`); results never recorded in the repository. |
| N.2 | **(new)** API latency target p50/p95/p99 (NFR-02) | NEEDS_VERIFICATION | Gauges only, no latency histogram (V `app/Metrics/AppMetricsCollector.php`). |
| N.3 | **(new)** Queue and outbox lag target (NFR-03) | PARTIALLY_IMPLEMENTED | Horizon `waits` thresholds configured (V `config/horizon.php:50`, values NEEDS_VERIFICATION). No outbox lag metric, no alert rule. |
| N.4 | **(new)** Availability target (NFR-04) | NEEDS_VERIFICATION | No SLO and no uptime measurement. Only 2 scheduled jobs ping healthchecks.io (I). |
| N.5 | **(new)** Recovery time objective, RTO (NFR-05) | MISSING | None defined. Compose shows replicas: topology NEEDS_VERIFICATION. |
| N.6 | **(new)** Recovery point objective, RPO (NFR-06) | MISSING | None defined. No WAL archive configuration found. |
| N.7 | **(new)** Backup and restoration testing (NFR-07) | MISSING | No backup job or restore test found. Deploy runs `migrate --force` with no backup step (I `.github/workflows/deploy.yml`). Hosting facilities: Q30. |
| N.8 | **(new)** Disaster-recovery drills (NFR-08) | MISSING | None. |

### Testing

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| T.1 | Money tests | MISSING | No Money class; `FeeCalculator` has no test file (V file list). |
| T.2 | Ledger tests | PARTIALLY_IMPLEMENTED | `tests/Unit/LedgerServiceTest.php` covers balance, unbalanced rejection, Eloquent immutability, negative guard. No DB-level immutability, concurrency or idempotency tests (I). |
| T.3 | Wallet tests | MISSING | No tests for `WalletLedgerService`, withdraw, deposit confirm, adjust (V file list; I). |
| T.4 | Idempotency tests | PARTIALLY_IMPLEMENTED | Duplicate transition and webhook cases in `SwapLifecycleTest`, `WebhookTest`. `IdempotencyKey` middleware has no dedicated test (I). |
| T.5 | Workflow tests | IMPLEMENTED (swap flow) | `OrderServiceTest`, `SwapLifecycleTest`, `SwapFailureTest`, `QuoteOrderFlowTest`. Legacy request flows untested. |
| T.6 | Reconciliation tests | MISSING | See 8.4. |
| T.7 | Governance / authorization tests | MISSING | No test that a non-admin gets 403 on `/admin/*`; V grep for `assertForbidden`/`lockForUpdate` in `tests/` returned nothing. |
| T.8 | Property tests | MISSING | (V grep.) |
| T.9 | Concurrency tests | MISSING | `tests/TestCase.php` wraps each test in `DatabaseTransactions` on one connection, which prevents real races (I). |
| T.10 | Fault-injection tests | MISSING | (I) |
| T.11 | CI test gate | MISSING | `.github/workflows/deploy.yml` is the only workflow and has no test job (I). Python repo has no CI (I). |
| T.12 | Suite health | NEEDS_VERIFICATION | Neither suite was run in this audit. PHP needs the docker host `db`; Python needs `pytest` (I). |

### Observability, alerting, runbooks

| ID | Feature | Status | Evidence |
|----|---------|--------|----------|
| O.1 | Metrics and dashboards | PARTIALLY_IMPLEMENTED | `app/Metrics/AppMetricsCollector.php`, `config/prometheus.php`, Grafana dashboard JSON under `.docker/monitoring/grafana/dashboards/` (I). No financial-invariant metrics. No test under `tests/` references the collector or `/metrics` (V grep). |
| O.2 | Alert rules | MISSING | `prometheus.yml` lists `rule_files`; no rule file or Alertmanager in git (I). |
| O.3 | Operator alerting | PARTIALLY_IMPLEMENTED | `app/Services/OperatorAlert.php` (log, Sentry, Slack, dedup). Dead-man pings on 2 of about 12 jobs; none on daily reconciliation (I). |
| O.4 | Runbooks | MISSING | No incident or recovery runbook under `docs/` (V listing: `docker`, `fintech`, `investigation`, `random` plus 4 files). |
| O.5 | Secrets and config hygiene in logs and repo | NEEDS_REFACTORING | Tracked `.env.docker` and literal passwords in `docker-compose.yml`; `docs/security_issues.md` quotes a credential; Sanctum tokens never expire (I). Values not reproduced here. |

---

## 2. Gap entries

Fields per entry: **Current**, **Missing**, **Files**, **Tables**, **DB changes**, **Depends on**, **Risks**, **Solution**, **Tests**. "Tables" lists existing tables only. Section 2.0 defines shared items referenced by many entries.

### 2.0 Shared building blocks (referenced as S-n)

- **S-1 Money type.** Wrap `brick/money` (already in `composer.json`, unused) in `app/Domain/Money/` (`Money`, `AssetId`, `RoundingPolicy`, as in roadmap FE-M01). No new dependency. Backfill through a lint rule that forbids `(float)` in money paths.
- **S-2 Rounding policy storage.** Add `rounding_policies` (operation, asset or network scope, mode, scale). This is a new concept, not a duplicate: nothing equivalent exists.
- **S-3 Idempotency store.** One `idempotency_keys` table (scope, key, request_hash, response, status, locked_until). Existing per-table `idempotency_key` columns stay and become secondary guards.
- **S-4 DB guard pattern.** Append-only enforcement as a PostgreSQL trigger plus a REVOKE for the app role, added one table at a time, each preceded by a backup, a duplicate/violation scan, and a staged rollout (log-only trigger first, enforcing second).
- **S-5 Approval workflow.** One `approval_requests` table (maker, checker, action, payload hash, status, expiry) reused by 9.x, 2.5, 6.15, 8.2. The maker-checker engine is FE-M09b. The FE-M09a minimum (permission enforcement, Auditor role, step-up) does not need it and is a hard prerequisite for any new financial operation (INV-GATE-1).
- **S-6 Hold service.** `HoldService` is the only writer of `balance_holds`. Reuses `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold` (extended, not replaced), `LedgerAccount::computeHeldAmount/computeAvailableBalance`. Adds `consumed_amount`, `released_amount`, `purpose`, `expires_at`, statuses `partially_consumed` and `expired`, a unique `(reference_type, reference_id, purpose)` and CHECK constraints. Formula: `Available = L - H`, where `L` is the ledger balance and `H` the sum of remaining amounts of active holds. Reserve posts no journal (INV-HOLD-1). Settle posts one journal entry and consumes the hold in one database transaction (INV-HOLD-2). `0 <= consumed + released <= amount` (INV-HOLD-3). `wallets.frozen_balance` is neither read nor written (D-01, Q15 closed). Used by 4.1, 4.2, 4.5, 5.5, 5.7.
- **S-7 Provider execution intent.** Reuses `provider_executions`; no new table and no `workflow_steps` (D-11). Adds `intent_state` (`intent`, `submitted`, `failed_definite`, `unknown`, `failed_safe`, `case_open`), `client_reference` (UUID), `attempt`, unique `(provider_id, client_reference)` and unique `(order_id, provider_id, attempt)`. The intent row is committed before the provider call. Used by 5.11, 6.3, 6.7, 6.17, 13.3.
- **S-8 Treasury account registry.** One new table `treasury_accounts` (kind `hot/warm/cold/bank/mfs/provider`, network, address or account reference, custodian, signer policy, one ledger account per asset). New because nothing equivalent exists: `wallet_addresses` holds customer deposit addresses only. Used by 12.x, 13.x.

### M01

**1.1 Money value object** (MISSING)
- Current: string + bcmath scale 8; `brick/money` installed, unused.
- Missing: typed amount with asset, precision metadata, comparison, rounding, serialization, asset-mismatch rejection.
- Files: `app/Services/LedgerService.php`, `FeeCalculator.php`, `QuoteEngine.php`, `WalletLedgerService.php`, `composer.json`.
- Tables: none.
- DB changes: none (S-2 for rounding).
- Depends on: 1.2 (asset identity), 1.10.
- Risks: switching from truncation to a rounding policy changes fee and payout amounts by up to one unit at the 8th decimal. Old orders must not be recomputed.
- Solution: introduce S-1 and use it first in new code (fee, ledger postings). Migrate call sites one service at a time behind characterization tests that pin today's outputs, then change the policy explicitly per operation. Do not rewrite stored values.
- Tests: bcmath-vs-Money differential tests; property tests (a+b-b=a, sum of split equals total, no float); 6, 8, 18-decimal vectors; mismatched-asset rejection.
- Milestone and acceptance: FE-M01; AT-M01-01, AT-M01-02; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.2 Asset registry** (PARTIALLY_IMPLEMENTED)
- Current: `currencies`, `networks`, `asset_networks`.
- Missing: asset type taxonomy (native, token, stablecoin, wrapped, bridged), canonical network id, metadata JSON, single source for decimals, minimums and confirmation policy, unique `(network_id, contract_address)`, contract address validation.
- Files: `database/migrations/2026_08_31_100000_create_networks_and_asset_networks_tables.php`, `app/Models/Currency.php`, `app/Models/AssetNetwork.php`, `app/Http/Controllers/Api/Admin/NetworkController.php`, `config/exchange.php`.
- Tables: `currencies`, `networks`, `asset_networks`.
- DB changes (canonical model, D-08, D-16; detail in 1.12): no new `assets` table. A `currencies` row is the canonical asset (one per `asset_key`); `asset_networks` is the trusted metadata of that asset on a network. Add to `currencies`: `asset_key` (unique, nullable until backfill), `asset_type` (`fiat, native, token, stablecoin, wrapped, bridged`; existing values mapped), `underlying_currency_id` (nullable self-FK), `legacy_pooled`. Add to `asset_networks`: `contract_address_normalized`, `is_native`, unique `(network_id, contract_address_normalized)` where not null, one native asset per network. `metadata` json is optional.
- Depends on: 1.3, 1.4, 1.12.
- Risks: duplicates already present will block the unique index. `asset_networks.decimals` defaults to 6, which is wrong for most native assets. Guest quotes use live-synced `currencies` rows: GX-5 (REQUIRES EXPLICIT OWNER AUTHORIZATION) covers any rename or deactivation. Additive columns only.
- Solution: scan for violations first (S0 audit queries), report them, fix by admin action under maker-checker (9.1), then add the index (`NOT VALID` first, validate after the audit is clean). Read confirmation policy from the DB first and keep `config/exchange.php` as a fallback during transition.
- Tests: registry constraint tests (AT-M01-05..07); seeder idempotency; contract address format per network family.
- Milestone and acceptance: FE-M01; AT-M01-05, AT-M01-06, AT-M01-07; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.3 Network-specific tokens** (NEEDS_REFACTORING)
- Current: seeded model and synced model differ; wallets and ledger pool by `currency_id`.
- Missing: a deposit or ledger account identity that includes the network.
- Files: `database/seeders/NetworkSeeder.php`, `app/Jobs/SyncChangeNowCurrencies.php`, `SyncSimpleSwapCurrencies.php`, `app/Models/Wallet.php`, `app/Models/LedgerAccount.php`, `app/Services/QuoteService.php`.
- Tables: `wallets`, `wallet_addresses` (already has network_id), `ledger_accounts`, `quotes`, `orders`.
- DB changes: decided in D-08. Wallets keep one row per user per canonical asset, and network-specific tokens are distinct canonical assets (INV-ASSET-2). Add nullable `asset_network_id` to `ledger_accounts` and `blockchain_deposits` for trusted deployment metadata. The wallet split is not a product question any more: the open part is the unattributed remainder of pooled balances (Q22, entry 1.13). No data rewrite and no deletion.
- Depends on: 1.2, 1.12, 1.13.
- Risks: wallets hold pooled funds of unknown network origin. The reclass is the largest data change in the program and needs M02, M09a, M09b and gates G1 and G2.
- Solution: stage 1 add the columns and populate them for new records, with deposit validation (5.2) rejecting a mismatch; stage 2 shadow-compare per-network ledger totals against wallet totals; stage 3 approved reclass journals (1.13). Do not merge the two currency models in one step.
- Tests: USDT on five networks produce five distinct identities (AT-M01-09); same-address EVM deposit on wrong chain is rejected (AT-M06-02); migration dry-run reconciles to the cent.
- Milestone and acceptance: FE-M01 then FE-M02; AT-M01-09, AT-M06-02, AT-M02-12; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**1.4 Network coverage** (PARTIALLY_IMPLEMENTED)
- Current: scanner supports six networks; seeder covers four.
- Missing: Bitcoin and Polygon `networks` rows, one canonical identifier set, mapping table or enum between `TRC20`/`TRON`, `BEP20`/`BSC`, `SOL`/`SOLANA`.
- Files: `app/Services/Blockchain/TatumBlockchainScanner.php:41-53,440-443`, `database/seeders/NetworkSeeder.php`, `config/tatum.php`.
- Tables: `networks`, `blockchain_deposits.network_identifier`.
- DB changes: add `networks.aliases` json or `network_aliases`; backfill `blockchain_deposits.network_identifier` only through a mapping view, never rewriting evidence.
- Depends on: 1.2.
- Risks: unique `(tx_hash, network_identifier)` fails to dedupe if spellings differ.
- Solution: canonicalize at ingestion, keep the raw value in `raw_data`.
- Tests: alias normalization; same tx under two spellings dedupes.
- Milestone and acceptance: FE-M01; AT-M01-07; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.5 Precision validation** (MISSING)
- Current: min/max only; over-precise input is rounded by Postgres.
- Missing: reject amounts with more decimals than the asset allows; validate scanner decimals against registry.
- Files: `app/Services/QuoteService.php:321,439`, `app/Services/LedgerService.php:460`, `app/Services/Blockchain/TatumBlockchainScanner.php:213,360,511`.
- Tables: `asset_networks.decimals`, `currencies.decimal_places`.
- DB changes: none beyond 1.2 single source for decimals.
- Depends on: 1.1, 1.2.
- Risks: rejecting inputs that were accepted before is an API behavior change. Return a validation error with the allowed scale and announce it.
- Solution: validate in `Money` construction; scanner uses registry decimals and records a discrepancy when payload metadata disagrees.
- Tests: 9-dp input for an 8-dp asset; payload decimals tampering.
- Milestone and acceptance: FE-M01; AT-M01-03, AT-M01-06; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.6 FX direction, bid/ask, spread** (MISSING)
- Current: single rate, admin percent adjustments.
- Missing: explicit direction, bid and ask, mid reference, provider rate, spread, customer executable quote.
- Files: `app/Services/FeeCalculator.php`, `app/Exchange/QuoteEngine.php`, `app/Services/QuoteService.php`, `app/Models/Quote.php`.
- Tables: `quotes`, `provider_quotes`.
- DB changes: add nullable `mid_rate`, `bid_rate`, `ask_rate`, `spread`, `rate_source`, `rate_at`, `pricing_inputs` json to `quotes` (the `pricing_version` hook already exists).
- Depends on: 1.1, 1.9.
- Risks: legacy `exchange_requests` has no quote row.
- Solution: write the new columns from `QuoteEngine`; for the legacy flow add the same snapshot columns to `exchange_requests`. Old rows stay NULL and are labelled "legacy, no snapshot".
- Tests: direction inversion; spread equals ask minus bid; golden quotes.
- Milestone and acceptance: FE-M01; AT-M01-04; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.7 Quote expiry** (IMPLEMENTED)
- Current: TTL, `ExpireQuotes`, lock on accept.
- Missing: nothing required by the master list; clock source for expiry in the revalidation path is NEEDS_VERIFICATION.
- Files: `app/Jobs/ExpireQuotes.php`, `app/Services/QuoteService.php`, `app/Services/QuoteRevalidationService.php`, `config/exchange.php`.
- Tables: `quotes`.
- DB changes: none.
- Depends on: none.
- Risks: low.
- Solution: keep. Add a regression test with a frozen clock.
- Tests: accept at expiry boundary; double accept.
- Milestone and acceptance: FE-M01 (regression only); AT-M01-04 plus the existing QuoteServiceTest and QuoteOrderFlowTest cases; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.8 Rate snapshot per executed exchange** (PARTIALLY_IMPLEMENTED)
- Current: quote fields and `provider_quotes.raw_response`; snapshot write errors swallowed.
- Missing: immutable snapshot linked from `orders` and `exchange_requests`; timestamp and source; failure to persist must fail the quote.
- Files: `app/Exchange/QuoteEngine.php:606-621`, `app/Services/OrderService.php`, `app/Services/ExchangeService.php`.
- Tables: `quotes`, `provider_quotes`, `orders`, `exchange_requests`, `exchange_rate_history`.
- DB changes: add `rate_snapshot` json (or reuse `quotes` row id) to `exchange_requests`; add `quote` snapshot hash column to `orders`. Reuse `exchange_rate_history` for market-rate series after 1.9 is fixed.
- Depends on: 1.6, 1.9.
- Risks: making snapshot failure fatal reduces quote availability. Alert on it.
- Solution: persist inside the quote transaction; hash the snapshot at order creation; forbid recalculation of completed exchanges (already true in `ExchangeService::complete`).
- Tests: completed order unchanged after a rate change; snapshot-failure path.
- Milestone and acceptance: FE-M01; AT-M01-04; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.9 Rate source integrity** (NEEDS_REFACTORING)
- Current: `mt_rand` drift fallback; float parse; history snapshot bug.
- Missing: stale/unavailable rate must be flagged, not synthesized.
- Files: `app/Services/ExchangeRateService.php:61-96`, `app/Jobs/SyncExchangeRates.php`, `routes/console.php:24`.
- Tables: `currencies`, `exchange_rate_history`.
- DB changes: add `rate_updated_at`, `rate_source` to `currencies` (reuse the table).
- Depends on: none (can ship first).
- Risks: removing the fallback makes some currencies stale. Customers may see "unavailable" instead of a synthetic number. This is a visible behavior change and needs a product decision before shipping. Alternative that keeps today's behavior: leave the value unchanged (no drift) and mark it stale after N minutes.
- Solution: step 1 remove the random drift and keep the last value; step 2 add staleness and block quoting on stale; step 3 fix history capture and string math.
- Tests: no-source run leaves rate unchanged; history row written on change; bcmath rate conversion vectors.
- Milestone and acceptance: FE-M00.1 H2, then FE-M01; AT-H2-01, AT-H2-02, AT-M01-04; approval: owner written approval of H2; Q21 for the stale-rate policy. See Roadmap traceability (section 11 of the Roadmap).

**1.10 Rounding policies** (MISSING)
- Current: truncation.
- Missing: configurable HALF_UP, HALF_EVEN, FLOOR, CEILING per operation and asset; residual capture.
- Files: `app/Services/FeeCalculator.php`, `app/Exchange/QuoteEngine.php:583`, `app/Http/Controllers/Api/WalletWithdrawalController.php` (fee), `app/Jobs/RecordBlockchainDeposit.php` (tolerance).
- Tables: none existing.
- DB changes: S-2; `rounding_residual` posting to a ledger account of type `rounding`.
- Depends on: 1.1, 2.1.
- Risks: policy change alters customer amounts. Default the new policy to the current truncation (FLOOR at scale 8) so behavior is unchanged until an admin changes it.
- Solution: implement the four modes in `Money`; route every fee and conversion through a named operation; post residuals to the ledger.
- Tests: exhaustive mode tables including negatives and ties; residual plus rounded value equals exact value.
- Milestone and acceptance: FE-M01; AT-M01-02; approval: G1 (rounding policy, Q4). See Roadmap traceability (section 11 of the Roadmap).

**1.11 Decimal-string serialization** (PARTIALLY_IMPLEMENTED)
- Current: mostly strings; float casts in several responses; frontend float display.
- Missing: contract that money is always a decimal string, frontend decimal helper.
- Files: `app/Http/Controllers/Api/ExchangeCalculateController.php:35,45,47`, `ExchangeEstimateController.php`, `Admin/DashboardController.php:30,115`, `Api/SettingController.php:17`, `frontend/lib/types.ts`, `frontend/components/shared/QuoteWizardParts.tsx`, `frontend/app/(admin)/admin/withdraw-requests/page.tsx`.
- Tables: none.
- DB changes: none.
- Depends on: 1.1.
- Risks: changing a JSON number to a string breaks API consumers. Plan: add string fields next to the numeric ones (`rate_str`), deprecate the numbers over a release, then remove.
- Solution: backend resources via Money; frontend adds a decimal-string utility (no new numeric library needed for display; use string formatting) and stops converting submit values.
- Tests: contract test that all money fields match `^-?\d+(\.\d+)?$`; jest tests for 8 and 18 dp.
- Milestone and acceptance: FE-M01 (backend) and FE-M10 (frontend); AT-M01-03, AT-M10-01, AT-M10-02; approval: G1. See Roadmap traceability (section 11 of the Roadmap).

**1.12 Canonical asset identity** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. `currencies` (type `fiat/crypto/stablecoin`, `source classic/live`, `decimal_places`), `networks` (`identifier`, `chain_id`, `required_confirmations`), `asset_networks` (`contract_address` nullable string with no unique or format check, `decimals` default 6, unique `(currency_id, network_id)`). No `asset_key`, no native sentinel, no wrapped/bridged link. Classic `USDT` and live-synced `USDT-<NET>` rows can coexist for one real asset. Evidence: `database/migrations/2026_07_29_101300_create_agio_core_tables.php:11-38`, `2026_08_31_100000_create_networks_and_asset_networks_tables.php`, `2026_09_01_000000_widen_currencies_code_column.php`, `2026_09_01_100000_add_source_to_currencies_table.php` (V). Whether data already contains duplicates: NEEDS_VERIFICATION.
- Target behaviour: one canonical asset = one `asset_key` = unique `(network code, normalized contract address or native sentinel)` (INV-ASSET-1). Format: `fiat:<ISO code>`, `<NETWORK_CODE>:native`, `<NETWORK_CODE>:<normalized contract>`. Assets with different keys are never fungible (INV-ASSET-2). Decimals and contract come only from verified registry metadata (INV-ASSET-3, D-15). Normalisation is per network family (D-16): EVM lower-case hex with EIP-55 validation of mixed-case input; Tron and Solana base58 case preserved; Bitcoin native only.
- Native, wrapped, bridged: native = the network's gas asset, `contract_address NULL`, `is_native`. Wrapped = token on the same network representing another asset 1:1 by contract. Bridged = token minted on another network by a bridge. Each is its own canonical asset with `underlying_currency_id` pointing to the underlying asset, and is never merged with it. Whether the platform supports wrapped or bridged assets at all is Q23; the data model supports them without enabling them.
- Relationship of currency, network, contract, decimals: `currencies.symbol/code` = display and provider mapping only, never identity. `networks.code` (canonical `BTC, ETH, TRON, BSC, POLYGON, SOLANA`) plus `family`; `networks.identifier` (`TRC20`) stays as an alias. `asset_networks` = deployment of an asset on a network: normalized contract, `is_native`, and `decimals` as the single source of truth. `currencies.decimal_places` becomes a display hint checked equal on write.
- Existing components to reuse: `currencies`, `networks`, `asset_networks`, `app/Models/Currency.php`, `AssetNetwork.php`, `Admin/NetworkController.php`, `NetworkSeeder`, the sync jobs `SyncChangeNowCurrencies`, `SyncSimpleSwapCurrencies`.
- Required changes: additive columns listed in entry 1.2; mapping function for `networks.identifier`/scanner spelling/`blockchain_deposits.network_identifier`; admin write path validation; backfill report listing ambiguous rows (listed, not changed); maker-checker for registry changes once M09b exists.
- Dependencies: 1.2, 1.4; M09a for any write that changes live assets.
- Risks: unique indexes fail on existing duplicates (use `NOT VALID`, validate after audit); code truncation to 30 characters can collide; GX-5 (REQUIRES EXPLICIT OWNER AUTHORIZATION) for any rename or deactivation of rows used by guest quotes.
- Tests and acceptance criteria: AT-M01-05 (`asset_key` and `(network_id, normalized contract)` unique; one native per network), AT-M01-06 (decimals from `asset_networks.decimals`; payload decimals ignored and raise a case), AT-M01-07 (normalisation per family), AT-M01-08 (S0 audit returns zero conflicts or the list is attached), AT-M01-09 (different keys never netted), AT-M01-10 (guest regression).
- Human approval requirements: owner written approval of the model; G1 for adding Bitcoin and Polygon `networks` rows and for the asset list; Q23 for wrapped/bridged support; G3 not required.
- Milestone and acceptance: FE-M01; AT-M01-05..AT-M01-10; approval: G1 and owner written approval. See Roadmap traceability (section 11 of the Roadmap).

**1.13 Pooled multi-network balance resolution** (MISSING, new)
- Current implementation status: MISSING. `wallets` is unique `(user_id, currency_id)` with no network column; `wallet_transactions` and `ledger_accounts` carry no network. The manual custodial deposit flow credits `Wallet(user_id, currency_id)` (V `Admin/DepositRequestController.php:104-121`). The network of an individual credit is recoverable only through `deposit_requests.wallet_address_id -> wallet_addresses.network_id` (nullable) or free text. Number of pooled wallets, totals per asset and attribution coverage: NEEDS_VERIFICATION (S0 queries).
- Target behaviour: after migration every balance is keyed by a canonical asset. A pooled balance is never silently assigned. Attribution evidence order: (1) `deposit_requests.wallet_address_id -> wallet_addresses.network_id`; (2) `blockchain_deposits.network_identifier` for the user's order-linked deposits; (3) `wallet_transactions` reference types; (4) `withdraw_requests.withdrawal_details` network, as a negative signal only. What remains is the unattributed remainder.
- Existing components to reuse: `wallets`, `wallet_transactions`, `wallet_addresses`, `deposit_requests`, `blockchain_deposits`, `ledger_accounts`, `journal_entries`, `reconciliation_items` (for the shadow attribution report).
- Required changes (staged, non-destructive): S0 read-only audit queries (duplicate contracts, `code` collisions after 30-character truncation, pooled wallet count and totals per asset, attribution coverage); S1 expand (nullable columns, no constraints); S2 backfill `asset_key` and normalized contract, list ambiguous rows; S3 add unique indexes and block new deposits into the `legacy_pooled` bucket; S4 shadow attribution report written to `reconciliation_items`; S5 approved reclass journals in batches (reference type `asset_reclass`: debit the legacy pooled customer account, credit the canonical per-network account, per user and asset). No row is dropped or renamed at any stage. No balance is updated directly.
- Unattributed remainder (Q22, owner decision): (a) assign to a default network chosen by the owner and notify users; (b) keep in the legacy pooled bucket (non-tradable, withdrawable only to a network the owner has proven treasury cover for, reconciled in aggregate against the sum of the network treasury accounts) and let the user elect a network at next withdrawal; (c) refuse withdrawals until the user elects. Recommendation: (b) as an interim, with an owner-set sunset date. The legacy pooled bucket is the only named exception to INV-ASSET-2 and the verifier monitors it (aggregate treasury >= aggregate liability).
- Dependencies: 1.12; FE-M02 (authoritative ledger and reclass journals); FE-M09a and FE-M09b (maker-checker); 12.1 proof-of-reserves check.
- Risks: R16 (pooled USDT cannot be attributed to networks); users may be notified or restricted (visible change); reclass journals are money-moving, so they are a new financial operation under INV-GATE-1. Guest Exchange: guest live orders have `user_id NULL` and no wallet legs, so they are untouched.
- Tests and acceptance criteria: AT-M01-08 (S0 audit), AT-M01-09 (no netting of different assets), AT-M02-12 (one approved journal per user moves legacy pooled to a canonical asset, totals conserved, no direct balance update), AT-M02-14 (guest regression).
- Human approval requirements: Q22 answer from the finance owner and the product owner; G1 (policy), G2 (independent ledger and custody review); G3 for the user notification text is not required; owner written approval per batch.
- Milestone and acceptance: FE-M01 (audit and registry) then FE-M02 (reclass journals); AT-M01-08, AT-M01-09, AT-M02-12; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

### M02

**2.1 Chart of accounts** (PARTIALLY_IMPLEMENTED)
- Current: `ledger_accounts` with types.
- Missing: normal side, parent/group, uniqueness of account identity, FX clearing, rounding, suspense usage rules.
- Files: `app/Models/LedgerAccount.php`, `database/migrations/2026_08_31_140000_create_ledger_tables.php`.
- Tables: `ledger_accounts`.
- DB changes: add `normal_balance`, `parent_id`; unique `(owner_type, owner_id, currency_id, account_type)`.
- Depends on: 1.2.
- Risks: duplicate rows may exist; `providerId = 0` accounts are suspected (I).
- Solution: scan duplicates and `owner_id=0`, report, merge by new postings only, then add the index.
- Tests: uniqueness; normal-balance sign tests.
- Milestone and acceptance: FE-M02; AT-M02-01, AT-M02-13; approval: G1, G2 (accountant review, Q32). See Roadmap traceability (section 11 of the Roadmap).

**2.2 GL and sub-ledgers** (PARTIALLY_IMPLEMENTED)
- Current: wallets are the authority; journal is a side effect.
- Missing: ledger as system of record, with wallets as a projection; control-account parity.
- Files: `app/Services/WalletLedgerService.php`, `app/Services/LedgerService.php`, `app/Services/ReconciliationService.php:120`.
- Tables: `wallets`, `wallet_transactions`, `journal_entries`, `ledger_postings`.
- DB changes: add unique `(reference_type, reference_id, type)` to `wallet_transactions`; add `journal_entry_id` FK to `wallet_transactions`.
- Depends on: 2.4, 5.1.
- Risks: making the ledger authoritative means operations fail when posting fails (visible behavior). Existing duplicates block the unique index.
- Solution: three stages. (1) Shadow: keep wallet writes, record every post failure in a table and alert; add wallet-vs-ledger parity reconciliation (8.1). (2) Once parity holds for N days, make the post mandatory in the same transaction. (3) Make wallet balance a projection. Do not rewrite historical balances. Settlement postings are ledger-backed; reservations are not posted (INV-HOLD-1, see 4.5). Turning the ledger authoritative is a new financial operation and needs FE-M09a first (INV-GATE-1).
- Tests: parity property test; failure injection on posting rolls back the wallet write (stage 2).
- Milestone and acceptance: FE-M02; AT-M02-04, AT-M02-11; approval: G1, G2; FE-M09a first (INV-GATE-1). See Roadmap traceability (section 11 of the Roadmap).

**2.3 Immutability** (NEEDS_REFACTORING)
- Current: hooks only; cascades.
- Missing: DB enforcement, restrict-on-delete, hooks on `WalletTransaction`, `OrderEvent` (has), `AuditLog`.
- Files: `app/Models/LedgerPosting.php`, `JournalEntry.php`, `WalletTransaction.php`, `app/Http/Controllers/Api/Admin/CurrencyController.php:69-76`, migrations listed in 0.1.
- Tables: `ledger_postings`, `journal_entries`, `ledger_accounts`, `wallet_transactions`, `wallets`, `order_events`, `deposit_requests`, `withdraw_requests`, `blockchain_deposits`, `blockchain_payouts`, `webhook_events`.
- DB changes: S-4 triggers; replace cascades with `restrictOnDelete` in new migrations; add `deleting` guard on `Currency` (block when wallets, postings or requests exist).
- Depends on: none.
- Risks: a trigger can break an existing path that updates a row. `JournalEntry` status moves `posted` to `reversed`, so allow only that column. Existing cascade drops cannot run on a populated database without an offline window check.
- Solution: log-only trigger first; review violations; enforce. Currency delete guard first because it is a live data-loss path.
- Tests: raw SQL update/delete fails; cascade delete attempt fails; allowed status transition passes.
- Milestone and acceptance: FE-M00.1 H4, then FE-M02; AT-H4-01, AT-H4-02, AT-M02-03, AT-M02-10; approval: owner written approval of H4; G2. See Roadmap traceability (section 11 of the Roadmap).

**2.4 Centralized LedgerPostingService** (PARTIALLY_IMPLEMENTED)
- Current: `LedgerService::post`, bridged by the wallet service, partly bypassed.
- Missing: mandatory use, idempotency key, account-level lock, per-currency balance check, error propagation.
- Files: `app/Services/LedgerService.php:48-90,442-472`, `app/Services/OrderService.php` (sell and buy legs), `WalletLedgerService.php`.
- Tables: `journal_entries`, `ledger_postings`, `ledger_accounts`.
- DB changes: add `idempotency_key` (unique) and `correlation_id` to `journal_entries`; deferred constraint trigger asserting per-currency debits equal credits at commit.
- Depends on: 1.1, 2.1.
- Risks: swap legs may currently fail silently (NEEDS_VERIFICATION). Fixing them starts producing journals for the first time and changes ledger totals.
- Solution: add the idempotency key and error propagation behind a flag; run swap legs in shadow, list failures, then correct the account design (customer funds in a swap are not customer wallet balances) before enforcement. Keep the existing public method signatures. Reservation (hold) creation and release never call `LedgerService::post` (INV-HOLD-1); only settlement does.
- Tests: duplicate post returns the same entry; concurrent posts keep non-negative accounts; cross-currency imbalance rejected.
- Milestone and acceptance: FE-M02; AT-M02-01, AT-M02-02, AT-M02-04, AT-M02-05; approval: G1, G2; FE-M09a first (INV-GATE-1). See Roadmap traceability (section 11 of the Roadmap).

**2.5 Reversals and adjustments** (PARTIALLY_IMPLEMENTED)
- Current: reverse() exists; adjustments are wallet writes.
- Missing: reason code, reversed_by/at, approval, "no reversal of a reversal", route all adjustments through journals.
- Files: `app/Services/LedgerService.php:111`, `app/Http/Controllers/Api/Admin/WalletController.php`, `Admin/WithdrawRequestController.php:243-261`.
- Tables: `journal_entries`, `wallet_transactions`.
- DB changes: `journal_entries.reversed_by_id`, `reason_code`, `approval_request_id`.
- Depends on: 9.1, 2.4.
- Risks: adjustment now needs a checker; operators lose one-click adjust. Product decision on thresholds (below threshold single actor with reason, above threshold two-step).
- Solution: wrap the existing endpoint with S-5; keep the URL and payload, return 202 with an approval id when approval is required (contract change, announce).
- Tests: adjustment without checker is not posted; reversal of reversal rejected.
- Milestone and acceptance: FE-M02 (with FE-M09b); AT-M02-08, AT-M09b-01; approval: G1, G2; Q5 thresholds. See Roadmap traceability (section 11 of the Roadmap).

**2.6 Accounting periods** (MISSING)
- Current: none.
- Missing: period table, close, post-close rejection, adjusting entries in open period.
- Files: new; touches `LedgerService::post`.
- Tables: none existing.
- DB changes: new `accounting_periods` (new concept); `journal_entries.period_id`.
- Depends on: 2.4.
- Risks: late posts after close (webhooks, reconciliation). Define a rule that posts into a closed period land in the current period with a back-reference.
- Solution: implement after 2.4 is enforced.
- Tests: post into closed period; close with unbalanced books fails.
- Milestone and acceptance: FE-M02; AT-M02-07; approval: G1 (accounting basis, Q18). See Roadmap traceability (section 11 of the Roadmap).

**2.7 Trial balance command** (PARTIALLY_IMPLEMENTED)
- Current: invariant check in a daily job.
- Missing: `php artisan ledger:trial-balance --as-of`, per-account, per-currency output, persisted result, alert on non-zero.
- Files: `app/Services/LedgerService.php::verifyGlobalBalance`, `app/Jobs/ReconcileWalletBalances.php`.
- Tables: `ledger_postings`, `reconciliation_runs`.
- DB changes: none (store results as a `reconciliation_runs` row).
- Depends on: 2.4.
- Risks: low; read-only.
- Solution: add the command, reuse `verifyGlobalBalance`, store output hash.
- Tests: balanced fixture, injected imbalance.
- Milestone and acceptance: FE-M02; AT-M02-06, AT-M02-11; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

### M03

**3.1 Audit trail** (PARTIALLY_IMPLEMENTED)
- Current: activitylog, partial coverage.
- Missing: coverage of every money and governance action, before/after, correlation id on audit rows, journal rows and outbox events.
- Files: `app/Models/User.php:24-36,77-80`, `app/Http/Controllers/Api/Admin/*`, `app/Http/Middleware/RequestId.php`, `config/activitylog.php`.
- Tables: `activity_log`, `journal_entries`, `outbox_events`.
- DB changes: add `correlation_id` (indexed) to `activity_log`, `journal_entries`, `outbox_events`.
- Depends on: 7.2.
- Risks: logging more may add PII; do 3.3 first.
- Solution: a single `AuditRecorder` called from the admin money actions; list covered actions in a test.
- Tests: each admin money endpoint writes one audit row with actor and before/after.
- Milestone and acceptance: FE-M03; AT-M03-01, AT-M03-05, AT-M03-06; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**3.2 Hash chain** (MISSING)
- Current: none.
- Missing: per-row hash and previous hash for audit and journal entries; periodic anchor and verifier command.
- Files: new; `activity_log`, `journal_entries`.
- Tables: `activity_log`, `journal_entries`.
- DB changes: add `row_hash`, `prev_hash` (and `chain_seq`) to each; no new table.
- Depends on: 3.1, 2.3.
- Risks: concurrent writers break a naive chain. Use a per-chain advisory lock and accept the throughput cost, or chain in batches.
- Solution: chain only new rows; verifier reports the first break; do not rewrite history.
- Tests: tamper detection; concurrent writes keep a single chain.
- Milestone and acceptance: FE-M03; AT-M03-02; approval: G3; Q11 anchor. See Roadmap traceability (section 11 of the Roadmap).

**3.3 PII separation** (MISSING)
- Current: fillable attributes logged.
- Missing: `logOnly` allowlist, masking, separate PII store, redaction of audit reads.
- Files: `app/Models/User.php`, `app/Http/Controllers/Api/Admin/ActivityLogController.php`, `app/Services/OutboxEventFactory.php`, `app/Http/Controllers/Api/Internal/InternalInvestigationController.php`.
- Tables: `activity_log`.
- DB changes: none; a one-off scrub of existing `properties` is a data operation that needs sign-off, because it edits audit rows. Prefer masking at read time.
- Depends on: none.
- Risks: scrubbing history conflicts with immutability; masking on read avoids that.
- Solution: split in two. **Hotfix H8 (FE-M00.1, applied now):** replace `logFillable()` with an explicit `logOnly([...])` allow-list on `User` (exclude `password`, `two_factor_secret`, `remember_token`, `phone`, `address`; mask `email`), `WithdrawRequest` (exclude `withdrawal_address`, `withdrawal_details`, `note`) and `DepositRequest` (exclude free text), and mask credential keys and address-like values in `ActivityLogController` at read time. No existing row is edited or deleted. **FE-M03 (full):** coverage of every money and governance action, correlation id, hash chain. The scrub of existing rows edits audit data and stays under Q13 (owner and counsel decision; default is masking at read only). Whether stored rows contain credentials is NEEDS_VERIFICATION; a read-only count query for the owner is in the Roadmap (H8).
- Tests: password, `two_factor_secret` and address never appear in new rows (AT-H8-01, AT-H8-02); read endpoint masks pre-existing rows (AT-H8-03); owner-run count recorded (AT-H8-04); full coverage AT-M03-03.
- Milestone and acceptance: FE-M00.1 H8, then FE-M03; AT-H8-01..AT-H8-04, AT-M03-03; approval: owner written approval of H8; G3; Q13 for any scrub. See Roadmap traceability (section 11 of the Roadmap).

### M04

**4.1 total / reserved / available** (MISSING)
- Current: `balance` only.
- Missing: reserved total, available derived, exposed in API and UI.
- Files: `app/Models/Wallet.php`, `app/Services/WalletLedgerService.php`, `app/Http/Resources/WalletResource.php`, `app/Http/Controllers/Api/WalletController.php`.
- Tables: `wallets` (`frozen_balance`, `pending_balance` unused).
- DB changes: none on `wallets`. Reserved funds are computed from active holds (D-01, Q15 closed); `wallets.frozen_balance` is neither read nor written. Add CHECK `balance >= 0` on `wallets` (see 4.4). Hold columns are in S-6.
- Depends on: 4.2, 4.5.
- Risks: existing rows may violate the CHECK; add `NOT VALID` first, then validate after a scan. A computed `reserved` costs one aggregate query per wallet read: index `balance_holds(ledger_account_id, status)`.
- Solution: `Total = L`, `Reserved = H = sum(remaining_i)` over holds with status `active` or `partially_consumed`, `Available = L - H`, computed in one place (`HoldService`). Until `fintech.ledger.authoritative` is on, `L` is read from `wallets.balance` and the verifier compares it with the ledger. `WalletResource` returns string `total`, `reserved`, `available`.
- Tests: `reserved` equals the sum of remaining active holds (AT-M04-01); invariant under random operation sequences (property test, AT-M04-10).
- Milestone and acceptance: FE-M04; AT-M04-01; approval: G1, G2; FE-M09a first (INV-GATE-1). See Roadmap traceability (section 11 of the Roadmap).

**4.2 Reservation lifecycle** (MISSING)
- Current: `balance_holds` primitive unused; no reservation on withdrawal.
- Missing: hold states `active`, `partially_consumed`, `consumed`, `released`, `expired` (a disputed hold is a case on the reference, not a hold state); expiry job; unique per `(reference_type, reference_id, purpose)`; partial consumption amounts. Reserving and releasing post no ledger entries (off-ledger encumbrance, INV-HOLD-1); settlement posts one entry.
- Files: `app/Services/LedgerService.php:155-200`, `app/Models/BalanceHold.php`, `app/Http/Controllers/Api/WalletWithdrawalController.php:124-200`, `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`, `ExchangeService.php`.
- Tables: `balance_holds`.
- DB changes: extend `balance_holds` (reuse, D-07): `consumed_amount`, `released_amount`, `purpose`, `expires_at`, statuses `partially_consumed` and `expired`, unique `(reference_type, reference_id, purpose)`, CHECK `0 <= consumed_amount + released_amount <= amount`; do not add a second holds table. Add `withdraw_requests.hold_id`.
- Depends on: 4.1, 4.5, 2.4, 5.1, FE-M09a (INV-GATE-1: reservations are a new financial operation).
- Risks: this changes withdrawal semantics: the customer's available balance drops at request time, and today it drops at admin approval. Visible to users. The model is decided (D-02, D-07); the timing and expiry values are owner decisions (Q5 for approval timeouts, G1). Existing pending requests are untouched and drain under the old path.
- Solution: introduce reservation for new requests behind `fintech.reservations.enabled` (shadow first); at approval, settle: one journal entry plus `consumed_amount` in one transaction.
- Tests: double submit; two pending requests exceeding balance (AT-M04-09); expiry releases and alerts (AT-M04-07); partial settle (AT-M04-03); release (AT-M04-04); terminal hold rejects later settle or release (AT-M04-06).
- Milestone and acceptance: FE-M04; AT-M04-02..AT-M04-07; approval: G1, G2; FE-M09a first (INV-GATE-1). See Roadmap traceability (section 11 of the Roadmap).

**4.3 Row locking** (PARTIALLY_IMPLEMENTED)
- Current: wallet lock in `record()`; request rows unlocked.
- Missing: `lockForUpdate` + re-check of status inside the transaction on every state-changing request action. Bulk withdraw also catches exceptions inside one transaction, which leaves a PostgreSQL transaction aborted after a failed statement.
- Files: `app/Http/Controllers/Api/Admin/DepositRequestController.php` (`confirm`:96-102, `reject`:150, `bulkAction`:194), `Admin/WithdrawRequestController.php` (`approve`:99-109, `markProcessing`:164, `complete`:197, `reject`:229-240, `bulkAction`:305-308); `app/Services/ExchangeService.php:106,124,128,156,160` (see GX-1 below).
- Tables: `deposit_requests`, `withdraw_requests`, `exchange_requests`.
- DB changes: unique `(reference_type, reference_id, type)` on `wallet_transactions` as the backstop (see 2.2). The hotfix has no schema change.
- Depends on: none (small, can ship first).
- Risks: existing duplicates block the unique index; scan first. Deadlock if lock order differs: lock the request row first, the wallet row second, everywhere (R13). Race outcomes were not executed: NEEDS_VERIFICATION.
- Solution, split in two. **Hotfix H7 (FE-M00.1):** in `DepositRequestController` and `WithdrawRequestController`, open the transaction first, re-read the request with `lockForUpdate()`, re-check status on the locked row (compare-and-set), then act. Bulk actions lock and re-check each item; a failing item runs in a nested transaction (savepoint) so it cannot abort the outer one. Same messages and HTTP codes. **FE-M04 (full):** the same pattern for every state-changing request action, plus the parallel-connection race tests. **GX-1 (REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed):** `ExchangeService::approve/reject/complete` and `Admin/ExchangeRequestController` also approve guest-linked `exchange_requests` (`guest_exchange_id`, created by `GuestExchangeController`), so they stay unchanged unless the owner authorizes it.
- Tests: AT-H7-01 (stale-instance double approve: one debit), AT-H7-02 (double confirm: one credit), AT-H7-03 (approve then reject: no double refund), AT-H7-04 (bulk with one failing item on PostgreSQL), AT-H7-05 (guest regression and hash check of excluded files); real parallel connections AT-M04-11 (needs the T.9 harness).
- Milestone and acceptance: FE-M00.1 H7, then FE-M04 (GX-1 excluded); AT-H7-01..AT-H7-05, AT-M04-11; approval: owner written approval of H7; independent code reviewer; GX-1 needs explicit owner authorization (not proposed). See Roadmap traceability (section 11 of the Roadmap).

**4.4 Overdraft handling** (PARTIALLY_IMPLEMENTED)
- Current: application check.
- Missing: DB CHECK, fix for `normalize()`, single decimal validation at input.
- Files: `app/Services/WalletLedgerService.php:47-60,98-110,216-218`, `app/Services/ExchangeService.php:71`, `app/Http/Controllers/Api/ExchangeRequestController.php:35`.
- Tables: `wallets`, `wallet_transactions`.
- DB changes: CHECK constraints (see 4.1).
- Depends on: none for the `normalize()` fix.
- Risks: the `normalize()` fix changes the amount debited for integer-string sells (today under-debited). Open exchange requests created under the bug stay as they are; a one-off report lists affected rows (`exchange_requests` of type sell where `amount` has no decimal point in the original request is not recoverable from data, so compare debit transactions with `amount`). Any correction is a posted adjustment, never an edit.
- Solution: replace `normalize()` with a strict decimal formatter (trim only after a decimal point) or Money; validate request amounts with a regex rule that rejects exponent notation.
- Tests: `'100'`, `'1000'`, `'10'`, `'100.50'`, `'1e3'` through `debit()`; reject-after-debit nets zero (AT-H1-01, AT-H1-02).
- Hotfix: the `normalize()` fix is H1 (FE-M00.1). Q14 (remediation of customers already under-debited) stays open.
- Milestone and acceptance: FE-M00.1 H1, then FE-M01; AT-H1-01, AT-H1-02, AT-M01-01; approval: owner written approval of H1; Q14 for remediation. See Roadmap traceability (section 11 of the Roadmap).

**4.5 Hold accounting model and available-balance invariant** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. The model already encodes an off-ledger encumbrance: `LedgerService::placeHold` "does not affect the posting history", and `LedgerAccount::computeAvailableBalance() = computeBalance() - computeHeldAmount()`. `BalanceHold::release()` and `consume()` only flip the status and store no amount. Not live: only tests call `placeHold` (V `app/Services/LedgerService.php:149-195`, `app/Models/LedgerAccount.php:98-112`, `app/Models/BalanceHold.php:57-66`, `tests/Unit/LedgerServiceTest.php:171,175,191`). Double-reduction hazard (audit M-21): if settlement posts a debit while the hold stays `active`, available = (balance - debit) - hold, so the amount is subtracted twice.
- Target behaviour (D-02, INV-HOLD-1..3): a hold is an OFF-LEDGER encumbrance. Reserving posts no journal entry. The journal entry is posted once, at settlement. `Available = L - H`; `L` = ledger balance, `H` = sum over holds of `remaining_i = amount_i - consumed_i - released_i` for holds with status `active` or `partially_consumed`. Reserve `a` requires `a <= Available`. Settle `s <= remaining_i` posts one entry for `s` AND increases `consumed_i` in the same database transaction, so `L` and `H` fall together and `Available` is unchanged by settlement (it was reduced once, at reserve). Release `r <= remaining_i` increases `released_i`, no journal. A hold is terminal when `consumed_i + released_i = amount_i`; later settle or release is rejected. A settlement with no hold (for example an approved adjustment) is allowed only if `s <= Available`. Lock order: request row, wallet row, hold rows.
- Worked example (USDT, L = 1000): reserve 300 -> L 1000, H 300, Available 700, no journal. Partial settle 120 -> L 880, H 180, Available 700, one journal entry of 120. Release remaining 180 -> L 880, H 0, Available 880, no journal. The total reduction of Available over the lifecycle (1000 - 880 = 120) equals the settled amount. The wrong sequence (post 120, leave the hold at 300) gives 880 - 300 = 580, a double reduction of 120; the atomic `HoldService::settle` and the verifier prevent and detect it.
- Existing components to reuse: `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold` (extended, not replaced), `LedgerAccount::computeHeldAmount/computeAvailableBalance`, `WalletLedgerService`, `WalletResource`.
- Required changes: S-6 (schema additions, `HoldService` as the only writer, CHECK constraints, unique reference). Remove every "cached projection of holds", `frozen_balance`, `reserved_funds` and "hold entries must be ledger-backed" statement from the design documents. Verifier recomputes `Available` and flags a mismatch as a break.
- Dependencies: 2.4 (posting service with idempotency), 4.1, 4.2; FE-M09a before `fintech.reservations.enabled` moves out of shadow (INV-GATE-1).
- Risks: visible change to when available balance drops (see 4.2); a settle path that forgets the hold is the main defect class, covered by the fault-injection test AT-M04-08. Guest Exchange: guest live orders have no wallet or ledger legs, so no hold applies to them.
- Tests and acceptance criteria: AT-M04-02 (reserve posts no journal), AT-M04-03 (partial settle in one transaction, available unchanged), AT-M04-04 (release), AT-M04-05 (CHECK constraints), AT-M04-06 (terminal hold), AT-M04-08 (fault injection: debit posted while hold stays active is detected as a double-reduction break), AT-M04-10 (worked example reproduces).
- Human approval requirements: G1 (financial policy: reservation timing and expiry values, Q5) and G2 (independent ledger review of the settle path); owner written approval; accountant review of the posting at settlement (Q32).
- Milestone and acceptance: FE-M04; AT-M04-02..AT-M04-10; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

### M05

**5.1 Idempotency framework** (NEEDS_REFACTORING)
- Current: Redis middleware on two routes; DB uniques on some tables.
- Missing: durable table, request hash comparison (409 on mismatch), required on money-moving POSTs including admin actions, stored error responses, lock longer than request time.
- Files: `app/Http/Middleware/IdempotencyKey.php`, `routes/api.php:213,218,255-266,359-372,477-485`, `app/Services/ExchangeService.php:61-96`.
- Tables: `orders`, `exchange_requests`, `webhook_events`.
- DB changes: S-3; add `idempotency_key` to `withdraw_requests`, `deposit_requests` (unique with user_id).
- Depends on: none.
- Risks: making the key required breaks clients that do not send one. Stage: accept optional with server-generated fallback for 90 days, log missing keys, then require. Frontend must send keys (`frontend/lib/api/http.ts`).
- Solution: reimplement the middleware over the table, same header name and same replay semantics for matching requests; mismatched body returns 422 (new behavior, announce).
- Tests: same key same body replays; same key different body rejected; cache flush does not lose state; concurrent identical requests produce one effect.
- Milestone and acceptance: FE-M05; AT-M05-01, AT-M05-02, AT-M05-03, AT-M05-04; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**5.2 Blockchain deposit workflow** (NEEDS_REFACTORING)
- Current: amount-only checks, payload-trusted data.
- Missing: asset/network/contract match, independent verification, summing partial deposits, bounded recheck, mismatch to `reconciliation_required`.
- Files: `app/Jobs/RecordBlockchainDeposit.php:58-181`, `app/Jobs/ProcessWebhookEvent.php:150-225`, `app/Http/Controllers/Webhooks/TatumWebhookController.php:62-90`, `app/Services/Blockchain/TatumBlockchainScanner.php:468-478`.
- Tables: `blockchain_deposits`, `orders`, `webhook_events`, `reconciliation_cases`.
- DB changes: `blockchain_deposits.asset_network_id`, `contract_address`, `verified_at`, `verification_source`, `last_checked_at`, `check_count`; keep unique `(tx_hash, network_identifier)`.
- Depends on: 1.2, 1.3, 6.13.
- Risks: stricter checks will route some real deposits to manual review. Roll out in report-only mode (log would-be rejections) for a period, then enforce.
- Solution: add the checks as a validator step before state change; replace self-requeue with a scheduled sweep reading DB state; stop substituting `sell_amount` when a webhook has no amount.
- Tests: wrong chain same address; unknown token with right amount; webhook without amount; two partial deposits; reorg.
- Milestone and acceptance: FE-M05 (workflow), FE-M06 (verification); AT-M05-06, AT-M06-01, AT-M06-02, AT-M06-03; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

**5.3 Blockchain payout workflow** (NEEDS_REFACTORING)
- Current: provider status as evidence.
- Missing: on-chain lookup, confirmations from chain, no default of 1, bounded retries.
- Files: `app/Jobs/VerifyPayout.php:161,223,240-276`, `app/Services/PayoutVerificationService.php`.
- Tables: `blockchain_payouts`, `orders`.
- DB changes: `blockchain_payouts.verification_source`, `verified_at`.
- Depends on: 6.13.
- Risks: chain lookup adds a Tatum dependency to completion; on failure the order stays in `settlement_pending` (already the safe state).
- Solution: keep provider data as secondary evidence; require chain evidence for completion; migrate by running both and comparing.
- Tests: provider says confirmed, chain says not found; missing confirmations field.
- Milestone and acceptance: FE-M05 (workflow), FE-M06 (verification); AT-M05-06, AT-M06-07, AT-M06-08; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

**5.4 Fiat deposit workflow** (NEEDS_REFACTORING)
- Current: user-declared amount; confirm races.
- Missing: actual received amount entered by operator with evidence, unique `transaction_hash` per currency, lock, ledger posting through 2.4, maker-checker above a threshold.
- Files: `app/Http/Controllers/Api/WalletFundingController.php:88-94`, `Admin/DepositRequestController.php:90-173`.
- Tables: `deposit_requests`, `wallet_transactions`.
- DB changes: add `received_amount`, `idempotency_key`; unique `(currency_id, transaction_hash)` where not null.
- Depends on: 4.3, 5.1, 9.1.
- Risks: duplicate hashes already present.
- Solution: lock and re-check; compare with `bccomp`; keep confirm endpoint contract.
- Tests: concurrent confirm credits once; duplicate hash rejected.
- Milestone and acceptance: FE-M05 (with FE-M04); AT-M04-11, AT-M04-12, AT-M05-01; approval: G1, G2; Q16. See Roadmap traceability (section 11 of the Roadmap).

**5.5 Withdrawal workflow** (NEEDS_REFACTORING)
- Current: pending without reservation; single-admin approve, process, complete; reject after processing refunds.
- Missing: reservation (4.2), state machine with allowed transitions, no refund after broadcast without on-chain proof, address and network validation, SoD.
- Files: `app/Http/Controllers/Api/WalletWithdrawalController.php:124-200`, `Admin/WithdrawRequestController.php:93-358`.
- Tables: `withdraw_requests`, `wallet_transactions`, `outbox_events`.
- DB changes: `withdraw_requests.network_id`, `asset_network_id`, `approved_by` kept and `rejected_by` added so reject no longer overwrites approver; `hold_id`; `idempotency_key`.
- Depends on: 4.2, 5.1, 9.1.
- Risks: behavior change in reject-after-processing (today allowed). Default: blocked unless chain or provider verification proves the funds were not sent; whether a second-approval path is allowed instead is open as Q34.
- Solution: add an explicit transition table; wrap bulk actions per item in their own transactions and report per-item results.
- Tests: all transitions; bulk partial failure; address checksum per network.
- Milestone and acceptance: FE-M05 (with FE-M04); AT-M05-01, AT-M04-03, AT-M09b-08; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**5.6 Swap order workflow** (IMPLEMENTED)
- Current: locked transitions, events, outbox.
- Missing: unique `orders.quote_id`; ledger legs (see 2.4); late-deposit rule after `failed`.
- Files: `app/Services/OrderService.php`, `app/Models/Order.php:78-122`.
- Tables: `orders`, `order_events`.
- DB changes: unique `orders.quote_id`.
- Depends on: none.
- Risks: low.
- Solution: add the unique key after a duplicate scan; keep the machine.
- Tests: exist; add duplicate-quote order.
- Milestone and acceptance: FE-M05 (regression and unique quote key); AT-M05-05, AT-M05-06 plus the existing swap suites; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**5.7 Fiat-to-crypto and crypto-to-fiat** (NEEDS_REFACTORING)
- Current: legacy `exchange_requests`.
- Missing: locks, reservation for buy, snapshot, ledger via 2.4, tests.
- Files: `app/Services/ExchangeService.php`, `FeeCalculator.php`, `Admin/ExchangeRequestController.php`.
- Tables: `exchange_requests`, `wallets`, `wallet_transactions`.
- DB changes: snapshot columns (1.8), `hold_id`.
- Depends on: 1.8, 4.2, 4.3.
- Risks: buy requests today debit only at completion and may fail late; reserving at creation changes UX.
- Solution: add characterization tests first, then locks, then reservation.
- Tests: sell, buy, reject, complete, concurrent complete.
- Milestone and acceptance: FE-M05 (with FE-M04); AT-M05-01, AT-M04-11; approval: G1, G2 (GX-1 for ExchangeService, not proposed). See Roadmap traceability (section 11 of the Roadmap).

**5.8 Internal transfer** (NOT_APPLICABLE)
- Current: no feature found.
- Missing: n/a for customers. Treasury or provider-account moves are covered in 11.17.
- Files: none.
- Tables: none.
- DB changes: none.
- Depends on: product decision.
- Risks: if introduced later without ledger routing it would violate rule 13.
- Solution: re-evaluate with product owner.
- Tests: none now.
- Milestone and acceptance: NOT_APPLICABLE (revisit with FE-M12 if treasury transfers are added); none; approval: owner decision if introduced. See Roadmap traceability (section 11 of the Roadmap).

**5.9 Provider settlement workflow** (PARTIALLY_IMPLEMENTED)
- Current: `VerifyPayout` completes orders.
- Missing: settlement record against provider statement, provider payable/receivable postings, exposure tie-out.
- Files: `app/Jobs/VerifyPayout.php`, `app/Services/ReconciliationService.php` (provider_exposure), `app/Models/ProviderAccount.php`.
- Tables: `provider_executions`, `provider_accounts`, `blockchain_payouts`.
- DB changes: none initially; add `settled_at`, `statement_ref` to `provider_executions`.
- Depends on: 2.4, 8.3.
- Risks: `provider_accounts` writers unknown.
- Solution: find writers (NEEDS_VERIFICATION), then post settlements to `provider_receivable/payable` accounts.
- Tests: settlement mismatch opens a case.
- Milestone and acceptance: FE-M05 (with FE-M08, FE-M12); AT-M05-05, AT-M08-01; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**5.10 Refund workflow** (PARTIALLY_IMPLEMENTED)
- Current: status only.
- Missing: refund record, ledger entry, payout evidence, approval.
- Files: `app/Services/OrderService.php:473-500`, `Admin/OrderController.php`.
- Tables: `orders`, `order_events`, `blockchain_payouts` (reuse for the refund payout, add `purpose`).
- DB changes: `blockchain_payouts.purpose` (`settlement|refund`).
- Depends on: 2.5, 9.1.
- Risks: refunds are manual today.
- Solution: add the record and ledger leg while keeping the manual action.
- Tests: refund posts balanced entry; double refund rejected.
- Milestone and acceptance: FE-M05 (with FE-M09b); AT-M05-05, AT-M02-08; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**5.11 Crash recovery** (PARTIALLY_IMPLEMENTED)
- Current: sweeps and recovery actions exist; provisioning is not crash-safe; queue in evicting Redis.
- Missing: persist intent before external calls, durable job fallback, `force_complete` without fabricated txid and with checker.
- Files: `app/Jobs/ProvisionDepositAddress.php:90-135`, `app/Services/OrderService.php:140-150`, `app/Http/Controllers/Api/Admin/RecoveryActionsController.php:77-128,254-275`, `docker-compose.yml:75-95`, `.env.docker`.
- Tables: `provider_executions`, `recovery_actions`, `orders`.
- DB changes: `provider_executions.state` (`intent|created|address_ready`), unique `(order_id)`; `recovery_actions.approval_request_id`.
- Depends on: 6.7, 9.1.
- Risks: Redis config change needs a deploy window. A separate Redis (or DB queue) for jobs with `noeviction` is the minimal fix.
- Solution: write the execution row first (S-7: intent state, `client_reference`, committed before the call), call the provider with a client reference, resume from state on retry; drop the generated `FORCE_<ts>` txid and require an operator-supplied reference. The reconcile-before-retry rule for an unknown outcome is INV-PROV-1, entry 6.17. FE-M05 adds the intent row and the `unknown` state; FE-M06 adds the lookup, reconcile job and router refusal. Behaviour-preserving for guest orders (GX-2).
- Tests: crash after provider create (AT-M05-05, AT-PROV-01); retry after address fetch failure; recovery action without txid rejected.
- Milestone and acceptance: FE-M05 (intent) then FE-M06 (INV-PROV-1); AT-M05-05, AT-PROV-01, AT-PROV-02, AT-PROV-03; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

### M06

**6.1 Adapter standardization** (PARTIALLY_IMPLEMENTED)
- Current: factory and router; inconsistent status mapping.
- Missing: single interface contract test, one status normalizer, per-adapter webhook spec.
- Files: `app/Exchange/Providers/*`, `app/Exchange/LiquidityRouter.php:302-322`, `app/Exchange/Providers/ChangeNowProvider.php`.
- Tables: `liquidity_providers`, `provider_executions`.
- DB changes: none.
- Depends on: none.
- Risks: unknown statuses currently map to `pending` in one path; changing it to `reconciliation_required` surfaces cases that are hidden today.
- Solution: contract test run against every adapter; unify normalization.
- Tests: adapter contract suite; unknown status maps to `reconciliation_required` in every adapter (AT-M06-13, AT-PROV-08).
- Milestone and acceptance: FE-M06; AT-M06-13; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.2 Timeouts** (PARTIALLY_IMPLEMENTED)
- Current: per-call total timeout in each adapter (lines in the section 1 row); no test asserts it.
- Missing: connect timeout; fiber timeout in `QuoteEngine` does not bound a blocking call (NEEDS_VERIFICATION).
- Files: provider adapters; `app/Exchange/QuoteEngine.php:49,339`.
- Tables: none.
- DB changes: none.
- Depends on: 6.3.
- Risks: low.
- Solution: central HTTP client factory sets connect and total timeouts; use `Http::pool` if parallel quotes are required.
- Tests: slow-response stub.
- Milestone and acceptance: FE-M06; AT-M06-09; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.3 Retries, backoff, jitter** (MISSING)
- Current: fixed job backoff.
- Missing: retry for safe (GET) calls only, exponential backoff with jitter, `Retry-After` handling, no retry for non-idempotent POST without a client reference.
- Files: adapters; `app/Jobs/ProvisionDepositAddress.php`, `ProcessWebhookEvent.php`, `ExecuteProviderOrder.php`, `RecordBlockchainDeposit.php`.
- Tables: none.
- DB changes: none.
- Depends on: 6.7.
- Risks: retrying POST would create duplicates; gate on 6.7.
- Solution: one HTTP wrapper used by all adapters; job `backoff()` arrays with jitter.
- Tests: sequence of 429/5xx/timeout stubs; no retry on POST.
- Milestone and acceptance: FE-M06; AT-M06-09; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.4 Circuit breaker** (PARTIALLY_IMPLEMENTED)
- Current: DB columns, non-atomic.
- Missing: atomic increment, real half-open, per-endpoint scope, only transport/5xx errors count, no write inside scopes.
- Files: `app/Models/LiquidityProvider.php:153-250`, `app/Jobs/SyncProviderStatuses.php:128-131`, `ExecuteProviderOrder.php:87`.
- Tables: `liquidity_providers`.
- DB changes: `half_open_at`, `probe_in_flight`; per-endpoint scope may need a small `provider_circuits` table (new concept) or Redis; decide with ops.
- Depends on: none.
- Risks: behavior change in which providers are routable after failures.
- Solution: fix in place incrementally; keep column names.
- Tests: concurrent failure counting; half-open single probe.
- Milestone and acceptance: FE-M06; AT-M06-09; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.5 Request/response evidence** (PARTIALLY_IMPLEMENTED)
- Current: latest response only.
- Missing: append-only exchange log (request hash, redacted request, status, latency, response, correlation id).
- Files: adapters, `app/Jobs/SyncProviderStatuses.php` (`applyStatus`), `app/Exchange/LiquidityRouter.php:230`.
- Tables: `provider_executions`, `provider_quotes`.
- DB changes: one new `provider_api_calls` table is justified: no existing table holds per-call history, and overwriting `raw_response` loses evidence.
- Depends on: 6.6.
- Risks: storage growth; add retention by archive, not delete.
- Solution: write through the HTTP wrapper from 6.3.
- Tests: two status changes keep two records.
- Milestone and acceptance: FE-M06; AT-M06-09; approval: G3 (evidence retention, Q10). See Roadmap traceability (section 11 of the Roadmap).

**6.6 Redaction** (MISSING)
- Current: none.
- Missing: Monolog processor and URL/header scrubber used for logs, Sentry and stored evidence; allowlist of stored headers.
- Files: `config/logging.php`, `config/sentry.php:83`, `app/Services/Blockchain/TatumBlockchainScanner.php:412`, SimpleSwap adapter.
- Tables: none.
- DB changes: none.
- Depends on: none.
- Risks: low.
- Solution: processor plus tests with known secret patterns; move the SimpleSwap key out of the query string if the API allows (NEEDS_VERIFICATION).
- Tests: exception message containing a key is masked.
- Milestone and acceptance: FE-M06 (with FE-QA); AT-M06-09, AT-M03-04, AT-QA-02; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.7 Idempotent provider writes** (MISSING)
- Current: create before intent.
- Missing: client reference, intent row, lookup-before-create on retry.
- Files: `app/Jobs/ProvisionDepositAddress.php`, adapters' `createExecution`.
- Tables: `provider_executions`.
- DB changes: see 5.11.
- Depends on: none.
- Risks: providers differ on support for client references (NEEDS_VERIFICATION per adapter).
- Solution: pass `client_reference` wherever the provider API accepts an external id. Where no reference is supported (capability flag false, Q33), a weaker lookup (destination address, amount, time window) produces a candidate only and a human confirms; no automatic retry. See 6.17 (INV-PROV-1).
- Tests: crash after create; retry after timeout (AT-PROV-02, AT-PROV-06).
- Milestone and acceptance: FE-M05 then FE-M06; AT-PROV-01..AT-PROV-08; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

**6.8 Webhook raw capture** (PARTIALLY_IMPLEMENTED)
- Current: providers yes, Tatum no.
- Missing: persist Tatum deliveries; store headers and source IP; no cascade from provider.
- Files: `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Http/Controllers/Api/WebhookController.php`, `database/migrations/2026_08_31_150000_create_webhook_events_table.php`.
- Tables: `webhook_events`.
- DB changes: reuse `webhook_events` (add `source`, `headers` json, `ip`); change `provider_id` FK to restrict; allow a Tatum pseudo-provider row.
- Depends on: 2.3.
- Risks: storage.
- Solution: persist first, ack, process async.
- Tests: Tatum duplicate, unknown order retained.
- Milestone and acceptance: FE-M06; AT-M06-06; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.9 Signature verification** (NEEDS_REFACTORING)
- Current: generic scheme with bugs.
- Missing: per-provider verifiers, constant-time compare, signed timestamp, secret rotation (two active secrets), no unsigned acceptance in any non-local env.
- Files: `app/Http/Middleware/VerifyProviderWebhook.php:48-152`, `app/Http/Controllers/Webhooks/TatumWebhookController.php:149-170`, `config/providers.php`.
- Tables: `liquidity_providers`.
- DB changes: none; secrets stay in env or vault.
- Depends on: none.
- Risks: wrong scheme rejects real traffic (Tatum). Verify against a recorded real delivery in a staging environment before switching; accept both schemes temporarily and log which one matched.
- Solution: fix `ltrim` with `preg_replace`; add Tatum Base64 variant; make the unsigned bypass local/testing only.
- Tests: signatures beginning with `a`, `2`, `5`, `6`; vectors from provider docs.
- Milestone and acceptance: FE-M00.1 H3 and H5, then FE-M06; AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05; approval: owner written approval of H3 and H5; G3. See Roadmap traceability (section 11 of the Roadmap).

**6.10 Timestamp / replay** (PARTIALLY_IMPLEMENTED)
- Current: unsigned header; unused window config.
- Missing: enforce window, include timestamp in signed material where the provider supports it.
- Files: `VerifyProviderWebhook.php`, `config/providers.php:157`.
- Tables: `webhook_events`.
- DB changes: none.
- Depends on: 6.9.
- Risks: providers without timestamps would all be rejected; make it per-provider.
- Solution: per-provider flag.
- Tests: stale, future, missing timestamp.
- Milestone and acceptance: FE-M06; AT-M06-05; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.11 Durable persist + dedupe** (IMPLEMENTED)
- Current: unique key; raw body.
- Missing: events without id dedupe by body hash (acceptable); document.
- Files: `app/Http/Controllers/Api/WebhookController.php:53-85`.
- Tables: `webhook_events`.
- DB changes: none.
- Depends on: none.
- Risks: low.
- Solution: keep.
- Tests: `WebhookTest` exists.
- Milestone and acceptance: FE-M06 (regression); AT-M06-05 plus the existing WebhookTest; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.12 Fast ack + async** (IMPLEMENTED)
- Current: persist, 200, dispatch.
- Missing: sweeper for `received`/`failed` rows (crash between insert and dispatch), `failed()` handler with alert.
- Files: `app/Jobs/ProcessWebhookEvent.php:38-80`, `routes/console.php`.
- Tables: `webhook_events`.
- DB changes: none.
- Depends on: none.
- Risks: low.
- Solution: scheduled sweep for rows older than N minutes.
- Tests: stale `received` row is re-dispatched.
- Milestone and acceptance: FE-M06; AT-M06-06; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.13 Authoritative status verification** (MISSING)
- Current: payload trust.
- Missing: verifier service that re-fetches the transaction or provider status through an independent channel before any money-relevant transition.
- Files: `app/Jobs/ProcessWebhookEvent.php`, `RecordBlockchainDeposit.php`, `VerifyPayout.php`, `app/Services/Blockchain/BlockchainScannerManager.php`.
- Tables: `blockchain_deposits`, `blockchain_payouts`, `provider_executions`.
- DB changes: evidence columns from 5.2 and 5.3.
- Depends on: 6.5.
- Risks: added latency and dependency on a second source.
- Solution: treat the webhook as a hint; verify; record both.
- Tests: forged webhook with no chain tx.
- Milestone and acceptance: FE-M06; AT-M06-07, AT-M06-08; approval: G3; Q8 chain data source. See Roadmap traceability (section 11 of the Roadmap).

**6.14 Ledger effects from webhooks** (MISSING)
- Current: none.
- Missing: webhook-driven state changes post journals through 2.4 with the webhook event id as idempotency key.
- Files: `ProcessWebhookEvent.php`, `OrderService.php`.
- Tables: `journal_entries`, `webhook_events`.
- DB changes: `journal_entries.source_event_id`.
- Depends on: 2.4.
- Risks: see 2.4.
- Solution: after 2.4 enforcement.
- Tests: webhook replay posts once.
- Milestone and acceptance: FE-M06 (with FE-M02); AT-M02-09, AT-M06-05; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**6.15 Webhook explorer and replay** (PARTIALLY_IMPLEMENTED)
- Current: list and retry.
- Missing: reason, permission, approval for replay of money-affecting events, replay audit.
- Files: `app/Http/Controllers/Api/Admin/WebhookEventController.php:67-81`, `frontend/app/(admin)/admin/webhooks`.
- Tables: `webhook_events`, `activity_log`.
- DB changes: `webhook_events.replayed_by`, `replay_count`.
- Depends on: 9.3.
- Risks: low.
- Solution: permission `webhooks.replay`, audit row.
- Tests: replay without permission is 403.
- Milestone and acceptance: FE-M06 (with FE-M09a); AT-M09a-02, AT-M06-05; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.16 Mock code in production path** (NEEDS_VERIFICATION)
- Current: `SandboxProvider` registered; `MarketService` demo values.
- Missing: confirmation that neither is reachable in production.
- Files: `app/Exchange/ProviderAdapterFactory.php:30`, `app/Exchange/LiquidityRouter.php:365-368`, `app/Services/MarketService.php:656-686`, `app/Http/Controllers/Api/MarketController.php:57`, `scripts/fix-providers.php`, `database/seeders/LiquidityProviderSeeder.php`.
- Tables: `liquidity_providers`.
- DB changes: none.
- Depends on: none.
- Risks: master rule 14.
- Solution: audit production flags and seed data, then guard by environment.
- Tests: sandbox adapter refuses in production (AT-M06-13).
- Milestone and acceptance: FE-M06; AT-M06-13; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**6.17 Provider execution safety, INV-PROV-1** (NEEDS_REFACTORING, new)
- Current implementation status: NEEDS_REFACTORING (code V; reproduction NEEDS_VERIFICATION). (1) Quoted orders cannot fail over: `resolveProviderForOrder` returns null for a non-routable selected provider and `ProvisionDepositAddress` returns for manual review (`ProvisionDepositAddress.php:68-75`, `LiquidityRouter.php:361`). (2) The unsafe path is the retry after an ambiguous create: `createExecution` runs before any local intent row and without a client reference (`ProvisionDepositAddress.php:90`, `ChangeNowProvider.php:215-266`), `OrderService` re-dispatches the job on any non-fatal exception (`OrderService.php:137-146`, job `$tries = 3`), and the `ProviderExecution` row is written only after success (`ProvisionDepositAddress.php:127`). A timeout after the provider created the transaction yields no local record and a second create. (3) Orders without a selected provider fall back to the first routable provider (`ProvisionDepositAddress.php:78`, `LiquidityRouter.php:366`), so a retry after the first provider's circuit breaker opens can reach a different provider while the first may hold a live execution. (4) `LiquidityRouter::executeOrder` wraps the call in `DB::transaction` (rolled back on timeout) and has no production caller found (`LiquidityRouter.php:188-250`). (5) `ExecuteProviderOrder` ignores unknown statuses (`:79-83`) and `ChangeNowProvider` maps unknown raw statuses to `pending` (`:353`). Adapters other than ChangeNOW were not read in detail: NEEDS_VERIFICATION (Q33). Audit finding: H-17.
- Target behaviour (INV-PROV-1, D-05): an unknown or ambiguous provider execution (timeout, connection reset, 5xx after send, lost or unparseable response, unknown status) is marked `unknown` and reconciled with the ORIGINAL provider by our client reference before ANY retry of the create call and before ANY routing to another provider. If the original provider cannot be queried, no automatic retry or failover happens: a `ReconciliationCase` is opened and a human with permission `provider.execution.resolve` decides. Definitive success (valid id) -> `submitted`. Definitive rejection (4xx other than 429, `ProviderFatalException`) -> `failed_definite`. Anything else -> `unknown`. From `unknown`: found at the original provider -> adopt and continue; authoritative "not found" -> `failed_safe`, after which a retry is allowed first on the SAME provider with the same `client_reference`; cannot answer -> case. Failover to another provider requires `failed_safe` or `cancelled_at_original` and, for an order that already has a customer deposit, an explicit human decision.
- Existing components to reuse: `provider_executions` (no new table, no `workflow_steps`, D-11), `ProvisionDepositAddress`, `LiquidityRouter`, adapters under `app/Exchange/Providers/*`, `LiquidityProviderInterface` (optional new method `findExecutionByClientReference`), `ExecuteProviderOrder`, `reconciliation_cases`, `OperatorAlert`.
- Required changes: S-7 intent row committed before the call; adapters pass `client_reference` where the API accepts one; `unknown` blocks a second create and any routing change (router and job refuse); `ReconcileProviderExecution` job with bounded backoff; unknown statuses map to `reconciliation_required` in every adapter; `ExecuteProviderOrder` default branch opens a case; self-requeue replaced by a sweeper with retry limits; flag `fintech.provider.reconcile_first`.
- Dependencies: FE-M05 (intent row, `unknown` state), FE-M06 (adapter lookup, reconcile job, router refusal), Q33 (per-provider lookup capability), FE-M08 (case workflow).
- Risks: R15 (a provider cannot be queried by our reference, so ambiguity needs a human). Behaviour change on the ambiguous path only: formerly an automatic retry, now a held order and a case. Guest Exchange: guest live orders use the same job; on the normal path they behave identically, and under `fintech.provider.reconcile_first` the default scope excludes `user_id IS NULL` until the owner authorizes it (GX-2, REQUIRES EXPLICIT OWNER AUTHORIZATION).
- Tests and acceptance criteria: AT-PROV-01 (intent committed before the call), AT-PROV-02 (timeout after send gives `unknown`, no second create), AT-PROV-03 (reconcile adopts by `client_reference`), **AT-PROV-04 (fault injection, timeout then failover: provider A accepts the create but replies after the client timeout; assert one execution at A, zero create calls to provider B, state `unknown` then adopted after reconcile; repeated with A's breaker open)**, AT-PROV-05 (authoritative not found gives `failed_safe`, retry on the same provider with the same reference), AT-PROV-06 (no lookup capability gives a case, no automatic retry), AT-PROV-07 (guest regression), AT-PROV-08 (unknown status never maps to `failed`, `pending` or `completed`), AT-M06-11, AT-M06-12.
- Human approval requirements: owner written approval of the invariant; G3 (security and privacy review of evidence stored); G2 for the case workflow; role with `provider.execution.resolve` named by the owner; GX-2 authorization for any guest-visible change.
- Milestone and acceptance: FE-M05 (intent, `unknown` state) and FE-M06 (reconcile before retry or failover); AT-PROV-01..AT-PROV-08, AT-M06-11..AT-M06-13; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

### M07

**7.1 Outbox write side** (PARTIALLY_IMPLEMENTED)
- Current: order events transactional; some best-effort.
- Missing: transactional writes for all money events; events for ledger, wallet, reservation, webhook, reconciliation, adjustment, config, approval.
- Files: `app/Services/OutboxEventFactory.php`, `app/Http/Controllers/Api/AuthController.php:89-170`, `WalletWithdrawalController.php:202`, `Admin/KycController.php`.
- Tables: `outbox_events`.
- DB changes: none.
- Depends on: 2.4, 4.2.
- Risks: event volume; consumers must tolerate new types.
- Solution: add events with schema version 1.0 and publish catalog.
- Tests: each money action writes one outbox row in the same transaction (rollback test).
- Milestone and acceptance: FE-M07; AT-M07-06; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**7.2 Outbox fields** (PARTIALLY_IMPLEMENTED)
- Current: JSON-only metadata.
- Missing: queryable columns.
- Files: `app/Models/OutboxEvent.php`, `database/migrations/2026_10_18_181524_create_outbox_events_table.php`, `OutboxEventFactory.php`.
- Tables: `outbox_events`.
- DB changes: add `aggregate_type`, `aggregate_id`, `schema_version`, `correlation_id`, `causation_id`, `status`, `next_attempt_at`, `failed_at`; use one id for the row and the payload.
- Depends on: none.
- Risks: consumer dedupe key change; keep `payload.event_id` equal to the row `event_id` for new rows only.
- Solution: additive migration; backfill from JSON in a separate job.
- Tests: factory sets all columns.
- Milestone and acceptance: FE-M07; AT-M07-06; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**7.3 Relay** (NEEDS_REFACTORING)
- Current: lock released before publish.
- Missing: claim with `FOR UPDATE SKIP LOCKED` held through publish or a claim token, per-message confirm tracking, success vs failure counters, ordering per aggregate.
- Files: `app/Console/Commands/PublishOutboxEvents.php:24-80`, `app/Services/OutboxPublisherService.php:107-149`, `routes/console.php:84`.
- Tables: `outbox_events`.
- DB changes: 7.2 columns.
- Depends on: 7.2.
- Risks: behavior under failure changes; test on staging with a stopped broker.
- Solution, split in two. **Hotfix H9 (FE-M00.1, no schema change):** select and publish inside one transaction with `FOR UPDATE SKIP LOCKED` (the lock is held until after publish and mark); increment `attempts` on failure only; per-row ACK/NACK handling (on a batch failure retry rows individually, so one NACK no longer fails 100); rows at the attempt cap raise one `OperatorAlert` and keep `last_error` instead of being skipped silently. No new columns, event types or status machine. **FE-M07 (complete):** the 7.2 columns, `failed` status, replay command, per-aggregate ordering, metrics. Change internals, keep the command name and schedule. Pre-count query for the owner (not run by the agent): `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`.
- Tests: two concurrent relays publish each row once (AT-H9-01, AT-M07-01); success does not increment `attempts` (AT-H9-02); capped row alerts once (AT-H9-03); mixed ACK/NACK (AT-H9-04, AT-M07-03); broker down.
- Milestone and acceptance: FE-M00.1 H9, then FE-M07; AT-H9-01..AT-H9-04, AT-M07-01..AT-M07-04; approval: owner written approval of H9; G3 reviewer for alert content (no PII). See Roadmap traceability (section 11 of the Roadmap).

**7.4 DLQ and failed state** (MISSING)
- Current: silent stop at 5.
- Missing: `failed` status, alert, requeue command.
- Files: same as 7.3.
- Tables: `outbox_events`.
- DB changes: 7.2.
- Depends on: 7.3.
- Risks: existing rows with `attempts >= 5` are stuck today; list them first.
- Solution: migration marks them `failed` without re-sending; operator decides.
- Tests: fifth failure moves to `failed` and alerts.
- Milestone and acceptance: FE-M07; AT-M07-04; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**7.5 Consumer dedupe** (PARTIALLY_IMPLEMENTED)
- Current: Python inbox.
- Missing: confirm dedupe key equals `message_id` and row id; Laravel-side consumers (none) would need the same.
- Files: `P:app/database/repositories/event_inbox_repository.py`, `P:app/messaging/handlers.py`.
- Tables: `P:event_inbox`.
- DB changes: none.
- Depends on: 7.2.
- Risks: NEEDS_VERIFICATION.
- Solution: contract test shared by both repos.
- Tests: duplicate delivery produces one investigation.
- Milestone and acceptance: FE-M07; AT-M07-02, AT-M07-06; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**7.6 Replay** (MISSING)
- Current: none.
- Missing: command to republish by id/range with audit.
- Files: new command next to `PublishOutboxEvents`.
- Tables: `outbox_events`.
- DB changes: `replayed_at`, `replay_count`.
- Depends on: 7.3.
- Risks: consumers must dedupe.
- Solution: permissioned command.
- Tests: replay republishes same `message_id`.
- Milestone and acceptance: FE-M07; AT-M07-04; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

**7.7 Outbox monitoring** (MISSING)
- Current: none.
- Missing: gauges for unpublished, oldest age, failed; alert rules.
- Files: `app/Metrics/AppMetricsCollector.php`, `.docker/monitoring/prometheus/`.
- Tables: `outbox_events`.
- DB changes: none.
- Depends on: O.2.
- Risks: low.
- Solution: add gauges and rules.
- Tests: metric collector test.
- Milestone and acceptance: FE-M07; AT-M07-04, AT-NFR-03; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**7.8 Broker durability** (NEEDS_VERIFICATION)
- Current: confirms yes; mandatory and persistence not confirmed; single node.
- Missing: verify, set `mandatory`, persistent delivery, consider quorum queue.
- Files: `app/Services/OutboxPublisherService.php`, `config/rabbitmq.php`, `docker-compose.yml:101-115`.
- Tables: none.
- DB changes: none.
- Depends on: none.
- Risks: switching queue type needs queue recreation; do not change without an approval (master rule 8).
- Solution: read code, add flags; propose quorum separately.
- Tests: unroutable message returns.
- Milestone and acceptance: FE-M07; AT-M07-02; approval: G2; Q12 (broker changes need approval). See Roadmap traceability (section 11 of the Roadmap).

### M08

**8.1 Reconciliation engine** (PARTIALLY_IMPLEMENTED)
- Current: five scopes, daily; swap recon every 5 min.
- Missing: wallet-vs-ledger parity, per-currency ledger totals vs wallet totals, tolerance in decimal, dead-man alert, tests.
- Files: `app/Services/ReconciliationService.php`, `app/Jobs/ReconcileWalletBalances.php`, `app/Services/SwapReconciliationService.php`.
- Tables: `reconciliation_runs`, `reconciliation_items`.
- DB changes: none; change `expected_value/actual_value` to decimal in a new column pair, keep strings.
- Depends on: 2.2.
- Risks: first parity run will show existing drift. Treat it as an inventory, not as an auto-fix (rule 12).
- Solution: add scope `wallet_ledger_parity`; ping a dead-man URL after each run.
- Tests: injected drift is found; run failure alerts.
- Milestone and acceptance: FE-M08; AT-M08-01, AT-M08-02, AT-M08-03, AT-M08-08; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**8.2 Cases and breaks** (PARTIALLY_IMPLEMENTED)
- Current: cases, recovery actions, single-actor resolve.
- Missing: SLA fields, assignment, checker for resolution types that post entries.
- Files: `app/Models/ReconciliationCase.php:150-162`, `Admin/ReconciliationCasesController.php`, `ReconciliationController.php`.
- Tables: `reconciliation_cases`, `reconciliation_items`.
- DB changes: `assigned_to`, `due_at`, `resolution_type`, `approval_request_id`.
- Depends on: 9.1.
- Risks: low.
- Solution: S-5 for resolutions that move money.
- Tests: resolution without approval blocked.
- Milestone and acceptance: FE-M08 (with FE-M09b); AT-M08-04, AT-M09b-01; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**8.3 External statement reconciliation** (NEEDS_VERIFICATION)
- Current: unknown.
- Missing: confirm comparison with provider balance, on-chain treasury balance, bank statements.
- Files: `ReconciliationService.php` (`provider_exposure`), `app/Models/ProviderAccount.php`.
- Tables: `provider_accounts`.
- DB changes: statement import table only if none exists (decide after reading).
- Depends on: none.
- Risks: unknown.
- Solution: read the scope code, then design. The statement tables `external_statements` and `external_statement_lines` (immutable, source file hash, per-asset tolerance) are introduced for treasury scope (12.x, chain, custodian and bank statements) and MFS settlement files (13.6); breaks become cases (INV-REC-1). Statement import rejects a modified file by hash (AT-M08-07).
- Tests: statement fixture; AT-M08-07.
- Milestone and acceptance: FE-M08 (statement tables; used by FE-M12 and FE-M13); AT-M08-07, AT-M12-06; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**8.4 Reconciliation tests** (MISSING)
- Current: one smoke test runs `ReconcileWalletBalances` and asserts `true` (`tests/Feature/BackendArchitectureJobsTest.php:154-160`). Swap reconciliation cases in `tests/Feature/SwapFailureTest.php`.
- Missing: one test per scope in `app/Services/ReconciliationService.php` (`reconcileWalletBalances:120`, `reconcileLedgerInvariant:161`, `reconcileOrderLedger:204`, `reconcileProviderExposure:252`, `reconcileWebhookEvents:314`), each with a clean fixture (no item) and a seeded break (item with the expected and actual values). Test that resolving an item changes no balance (rule 12). Test `ReconcileBlockchainDeposits` and `SwapReconciliationService`.
- Files: `app/Services/ReconciliationService.php`, `app/Jobs/ReconcileWalletBalances.php`, `app/Jobs/Blockchain/ReconcileBlockchainDeposits.php`, `app/Services/SwapReconciliationService.php`, `tests/Feature/BackendArchitectureJobsTest.php`; new `tests/Feature/Reconciliation/*`.
- Tables: `reconciliation_runs`, `reconciliation_items` (`2026_08_31_160000_create_reconciliation_tables.php`), `reconciliation_cases`, `recovery_actions`, `wallets`, `wallet_transactions`, `journal_entries`, `ledger_postings`.
- DB changes: none.
- Depends on: none for the current scopes; the wallet-versus-ledger parity scope (8.1) gets its tests when it is added.
- Risks: `DatabaseTransactions` in `tests/TestCase.php` is fine here (no concurrency); fixtures that bypass `WalletLedgerService` must be explicit so a test does not hide the bug it checks for.
- Solution: factory-built fixtures per scope; assert item count, `expected_value`, `actual_value` and run status.
- Tests: this entry (also T.6).
- Milestone and acceptance: FE-M08; AT-M08-01..AT-M08-08; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

### M09

**9.1 Maker-checker** (MISSING)
- Current: none.
- Missing: S-5, thresholds, expiry, checker != maker, payload-hash binding so the approved payload is what runs.
- Files: new; first consumers `Admin/WalletController.php::adjust`, `Admin/WithdrawRequestController.php`, `Admin/RecoveryActionsController.php`, `Admin/ReconciliationCasesController.php`, `Admin/RoleController.php`, `Admin/NetworkController.php:143-147`.
- Tables: none existing (new `approval_requests`).
- DB changes: S-5.
- Depends on: 9.3.
- Risks: workflow friction; an emergency path is 9.13. API behavior change for guarded endpoints (202 + approval id).
- Solution: opt-in per action through config with thresholds; start log-only (record would-require-approval), then enforce.
- Tests: maker cannot approve own; payload tampering rejected; expiry.
- Milestone and acceptance: FE-M09b; AT-M09b-01..AT-M09b-04, AT-M09b-06; approval: G1, G3; Q5. See Roadmap traceability (section 11 of the Roadmap).

**9.2 Segregation of duties** (MISSING)
- Current: none.
- Missing: rules matrix (requester, approver, processor, completer distinct).
- Files: `Admin/WithdrawRequestController.php`.
- Tables: `withdraw_requests`.
- DB changes: `processed_by`, `completed_by`, `rejected_by`.
- Depends on: 9.1.
- Risks: small admin teams cannot satisfy it; configurable.
- Solution: enforce in the transition table.
- Tests: same user for two steps rejected.
- Milestone and acceptance: FE-M09b; AT-M09b-08; approval: G1, G3; Q5. See Roadmap traceability (section 11 of the Roadmap).

**9.3 Fine-grained permissions** (MISSING)
- Current: flat gate; seeded permissions unused.
- Missing: route-level `permission:` middleware or Policies; remove `is_admin` bypass after migration.
- Files: `routes/api.php:272-512`, `app/Http/Middleware/EnsureUserIsAdmin.php`, `database/seeders/DatabaseSeeder.php:25-44`, `app/Http/Controllers/Api/Admin/RoleController.php`.
- Tables: Spatie tables (`roles`, `permissions`, `model_has_roles`, ...).
- DB changes: none (seed data only).
- Depends on: none.
- Risks: locking out current admins. Migrate by giving every existing admin all permissions, enforce, then narrow per person.
- Solution: **FE-M09a minimum control, mandatory before any new financial operation (INV-GATE-1, D-04).** Reuse `spatie/laravel-permission`. Permission names `<domain>.<action>`; the minimum set is listed in the Roadmap (FE-M09a) and includes `wallet.adjust.request`, `withdrawal.approve/process/complete/reject`, `deposit.confirm`, `exchange.approve`, `order.force_complete`, `reconciliation.resolve`, `provider.execution.resolve`, `asset.configure`, `role.manage`, `audit.read`, `internal.read`, `findings.create`. A generated `route -> permission` table; `can:` middleware on every `/admin/*` route; unclassified routes DENY by default; the flat `admin` gate stays as the outer layer. Shadow mode (log would-deny) for two weeks before `fintech.governance.enforce` turns on. Existing admins are mapped by an owner-approved mapping, never automatically to Super Admin. Boot check refuses any financial-operation flag set to `true` while `fintech.governance.enforce` is false.
- Tests: route-list test asserts every `/admin/*` route has a permission and unclassified routes fail (AT-M09a-02); non-admin gets 403 (AT-M09a-03); shadow mode (AT-M09a-10); gate (AT-GATE-01, AT-GATE-02, AT-M09a-12); no lockout (AT-M09a-13).
- Milestone and acceptance: FE-M09a (mandatory gate, INV-GATE-1); AT-M09a-02, AT-M09a-03, AT-M09a-10, AT-M09a-12, AT-M09a-13, AT-GATE-01, AT-GATE-02; approval: G3; owner written sign-off of the role-to-person mapping. See Roadmap traceability (section 11 of the Roadmap).

**9.4-9.12 Roles** (see row statuses; shared entry)
- Current: `admin`, `customer` seeded; `super-admin` string accepted by the gate; service token for AGIO.
- Missing: roles Super Admin, Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor (read-only), Support Operator, Service Account with a dedicated principal and expiry.
- Files: `database/seeders/DatabaseSeeder.php`, `app/Http/Controllers/Api/Admin/RoleController.php:35-60`, `app/Http/Middleware/VerifyInternalServiceToken.php`, `config/sanctum.php`.
- Tables: Spatie tables, `personal_access_tokens`.
- DB changes: none for roles; service principal marker column `users.is_service` or a `service_accounts` table (decide; prefer column to avoid a duplicate concept).
- Depends on: 9.3.
- Risks: role design needs the business owner's sign-off on the permission matrix.
- Solution: seed roles through a migration-safe seeder that is idempotent (additive, none removed). **Auditor (FE-M09a minimum):** only `*.view`, `audit.read`, `ledger.view`, `report.view`, `compliance.view`; a middleware denies every non-safe HTTP method for a user whose only admin role is Auditor; PII is masked unless the owner approves otherwise (G3); no access to Horizon, secrets, webhook retry or KYC document downloads; Auditor access is itself logged. **Service Account (AGIO):** a dedicated non-user principal (or a `users` row with no role) holding only `internal.read` and `findings.create`, expiring token, ability enforced by middleware (INV-AGIO-1, 11.24). Roles beyond this minimal set are completed in FE-M09b.
- Tests: per role, allowed and denied route sets; Auditor cannot write, PII masked, access logged (AT-M09a-04); AGIO identity limited and token expiry enforced (AT-M09a-11).
- Milestone and acceptance: FE-M09a (minimal set), completed in FE-M09b; AT-M09a-01, AT-M09a-04, AT-M09a-11; approval: G3; owner mapping of roles to people. See Roadmap traceability (section 11 of the Roadmap).

**9.13 Break-glass** (MISSING)
- Current: none.
- Missing: time-boxed elevated role, mandatory reason, alert, post-use review.
- Files: new.
- Tables: Spatie tables, `activity_log`.
- DB changes: temporary role assignment with `expires_at` (add column to `model_has_roles` pivot is a package table; use a small `break_glass_grants` table, new concept).
- Depends on: 9.3, 3.1.
- Risks: abuse; every use pages the owners.
- Solution: implement after 9.1.
- Tests: expiry; alert on grant.
- Milestone and acceptance: FE-M09b; AT-M09b-05; approval: G1, G3. See Roadmap traceability (section 11 of the Roadmap).

**9.14 Permission history** (MISSING)
- Current: none.
- Missing: audit rows for grant and revoke.
- Files: `RoleController.php`, `DatabaseSeeder.php`.
- Tables: `activity_log`.
- DB changes: none.
- Depends on: 3.1.
- Risks: low.
- Solution: observer on role assignment events.
- Tests: grant writes audit row.
- Milestone and acceptance: FE-M09b (minimal logging already in FE-M09a); AT-M09a-09; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**9.15 Step-up auth** (PARTIALLY_IMPLEMENTED, changed from NEEDS_VERIFICATION)
- Current: user 2FA exists (`app/Services/Security/TwoFactor/{TotpService,TwoFactorService,TwoFactorChallengeService,RecoveryCodeService}.php`, `UserTwoFactor`, routes `auth/2fa/*`). `POST auth/2fa/challenge` (`TwoFactorController.php:275-310`) verifies a TOTP with replay protection and returns `verified_at`, stores no freshness marker, and nothing consumes it: no admin route requires a fresh challenge. Tests: `tests/Feature/TwoFactor/*` (not run). The `.agents/tasks/2fa-task` state is stale (`task.json` says `pending`, `features/FEAT-001..004.json` say `completed`). Two parallel TwoFactor service classes exist (`app/Services/TwoFactorService.php`, `app/Services/Security/TwoFactor/TwoFactorService.php`) plus `ProfileController` 2FA routes: which is live is NEEDS_VERIFICATION.
- Missing: server-side freshness marker, `step-up` middleware, enforced admin enrolment, unification of the duplicate services.
- Files: `app/Services/Security/TwoFactor/*`, `app/Http/Controllers/Api/TwoFactorController.php`, `routes/api.php:168-184,193-195`.
- Tables: `user_two_factors` (existing), none new.
- DB changes: none; the freshness marker is bound to the Sanctum token id with a TTL (proposed 5 minutes, Q5), stored in cache or a column on the token record (decide in M09a).
- Depends on: 9.3.
- Risks: friction on bulk actions (R14); TOTP clock drift; admin lockout if enrolment is enforced before accounts are enrolled. Shadow period first.
- Solution: **FE-M09a minimum control.** The `step-up` middleware returns 403 `STEP_UP_REQUIRED` when the marker is absent or stale. Applied to: wallet adjust, withdrawal approve/process/complete/reject and bulk, deposit confirm and bulk, exchange approve/complete, force-complete and recovery actions, reconciliation resolve, role and permission changes, admin creation, provider/asset/currency/network configuration, webhook retry. Admins without 2FA enrolment are refused on those routes.
- Tests: AT-M09a-05 (no fresh challenge returns 403 `STEP_UP_REQUIRED`), AT-M09a-06 (stale challenge rejected), AT-M09a-07 (fresh challenge allows once per TTL; replayed TOTP step refused), AT-M09a-08 (non-enrolled admin refused).
- Milestone and acceptance: FE-M09a; AT-M09a-05, AT-M09a-06, AT-M09a-07, AT-M09a-08; approval: G3; Q5 for the TTL. See Roadmap traceability (section 11 of the Roadmap).

### M10

**10.1 Finance dashboard** (PARTIALLY_IMPLEMENTED)
- Current: dashboard, reports, operations.
- Missing: fee revenue, treasury, FX, exposure; string money.
- Files: `frontend/app/(admin)/admin/dashboard`, `reports`, `Admin/DashboardController.php`, `Admin/ReportController.php`.
- Tables: `orders`, `journal_entries`, `ledger_postings`.
- DB changes: none.
- Depends on: 2.4, 1.11.
- Risks: numbers from wallets and from the ledger can disagree until parity holds.
- Solution: read from the ledger when 2.2 stage 2 is reached; label the source on screen.
- Tests: jest for formatting; API contract tests.
- Milestone and acceptance: FE-M10; AT-M10-01, AT-M10-06; approval: owner approval of dashboard scope. See Roadmap traceability (section 11 of the Roadmap).

**10.2 Ledger dashboard** (MISSING)
- Current: none.
- Missing: journal browser, account balances, trial balance, hash-chain status.
- Files: new page under `frontend/app/(admin)/admin/`; new read endpoints.
- Tables: `journal_entries`, `ledger_postings`, `ledger_accounts`.
- DB changes: none.
- Depends on: 2.7, 9.3.
- Risks: read load; use the read replica carefully (sticky reads, lag NEEDS_VERIFICATION).
- Solution: paginated read-only endpoints under the Auditor permission.
- Tests: pagination, permission.
- Milestone and acceptance: FE-M10; AT-M10-06, AT-M10-04; approval: owner; G3 for PII masking. See Roadmap traceability (section 11 of the Roadmap).

**10.3 Wallet dashboard** (PARTIALLY_IMPLEMENTED)
- Current: wallets page.
- Missing: reserved and available, holds list, drift indicator.
- Files: `frontend/app/(admin)/admin/wallets`, `Admin/WalletController.php`.
- Tables: `wallets`, `balance_holds`.
- DB changes: none.
- Depends on: 4.1, 4.2.
- Risks: low.
- Solution: extend.
- Tests: jest and API.
- Milestone and acceptance: FE-M10; AT-M10-04, AT-M10-06; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**10.4 Reconciliation dashboard** (PARTIALLY_IMPLEMENTED)
- Current: pages exist.
- Missing: parity scope, run history, aging, dead-man status; contents NEEDS_VERIFICATION.
- Files: `frontend/app/(admin)/admin/reconciliation`, `recovery-actions`.
- Tables: `reconciliation_*`, `recovery_actions`.
- DB changes: none.
- Depends on: 8.1.
- Risks: low.
- Solution: extend after 8.1.
- Tests: jest.
- Milestone and acceptance: FE-M10; AT-M10-06; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**10.5 Governance dashboard** (MISSING)
- Current: `roles` only; one nav list.
- Missing: approvals inbox, role history, break-glass log, permission-aware navigation.
- Files: `frontend/app/(admin)/layout.tsx:119`, `frontend/middleware.ts`.
- Tables: `approval_requests`, `activity_log`.
- DB changes: none beyond S-5.
- Depends on: 9.1, 9.3.
- Risks: UI role checks are advisory; the backend is the gate.
- Solution: nav filtered by permissions returned from the profile endpoint.
- Tests: jest for nav; backend remains the authority.
- Milestone and acceptance: FE-M10; AT-M10-03, AT-M10-04, AT-M10-05; approval: owner; G3. See Roadmap traceability (section 11 of the Roadmap).

### M11

**11.1 Evidence feeds** (PARTIALLY_IMPLEMENTED)
- Current: 20 GET routes.
- Missing: feeds for wallet movements, reservations, webhooks, reconciliation runs, global duplicate scans, treasury, approvals, adjustments, config history; field allowlists; pagination; contract tests.
- Files: `routes/api.php:491-516`, `InternalInvestigationController.php`, `VerifyInternalServiceToken.php`.
- Tables: all feed sources.
- DB changes: none.
- Depends on: 2.4, 4.2, 9.1, 7.1.
- Risks: PII leakage via raw models; data-sharing decision for the external LLM.
- Solution: API resources with explicit fields; keep GET-only; add cursor pagination; Laravel runs scheduled invariant scans and AGIO consumes the results as evidence.
- Tests: contract tests shared by both repos; token without ability rejected.
- Milestone and acceptance: FE-M11; AT-M11-05, AT-M11-06; approval: G3; Q10. See Roadmap traceability (section 11 of the Roadmap).

**11.2-11.17 Detection rules** (shared entry for rule rows; per-rule needs listed)
- Current: five analyzers, per-order.
- Missing: per rule, with its data source: 11.2 global journal imbalance scan feed; 11.3 duplicate postings by `(reference_type, reference_id, type)` (needs 2.2 unique key); 11.4 duplicate provider execution ids across orders; 11.5 duplicate webhook events (feed from `webhook_events`); 11.6 missing journal for withdrawals, deposits, fees, refunds; 11.7 wallet vs ledger projection per wallet; 11.8 negative balance on wallets and ledger accounts; 11.9 holds past expiry or without owner (needs 4.2); 11.10 sweeper over orders in intermediate states; 11.11 compare stored provider status with a fresh provider call; 11.12 compare deposit asset and network to the order (needs 5.2 columns); 11.13 settlement age against SLA; 11.14 adjustments without approval (needs 9.1); 11.15 maker equals checker (needs 9.1); 11.16 settings, provider, asset-network changes (needs events 7.1); 11.17 treasury balance movements without a journal or order (needs treasury feed).
- Files: `P:app/investigation/rules/*.py`, `P:app/investigation/evidence_collector.py`, `InternalInvestigationController.php`.
- Tables: `P:evidence_records`, `P:investigation_findings`; Laravel sources above.
- DB changes: Laravel none; Python add `subject_id` to findings for dedup.
- Depends on: 11.1, 11.18.
- Risks: thresholds are hard-coded constants; rules without data produce false negatives that look like a clean result.
- Solution: each rule reads from a scheduled Laravel scan result (global) and from per-order evidence (local); thresholds from config; every rule has a fixture test with a true positive and a true negative.
- Tests: `P:tests/test_rule_engine.py` additions per rule; no rule is considered live until its data feed exists.
- Milestone and acceptance: FE-M11 (each rule only after its data feed exists); AT-M11-01, AT-M11-04; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**11.18 Fail-closed engine and dedup** (NEEDS_REFACTORING)
- Current: exceptions swallowed; dedup by code.
- Missing: analyzer failure marks investigation `analysis_failed`; dedup by `(code, subject_id)`.
- Files: `P:app/investigation/rules/engine.py:110-155`, `P:app/investigation/orchestrator.py:129`.
- Tables: `P:investigation_findings`, `P:investigations`.
- DB changes: add `subject_id` and a status value (Alembic migration).
- Depends on: none.
- Risks: investigations that previously "completed" with errors will now show as failed; a visible change in the Python admin API. Alternative: keep the status but add a `degraded` flag.
- Solution: implement with the flag first.
- Tests: raising analyzer; two imbalanced journals produce two findings.
- Milestone and acceptance: FE-M11; AT-M11-02, AT-M11-03; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**11.19 Write-back and reviewer identity** (MISSING)
- Current: local feedback; shared key. No Laravel route accepts findings.
- Missing: findings surfaced to Laravel cases through ONE narrow ingest endpoint that can only insert a `reconciliation_cases` row of type `agio_finding` with evidence hashes (Laravel recomputes the hashes), with idempotency; per-user admin auth on the Python side.
- Files: `P:app/api/dependencies.py:37-63`, `P:app/api/v1/investigations.py`, Laravel `reconciliation_cases`, `routes/api.php:493-516`.
- Tables: `reconciliation_cases`, `P:investigation_feedback`.
- DB changes: `reconciliation_cases.source`, `external_ref`, type `agio_finding`.
- Depends on: 9.12 (service identity), 11.24 (INV-AGIO-1), 8.2.
- Risks: the ingest endpoint is the only write path from AGIO to Laravel; it must not be able to touch any financial record. A compromised AGIO credential can create noise cases (rate limit and de-duplicate). This replaces the earlier "polling alternative" option: the narrow ingest is the decided design (INV-AGIO-1); polling is not needed.
- Solution: the ingest endpoint is part of the INV-AGIO-1 enforcement stack (see 11.24). A compliance or reconciliation operator triages the case; AGIO never decides, closes or files.
- Tests: duplicate finding creates one case; ingest rejects any attempt to change balances, post journals, approve or edit other records with 403 or 422 (AT-M11-09); evidence hashes verified on ingest and on read (AT-M11-08); `agio_finding` case enters the compliance queue and AGIO cannot close it (AT-M14-08).
- Milestone and acceptance: FE-M11 (ingest) with FE-M09a (identity); AT-M11-08, AT-M11-09, AT-M09a-11; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**11.20 LLM non-authoritative** (IMPLEMENTED)
- Current: disabled by default; findings only from rules; sanitizer.
- Missing: nothing blocking while disabled.
- Files: `P:app/intelligence/llm/*`, `P:app/core/config.py`.
- Tables: `P:investigation_reports`.
- DB changes: none.
- Depends on: none.
- Risks: see 11.21.
- Solution: keep disabled until 11.21.
- Tests: `P:tests/test_llm.py` exists (not run).
- Milestone and acceptance: FE-M11 (regression only; stays disabled until 11.21); AT-M11-01; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

**11.21 RAG reports** (MISSING)
- Current: none; ungrounded facts are kept; sanitizer misses addresses and email.
- Missing: retrieval (only if justified; the master list asks for it, no new vector store without approval, rule 8; pgvector inside the existing Postgres is the lowest-footprint option), fact grounding, numeric cross-check, PII and address redaction, default report version shown to reviewers is the deterministic one.
- Files: `P:app/intelligence/llm/explainer.py:177-201`, `prompt_builder.py:28-170`, `P:app/api/v1/investigations.py:278-300`.
- Tables: `P:investigation_reports`.
- DB changes: Python side only.
- Depends on: 11.20, data-sharing approval.
- Risks: leakage to an external model; hallucinated amounts.
- Solution: grounding validator drops or flags ungrounded statements; verify numbers against evidence.
- Tests: ungrounded statement flagged; injected amount rejected.
- Milestone and acceptance: FE-M11; AT-M11-01 (grounding tests added with the feature); approval: G3; Q10 data sharing. See Roadmap traceability (section 11 of the Roadmap).

**11.22 Evidence retention** (NEEDS_REFACTORING)
- Current: hard delete at 90 days.
- Missing: archive to append-only storage; verify hashes.
- Files: `P:app/workers/retention.py:99-156`, `P:app/investigation/evidence_collector.py:86-89`.
- Tables: `P:evidence_records`, `P:investigations`.
- DB changes: `archived_at`; archive table or export.
- Depends on: policy decision.
- Risks: storage vs retention policy; Laravel remains the primary store only if it keeps source rows.
- Solution: change delete to archive after the decision.
- Tests: hash re-verification test.
- Milestone and acceptance: FE-M11 (with FE-M14); AT-M11-08, AT-M14-06; approval: G3, G4; Q10. See Roadmap traceability (section 11 of the Roadmap).

**11.23 "AGIO Sentinel"** (NEEDS_VERIFICATION)
- Current: no component by that name.
- Missing: owner confirmation of what it refers to.
- Files: n/a.
- Tables: n/a.
- DB changes: none.
- Depends on: owner.
- Risks: duplicating an existing capability under another name (rule 2).
- Solution: ask (Q1); until then treat `agio-investigation` plus the Laravel internal API as the AGIO integration.
- Tests: none.
- Milestone and acceptance: FE-M11 (owner answer Q1); none until Q1 is answered; approval: owner (Q1). See Roadmap traceability (section 11 of the Roadmap).

**11.24 AGIO non-authoritative enforcement, INV-AGIO-1** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. Laravel exposes 20 GET routes under `internal/investigation/v1` with middleware `auth.internal` (`routes/api.php:493-516`); `InternalInvestigationController` has no `create/update/delete/save` calls (V). Python uses GET calls only; its own POST routes write only to its own database (V `P:app/api/v1/investigations.py:312,370`). Python has `investigation_database_url` (its own PostgreSQL), `rabbitmq_url`, `laravel_service_token` and a static `admin_api_key`; no Laravel database URL exists in its config (V `P:app/core/config.py:27`). Not enforced: the credential is a Sanctum token on a normal `users` row (`service-investigation@internal.agio`), the token ability `service:internal` is checked only by `VerifyInternalServiceToken`, abilities are not enforced on ordinary `auth:sanctum` routes and expiry is not checked (V `app/Http/Middleware/VerifyInternalServiceToken.php`, `app/Console/Commands/IssueInternalServiceToken.php:17-28`). The user has no admin flag or role, so the `admin` middleware still returns 403. Whether the token reaches ordinary user routes, and the broker permissions of the AGIO user: NEEDS_VERIFICATION. Audit finding: M-22.
- Target behaviour (INV-AGIO-1, D-03): AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions (and changes no other financial record). Five enforcement layers, all required: (1) no Laravel DB credential or role for AGIO; (2) the only Laravel interface is the GET-only internal API plus ONE ingest endpoint that can only insert an `agio_finding` case with evidence hashes; (3) a dedicated non-user principal with only `internal.read` and `findings.create`, an expiring token, ability enforced by middleware, no `approval.*`, `adjustment.*`, `ledger.*` or `wallet.*` permission; (4) the AGIO RabbitMQ user is consume-only on `agio.investigation`; (5) tests: every route reachable with the AGIO credential is GET or the ingest route, a negative test per write route family returns 403, and the Python repository contains no Laravel write client (static test, CI contract test in both repos).
- Existing components to reuse: `VerifyInternalServiceToken`, `IssueInternalServiceToken`, the internal GET route group, `reconciliation_cases`, spatie permissions (M09a), Python `RuleEngine` and its GET-only client.
- Required changes: service identity and token expiry (FE-M09a); ability middleware on every route the credential can reach; ingest endpoint and evidence-hash verification (FE-M11); route-introspection test; static no-write-client test; broker permission review (NEEDS_VERIFICATION).
- Dependencies: 9.3, 9.12, 8.2, 11.19, 7.7.
- Risks: noise cases from a compromised credential; the ingest endpoint becoming a general write API (blocked by test AT-M11-09); AGIO evidence retention (11.22).
- Tests and acceptance criteria: AT-M09a-11 (AGIO identity holds only `internal.read` and `findings.create`; every other permission and every write route returns 403; expiry enforced), AT-M11-07 (route introspection and static no-write-client test), AT-M11-09 (ingest can only insert an `agio_finding` case), AT-M11-08, AT-M14-08.
- Human approval requirements: owner written approval of the invariant; G3 (security and privacy review) for the identity and ingest design; Q1 answer for what "AGIO Sentinel" means; Q10 for PII sent to AGIO.
- Milestone and acceptance: FE-M09a (identity) and FE-M11 (ingest, tests); AT-M09a-11, AT-M11-07, AT-M11-09; approval: G3. See Roadmap traceability (section 11 of the Roadmap).

### M12 Treasury and custody

**12.1 Customer liabilities by asset** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. The `customer_liability` account type exists and `wallets` plus `wallet_transactions` are the customer sub-ledger and authority today (V `database/migrations/2026_08_31_140000_create_ledger_tables.php:31-62`; `app/Services/WalletLedgerService.php:74-83`, I). No control-account parity check and no proof-of-reserves check.
- Target behaviour: customer liability per canonical asset is always covered by treasury plus provider-held assets plus recorded in-transit, as a MONITORED proof-of-reserves check. A shortfall opens a case and raises an alert. It never auto-corrects (INV-REC-1). Wallet totals per asset equal the `customer_liability` control account, checked daily (sub-ledger to GL control).
- Existing components to reuse: `ledger_accounts` (`customer_liability`), `LedgerService::verifyGlobalBalance`, `ReconciliationService`, `reconciliation_*`, `OperatorAlert`.
- Required changes: control account per asset; scheduled parity scope; proof-of-reserves scope reading 12.2-12.5; dead-man switch.
- Dependencies: 2.2, 2.4, 1.12, 1.13, 8.1, 12.2-12.5.
- Risks: first run shows existing drift (inventory, not an auto-fix); the legacy pooled USDT bucket is the only named exception to per-asset fungibility (1.13). Custody status of the business is a legal question (Q2, Q17): this document asserts nothing.
- Tests and acceptance criteria: AT-M12-02 (seeded shortfall opens a case and corrects nothing), AT-M12-05 (wallet totals per asset equal the control account).
- Human approval requirements: G1 (policy), G2 (independent ledger and custody review); Finance Admin owns the check; accountant review (Q32).
- Milestone and acceptance: FE-M12; AT-M12-02, AT-M12-05; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**12.2 Treasury wallet inventory and custody policy** (MISSING, new)
- Current implementation status: MISSING. The only wallet-address table holds customer deposit addresses (V `database/migrations/2026_08_27_161622_create_wallet_addresses_table.php`, `2026_08_31_100001_add_network_to_wallet_addresses.php`). No registry of hot, warm or cold wallets, custodians, signer policy or limits. Key custody (who holds keys, signing policy, third-party custodian) is not in code: NEEDS_VERIFICATION (Q31).
- Target behaviour: a registry `treasury_accounts` (kind `hot/warm/cold`, network, address, custodian, signer policy, one ledger account per asset, `platform_treasury`). Every movement is a journal entry linked to a reference, an on-chain hash and an approval. Hot-to-cold and cold-to-hot sweeps need maker-checker (M09b). The chain balance is read from an independent source (Q8) and compared with the ledger.
- Existing components to reuse: `ledger_accounts` (`platform_treasury`), `LedgerAccount::findOrCreateFor`, `TatumBlockchainScanner` (with M06 fixes), `wallet_addresses` (unchanged), `reconciliation_*`.
- Required changes: new table `treasury_accounts` (S-8); chain-balance scope; sweep workflow through maker-checker; treasury feed for AGIO (11.17).
- Dependencies: 2.4, 8.1, 9.1 (M09b), Q2, Q31, Q8; 1.12.
- Risks: R17 (custody facts differ from assumptions). The design assumes nothing about key custody. Treasury transfers are a new financial operation (INV-GATE-1, flag `fintech.treasury.enabled`). Guest Exchange: guest orders are non-custodial and unaffected.
- Tests and acceptance criteria: AT-M12-01 (constraints: kind, network, one ledger account each), AT-M12-03 (sweep posts through maker-checker with a linked journal), AT-M12-06 (chain and bank statement imports match ledger movements), AT-M12-08 (guest regression).
- Human approval requirements: owner written approval; G1, G2 and G4 where licensing applies (Q17, Q31); named Treasury Operator and Finance Admin approvers.
- Milestone and acceptance: FE-M12; AT-M12-01, AT-M12-03, AT-M12-06, AT-M12-08; approval: G1, G2, G4. See Roadmap traceability (section 11 of the Roadmap).

**12.3 Provider (prefunded) balances** (NEEDS_VERIFICATION, new)
- Current implementation status: NEEDS_VERIFICATION. `provider_accounts` exists with `current_balance`; no writer was found (I). The `provider_exposure` reconciliation scope exists and what it compares is not confirmed (`ReconciliationService.php`, not read in this revision).
- Target behaviour: provider balances are recorded in `provider_receivable` or `provider_payable` accounts per asset and reconciled to a provider balance API or statement. A difference opens a case.
- Existing components to reuse: `provider_accounts`, `ProviderAccount` model, `provider_receivable`/`provider_payable` types, `ReconciliationService::reconcileProviderExposure`.
- Required changes: find the writers of `provider_accounts.current_balance` first (NEEDS_VERIFICATION); provider balance fetch through the M06 HTTP wrapper; statement import (8.3).
- Dependencies: 5.9, 8.3, 6.5.
- Risks: unknown writers; provider APIs may not expose balances (Q3).
- Tests and acceptance criteria: AT-M12-06 (matching), AT-M08-01.
- Human approval requirements: G1, G2; Treasury Operator ownership; Q3 for arrangements.
- Milestone and acceptance: FE-M12; AT-M12-06, AT-M08-01; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**12.4 Bank and MFS settlement account balances** (MISSING, new)
- Current implementation status: MISSING. No model for bank or MFS balances (V grep, no match in `app/` or `database/` beyond the static payment-method rows in 13.1).
- Target behaviour: `treasury_accounts` kind `bank` or `mfs` with a `bank_mfs_clearing` ledger account per account, reconciled against imported statement lines (`external_statements`, `external_statement_lines`).
- Existing components to reuse: `ledger_accounts`, `reconciliation_*`, `payment_methods` (read-only reference).
- Required changes: new account type `bank_mfs_clearing` (proposal, needs accountant review, G1); statement import; matching rules per account.
- Dependencies: 12.2, 8.3, 13.6, Q3, Q32.
- Risks: statement formats unknown (Q3). GX-3 (REQUIRES EXPLICIT OWNER AUTHORIZATION) forbids changing `payment_methods` or `exchange_requests`.
- Tests and acceptance criteria: AT-M12-06, AT-M08-07 (modified file rejected by hash).
- Human approval requirements: G1, G2; accountant review of the chart-of-accounts mapping (Q32).
- Milestone and acceptance: FE-M12; AT-M12-06, AT-M08-07; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**12.5 Funds in transit and settlement receivable/payable** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. Account types `provider_receivable` and `provider_payable` exist (V migration `2026_08_31_140000_create_ledger_tables.php`). No `funds_in_transit` type. Swap ledger legs are swallowed on failure (I, `OrderService.php:260-263,422-425`).
- Target behaviour: value sent but not confirmed at the destination (sweeps, payouts, MFS float transfers) sits in `funds_in_transit`: Dr `funds_in_transit`, Cr source at send; Dr destination, Cr `funds_in_transit` at confirmation. Items older than the SLA open a case. Settlement receivables and payables are recorded per provider and MFS operator and matched to settlement statements.
- Existing components to reuse: `ledger_accounts`, `LedgerService::post`, `reverse`, `reconciliation_cases`.
- Required changes: new account type `funds_in_transit` (proposal, G1); aging job; settlement records tied to journals; fix swallowed swap legs first (2.4).
- Dependencies: 2.4, 5.9, 12.2, 12.4.
- Risks: turning on swap legs changes ledger totals for the first time (see 2.4).
- Tests and acceptance criteria: AT-M12-04 (in-transit older than SLA opens a case), AT-M12-03.
- Human approval requirements: G1 (SLA and posting design), G2.
- Milestone and acceptance: FE-M12; AT-M12-03, AT-M12-04; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**12.6 Suspense and unmatched-funds handling** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. The `suspense` account type and `LedgerService::suspenseAccount` exist (V `app/Services/LedgerService.php:217-269`). A late deposit to a cancelled order is dropped (finding M-11), and no unmatched-deposit evidence table exists.
- Target behaviour: unmatched or unexplained funds are parked in `suspense` per asset (Dr treasury, Cr `suspense`) with an `unmatched_deposits` evidence row, aged, alerted, and closed only by an approved journal. Maximum age SLA per owner.
- Existing components to reuse: `suspense` account, `reconciliation_cases`, `OperatorAlert`, `blockchain_deposits`.
- Required changes: new table `unmatched_deposits` (D-11, shared with M06); aging alert; closure workflow through maker-checker.
- Dependencies: 5.2, 6.13, 9.1, 2.4.
- Risks: closure of suspense is a money-moving adjustment (new financial operation, INV-GATE-1).
- Tests and acceptance criteria: AT-M12-07 (suspense items age and alert), AT-M06-03 (late deposit stored in `unmatched_deposits`).
- Human approval requirements: G1 (SLA and closure policy), G2; Reconciliation Operator proposes, Finance closes.
- Milestone and acceptance: FE-M12; AT-M12-07, AT-M06-03; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

### M13 BDT/MFS settlement

Context for every M13 entry: which MFS providers are integrated, directly or through an aggregator, is Q24; until answered every adapter name is a placeholder (NEEDS_VERIFICATION). Settlement cycle, fees, reversal and chargeback liability are Q25. The existing manual proof-upload flow stays and is not changed (GX-3). New tables only: `mfs_transactions`, `mfs_events`.

**13.1 MFS provider adapters** (MISSING, new)
- Current implementation status: MISSING. No API integration for bKash, Nagad or Rocket. bKash and Nagad exist only as static merchant numbers (values not reproduced) and enums; Rocket is not referenced (V `database/seeders/DatabaseSeeder.php:56-70`, `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php`, `2026_08_06_141240_create_subscription_orders_table.php`, `app/Http/Controllers/Api/SubscriptionOrderController.php:33-47`).
- Target behaviour: `MfsProviderInterface` (collect, payout, status by our reference, refund, statement fetch) with one adapter per provider or aggregator, modelled on `LiquidityProviderInterface` and `ProviderAdapterFactory`. HTTP timeouts and breaker follow M06. Credentials in environment only.
- Existing components to reuse: `app/Contracts/LiquidityProviderInterface.php` (pattern), `ProviderAdapterFactory`, the M06 HTTP wrapper, `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`.
- Required changes: new code under `app/Domain/Settlement/Mfs/`; no change to `Exchange/Providers/*`; sandbox adapter refused in production.
- Dependencies: Q24, Q25, 6.1-6.6, 5.1.
- Risks: R18 (provider terms or APIs not available). Provider contracts and licensing are legal matters (G4).
- Tests and acceptance criteria: AT-M13-01 (adapter contract tests with recorded fixtures), AT-M13-10 (guest regression).
- Human approval requirements: owner written approval; G1, G2, G3, G4; Q24 answer.
- Milestone and acceptance: FE-M13; AT-M13-01, AT-M13-10; approval: G1, G2, G3, G4. See Roadmap traceability (section 11 of the Roadmap).

**13.2 Transaction references for MFS payments** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. `exchange_requests.transaction_reference` is a nullable string with no unique index (V `database/migrations/2026_08_15_000000_add_transaction_fields_to_exchange_requests.php:15`). `transaction_ref` is fillable on `ExchangeRequest` with no creating migration found: NEEDS_VERIFICATION (possible dead attribute).
- Target behaviour: our `client_reference` (UUID) per attempt; the provider id stored as `provider_trx_id`; unique `(provider, provider_trx_id)` and unique `(provider, client_reference)`. A user-supplied TrxID is evidence to match, never a credit (Q16: credit only from the verified amount).
- Existing components to reuse: pattern of `provider_executions.client_reference` (S-7); `webhook_events`.
- Required changes: new `mfs_transactions` table with the unique keys; the legacy columns on `exchange_requests` are not changed (GX-3).
- Dependencies: 13.1, Q16, Q24.
- Risks: duplicate TrxIDs from users in the manual flow remain possible until the new flow is used.
- Tests and acceptance criteria: AT-M13-02 (unique constraints), AT-M13-10.
- Human approval requirements: G1, G3.
- Milestone and acceptance: FE-M13; AT-M13-02, AT-M13-10; approval: G1, G3. See Roadmap traceability (section 11 of the Roadmap).

**13.3 MFS idempotency** (MISSING, new)
- Current implementation status: MISSING. No client reference or idempotency key on the manual flow.
- Target behaviour: create and refund calls carry `client_reference`; webhook events dedupe through `webhook_events (provider_id, provider_event_id)`; the HTTP layer uses the M05 `idempotency_keys`; an ambiguous outcome follows INV-PROV-1 (status `unknown`, query the original provider first, no blind retry).
- Existing components to reuse: `webhook_events`, M05 `idempotency_keys` (S-3), S-7, `ProcessWebhookEvent`.
- Required changes: apply S-7 to MFS; per-adapter lookup by `client_reference` (Q33-style capability flag).
- Dependencies: 5.1, 6.17, 13.1, 13.2.
- Risks: a provider without lookup by reference forces human resolution.
- Tests and acceptance criteria: AT-M13-03 (repeated create with one `client_reference` yields one provider transaction), AT-M13-04 (webhook signature and dedupe via the existing pipeline), AT-M13-06 (ambiguous outcome reconciled with the original provider before any retry).
- Human approval requirements: G2, G3.
- Milestone and acceptance: FE-M13; AT-M13-03, AT-M13-04, AT-M13-06; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

**13.4 MFS status state machine** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. Manual statuses only: `pending/approved/completed/rejected` on `exchange_requests`; `pending/processing/completed/rejected` on subscription orders. No provider-driven states and no events table.
- Target behaviour: `initiated -> pending_provider -> confirmed -> settled`; side paths `failed`, `expired`, `unknown`, `reversal_requested -> reversed`. Transitions only through a service with a row lock and an append-only `mfs_events` row; terminal states immutable (same pattern as `OrderService::transition`).
- Existing components to reuse: `OrderService::transition` pattern, `order_events` pattern, outbox.
- Required changes: new `mfs_events` table; transition table; outbox events for each transition.
- Dependencies: 13.1, 13.2, 7.1.
- Risks: mapping provider statuses to ours is provider-specific (Q24).
- Tests and acceptance criteria: AT-M13-05 (illegal transitions rejected; terminal states immutable).
- Human approval requirements: G2.
- Milestone and acceptance: FE-M13; AT-M13-05; approval: G2. See Roadmap traceability (section 11 of the Roadmap).

**13.5 MFS reversals and refunds** (MISSING, new)
- Current implementation status: MISSING. Order refund is status-only (see 5.10).
- Target behaviour: a provider refund call plus a reversing ledger entry through `LedgerService::reverse()`; approval by maker-checker above a threshold (Q5); refund evidence stored; a reversal never edits history.
- Existing components to reuse: `LedgerService::reverse`, S-5 approvals, `blockchain_payouts.purpose` pattern (5.10).
- Required changes: refund call in the adapter, `reversal_requested` and `reversed` states, evidence storage.
- Dependencies: 2.5, 9.1, 13.4, Q25 (liability).
- Risks: chargeback liability is a contract and legal matter (Q25, G4).
- Tests and acceptance criteria: AT-M13-07 (reversal posts a reversing entry, needs approval, stores evidence).
- Human approval requirements: G1, G2, G4; maker-checker per transaction above the owner threshold.
- Milestone and acceptance: FE-M13; AT-M13-07; approval: G1, G2, G4. See Roadmap traceability (section 11 of the Roadmap).

**13.6 MFS settlement matching against statements** (MISSING, new)
- Current implementation status: MISSING. No statement import or matching (see 8.3).
- Target behaviour: provider settlement files or API lines are imported into `external_statements` and matched to `mfs_transactions` by `provider_trx_id` and amount; bank credit lines are matched to settlement batches; unmatched items go to `suspense` and cases; tolerance and fee rules per provider (Q25).
- Existing components to reuse: `reconciliation_*`, `external_statements`/`external_statement_lines` (8.3), `suspense` (12.6).
- Required changes: import parsers per provider format; matching job; break cases.
- Dependencies: 8.3, 12.4, 12.6, 13.1, Q3, Q25.
- Risks: statement formats unknown; matching tolerance disputes.
- Tests and acceptance criteria: AT-M13-08 (matched, unmatched to suspense, amount mismatch to case), AT-M08-07.
- Human approval requirements: G1, G2.
- Milestone and acceptance: FE-M13; AT-M13-08; approval: G1, G2. See Roadmap traceability (section 11 of the Roadmap).

**13.7 MFS outage recovery and manual fallback** (MISSING, new)
- Current implementation status: MISSING as an automated recovery. The manual proof-upload flow (`ExchangeRequestController.php:66`, admin approval via `ExchangeService`) is the only path today.
- Target behaviour: per-provider circuit breaker; pending items polled by a scheduler sweep (not self-requeue); the manual proof-upload flow remains available as fallback and is NOT removed or changed; backlog replay by idempotent re-query; incident runbook and status note.
- Existing components to reuse: M06 breaker, `OperatorAlert`, `recovery_actions`, the existing manual flow.
- Required changes: sweeper, runbook (O.4), replay by `client_reference`.
- Dependencies: 13.1, 13.3, 6.4, O.4.
- Risks: outage replay must not double-credit (INV-PROV-1, idempotency).
- Tests and acceptance criteria: AT-M13-09 (outage opens the breaker, pending items resume after recovery, manual proof-upload flow unchanged), AT-M13-10.
- Human approval requirements: G2, G3.
- Milestone and acceptance: FE-M13; AT-M13-09, AT-M13-10; approval: G2, G3. See Roadmap traceability (section 11 of the Roadmap).

### M14 Fraud, AML and compliance

Boundary: this scope is separate from M09 (access control) and M11 (AGIO). AGIO proposes `agio_finding` cases; a compliance officer triages them; AGIO never decides, files or blocks. Items marked LEGAL are legal or business decisions that need counsel (G4, Q17). No legal conclusion is asserted. `CheckJurisdiction`, `GuestLimitService` caps and guest KYC documents are protected and untouched (GX-4); extending any rule to guests REQUIRES EXPLICIT OWNER AUTHORIZATION.

**14.1 KYC onboarding and document review** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. User-side `GET/POST kyc/documents` (`KycController`), admin `kyc/{doc}/approve|reject` setting `users.kyc_status` (`Admin/KycController.php:75-124`), `ProcessKycDocument` calling `ScreeningService::screenKycDocument`. Gate use in `ExchangeService.php:43,54`. No test found referencing `KycDocument` or `ScreeningService`.
- Target behaviour: a document review workflow with audit, maker-checker for overrides, tiers that drive limits. LEGAL: which documents, tiers and retention (Q10, Q26).
- Existing components to reuse: `KycDocument`, `KycController`, `Admin/KycController`, `JurisdictionService::assertKycLevel`.
- Required changes: tier model, override approval, audit rows, tests.
- Dependencies: M03, M09b, Q26.
- Risks: PII handling and retention (Q10).
- Tests and acceptance criteria: AT-M14-05 (second reviewer closes), AT-M14-09 (guest regression).
- Human approval requirements: G3, G4; Compliance Officer.
- Milestone and acceptance: FE-M14; AT-M14-05, AT-M14-09; approval: G3, G4. See Roadmap traceability (section 11 of the Roadmap).

**14.2 Sanctions and address screening (real provider)** (MISSING, new)
- Current implementation status: MISSING in effect. `ScreeningService` writes `ScreeningResult` rows with `provider = 'internal_stub'`, and `stubScreeningResult` always returns `clear` with score `0.00` (V `app/Services/ScreeningService.php:54,81,110,162-167`; `app/Jobs/ProcessKycDocument.php:17-18`). Automatic triggering on withdrawal or exchange was not found: NEEDS_VERIFICATION. Audit finding: H-19.
- Target behaviour: a real screening adapter. FAIL CLOSED: in production a stub or an unavailable provider yields `review_required`, never `clear`. Results are immutable. LEGAL: lists, vendor, jurisdictions (Q27).
- Existing components to reuse: `ScreeningService`, `ScreeningResult`, `RiskCase`, `openRiskCase`, `Admin/ComplianceController` (`screen-user/{user}`).
- Required changes: adapter interface and vendor adapter; fail-closed rule; triggers on registration, withdrawal and address add.
- Dependencies: Q27, G4, M06 HTTP wrapper.
- Risks: false positives block users (visible change); vendor contracts and data sharing (Q10).
- Tests and acceptance criteria: AT-M14-01 (the stub cannot return `clear` in production; unavailable provider gives `review_required`), AT-M14-02 (adapter fixtures: match, no match, error).
- Human approval requirements: G3, G4; Compliance Officer; owner written approval.
- Milestone and acceptance: FE-M14; AT-M14-01, AT-M14-02; approval: G3, G4. See Roadmap traceability (section 11 of the Roadmap).

**14.3 Transaction monitoring rules** (MISSING, new)
- Current implementation status: MISSING. No code found for velocity, structuring-like patterns or monitoring.
- Target behaviour: deterministic rules (velocity, structuring-like patterns, high-risk counterparties, first large withdrawal) producing `RiskCase`; thresholds are data owned by the compliance officer; shadow first. BUSINESS and LEGAL: thresholds and typologies.
- Existing components to reuse: `RiskCase`, outbox events, M08 cases, AGIO `agio_finding` cases as an additional source.
- Required changes: rule runner, threshold table owned by compliance, shadow mode.
- Dependencies: M03, M07, 14.5, G4.
- Risks: false-positive volume; thresholds are not engineering decisions.
- Tests and acceptance criteria: AT-M14-03 (one positive and one negative case per rule, thresholds from data).
- Human approval requirements: G4; Compliance Officer owns thresholds; G1 for limits.
- Milestone and acceptance: FE-M14; AT-M14-03; approval: G4. See Roadmap traceability (section 11 of the Roadmap).

**14.4 Travel Rule data capture and exchange** (MISSING, new)
- Current implementation status: MISSING. No code found. A possible capture point is `withdraw_requests.withdrawal_details` (json): NEEDS_VERIFICATION.
- Target behaviour: capture and store originator and beneficiary data where applicable; the transport protocol is decided later. LEGAL: applicability, thresholds and jurisdictions (Q28). No protocol design before counsel answers.
- Existing components to reuse: `withdraw_requests.withdrawal_details`, `JurisdictionRule`.
- Required changes: none until Q28 is answered; then a data capture field set behind an owner-set applicability flag.
- Dependencies: Q28, G4, Q10.
- Risks: R19 (legal answers change scope).
- Tests and acceptance criteria: AT-M14-07 (capture present only when the owner-set applicability flag is on).
- Human approval requirements: G4 (counsel answer required); owner written approval.
- Milestone and acceptance: FE-M14; AT-M14-07; approval: G4. See Roadmap traceability (section 11 of the Roadmap).

**14.5 Risk limits** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. `JurisdictionService::assertTransactionLimit` (`:122`), `assertKycLevel` (`:105`), `currencies.daily_buy_limit/daily_sell_limit`; enforcement scope of `ExchangeService::validateLimits` (`:23`) NEEDS_VERIFICATION. Guest caps in `GuestLimitService` are protected.
- Target behaviour: limits per user tier, asset, jurisdiction and velocity; an action above the limit is held for review and opens a case; limit changes go through maker-checker. BUSINESS: limit values.
- Existing components to reuse: `JurisdictionRule`, `JurisdictionService`, `currencies` limit columns, `RiskCase`.
- Required changes: limit evaluation service, hold-for-review path, approval of limit changes (M09b).
- Dependencies: 14.1, 9.1, Q5.
- Risks: held transactions change user experience; limit values need the business owner.
- Tests and acceptance criteria: AT-M14-04 (a limit breach holds the action for review and opens a case).
- Human approval requirements: G1 (values), G4 where legally required.
- Milestone and acceptance: FE-M14; AT-M14-04; approval: G1, G4. See Roadmap traceability (section 11 of the Roadmap).

**14.6 Suspicious-activity escalation and case workflow** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. `RiskCase` list, show, update and `screening-results` routes exist (V `routes/api.php:342-351`, `Admin/ComplianceController.php`). No escalation levels, no four-eyes closure, no tests found.
- Target behaviour: escalation levels, closure by a second reviewer, immutable case notes. External filing is performed by the designated officer OUTSIDE the system; the system records the decision and evidence. LEGAL: filing duty, authority, timelines and tipping-off rules (G4).
- Existing components to reuse: `RiskCase`, `reconciliation_cases` pattern, S-5 approvals.
- Required changes: escalation model, immutable notes, four-eyes closure, queue that also receives `agio_finding` cases.
- Dependencies: M09b, 14.2, 14.3, G4.
- Risks: R19; mishandled case data is a privacy risk (G3).
- Tests and acceptance criteria: AT-M14-05 (second reviewer needed to close; notes immutable), AT-M14-08 (`agio_finding` case enters the compliance queue; AGIO cannot close it).
- Human approval requirements: G3, G4; Compliance Officer.
- Milestone and acceptance: FE-M14; AT-M14-05, AT-M14-08; approval: G3, G4. See Roadmap traceability (section 11 of the Roadmap).

**14.7 Compliance evidence retention** (MISSING, new)
- Current implementation status: MISSING. No retention policy or job found. AGIO deletes completed investigations after 90 days (V `P:app/workers/retention.py`). `config/activitylog.php` has `clean_after_days = 365` and no scheduled prune was found (I).
- Target behaviour: a retention schedule per record class, a legal-hold flag, WORM-capable storage, and a rule that resolves erasure versus retention. LEGAL: periods per jurisdiction (Q10).
- Existing components to reuse: `financial_audit_entries` (M03), AGIO evidence store, `activity_log`.
- Required changes: schedule table or config, legal-hold flag, archive instead of delete (11.22).
- Dependencies: Q10, M03, 11.22, G4.
- Risks: conflict between erasure rights and retention duties (counsel).
- Tests and acceptance criteria: AT-M14-06 (legal hold blocks erasure; the retention job honors it).
- Human approval requirements: G3, G4; Q10 answer.
- Milestone and acceptance: FE-M14; AT-M14-06; approval: G3, G4. See Roadmap traceability (section 11 of the Roadmap).

**14.8 Jurisdiction and geo controls** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. `JurisdictionService` (`check`, `checkCountry`, `assertKycLevel`, `assertTransactionLimit`), `CheckJurisdiction` middleware, `JurisdictionRule` model, `tests/Unit/JurisdictionServiceTest.php` (V). Rule content is business and legal owned.
- Target behaviour: data-driven rules owned by the compliance officer, changes under maker-checker with audit.
- Existing components to reuse: all of the above.
- Required changes: audit and approval of rule changes only. `CheckJurisdiction` is shared with Guest Exchange and is not modified (GX-4).
- Dependencies: M09b, M03.
- Risks: a rule change can block customers.
- Tests and acceptance criteria: AT-M14-09 (guest regression: `CheckJurisdiction`, guest caps and the guest KYC flow unchanged).
- Human approval requirements: G4; Compliance Officer.
- Milestone and acceptance: FE-M14; AT-M14-09; approval: G4. See Roadmap traceability (section 11 of the Roadmap).

### Testing

**T.1 Money tests** (MISSING). Files: new `tests/Unit/Money/*`. Tables: none. DB: none. Depends: 1.1. Risks: none. Solution: vectors for add, sub, mul, div, rounding modes, scales 0 to 18, mismatched assets. Tests: property tests (commutativity, associativity within scale, split-sum conservation). Current: none. Missing: all. Milestone and acceptance: FE-QA; AT-M01-01, AT-QA-01; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.2 Ledger tests** (PARTIALLY_IMPLEMENTED). Current: `tests/Unit/LedgerServiceTest.php`. Missing: DB-level immutability, concurrency, idempotent post, per-currency balance, period close, trial balance. Files: `tests/Unit/LedgerServiceTest.php`, new feature tests. Tables: ledger tables. DB: none. Depends: 2.3, 2.4. Risks: tests need a real PG connection without the wrapping transaction (see T.9). Solution: add. Tests: this entry. Milestone and acceptance: FE-QA; AT-QA-03, AT-M02-03; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.3 Wallet tests** (MISSING). Current: none. Missing: credit, debit, freeze, adjust, withdraw reserve, parity with ledger, the `normalize()` regression. Files: new `tests/Feature/Wallet*`. Tables: `wallets`, `wallet_transactions`. DB: none. Depends: 4.x. Risks: none. Solution: write the `normalize()` regression first, since it documents a live defect. Tests: this entry. Milestone and acceptance: FE-QA; AT-H1-02, AT-QA-03; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.4 Idempotency tests** (PARTIALLY_IMPLEMENTED). Current: indirect. Missing: middleware tests, fingerprint mismatch, eviction, concurrent identical requests. Files: `app/Http/Middleware/IdempotencyKey.php`. Tables: S-3. DB: S-3. Depends: 5.1. Risks: none. Solution: add with 5.1. Tests: this entry. Milestone and acceptance: FE-QA; AT-M05-01..AT-M05-04; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.5 Workflow tests** (IMPLEMENTED for swap). Current: swap suites. Missing: legacy request flows, deposit/payout verification, provisioning crash. Files: see 5.x. Tables: request tables. DB: none. Depends: 5.x. Risks: none. Solution: add per workflow with a transition-matrix test. Tests: every allowed and forbidden transition. Milestone and acceptance: FE-QA; AT-M05-05, AT-M05-06; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.6 Reconciliation tests** (MISSING). Current: a smoke test only (`tests/Feature/BackendArchitectureJobsTest.php:154-160`). Missing: per-scope assertions. Files: `app/Services/ReconciliationService.php`, new `tests/Feature/Reconciliation/*`. Tables: `reconciliation_runs`, `reconciliation_items`, `reconciliation_cases`. DB: none. Depends: none. Risks: see 8.4. Solution: as 8.4, which holds the full detail. Tests: this entry. Milestone and acceptance: FE-QA; AT-M08-01..AT-M08-08; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.7 Governance tests** (MISSING). Current: none. Missing: 403 matrix per role, maker-checker, break-glass, permission history. Files: new `tests/Feature/Governance/*`. Tables: Spatie, `approval_requests`. DB: none. Depends: 9.x. Risks: none. Solution: a route-list walker that fails when an admin route lacks a permission. Tests: this entry. Milestone and acceptance: FE-QA; AT-M09a-02, AT-M09a-03, AT-M09a-04; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.8 Property tests** (MISSING). Current: none. Missing: money, ledger balance, wallet invariants under random operation sequences. Files: new. Tables: none. DB: none. Depends: T.1. Risks: PHP property-test library choice needs approval (new dev dependency); a seeded random loop in PHPUnit needs no dependency. Solution: start with seeded loops. Tests: this entry. Milestone and acceptance: FE-QA; AT-M01-01, AT-M02-06; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.9 Concurrency tests** (MISSING). Current: none; `tests/TestCase.php` uses `DatabaseTransactions` on one connection. Missing: multi-connection harness (separate DB, `RefreshDatabase`-style or per-test truncate) that runs parallel requests against locks. Files: `tests/TestCase.php`, `phpunit.xml`. Tables: all money tables. DB: a test schema (`paymentexchange_test` exists). Depends: none. Risks: slower tests; mark with a group. Solution: a dedicated `@group concurrency` suite that spawns processes. Tests: double confirm, double approve, double submit. Milestone and acceptance: FE-QA; AT-QA-03, AT-M04-11; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.10 Fault-injection tests** (MISSING). Current: none. Missing: crash points (after provider create, after wallet write before journal, after publish before mark), broker down, Redis flush. Files: new. Tables: various. DB: none. Depends: 5.11, 7.3. Risks: none. Solution: inject failures through container bindings and a fake HTTP layer. Tests: this entry. Milestone and acceptance: FE-QA; AT-PROV-04, AT-M05-05; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.11 CI test gate** (MISSING). Current: deploy-only workflow. Missing: PHP tests, frontend jest and type check, Python tests, static checks (float in money paths), gate before deploy. Files: `.github/workflows/deploy.yml`. Tables: none. DB: service container for Postgres. Depends: T.12. Risks: deploy behavior changes (blocked by failing tests). Solution: add a separate `ci.yml`, then make deploy depend on it. Tests: n/a. Milestone and acceptance: FE-QA; AT-QA-01; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**T.12 Suite health** (NEEDS_VERIFICATION). Current: not run. Missing: a baseline run. Files: `phpunit.xml`, `.env.testing`, `P:pyproject.toml`. Tables: test DB. DB: none. Depends: docker DB. Risks: unknown failures. Solution: run both suites before FE-M01 and record the result. Tests: n/a. Milestone and acceptance: FE-QA; AT-QA-05; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

### Observability

**O.1 Metrics and dashboards** (PARTIALLY_IMPLEMENTED). Current: HTTP, queue, provider circuit gauges, Grafana. Missing: financial invariants (ledger imbalance, parity drift, reservation age, unpublished outbox, stale webhooks, reconciliation last run). Files: `app/Metrics/AppMetricsCollector.php`, `config/prometheus.php`, `.docker/monitoring/grafana/dashboards/paymentexchange.json`. Tables: reads from money tables. DB: none. Depends: 2.7, 7.7. Risks: query cost; cache for 60 s. Solution: add gauges. Tests: collector unit tests. Milestone and acceptance: FE-QA; AT-QA-07, AT-NFR-03; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**O.2 Alert rules** (MISSING). Current: `rule_files` declared, no files, no Alertmanager. Missing: rules and routing for the gauges above, plus job-did-not-run alerts. Files: `.docker/monitoring/prometheus/prometheus.yml:9`, `docker-compose.monitoring.yml`. Tables: none. DB: none. Depends: O.1. Risks: alert fatigue; start with five alerts. Solution: add rule files and Alertmanager to the monitoring compose. Tests: `promtool check rules` in CI. Milestone and acceptance: FE-QA; AT-QA-07; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**O.3 Operator alerting and dead-man switches** (PARTIALLY_IMPLEMENTED). Current: `OperatorAlert`; 2 of about 12 jobs ping. Missing: ping after daily reconciliation, outbox relay, trial balance. Files: `app/Services/OperatorAlert.php`, `routes/console.php`. Tables: none. DB: none. Depends: none. Risks: low. Solution: `->pingOnSuccess` per job. Tests: schedule test. Milestone and acceptance: FE-QA; AT-QA-07; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**O.4 Runbooks** (MISSING). Current: none. Missing: stuck order, stuck withdrawal, outbox backlog, reconciliation break, webhook failure, provider outage, key rotation, restore from backup, break-glass use. Files: new `docs/runbooks/`. Tables: none. DB: none. Depends: the features each describes. Risks: stale docs; each runbook names the command or screen. Solution: write alongside each milestone. Tests: tabletop review. Milestone and acceptance: FE-QA; AT-NFR-08; approval: owner. See Roadmap traceability (section 11 of the Roadmap).

**O.5 Secrets and config hygiene** (NEEDS_REFACTORING). Current: tracked credentials in `.env.docker`, `docker-compose.yml`, `docs/security_issues.md`; Sanctum tokens without expiry; weak broker defaults; unsigned webhooks accepted when no secret and not production; deploy uses the dev compose. Missing: rotation and history purge, `docker-compose.prod.yml` in the deploy, expiry, no default credentials. Files: those files plus `.github/workflows/deploy.yml`, `config/sanctum.php`, `config/rabbitmq.php`. Tables: `personal_access_tokens`. DB: none. Depends: owner action (rotation, history rewrite needs approval, it is destructive). Risks: rotation breaks running services; history purge changes commit hashes. Solution: rotate first, purge after sign-off. Tests: CI secret scan. Milestone and acceptance: FE-M00.1 H6, then FE-QA; AT-H6-01, AT-H6-02, AT-QA-02; approval: H6 is performed by the owner; G3. See Roadmap traceability (section 11 of the Roadmap).

### NFR Non-functional targets

All values below are PROPOSED and need owner approval (Q29). They become acceptance gates for production activation of FE-M02, FE-M04, FE-M05 and FE-M07 (not for shadow runs). Baseline for every item is NEEDS_VERIFICATION: nothing is measured today (gauges only in `app/Metrics/AppMetricsCollector.php`, no latency histogram, no SLO, no backup configuration found). Owner milestone: FE-QA. Audit finding: M-23. Guest Exchange: NFR tests treat guest endpoints as read-only regression (AT-QA-08). Hosting facilities (managed PostgreSQL, PITR, replica promotion, regions) decide whether RPO and RTO are reachable (Q30).

**N.1 Transaction throughput, NFR-01** (NEEDS_VERIFICATION, new)
- Current implementation status: NEEDS_VERIFICATION. `tests/stress/scenarios/*.js` exist; results were never recorded.
- Target behaviour: sustained 10 order creations/s and 100 ledger journal postings/s for 30 minutes; peak 50 order creations/s for 5 minutes; zero lost or duplicated financial rows; error rate under 0.1%.
- Existing components to reuse: the k6-style scripts in `tests/stress/scenarios/`.
- Required changes: extend scripts; run against a staging copy with production-like anonymised data (Q19); post-run correctness check (trial balance zero, holds consistent, no duplicate references).
- Dependencies: Q19 staging, FE-M02, FE-M04, Q29.
- Risks: R20 (targets unreachable on current hosting); load tests must never run against production.
- Tests and acceptance criteria: AT-NFR-01.
- Human approval requirements: owner approval of values (Q29).
- Milestone and acceptance: FE-QA; AT-NFR-01; approval: owner (Q29). See Roadmap traceability (section 11 of the Roadmap).

**N.2 API latency, NFR-02** (NEEDS_VERIFICATION, new)
- Current implementation status: NEEDS_VERIFICATION. Gauges only, no histogram.
- Target behaviour (server side, excluding provider calls): reads p50 <= 150 ms, p95 <= 400 ms, p99 <= 1 s; money writes p50 <= 300 ms, p95 <= 800 ms, p99 <= 2 s; quote endpoint (provider bound) p95 <= 3 s within the existing 8 s provider cap.
- Existing components to reuse: `AppMetricsCollector`, `config/prometheus.php`, Grafana dashboards.
- Required changes: Prometheus histogram `http_request_duration_seconds` by route class (new); 28-day window; load-test confirmation.
- Dependencies: O.1, O.2.
- Risks: label cardinality; low.
- Tests and acceptance criteria: AT-NFR-02.
- Human approval requirements: Q29.
- Milestone and acceptance: FE-QA; AT-NFR-02; approval: owner (Q29). See Roadmap traceability (section 11 of the Roadmap).

**N.3 Queue and outbox lag, NFR-03** (PARTIALLY_IMPLEMENTED, new)
- Current implementation status: PARTIALLY_IMPLEMENTED. Horizon `waits` thresholds exist (`config/horizon.php:50`), values NEEDS_VERIFICATION; no outbox lag metric, no alert rules.
- Target behaviour: Horizon queue wait p95: `critical` <= 10 s, `high` <= 30 s, `default` <= 60 s. Oldest unpublished outbox row: warn at 120 s, page at 300 s. Reconciliation run starts within 5 minutes of its schedule.
- Existing components to reuse: Horizon, `OperatorAlert`, outbox (7.7).
- Required changes: gauges (oldest unpublished age, failed count); alert rules file (new); dead-man switch on each scheduled financial job.
- Dependencies: 7.7, O.2, O.3.
- Risks: alert fatigue; start with five alerts.
- Tests and acceptance criteria: AT-NFR-03, AT-QA-07.
- Human approval requirements: Q29.
- Milestone and acceptance: FE-QA; AT-NFR-03; approval: owner (Q29). See Roadmap traceability (section 11 of the Roadmap).

**N.4 Availability, NFR-04** (NEEDS_VERIFICATION, new)
- Current implementation status: NEEDS_VERIFICATION. No SLO; two jobs ping healthchecks.io.
- Target behaviour: customer API 99.9% monthly (about 43 minutes downtime); admin API 99.5%; planned maintenance announced 48 hours ahead is excluded.
- Existing components to reuse: the `/health` endpoint (NEEDS_VERIFICATION), healthchecks.io.
- Required changes: external synthetic probe every 60 s on `/health` plus an authenticated read; monthly report; error-budget policy.
- Dependencies: O.2.
- Risks: single-node dependencies (broker, Redis) may cap the achievable figure (Q12).
- Tests and acceptance criteria: AT-NFR-04.
- Human approval requirements: Q29.
- Milestone and acceptance: FE-QA; AT-NFR-04; approval: owner (Q29). See Roadmap traceability (section 11 of the Roadmap).

**N.5 Recovery time objective (RTO), NFR-05** (MISSING, new)
- Current implementation status: MISSING. Compose shows two streaming replicas; topology NEEDS_VERIFICATION.
- Target behaviour: full service restored within 4 hours of a declared disaster; database failover within 30 minutes where a promotable replica exists.
- Existing components to reuse: existing replicas (if confirmed), deploy workflow.
- Required changes: runbooks (O.4); timed restore and failover exercises (N.7, N.8); the measured time recorded in `docs/fintech/reviews/`.
- Dependencies: N.7, N.8, Q30.
- Risks: R20.
- Tests and acceptance criteria: AT-NFR-05.
- Human approval requirements: Q29; G2 reviews drill results.
- Milestone and acceptance: FE-QA; AT-NFR-05; approval: owner (Q29); G2. See Roadmap traceability (section 11 of the Roadmap).

**N.6 Recovery point objective (RPO), NFR-06** (MISSING, new)
- Current implementation status: MISSING. No WAL archive configuration found.
- Target behaviour: PostgreSQL loses at most 5 minutes of committed data (continuous WAL archiving with point-in-time recovery). Redis and RabbitMQ hold no financial fact that cannot be rebuilt from PostgreSQL (outbox, workflow rows).
- Existing components to reuse: PostgreSQL; hosting platform features (NEEDS_VERIFICATION).
- Required changes: WAL archiving and PITR configuration (an infrastructure change, after approval); archive lag metric.
- Dependencies: Q30, Q12.
- Risks: reachable only if the hosting platform supports it.
- Tests and acceptance criteria: AT-NFR-06 (restore to a chosen timestamp and compare row counts, last journal id and trial balance).
- Human approval requirements: Q29; owner approval of any infrastructure change.
- Milestone and acceptance: FE-QA; AT-NFR-06; approval: owner (Q29). See Roadmap traceability (section 11 of the Roadmap).

**N.7 Backup and restoration testing, NFR-07** (MISSING, new)
- Current implementation status: MISSING. No backup job or restore test found; deploy runs `migrate --force` with no backup step (I).
- Target behaviour: daily full backup plus continuous WAL; automated restore to an isolated instance weekly with integrity checks (row counts, trial balance zero, checksum of ledger postings); a timed full restore monthly checked against RTO; every migration preceded by a verified backup.
- Existing components to reuse: `.github/workflows/deploy.yml` (add a backup gate after approval).
- Required changes: scheduled restore job and report; backup-age gauge; page on failure.
- Dependencies: N.6, Q30.
- Risks: restore tests on production-like data need PII protection (Q10).
- Tests and acceptance criteria: AT-NFR-07.
- Human approval requirements: Q29; G3 for PII in restore environments.
- Milestone and acceptance: FE-QA; AT-NFR-07; approval: owner (Q29); G3. See Roadmap traceability (section 11 of the Roadmap).

**N.8 Disaster-recovery drills, NFR-08** (MISSING, new)
- Current implementation status: MISSING.
- Target behaviour: tabletop exercise twice a year; full failover exercise once a year; game days for provider outage, broker loss, Redis flush and database restore, each with a written result and tracked fixes.
- Existing components to reuse: runbooks (O.4), monitoring.
- Required changes: drill plan and reports in `docs/fintech/reviews/`.
- Dependencies: N.5, N.6, N.7.
- Risks: drills disturb production if mis-scoped; run in staging first.
- Tests and acceptance criteria: AT-NFR-08.
- Human approval requirements: Q29; G2 reviews open actions.
- Milestone and acceptance: FE-QA; AT-NFR-08; approval: owner (Q29); G2. See Roadmap traceability (section 11 of the Roadmap).

---

## 3. Classification summary

Counts are over the rows of the section 1 tables (one row = one item; roles and detection rules are counted individually).

| Classification | Items |
|----------------|-------|
| IMPLEMENTED | 6 |
| PARTIALLY_IMPLEMENTED | 57 |
| MISSING | 70 |
| NEEDS_REFACTORING | 15 |
| NEEDS_VERIFICATION | 9 |
| NOT_APPLICABLE | 1 |
| **Total** | **158** |

Check: 6 + 57 + 70 + 15 + 9 + 1 = 158.

Rows per section (sum 158): M01 13, M02 7, M03 3, M04 5, M05 11, M06 17, M07 8, M08 4, M09 15, M10 5, M11 24, M12 6, M13 7, M14 8, Testing 12, Observability 5, NFR 8.

### 3.1 Changes since revision 1

| Item | Revision 1 | Revision 2 |
|---|---|---|
| Inventory rows | 124 | 158 (34 new rows) |
| IMPLEMENTED / PARTIALLY_IMPLEMENTED / MISSING / NEEDS_REFACTORING / NEEDS_VERIFICATION / NOT_APPLICABLE | 6 / 43 / 54 / 14 / 6 / 1 | 6 / 57 / 70 / 15 / 9 / 1 |
| New rows by status | n/a | PARTIALLY_IMPLEMENTED 13 (1.12, 4.5, 11.24, 12.1, 12.5, 12.6, 13.2, 13.4, 14.1, 14.5, 14.6, 14.8, N.3), MISSING 16 (1.13, 12.2, 12.4, 13.1, 13.3, 13.5, 13.6, 13.7, 14.2, 14.3, 14.4, 14.7, N.5, N.6, N.7, N.8), NEEDS_REFACTORING 1 (6.17), NEEDS_VERIFICATION 4 (12.3, N.1, N.2, N.4) |
| Status change | n/a | 9.15 step-up auth: NEEDS_VERIFICATION -> PARTIALLY_IMPLEMENTED |
| New rows per section | n/a | M01 +2 (1.12, 1.13), M04 +1 (4.5), M06 +1 (6.17), M11 +1 (11.24), M12 +6, M13 +7, M14 +8, NFR +8 |

Reconciliation arithmetic: PARTIALLY_IMPLEMENTED 43 + 13 + 1 (9.15) = 57; MISSING 54 + 16 = 70; NEEDS_REFACTORING 14 + 1 = 15; NEEDS_VERIFICATION 6 + 4 - 1 (9.15) = 9. The IMPLEMENTED count and the NOT_APPLICABLE count do not change.

The IMPLEMENTED items are: quote expiry (1.7), swap order workflow (5.6), webhook durable persist and dedupe (6.11), fast ack and async processing (6.12), LLM non-authoritative design (11.20), and workflow tests for the swap flow (T.5). Each has both code and a test file cited, and a stated residual gap in its entry. HTTP timeouts (6.2) and metrics/dashboards (O.1) were downgraded to PARTIALLY_IMPLEMENTED in the consistency pass because no test covers them. Status labels such as "IMPLEMENTED (providers)" in section 1 are counted under the base label.

Roles (9.4-9.12) and detection rules (11.2-11.17) have one row each in section 1 and share one gap entry each in section 2, because their current state, files, tables and risks are identical.

## 4. Dependency order (for the roadmap document)

1. **No-regret fixes that remove live defects (FE-M00.1, hotfixes H1 to H9, each needs separate written owner approval; hotfix IDs have no dash, finding IDs do):** 4.4 -> H1 (`normalize()`); 1.9 -> H2 (random drift); 6.9 -> H3 and H5 (`ltrim`, unsigned bypass); 2.3 currency delete guard -> H4; O.5 -> H6 (secret rotation, owner-performed); 4.3 -> H7 (request-row locks, deposit and withdraw controllers only; `ExchangeService` is GX-1); 3.3 -> H8 (activity-log allow-list and read-time masking); 7.3 -> H9 (outbox relay claim, attempts, cap alert). None is a new financial operation under INV-GATE-1, because each corrects existing behaviour.
2. **FE-M09a, mandatory gate (INV-GATE-1):** 9.3 permissions, 9.10 Auditor, 9.15 step-up, 9.12 service identity (11.24). It may be built in parallel with M01 in shadow only. Nothing that newly moves, reserves, posts, approves, adjusts or pays out money is switched on before it is enforced and G3 has signed it off.
3. **Foundations:** 1.1/1.10 Money and rounding, 1.2/1.12 canonical registry, 5.1 durable idempotency, 2.4 posting service.
4. **State (needs item 2):** 2.2 ledger authoritative (staged) with 1.13 pooled reclass, 4.1/4.2/4.5 reservations, 5.x workflows with 5.11 intent row, 6.13 verification, 6.17 INV-PROV-1.
5. **Control:** 9.1 maker-checker (FE-M09b), 8.1 parity reconciliation, 3.2 hash chain, 7.2-7.7 outbox hardening.
6. **Treasury, settlement, compliance (need items 2 to 5 and gates G1, G2, G4):** M12 (12.1-12.6), M13 (13.1-13.7), M14 (14.1-14.8).
7. **Surfaces and measurement:** M10 dashboards, M11 feeds and rules with 11.24, O.1-O.4, N.1-N.8 (FE-QA).

### 4.1 Decisions

Decided items are not repeated as open questions here. They are cited: Q15 -> D-01 (reserved funds computed from active holds; `frozen_balance` unused); holds are off-ledger -> D-02; AGIO non-authoritative -> D-03; M09a mandatory -> D-04; INV-PROV-1 -> D-05; Guest Exchange protected -> D-06; reuse `balance_holds` -> D-07; canonical asset model (wallet split) Q6 -> D-08; `decimals` source of truth -> D-15; contract normalisation per family -> D-16. The reservation model (1.3 wallet split and 4.2 reservation hold model) is therefore no longer an owner question. The 11.19 write-path question is closed by D-03 and the narrow ingest design (11.24).

Questions that remain open and affect gap rows (full table with owner, options, recommendation and blocked milestone: Roadmap section 9.2):

| Open question | Affects rows |
|---|---|
| Q1 what "AGIO Sentinel" refers to | 11.23 |
| Q2, Q3, Q31, Q32 custody model, settlement arrangements, key custody, chart-of-accounts approval | 2.x, 8.3, 12.x, 13.x |
| Q4 rounding policy | 1.10 |
| Q5 approval thresholds, role-to-person mapping, step-up TTL (proposed 5 minutes), approval timeouts | 2.5, 4.2, 5.5, 9.x |
| Q10 retention and erasure law | 3.3, 11.22, 14.1, 14.7 |
| Q13 scrub of existing `activity_log` rows | 3.3 |
| Q14 remediation of users under-debited by `normalize()` | 4.4 |
| Q16 credit deposits only from the verified amount | 5.4, 13.2 |
| Q17 legal entity, jurisdictions, licence class | 12.x, 13.x, 14.x |
| Q21 rate staleness when no source rate exists (default in H2: keep last rate, mark stale, alert) | 1.9 |
| Q22 unattributed pooled USDT remainder | 1.13 |
| Q23 wrapped and bridged asset support | 1.12 |
| Q24, Q25 MFS providers; settlement cycle, fees, reversal liability | 13.x |
| Q26, Q27, Q28 KYC vendor and tiers, screening vendor and lists, Travel Rule applicability | 14.x |
| Q29, Q30 NFR values; hosting facilities | N.x |
| Q33 per-provider lookup by client reference | 6.7, 6.17, 13.3 |
| Q34 reject of a withdrawal after processing (blocked unless proof, or allowed with a second approval) | 5.5 |
| 11.21 external LLM data sharing is decided under Q10 | 11.21 |

### 4.2 Critical and no-regret items: milestone and acceptance (no orphans)

The Roadmap (section 11) owns the full finding -> milestone -> acceptance table for all 57 findings. This table proves that every critical finding and every no-regret gap item has a milestone and acceptance tests, and shows the gap row that carries it.

| Finding or item | Gap row | Hotfix (FE-M00.1) | Then milestone | Acceptance tests |
|---|---|---|---|---|
| C-1 integer-string debit corruption | 4.4 | H1 | FE-M01 | AT-H1-01, AT-H1-02, AT-M01-01 |
| C-2 invented rates | 1.9 | H2 | FE-M01 | AT-H2-01, AT-H2-02, AT-M01-04 |
| C-3 deposit for wrong asset or network | 5.2, 1.3 | | FE-M06 | AT-M06-01, AT-M06-02 |
| C-4 deposit amount invented when absent | 5.2, 6.13 | | FE-M06 | AT-M06-03 |
| C-5 circular payout verification | 5.3, 6.13 | | FE-M06 | AT-M06-07, AT-M06-08 |
| C-6 flat admin gate, no maker-checker | 9.1, 9.3, 9.10, 9.15 | | FE-M09a, FE-M09b | AT-M09a-02..08, AT-M09b-01 |
| C-7 ledger not authoritative, failures swallowed | 2.2, 2.4 | | FE-M02 | AT-M02-04, AT-M02-11 |
| H-1 check-then-act races (request-row concurrency) | 4.3 | H7 | FE-M04 | AT-H7-01..AT-H7-05, AT-M04-11 |
| H-4 cascade deletes, currency delete | 2.3 | H4 | FE-M02 | AT-H4-01, AT-H4-02, AT-M02-10 |
| H-6, H-7 webhook signatures | 6.9 | H3, H5 | FE-M06 | AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 |
| H-10 outbox relay | 7.3 | H9 | FE-M07 | AT-H9-01..AT-H9-04, AT-M07-01..AT-M07-04 |
| H-11 committed secrets | O.5 | H6 | FE-QA | AT-H6-01, AT-H6-02, AT-QA-02 |
| H-12 activity-log PII | 3.3 | H8 | FE-M03 | AT-H8-01..AT-H8-04, AT-M03-03 |
| H-17 unknown provider outcome retried | 6.17, 5.11, 6.7 | | FE-M05, FE-M06 | AT-PROV-01..AT-PROV-08, AT-M06-11, AT-M06-12 |
| H-18 no canonical asset identity, pooled balances | 1.12, 1.13, 1.2, 1.3 | | FE-M01, FE-M02 | AT-M01-05..AT-M01-09, AT-M02-12 |
| H-19 screening stub always `clear` | 14.2 | | FE-M14 | AT-M14-01, AT-M14-02 |
| M-21 hold accounting hazard | 4.5, 4.2, 4.1 | | FE-M04 | AT-M04-08, AT-M04-10 |
| M-22 AGIO credential is a normal Sanctum token | 11.24, 9.12 | | FE-M09a, FE-M11 | AT-M09a-11, AT-M11-07 |
| M-23 no measurable NFR targets, no backup config | N.1-N.8 | | FE-QA | AT-NFR-01..AT-NFR-08 |
| M-24 MFS settlement manual only | 13.1-13.7 | | FE-M13 | AT-M13-01..AT-M13-09 |
| M-25 treasury and custody not modelled | 12.1-12.6 | | FE-M12 | AT-M12-01..AT-M12-07 |
| INV-GATE-1 M09a gate | 9.3, 9.15 | | FE-M09a | AT-GATE-01, AT-GATE-02, AT-M09a-12 |

Other findings map by the 4.3 prefix rule in section 0.3 and appear in the Roadmap table. Hotfix details (files, behaviour change, tests) are in Roadmap section 4. Hotfix H7 excludes `ExchangeService` and `Admin/ExchangeRequestController` (GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION). H6 is performed by the owner.

## 5. Stop gate

This is a documentation-only revision. No application code, migration, configuration, test, infrastructure or production data was changed, and the test suite was not run. FE-M00.1 and FE-M01 are not started. All work stops until the project owner gives written approval of the four FE-M00 documents. Guest Exchange remains unchanged.
