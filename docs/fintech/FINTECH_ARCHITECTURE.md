# FINTECH ARCHITECTURE: Target Architecture (FE-M00, document 3 of 4)

Status: DESIGN ONLY. REVISION 2. DRAFT FOR OWNER REVIEW AND WRITTEN APPROVAL. No application code, migration, config, test, infrastructure or production data was changed to produce this document.
Scope: PaymentExchange (Laravel 13, PostgreSQL, Redis, RabbitMQ, Nginx, Next.js) and `agio-investigation` (Python).
Companion documents: `FINTECH_ENGINEERING_AUDIT.md`, `FINTECH_GAP_ANALYSIS.md`, `FINTECH_IMPLEMENTATION_ROADMAP.md`.

Evidence labels: **VERIFIED** (read in source during this step or the FE-M00 investigations), **NEEDS_VERIFICATION** (inferred, not executed or not read). Source of facts: the four investigation notes in `.agents/tasks/fintech-m00/` (`inv-money.md`, `inv-platform.md`, `inv-providers.md`, `inv-agio.md`) and the revision 2 evidence note `.agents/tasks/fintech-m00/rev2-evidence.md` (cited as E1 to E13), with spot checks against source listed in section 12. Paths are relative to the PaymentExchange repository root unless prefixed `P:` (the `agio-investigation` repository).

Stop rule: this document set stops after FE-M00 revision 2. Nothing in FE-M00.1 or any later milestone starts before the owner signs the approval block in the Roadmap (section 12 there).

---

## Revision log (revision 2, owner review 2026-11-16)

Source of every row: `owner review 2026-11-16`. The master log (RL-01 to RL-21, all four documents) is in the Roadmap. This table lists only the sections of this document.

| Correction | Source | Sections changed in this document | Summary |
|---|---|---|---|
| 1. Reconcile Gap Analysis and Roadmap | owner review 2026-11-16 | 5 (module map lists the milestone per component), 14 (invariants with acceptance test IDs), each new requirement section 3.x, 15 to 18 (eight fields with AT IDs) | Every architecture requirement carries a milestone and acceptance test IDs that exist in the Roadmap registry. |
| 2. FE-M00.1 covers request-row races, activity-log PII, outbox relay | owner review 2026-11-16 | 2.3 (D3, D10, D12 pointers), 4.5, 4.7 (audit row), 10.2 (stage 1) | Stage 1 lists hotfixes H1 to H9. H7 is limited to deposit and withdraw controllers (GX-1). |
| 3. M09a mandatory before new financial operations | owner review 2026-11-16 | 1.2, 4.7 (rewritten), 10.2 (stage 2 reordered), 14 (INV-GATE-1) | Minimum permission model, read-only Auditor role and step-up authentication are a hard gate. |
| 4. Provider execution safety invariant | owner review 2026-11-16 | 2.3 (D15), 4.4, 4.9, 4.12, 6.8 (new), 14 (INV-PROV-1) | Unknown outcome is reconciled with the original provider before any retry or failover. State machine and sequence diagram added. |
| 5. Canonical asset identity and pooled USDT | owner review 2026-11-16 | 2.3 (D16), 4.1.1 (rewritten), 10.3 items 5 and 8 | Entities, keys, native sentinel, decimals source, wrapped and bridged types, staged non-destructive migration, owner decision items. |
| 6. Balance holds accounting | owner review 2026-11-16 | 2.3 (D18), 4.2, 4.3 (rewritten), 4.6, 4.10, 6.1, 6.9 (new), 14 (INV-HOLD-1..3) | Holds are off-ledger encumbrances. Formula, invariants, worked example. Q15 is decided (D-01). |
| 7. Treasury and custody | owner review 2026-11-16 | 5, 9, 15 (new) | Seven balance classes, proposed chart-of-accounts mapping (needs accounting review), flows, ownership. |
| 8. BDT/MFS settlement | owner review 2026-11-16 | 5, 16 (new) | Verified current state (manual only), adapters, references, idempotency, state machine, reversals, matching, outage recovery. |
| 9. Fraud, AML and compliance | owner review 2026-11-16 | 2.3 (D17), 5, 17 (new) | Separately defined scope. Legal and business decisions are flagged for counsel (gate G4). AGIO boundary stated. |
| 10. Measurable non-functional targets | owner review 2026-11-16 | 18 (new) | NFR-01 to NFR-08 as PROPOSED values with measurement method and acceptance test. |
| 11. Remove contradictory or decided options | owner review 2026-11-16 | 4.1.1, 4.2, 4.3, 4.4, 4.7, 4.9, 4.10, 6.1, 6.2, 9, 10.1, 10.2, 12, 13 | Removed: `frozen_balance` repurposing, `reserved_funds`, `workflow_steps`, `financial_audit_log`, `deposit_exceptions`, universal `lower(contract_address)`, Super Admin mapping sentence, open decisions that are decided. Section 13 now points to the Roadmap decisions register. |
| 12. AGIO non-authoritative | owner review 2026-11-16 | 6.6, 7 (authority enforcement row and diagram), 14 (INV-AGIO-1) | Enforcement stack and acceptance tests. AGIO opens cases only. |
| Protected module: Guest Exchange | owner review 2026-11-16 (owner instruction) | 1.1 (new), 5, 6.8, 14 (INV-GUEST-1), 15 to 18 | Guest Exchange is protected. Nothing is proposed against it. Items that would touch it are GX-1 to GX-5 and REQUIRE EXPLICIT OWNER AUTHORIZATION. |
| Extra consistency fixes | owner review 2026-11-16 | 4.3 and 13 (Q34), 14 (invariant wording), 2.3 (defect IDs D15 to D18 used because D14 is already the Tatum signature item), 4.1, 9 (`brick/money` wording), 10.1 rule 7, 12 (`app/Policies` VERIFIED absent; gap reference corrected to 0.1 item 16) | Naming and wording unified across the four documents. |

---

## Counts used in this document (must match the other three documents)

57 audit findings, 158 gap rows, 9 hotfixes (H1 to H9), 14 numbered milestones (FE-M01 to FE-M14) plus FE-M09a/FE-M09b, 4 review gates (G1 to G4), 12 invariants, 8 NFR targets, 48 decisions (16 decided, 32 open).

---

## 1. Design position

The target architecture extends the current system. It keeps the Laravel monolith, one PostgreSQL primary, Redis, RabbitMQ, Horizon and the Python investigation service. It adds no service, broker or database.

Three principles drive every decision:

| Principle | Architectural consequence |
|---|---|
| No invented data | One `Money` type with BCMath and explicit rounding. Deposit amount, asset, network and confirmations come from an independent chain lookup, never from a payload default. No `mt_rand` rates. |
| No lost data | Every financial operation is a durable row written in the same PostgreSQL transaction as its effects. Raw webhook evidence is kept. Outbox rows are written with the business change. |
| No trust | Provider and webhook claims are evidence to verify, not facts. Invariants are checked independently by a verifier and by AGIO. External sources are reconciled against the ledger. |

Hard constraints (from the master instruction, rules 9 to 13) that apply to every component below:

1. No PHP float or JavaScript Number for money.
2. No cascading deletes on posted financial records.
3. Posted ledger entries are immutable. Errors are corrected by reversal entries.
4. No financial operation bypasses the ledger.
5. A reconciliation discrepancy is never corrected by updating a balance. It is recorded, investigated and fixed with a reviewed, ledgered adjustment.

### 1.1 Protected modules

> **Guest Exchange is an existing, implemented feature and is PROTECTED.** Its limitations are intentionally set by provider capabilities. No proposal in this document modifies, refactors, replaces or extends it. Every fintech change must preserve its behaviour. Any change that touches it requires explicit authorization from the project owner and is flagged `REQUIRES EXPLICIT OWNER AUTHORIZATION`. None is proposed by default.

The name covers two features (VERIFIED, E9):

| Part | Files (not to be modified) |
|---|---|
| A. Legacy manual guest exchange (`guest_exchanges` plus `exchange_requests.guest_exchange_id`) | `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, routes `routes/api.php:147-151`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, admin `kyc/guest-documents` |
| B. Guest live orders (provider-backed, no account) | `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, routes `routes/api.php:153-161`, `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `tests/Feature/GuestLiveOrderTest.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `tests/stress/scenarios/guest_exchange.js` |

**Shared files** (used by guest and by core flows): `OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, provider adapters, `QuoteService`, `ExchangeService` approve/reject/complete, `exchange_requests`, `payment_methods`, `FeeCalculator`, `CheckJurisdiction`, the outbox, `orders`, `currencies`. A change to a shared file is allowed in this design only when it is behaviour-preserving for guest flows and carries the guest regression test (AT-QA-08 and the milestone's own guest test).

**Behaviour to preserve:** guest limits come from the provider `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD`; guest orders have `orders.user_id = NULL` and no ledger legs (non-custodial); server-derived idempotency key `guest-{quote uuid}`; single-use quote UUID and per-order token; throttles `guest-order-create` and `guest-order-read`; kill switch `guest_exchange_enabled`.

**Interplay in this architecture is read-only observation.** Guest orders appear in the shared tables, so verifiers, reconciliation and AGIO may read them. No component in sections 4 to 18 writes to a guest record, changes a guest limit, or changes a guest route.

| ID | Item that would touch Guest Exchange | Default in this design |
|---|---|---|
| GX-1 | Request-row locking in `ExchangeService::approve/reject/complete` and `Admin/ExchangeRequestController` (they also approve guest-linked `exchange_requests`) | NOT proposed. Hotfix H7 covers the deposit and withdraw controllers only |
| GX-2 | A change to `ProvisionDepositAddress`, `OrderService::createFromQuote`, `LiquidityRouter::executeOrder` or adapter `createExecution` that alters observable guest behaviour (INV-PROV-1) | Behaviour-preserving only. Under flag `fintech.provider.reconcile_first` the default scope excludes `user_id IS NULL` orders |
| GX-3 | Changes to `exchange_requests`, `payment_methods`, `FeeCalculator` for MFS or treasury work | NOT proposed. MFS uses new tables and a new service |
| GX-4 | Changes to `CheckJurisdiction`, `GuestLimitService` caps, guest KYC document handling | NOT proposed |
| GX-5 | Asset registry changes that rename or deactivate `currencies` rows used by guest quotes | Additive columns only |

### 1.2 Invariants at a glance

Twelve invariants bind every section below. The full table with enforcement, detector and acceptance tests is section 14.

| ID | One-line statement |
|---|---|
| INV-GATE-1 | No new financial operation is enabled before M09a (minimum permissions, read-only Auditor role, step-up authentication) is enforced and signed off (G3). |
| INV-PROV-1 | An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider. |
| INV-AGIO-1 | AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions. |
| INV-GUEST-1 | Guest Exchange is unchanged by every milestone |
| INV-REC-1 | Reconciliation never auto-corrects |
| INV-HOLD-1 | A hold is an off-ledger encumbrance; reserving posts nothing |
| INV-HOLD-2 | Available = ledger balance minus remaining active holds; settle posts and consumes in one transaction |
| INV-HOLD-3 | `0 <= consumed + released <= amount` for every hold |
| INV-ASSET-1 | One canonical asset has one `asset_key`, unique by (network, normalized contract or native sentinel) |
| INV-ASSET-2 | Different `asset_key` values are never fungible |
| INV-ASSET-3 | Decimals and contract address come only from verified registry metadata |
| INV-LEDGER-1 | Posted journal entries are immutable; corrections are reversing entries |

---

## 2. Current architecture (as found)

### 2.1 Component view

```mermaid
flowchart LR
  subgraph Clients
    FE[Next.js frontend]
    EXT[Providers: ChangeNOW, Changelly, SimpleSwap, FixedFloat]
    TAT[Tatum webhooks and API]
  end
  subgraph Laravel[Laravel 13 monolith]
    API[HTTP controllers: Api, Admin, Guest, Internal, Webhooks]
    SVC[Services: WalletLedger, Ledger, Exchange, Order, Quote, Reconciliation]
    JOB[Horizon jobs and scheduler]
    OBX[OutboxPublisherService]
  end
  PG[(PostgreSQL primary + 2 replicas)]
  RD[(Redis: queue, cache, idempotency)]
  MQ[[RabbitMQ agio.events]]
  PY[agio-investigation: FastAPI + own PostgreSQL]
  FE --> API
  EXT --> API
  TAT --> API
  API --> SVC --> PG
  JOB --> SVC
  JOB --> RD
  API --> RD
  SVC --> EXT
  JOB --> OBX --> MQ --> PY
  PY -- GET /internal/investigation/v1 --> API
```

### 2.2 Two money systems (VERIFIED, `inv-money.md` section 0)

| System | Tables | Authority today | Notes |
|---|---|---|---|
| Legacy custodial flow | `wallets`, `wallet_transactions`, `deposit_requests`, `withdraw_requests`, `exchange_requests` | `wallets.balance` | Admin-approved. Ledger is a best-effort side effect in `app/Services/WalletLedgerService.php` (journal post wrapped in `catch (\Throwable)` at ~line 209, VERIFIED). |
| Swap flow | `quotes`, `provider_quotes`, `orders`, `order_events`, `provider_executions`, `blockchain_deposits`, `blockchain_payouts`, `outbox_events` | `orders.status` plus `order_events` | Durable, row-locked state machine in `app/Services/OrderService.php`. Ledger legs wrapped in `catch (\Throwable)` at lines 260 and 422 (VERIFIED). |

Existing ledger: `ledger_accounts`, `journal_entries`, `ledger_postings`, `balance_holds` (migration `2026_08_31_140000_create_ledger_tables.php`), service `app/Services/LedgerService.php`. Immutability is enforced only by Eloquent hooks in `app/Models/LedgerPosting.php` and `app/Models/JournalEntry.php`. `BalanceHold` and `placeHold` are not used by any production flow (inv-money section 8).

### 2.3 Defects that shape the target design

These are the findings the target architecture must remove. Full detail is in the audit and gap documents.

| Id | Defect | Evidence |
|---|---|---|
| D1 | `WalletLedgerService::normalize()` strips trailing zeros of integer strings (`'100'` becomes `'1'`) | VERIFIED at `WalletLedgerService.php:216-218` (`rtrim(rtrim($value,'0'),'.')`). Impact on the sell flow was PROBED by the investigator; end-to-end route behavior NEEDS_VERIFICATION. |
| D2 | `ExchangeRateService` applies `mt_rand` drift to stored rates when no source exists | VERIFIED at `ExchangeRateService.php:81` |
| D3 | Check-then-act races on deposit confirm, withdrawal approve, exchange approve/complete/reject. The status is read from the route-bound model before `DB::transaction`; the transaction locks only the wallet row (audit H-1) | VERIFIED in source (E1: `Admin/DepositRequestController.php:96,102,150,194`, `Admin/WithdrawRequestController.php:99,105,109,164,197,229,235,305,308`); race outcomes not executed, NEEDS_VERIFICATION. Hotfix H7 covers the deposit and withdraw controllers. The `ExchangeService` methods (`:106,124,156`) also serve Guest Exchange: GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed |
| D4 | Ledger writes are swallowed on failure. Wallet and ledger can diverge silently | VERIFIED (catch sites above) |
| D5 | No withdrawal reservation. `wallets.frozen_balance` and `pending_balance` are unused | inv-money section 2.3, grep-verified by investigator |
| D6 | Immutability is app-level only. FK cascades reach `ledger_postings`, `wallet_transactions`, `orders`, `order_events`, `webhook_events` | inv-platform #5, inv-money section 2.2 |
| D7 | `CurrencyController::destroy` hard-deletes a currency with no guard | VERIFIED at `Admin/CurrencyController.php:72` |
| D8 | Deposit accepted without comparing asset and network to the order. Amount and confirmations taken from payloads. Missing amount defaults to expected amount | inv-providers F-01, F-02. Job path is `app/Jobs/RecordBlockchainDeposit.php` (the investigator cited `app/Jobs/Blockchain/`, which does not exist; the file is directly under `app/Jobs/`). |
| D9 | Payout verification uses the provider's own status response | inv-providers F-03 |
| D10 | Outbox relay (audit H-10): `lockForUpdate` locks are released when the select transaction commits, before publish (`PublishOutboxEvents.php:25-32`); `attempts` counts successes (`:61-63`); rows with `attempts >= 5` are never selected again and raise no alert (`:26`); one NACK fails the whole batch of 100 (`:55-76`); ordering by `created_at` only; row `event_id` differs from `payload.event_id` | VERIFIED (E3). Hotfix H9 is the minimal relay fix with no schema change; FE-M07 completes status, replay and ordering |
| D11 | Idempotency state lives in Redis cache with `allkeys-lru` eviction. Not applied to withdrawals or wallet funding | inv-platform #10, inv-providers F-11 |
| D12 | Flat `admin` gate on every money route. No permission checks, no maker-checker, no step-up on any admin money route | inv-platform #1, #2; E8 (`POST auth/2fa/challenge` exists but no middleware consumes it) |
| D13 | Provisioning is not crash-safe and can create duplicate provider transactions | inv-providers F-07 |
| D14 | Tatum signature scheme in code (hex HMAC-SHA512) may differ from Tatum's documented Base64 scheme | inv-providers F-04, NEEDS_VERIFICATION against a live delivery |
| D15 | Unknown provider outcome is retried, not reconciled (audit H-17, extends H-8). `createExecution` runs before any local intent row exists and without a client reference; a timeout after the provider created the transaction leaves no local record and the retry posts again. Orders without a selected provider can be routed to another provider on retry | VERIFIED in code (E4: `ProvisionDepositAddress.php:37,78,90,127`, `OrderService.php:137-146`, `LiquidityRouter.php:188-250,366`, `ChangeNowProvider.php:215-266,482-490`); reproduction NEEDS_VERIFICATION |
| D16 | No canonical asset identity; balances pool across networks (audit H-18). `wallets` unique `(user_id, currency_id)` with no network; `asset_networks.contract_address` has no uniqueness; classic `USDT` coexists with live-synced `USDT-<NET>` rows | VERIFIED schema (E5); data NEEDS_VERIFICATION |
| D17 | Sanctions, KYC-document and wallet-address screening is an internal stub that always returns `clear` (audit H-19) | VERIFIED (E8: `ScreeningService.php:54,81,110,162-167`) |
| D18 | Hold accounting is undefined and has a double-reduction hazard (audit M-21). `placeHold` posts nothing; `consume()` and `release()` only flip status and track no amount; settling by posting a debit while the hold stays active reduces available twice | VERIFIED (E6: `LedgerService.php:149-195`, `LedgerAccount.php:98-112`, `BalanceHold.php:57-66`); not live, only tests call it |

Defect numbering note: the plan text asks for D14 to D17 for the new items, but D14 is already the Tatum signature item in this document, so the four new items are D15 to D18.

---

## 3. Target architecture overview

### 3.1 Principle: a modular monolith with explicit ledger-centered boundaries

The current code is organised by technical type (`app/Models`, `app/Services`, `app/Jobs`, `app/Exchange`). The target does not move files wholesale. It introduces a namespace per bounded context for new code and migrates existing classes behind those boundaries only when they are touched. New code goes under `app/Domain/<Context>`; existing services keep their paths and become adapters or are wrapped.

```mermaid
flowchart TB
  subgraph Edge[Edge layer]
    HTTP[Controllers and FormRequests]
    WH[Webhook ingress]
    ADM[Admin controllers]
  end
  subgraph Gov[Governance]
    AUTHZ[Permissions and policies]
    APPR[Approval requests: maker-checker]
    AUD[Audit log]
  end
  subgraph Core[Financial core]
    MONEY[Money and Asset registry]
    PRICE[Pricing: quotes, rate snapshots, rounding]
    WAL[Wallet: balances, reservations]
    LED[Ledger: journals, postings, periods]
    WF[Workflow: transactions and execution intents]
  end
  subgraph Ext[External boundary]
    PROV[Provider adapters]
    CHAIN[Chain verifier]
  end
  subgraph Rel[Reliability]
    OUT[Outbox and relay]
    IDEM[Idempotency store]
    REC[Reconciliation]
    INV[Invariant verifier]
  end
  Edge --> Gov --> Core
  WF --> LED
  WAL --> LED
  PRICE --> WF
  WF --> PROV
  WF --> CHAIN
  Core --> OUT
  Edge --> IDEM
  REC --> LED
  REC --> PROV
  REC --> CHAIN
  INV --> LED
  INV --> WAL
```

### 3.2 Layer rules

1. Controllers never touch balances. They call a use-case service.
2. Only the ledger service writes `journal_entries` and `ledger_postings`. Wallet balance changes happen only through the wallet service, which calls the ledger in the same DB transaction.
3. Only the workflow layer changes a transaction's status, and it writes the status change, the execution intent record where an external call follows, the ledger effect and the outbox row in one transaction.
4. Provider adapters never write money tables. They return verified-shape DTOs and the workflow decides.
5. Redis is used for queues, locks, rate limits and caches. No financial fact exists only in Redis.

---

## 4. Component placement

### 4.1 Money and asset foundation (FE-M01)

| Item | Placement |
|---|---|
| `Money` value object (BCMath, asset-aware, rounding policies) | `app/Domain/Money/` (new). Pure PHP, no DB access. Stored as `decimal` strings; PHP never holds a float. |
| Rounding policy resolver (`HALF_UP`, `HALF_EVEN`, `FLOOR`, `CEILING` by operation and asset) | `app/Domain/Money/Rounding/` and a config table `rounding_policies` (new, small). |
| Asset registry | Extend existing `currencies` and `asset_networks` (`app/Models/Currency.php`, `app/Models/AssetNetwork.php`, `app/Models/Network.php`). Add columns, not a new table. See 4.1.1. |
| Rate snapshot | New `rate_snapshots` table, referenced by `quotes` and `exchange_requests`. Reuses data already stored in `provider_quotes.raw_response`. |

#### 4.1.1 Canonical asset identity and pooled balances (correction 5; D-08, D-15, D-16; INV-ASSET-1..3)

**Current implementation status: PARTIALLY_IMPLEMENTED (gap 1.12), MISSING for pooled-balance resolution (gap 1.13).** Verified schema (E5):

| Table | Facts |
|---|---|
| `currencies` | `code` (widened to 30), `symbol`, `type` enum `fiat/crypto/stablecoin`, `source` enum `classic/live`, `decimal_places` default 2. Unique `code` restored by `2026_08_20_154038_cleanup_duplicate_currencies_and_restore_unique_constraint.php` (content NEEDS_VERIFICATION, has a MySQL branch) |
| `networks` | `identifier` unique (`TRC20`, `ERC20`, `BEP20`, `SOL`), `chain_id`, confirmation and enable flags. No canonical code, no family |
| `asset_networks` | `currency_id`, `network_id`, nullable `contract_address` (no unique, no format check), `decimals` default 6, limits, `unique(currency_id, network_id)` |
| `wallets` | `unique(user_id, currency_id)`, `balance`, `frozen_balance`, `pending_balance`. No network column |
| `wallet_transactions`, `ledger_accounts` | no network column; ledger accounts are per `currency_id` |
| `wallet_addresses` | `network_id` nullable; unique `(address, network_id)` |
| `blockchain_deposits` | free string `network_identifier`; `unique(tx_hash, network_identifier)` |
| `orders` | sell and buy `currency_id` and `network_id` (the swap flow is network-aware at order level) |

Two mechanisms coexist for one real-world asset: a seeded classic `USDT` row with several `asset_networks` rows (`database/seeders/NetworkSeeder.php`, from notes), and live-synced rows such as `USDT-TRC20` (`app/Jobs/SyncChangeNowCurrencies.php`, `SyncSimpleSwapCurrencies.php`, code truncated to 30 characters, from notes). Which users hold both: NEEDS_VERIFICATION (data query).

**Target behaviour.** One canonical asset is one `currencies` row, identified by one `asset_key`. Balances are keyed by canonical asset. No two network variants of a token share a balance. No new `assets` table (D-08).

**Entities and keys (reusing existing tables):**

| Concept | Table and column | Role | Change (expand only) |
|---|---|---|---|
| Canonical asset | `currencies` row | One row per `asset_key` | add `asset_key` (unique, nullable until backfill), `asset_type`, `underlying_currency_id` (nullable self-FK), `legacy_pooled` (bool) |
| Network | `networks` | The chain | add canonical `code` (`BTC`, `ETH`, `TRON`, `BSC`, `POLYGON`, `SOLANA`) and `family` (`bitcoin`, `evm`, `tron`, `solana`); keep `identifier` as an alias. Bitcoin and Polygon rows are not seeded today (notes) and need owner approval (G1) |
| Deployment of an asset on a network | `asset_networks` | Trusted metadata: contract, decimals, limits | add `contract_address_normalized`, `is_native` (bool) |
| Display symbol | `currencies.symbol`, `currencies.code` | Display and provider mapping only. Never an identity key | none |
| Balance | `wallets`, `ledger_accounts`, `wallet_transactions` | Keyed by `currency_id` = canonical asset | none structurally |

**`asset_key` format and uniqueness (INV-ASSET-1).** `fiat:<ISO code>` (for example `fiat:BDT`); `<NETWORK_CODE>:native` for a native asset (contract NULL, `is_native = true`); `<NETWORK_CODE>:<normalized contract>` for a token. Unique indexes: `currencies.asset_key`; `asset_networks (network_id, contract_address_normalized)` where not null; `asset_networks (network_id)` where `is_native`. This enforces uniqueness of (network, normalized contract address) and gives a native sentinel (`native`, NULL contract).

**Contract normalisation per network family (D-16).** EVM: lower-case hex with `0x`; mixed-case input must pass EIP-55 checksum validation or be rejected. Tron and Solana: base58 is case-sensitive; store as given after base58 and length validation; never lower-case. Bitcoin: native only. Validation runs on the admin write path (maker-checker for changes, M09b) and in the backfill report; a failing row is listed, never altered.

**Native, wrapped, bridged.** Native = the network gas asset, no contract. Wrapped = a token on the same network that represents another asset one-to-one by contract (for example WETH on Ethereum); `underlying_currency_id` points to the native asset. Bridged = a token minted on another network by a bridge; `underlying_currency_id` points to the origin-chain asset and `asset_type = bridged`. Each has its own `asset_key` and is never fungible with its underlying (INV-ASSET-2). `asset_type` values: `fiat`, `native`, `token`, `stablecoin`, `wrapped`, `bridged`. Existing `fiat/crypto/stablecoin` stay and map: `fiat` to `fiat`, `stablecoin` to `stablecoin`, `crypto` with a contract to `token`, `crypto` without a contract to `native`. Whether wrapped or bridged assets are supported at all: Q23.

**Decimals source of truth (D-15, INV-ASSET-3).** `asset_networks.decimals` only. `currencies.decimal_places` becomes a display hint and must equal it on write. Webhook or provider decimals never override it; a mismatch opens a case. Raw on-chain integer units are stored with each deposit (M06) so no precision is lost. Which code reads `decimal_places` today: NEEDS_VERIFICATION.

**Network identifiers.** `networks.identifier` (`TRC20`), scanner canonical names (`TRON`, `BSC`, `POLYGON`, `SOLANA` at `app/Services/Blockchain/TatumBlockchainScanner.php:440-443`, from notes) and the free string `blockchain_deposits.network_identifier` map through one function to `networks.code`. Deposit matching compares `(asset_key, network, contract)` of the observed transfer with the order's sell asset. A mismatch is stored in `unmatched_deposits` (6.2), never credited.

```mermaid
erDiagram
  NETWORKS ||--o{ ASSET_NETWORKS : hosts
  CURRENCIES ||--o{ ASSET_NETWORKS : deployed_as
  CURRENCIES ||--o| CURRENCIES : underlying
  CURRENCIES ||--o{ WALLETS : balance_of
  CURRENCIES ||--o{ LEDGER_ACCOUNTS : accounts_for
  NETWORKS {
    bigint id
    string code
    string family
    string identifier
  }
  ASSET_NETWORKS {
    bigint id
    bigint currency_id
    bigint network_id
    string contract_address_normalized
    boolean is_native
    int decimals
  }
  CURRENCIES {
    bigint id
    string asset_key
    string asset_type
    bigint underlying_currency_id
    boolean legacy_pooled
    string symbol
  }
  WALLETS {
    bigint user_id
    bigint currency_id
    decimal balance
  }
  LEDGER_ACCOUNTS {
    string code
    bigint currency_id
    string account_type
  }
```

**Mapping from existing data:**

| Existing | Becomes |
|---|---|
| Live-synced `currencies` rows such as `USDT-TRC20`, `USDT-ERC20` (`source = live`) | Canonical assets. `asset_key` derived from the network suffix plus the contract from `asset_networks` or the provider. Rows with no resolvable contract go to a manual mapping list |
| Classic `USDT` row with several `asset_networks` rows | `legacy_pooled = true`. Not a canonical asset. It is the legacy pooled bucket. New deposits into it are blocked after stage S3 |
| `asset_networks (currency_id, network_id, contract_address, decimals)` | Trusted deployment metadata. Each classic `(currency, network)` pair that holds real funds gets a canonical per-network currency row, reusing the live-synced row when one exists |
| `networks.identifier`, scanner names, `blockchain_deposits.network_identifier` | Canonical `networks.code` and one mapping function used by every writer |
| `currencies.type` | `asset_type` as above |

**Pooled USDT resolution (balances in the classic `USDT` wallet of unknown network origin).**

- Rule: after migration every balance is keyed by a canonical asset id. A pooled balance is never silently assigned to a network.
- Attribution evidence, in order: (1) `deposit_requests.wallet_address_id` to `wallet_addresses.network_id` (nullable); (2) `blockchain_deposits.network_identifier` for the user's order-linked deposits; (3) `wallet_transactions` reference types; (4) `withdraw_requests.withdrawal_details` network, as a negative signal only (content NEEDS_VERIFICATION). What cannot be attributed is the **unattributed remainder**.
- Journals: reclass is one approved journal per user and asset: debit the legacy pooled customer account, credit the canonical per-network customer account, same amount, reference type `asset_reclass`. It is never an update of a balance or of a posted row. It needs M02 (authoritative ledger), M09a and M09b (maker-checker), and G1 and G2.
- Unattributed remainder (owner decision Q22): (a) assign to a default network chosen by the owner and notify users; (b) keep it in the legacy pooled bucket, non-tradable, withdrawable only to a network where the owner has proven treasury cover, reconciled in aggregate against the sum of the network treasury accounts, and let the user elect a network at the next withdrawal; (c) refuse withdrawals until the user elects. Recommendation: (b) as an interim with an owner-set sunset date. The legacy bucket is the only named exception to INV-ASSET-2. The verifier monitors it (aggregate treasury at least aggregate liability).

**Staged, non-destructive migration and backfill:**

| Stage | Content | Rollback |
|---|---|---|
| S0 | Read-only audit queries: duplicate contracts, `code` collisions after 30-character truncation, number of pooled wallets and totals per asset, attribution coverage. Results go to the review | none needed |
| S1 | Expand: nullable columns, no constraints | leave in place |
| S2 | Backfill `asset_key` and normalized contract in resumable batches. Ambiguous rows are listed, not changed | clear the new columns |
| S3 | Add unique indexes `NOT VALID`, validate after a clean audit. Block new deposits into `legacy_pooled` | drop the index |
| S4 | Shadow attribution report written to `reconciliation_items` | none |
| S5 | Approved reclass journals in batches | reverse with `LedgerService::reverse()` |
| Contract | Retiring the legacy bucket | later owner decision only |

No row is dropped or renamed at any stage.

**Existing components to reuse:** `currencies`, `networks`, `asset_networks` (`app/Models/Currency.php`, `Network.php`, `AssetNetwork.php`), `NetworkSeeder`, the live-sync jobs, `TatumBlockchainScanner`, `LedgerService::reverse()`, `reconciliation_items`.

**Required changes:** the columns, indexes, mapping function and S0 to S5 above. Admin write path validates normalisation; changes to `asset_networks` contract or decimals need maker-checker (the existing comment in `Admin/NetworkController::assetNetworkUpdate` defers it, from notes).

**Dependencies:** M01 (registry), M02 (reclass journals), M09a and M09b (approval), M06 (deposit matching and raw units).

**Risks:** pooled USDT cannot be attributed (R16, high); live-synced code truncation collisions; the registry change alters rows that guest quotes use (GX-5). Mitigation: S0 first, additive columns, no row renamed or deactivated without authorization.

**Tests and acceptance:** AT-M01-05 to AT-M01-09, AT-M02-12, AT-M06-02, AT-M06-10, guest regression AT-M01-10.

**Human approval requirements:** G1 (network list, default network, chart mapping), G2 (reclass journals), owner written decision on Q22 and Q23, maker-checker per reclass batch. **Guest Exchange:** guest quotes keep using the same currency rows and codes. Renaming codes or deactivating live-synced rows is GX-5 and REQUIRES EXPLICIT OWNER AUTHORIZATION. None proposed.

### 4.2 Ledger

| Item | Placement |
|---|---|
| Journal and posting model | Keep `ledger_accounts`, `journal_entries`, `ledger_postings` and `app/Services/LedgerService.php`. Extend, do not replace. |
| Chart of accounts | Existing `account_type` set (`customer_asset`, `customer_liability`, `platform_treasury`, `fee_revenue`, `provider_receivable`, `provider_expense`, `network_expense`, `refund_liability`, `suspense`, `provider_payable`). Add `fx_clearing`, `rounding_adjustment` where needed. Treasury and settlement additions (`funds_in_transit`, `bank_mfs_clearing`, optional `settlement_receivable`) are proposed in section 15 and need accounting review (Q32). There is no `reserved_funds` account: reservations are off-ledger encumbrances and post nothing (4.3, INV-HOLD-1). Naming and normal-side metadata are an FE-M02 design task. |
| Idempotent posting | Add `journal_entries.idempotency_key` with a unique index, and unique `(reference_type, reference_id, entry_type)`. `LedgerService::post` returns the existing entry on a duplicate key. |
| Multi-currency entries | A journal entry balances **per currency** (sum of debits equals sum of credits for each `currency_id`). Conversions post through `fx_clearing` accounts in both currencies. Today `assertBalanced` sums across currencies (inv-money section 8, NEEDS_VERIFICATION by test). |
| Immutability | Database-enforced. See 4.2.1. |
| Reversal | Existing `LedgerService::reverse()` stays the only correction path. Corrections use new entries linked by `reversal_of`. |
| Accounting periods | New `accounting_periods` (open, closing, closed). Posting into a closed period is rejected by a trigger. A correction in a closed period posts into the current open period with a link to the original. |
| Evidence link | `journal_entries` gets `correlation_id`, `workflow_id` and `source_event_id` columns so audit, outbox and AGIO can join. |

#### 4.2.1 Database-level immutability (PostgreSQL)

App-level hooks do not run for `DB::table()`, bulk queries, raw SQL or FK cascades (inv-platform #5). The target adds, in a reviewed migration (FE-M02):

1. `BEFORE UPDATE OR DELETE` triggers on `ledger_postings` and on posted `journal_entries` that raise an exception, except for the single permitted transition `posted -> reversed` on `journal_entries.status` and its `reversed_at` column.
2. `BEFORE TRUNCATE` trigger on both tables.
3. `CHECK` constraints on `ledger_postings`: `debit >= 0`, `credit >= 0`, and exactly one of `debit`, `credit` is non-zero.
4. Foreign keys from `ledger_postings` to `journal_entries` and `ledger_accounts` change from `ON DELETE CASCADE` to `ON DELETE RESTRICT`. The same change applies to the money tables listed in 4.7. Changing an FK is a schema-only change: no row is touched.
5. The application database role gets no `DELETE` or `TRUNCATE` privilege on ledger tables. A separate migration role owns the schema. NEEDS_VERIFICATION of current role setup (`init-db.sh`, `.docker/postgres/*`, not reviewed).

Trigger behavior on PostgreSQL 16 is the documented design target. Triggers are tested in a pgsql test run before rollout (section 11).

### 4.3 Wallet and reservations (correction 6; D-01, D-02, D-07; INV-HOLD-1..3)

**Current implementation status: PARTIALLY_IMPLEMENTED (gap 4.5).** Verified (E6):

- `app/Services/LedgerService.php:149-181` `placeHold` creates a `BalanceHold` row and posts no journal entry (docblock at `:153`: "Does not affect the posting history").
- `app/Models/LedgerAccount.php:98-112`: `computeHeldAmount()` sums active hold amounts; `computeAvailableBalance() = computeBalance() - computeHeldAmount()`; `computeBalance()` is the sum of postings.
- `app/Models/BalanceHold.php:57-66`: `release()` and `consume()` only change `status`; neither posts a journal and neither records a partial amount. Table `balance_holds` has `amount decimal(30,8)`, status `active/released/consumed`, no `consumed_amount`, no expiry, no unique reference.
- Only tests call `placeHold` (`tests/Unit/LedgerServiceTest.php:171,175,191`). No production flow uses holds. `wallets.frozen_balance` is neither read nor written by any money flow (E6).
- Hazard (audit M-21): if a settlement posts a debit while the hold stays `active`, available = (balance minus debit) minus hold, so the amount is reduced twice.

**Decision (D-01, D-02, closes Q15).** A hold is an **off-ledger encumbrance**. Reserving posts nothing. The journal entry is posted once, at settlement. Reserved funds are **computed from active holds**. `wallets.frozen_balance` is not repurposed, cached, read or written. No second reservation table is added (D-07). There is no alternative left open.

**Target behaviour.** Definitions per customer account and canonical asset:

- `L` = ledger balance from postings. Until `fintech.ledger.authoritative` is on, `L` is read from `wallets.balance` and the verifier compares both.
- For hold `i`: `amount_i`, `consumed_i`, `released_i`, `remaining_i = amount_i - consumed_i - released_i`.
- `H = sum(remaining_i)` over holds in status `active` or `partially_consumed`.
- **`Available = L - H`. `Reserved = H`** (computed, never stored).

Operations (one DB transaction each; lock order: request row, wallet row, hold rows):

| Operation | Precondition | Effect | Journal |
|---|---|---|---|
| Reserve `a` | `a <= Available` | insert hold; `H += a`; `Available -= a` | none |
| Settle `s` (partial or full) | `s <= remaining_i` | post ONE journal entry for `s` and `consumed_i += s` in the same transaction; `L -= s`, `H -= s`; `Available` unchanged | one |
| Release `r` (reject, cancel, expiry) | `r <= remaining_i` | `released_i += r`; `H -= r`; `Available += r` | none |
| Settlement with no hold (for example an approved adjustment) | `s <= Available` | posts directly | one |

A hold is terminal (`consumed`, `released` or `expired`) when `consumed_i + released_i = amount_i`. A later settle or release is rejected.

**Invariants.**

- INV-HOLD-1: a hold is an off-ledger encumbrance; reserve never calls `LedgerService::post`.
- INV-HOLD-2: `Available = L - H`; settle posts the journal and consumes the hold in one transaction, so available is never reduced twice.
- INV-HOLD-3: `0 <= consumed + released <= amount`; release after full consumption is rejected; expiry releases the remainder.

**Worked example** (asset USDT, `L = 1000`, one withdrawal hold):

| Step | Action | L | H | Available | Journal |
|---|---|---|---|---|---|
| 0 | start | 1000 | 0 | 1000 | none |
| 1 | reserve 300 for a withdrawal | 1000 | 300 | 700 | none |
| 2 | partial settle 120 (payout sent) | 880 | 180 | 700 | one entry, 120 |
| 3 | release the remaining 180 (request closed) | 880 | 0 | 880 | none |

Check: the total reduction of Available over the lifecycle is 1000 - 880 = 120, equal to the settled amount. Available fell by 300 at step 1 and rose by 180 at step 3. The wrong sequence (post 120 but leave the hold at 300) gives `Available = 880 - 300 = 580`, a double reduction of 120. The single-transaction `HoldService::settle` makes it impossible, and the verifier (4.10) flags any such state as a break.

```mermaid
stateDiagram-v2
  [*] --> active: reserve, no journal
  active --> partially_consumed: settle part, one journal plus consumed amount
  partially_consumed --> partially_consumed: settle more
  partially_consumed --> consumed: remainder settled
  active --> consumed: settled in full
  active --> released: release, no journal
  partially_consumed --> released: release remainder
  active --> expired: expiry job releases
  consumed --> [*]
  released --> [*]
  expired --> [*]
```

**Existing components to reuse:** `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold` (extended, not replaced), `LedgerAccount::computeHeldAmount/computeAvailableBalance`, `WalletLedgerService` (public API `credit`, `debit`, `record` unchanged; it keeps the wallet row lock, VERIFIED near line 44), `WalletResource`.

**Required changes (expand only):**

1. `balance_holds`: add `consumed_amount`, `released_amount` (`decimal(30,8)` default 0), `purpose`, `expires_at`; status values add `partially_consumed` and `expired`; unique `(reference_type, reference_id, purpose)`; CHECK constraints for INV-HOLD-3.
2. A `HoldService` (`app/Domain/Wallet/`, new) is the only writer of `balance_holds`. It exposes reserve, settle, release and expire. Settle calls the ledger and updates the hold in one transaction.
3. Withdrawal: reserve at submit; approve and complete settle the hold into the debit entry; reject releases it. A refund after `processing` is blocked unless chain verification proves the funds were not sent (inv-money 4.2); whether a second-approval path may replace the block is open as Q34.
4. Wallet API: `WalletResource` returns string fields `total`, `reserved`, `available`.
5. Wallet guards: `CHECK (balance >= 0)` on `wallets` unless the account type is flagged as allowed negative. `wallet_transactions` becomes append-only with unique `(reference_type, reference_id, type)`.
6. Request-row locking for the deposit and withdraw controllers is hotfix H7 (fixed lock order: request row, then wallet row). The `ExchangeService` part is GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed.

**Dependencies:** M01 (money type, asset identity), M02 (ledger postings at settlement), M09a (INV-GATE-1: `fintech.reservations.enabled` is a financial-operation flag), H7.

**Risks:** double reduction if a caller bypasses `HoldService` (mitigated by the verifier and a fault-injection test); users see lower available balance at submit, which is a visible behaviour change that needs owner confirmation; backfill of pending withdrawals at cut-over can fail for accounts with insufficient balance (becomes a case, never a forced hold).

**Tests and acceptance:** AT-M04-01 to AT-M04-10, AT-M04-13, AT-M04-14, AT-M02-09 (reservations post nothing). The worked example is AT-M04-10.

**Human approval requirements:** G1 (reservation timing, expiry timeouts under Q5, user-visible change), G2 (independent ledger review), owner written approval before `fintech.reservations.enabled` leaves shadow, and M09a signed off first.

### 4.4 Workflow (durable transaction state machines)

The swap flow already has the best state machine: `Order::TRANSITIONS`, `OrderService::transition()` with a row lock, `order_events` and an outbox write in one transaction (inv-money 7.10, IMPLEMENTED). The target reuses it.

| Item | Placement |
|---|---|
| Order state machine | Keep `app/Services/OrderService.php`, `app/Models/Order.php`, `OrderEvent`. Extend, do not rewrite. |
| Provider execution intent | No `workflow_steps` table is added (decided, D-11). The record of an external side effect is the existing `provider_executions` row with an `intent_state` and a `client_reference` (design in 4.12 and 6.8, INV-PROV-1). The intent row is committed before the provider call. |
| Legacy flows | `deposit_requests` and `withdraw_requests` get the locked-transition pattern: open the transaction, re-read the request row with `lockForUpdate()`, re-check the status on the locked row (compare-and-set), then act. Hotfix H7 applies this to the deposit and withdraw controllers. `exchange_requests` approve, reject and complete (`ExchangeService`) use the same pattern in FE-M04 only after GX-1 authorization (the same methods approve guest-linked requests). |
| External side effects | Intent-first: commit an intent row with an idempotency or client reference before calling a provider. After the call, record the result. A row in `intent` or `unknown` is resolved by querying the original provider with the stored reference, never by repeating a non-idempotent create (fixes D13, D15). |
| Self-requeue loops | Replace unbounded self-dispatch (`RecordBlockchainDeposit`, `VerifyPayout`, `ExecuteProviderOrder`) with state-driven polling: the scheduler selects rows that are due (`next_check_at <= now()`), claims them with `FOR UPDATE SKIP LOCKED`, and updates `next_check_at` with backoff and a deadline. Loss of a Redis job then cannot stop a workflow. |
| Time-outs | Every non-terminal state has a deadline column and a sweeper that opens a `reconciliation_cases` record, not a silent retry. Existing `DetectStuckSwaps` and `RunSwapReconciliation` become consumers of these deadlines. |

Eight fields (milestones FE-M04 and FE-M05; gap rows 4.3, 5.x):

- **Current implementation status:** NEEDS_REFACTORING for the legacy request controllers (E1); IMPLEMENTED for the order state machine (inv-money 7.10); provider intent MISSING (gap 6.17).
- **Target behaviour:** exactly-once state transition per request under concurrency; every external side effect has a durable local record before the call.
- **Existing components to reuse:** `OrderService::transition`, `Order::TRANSITIONS`, `order_events`, `provider_executions`, `DB::transaction`, Eloquent `lockForUpdate`, `OperatorAlert`.
- **Required changes:** as in the table.
- **Dependencies:** H7 (no dependency), FE-M04, FE-M05 (needs M02 and M04).
- **Risks:** deadlock if lock order differs (fixed order: request row, wallet row, hold rows, everywhere; R13); changed bulk semantics (partial success was already possible).
- **Tests and acceptance:** AT-H7-01 to AT-H7-05, AT-M04-11, AT-M05-05, AT-M05-06.
- **Human approval requirements:** owner written approval per hotfix item; reviewer who did not write the code; G2 for FE-M05.

### 4.5 Outbox and reliable messaging

Keep `outbox_events`, `app/Models/OutboxEvent.php`, `app/Services/OutboxEventFactory.php`, `app/Services/OutboxPublisherService.php` (php-amqplib, publisher confirms, exchanges `agio.events`, `agio.dlx`, `agio.retry`) and the command `app/Console/Commands/PublishOutboxEvents.php`. PostgreSQL stays the source of truth for events; RabbitMQ is delivery only.

Hotfix H9 (FE-M00.1, no schema change, owner approval per item) applies the minimal relay fix first: select and publish inside one transaction with `FOR UPDATE SKIP LOCKED`, increment `attempts` on failure only, handle ACK and NACK per row, and raise `OperatorAlert` for rows at the retry cap (`app/Console/Commands/PublishOutboxEvents.php:25-32,55-76`). Acceptance AT-H9-01 to AT-H9-04. The schema-level changes below stay in FE-M07 (AT-M07-01 to AT-M07-06).

Changes (FE-M07, staged):

1. Relay claims rows with `FOR UPDATE SKIP LOCKED` and keeps the claim until the broker confirm is recorded, or uses a `claimed_by`, `claimed_until` lease. Today the lock is released before publish (VERIFIED by inv-agio 2.3, `PublishOutboxEvents.php:24-31`).
2. Split `attempts` into `publish_attempts` (failures only). Add `status` (`pending`, `published`, `failed`, `dead`), `next_attempt_at`, `aggregate_type`, `aggregate_id`, `correlation_id`, `schema_version`, plus an index on `(aggregate_type, aggregate_id, id)`. Today these exist only inside the JSON payload.
3. Rows that exceed the retry limit move to `dead`, raise `OperatorAlert`, and appear in an admin view with a replay action. Nothing is silently dropped.
4. Per-batch confirms are tracked per message so one NACK does not mark 100 rows failed.
5. Add an outbox emitter for every financial event that is missing today: ledger posted and reversed, wallet movement, reservation placed and released, blockchain deposit recorded, payout verified, webhook received and rejected, reconciliation case opened, adjustments, permission and config changes. The factory methods `deposit.*` and `payout.verified` already exist but have no call sites (inv-agio 2.2).
6. Outbox rows are written inside the business transaction at every call site. Sites flagged NEEDS_VERIFICATION: `AuthController` (lines 89, 117, 164), `WalletWithdrawalController:202`, `Admin/KycController`.
7. Keep the consumer contract at-least-once. Consumers dedupe on the payload `event_id`. The outbox row `event_id` and `payload.event_id` are currently different values (inv-agio 2.2). Unify them.

### 4.6 Reconciliation

Keep `app/Services/ReconciliationService.php`, `SwapReconciliationService.php`, `PayoutVerificationService.php`, `app/Jobs/ReconcileWalletBalances.php`, `RunSwapReconciliation`, `DetectStuckSwaps`, `app/Jobs/Blockchain/ReconcileBlockchainDeposits.php`, and the models `ReconciliationRun`, `ReconciliationItem`, `ReconciliationCase`, `RecoveryAction`.

Target scopes:

| Scope | Compares | Status today |
|---|---|---|
| Wallet vs ledger | `wallets.balance` vs ledger customer account balance | MISSING. Existing `reconcileWalletBalances` compares to `SUM(wallet_transactions.amount)` (inv-money section 3). |
| Ledger invariant | Per-currency debits equal credits; no negative balance on restricted account types | IMPLEMENTED daily (`reconcileLedgerInvariant`); NEEDS_VERIFICATION of per-currency logic. |
| Reservation | Hold integrity: `0 <= consumed + released <= amount` per hold, no active hold on a terminal request, no orphan hold, and `Available = L - H` recomputed (a debit posted while its hold is still active is a break, INV-HOLD-2). `wallets.frozen_balance` is not part of this check (D-01) | MISSING |
| Order vs ledger | Every completed order has balanced journals | PARTIAL (`reconcileOrderLedger`, NEEDS_VERIFICATION) |
| Chain vs internal | Deposit and payout records vs an independent chain read | PARTIAL (deposit side only) |
| Provider vs internal | Provider execution status and amounts vs provider API, provider balance vs `provider_accounts` | NEEDS_VERIFICATION |
| Webhook evidence | Stale `received` and `failed` `webhook_events` rows | PARTIAL, no sweeper found |
| Treasury and external statements | On-chain, bank, MFS and provider balances and statement lines vs ledger treasury accounts (section 15, `external_statements`) | MISSING |

Rules for reconciliation output (rule 12 compliance):

1. A reconciliation run writes `reconciliation_items` and opens `reconciliation_cases`. It never edits `wallets`, `ledger_postings` or `orders`.
2. Resolving a case records the decision. If money must move, the resolution creates an `approval_request` (4.8) for a **ledger adjustment** of type `reconciliation_adjustment`, which is posted as a normal journal entry after a different person approves it. This keeps the existing `ReconciliationItem::resolve` semantics (status and note only, VERIFIED by inv-platform section 4).
3. `reconciliation_items.expected_value`, `actual_value`, `difference` are strings today. Add numeric `decimal` columns alongside and fill both; the string columns are kept for compatibility.
4. Every scheduled reconciliation job pings a dead-man switch (only 2 of ~12 scheduled jobs do today, inv-platform section 5).

### 4.7 Governance: access control, maker-checker, audit (correction 3; INV-GATE-1, D-04)

#### 4.7.1 M09a is a mandatory hard gate

**No new financial operation is enabled until FE-M09a is enforced and signed off at gate G3.** "New financial operation" means any flag or code path that newly moves, reserves, posts, approves, adjusts or pays out money, or newly credits a customer balance: `fintech.ledger.authoritative`, `fintech.reservations.enabled`, `fintech.webhooks.verify_onchain` when it changes crediting, pooled-balance reclass, treasury transfers, MFS collection or payout, approval-driven adjustments, reconciliation adjustments. Shadow-mode computation with no effect on balances is not a financial operation. Hotfixes H1 to H9 correct existing behaviour and are not new operations.

Enforcement:

1. Roadmap start-gate item (a milestone whose flag is on the list does not leave shadow until G3 is signed).
2. `config/fintech.php` boot validation refuses `true` for any financial-operation flag while `fintech.governance.enforce` is false (AT-GATE-01).
3. A CI test lists every financial-operation flag and asserts each declares the M09a dependency (AT-GATE-02, AT-M09a-12).

M09a may be built in parallel with FE-M01 in shadow mode only. The earlier wording that M09 "may be pulled forward" is removed: M09a is mandatory.

```mermaid
flowchart TD
  S["Start of any milestone with a financial-operation flag"] --> Q{"fintech.governance.enforce true and M09a signed off by G3?"}
  Q -->|"no"| SH["Shadow mode only, no effect on balances"]
  Q -->|"yes"| EN["Flag may be enabled"]
  SH --> BC["Boot check refuses true, AT-GATE-01"]
```

#### 4.7.2 Minimum permission model (M09a)

**Current implementation status:** PARTIALLY_IMPLEMENTED for the library, MISSING for enforcement. `spatie/laravel-permission` is installed with 9 coarse permissions seeded and none enforced; `app/Policies` does not exist (VERIFIED in this revision, `Test-Path app\Policies` is false, E13). Every `/admin/*` route sits behind the flat `EnsureUserIsAdmin` gate (`app/Http/Middleware/EnsureUserIsAdmin.php:15`).

**Target behaviour.** Permission names are `<domain>.<action>`. Minimum set for M09a (the full catalogue completes in M09b): `wallet.view`, `wallet.adjust.request`, `wallet.freeze`, `deposit.view`, `deposit.confirm`, `withdrawal.view`, `withdrawal.approve`, `withdrawal.process`, `withdrawal.complete`, `withdrawal.reject`, `exchange.approve`, `order.recovery.execute`, `order.force_complete`, `reconciliation.view`, `reconciliation.resolve`, `provider.configure`, `provider.execution.resolve`, `asset.configure`, `currency.configure`, `webhook.retry`, `role.manage`, `user.admin.create`, `kyc.review`, `compliance.view`, `audit.read`, `ledger.view`, `report.view`, `internal.read`, `findings.create`.

Roles seeded additively (none removed): Super Admin (no standing use; break-glass is M09b), Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor (read-only), Support Operator, Service Account (AGIO: `internal.read` and `findings.create` only). Existing admins are mapped to roles by an owner-approved mapping and never automatically to Super Admin (this replaces the earlier "Super Admin mapping" sentence in the stage plan).

Enforcement mechanics: every `/admin/*` route is classified in a generated table (`route -> permission`); `can:` middleware on each route; unclassified routes are DENIED by default; the authorization matrix test fails when a new route is unclassified (AT-M09a-02). The flat `admin` gate stays as the outer layer. A shadow period logs would-deny decisions without denying for two weeks before `fintech.governance.enforce` turns on (AT-M09a-10). Emergency recovery is an owner-held, environment-gated procedure in the runbook, not a code backdoor.

#### 4.7.3 Read-only Auditor role

The Auditor holds only `*.view`, `audit.read`, `ledger.view`, `report.view`, `compliance.view`. A middleware rejects every non-safe HTTP method for a user whose only admin role is Auditor (defence in depth on top of permissions). PII fields are masked unless the owner approves otherwise (G3). No access to Horizon, secrets, webhook retry or KYC document downloads unless granted. Auditor access is itself logged (AT-M09a-04).

#### 4.7.4 Step-up authentication (reuse of existing 2FA work)

Verified existing work (E8): `POST auth/2fa/challenge` (`app/Http/Controllers/Api/TwoFactorController.php:275-310`) verifies a TOTP for the signed-in user with replay protection (`last_used_step`) and returns `verified_at`. The services are `app/Services/Security/TwoFactor/{TotpService,TwoFactorService,TwoFactorChallengeService,RecoveryCodeService}.php`, model `app/Models/UserTwoFactor.php`, routes `routes/api.php:168-184`, tests `tests/Feature/TwoFactor/{TwoFactorEnrollmentTest,TwoFactorLoginTest,TwoFactorSecurityTest}.php`. The task note `.agents/tasks/2fa-task/task.json` says `pending` while `features/FEAT-001..004.json` say `completed`: stale. Test pass status NEEDS_VERIFICATION (not run). Gaps (VERIFIED): no server-side freshness marker is stored, and no middleware or admin route consumes the challenge, so step-up is enforced on no admin money route. A legacy duplicate exists (`app/Services/TwoFactorService.php`, `ProfileController` 2FA routes at `routes/api.php:193-195`); which is live is NEEDS_VERIFICATION and must be reconciled before reuse. Whether admin accounts must enrol in 2FA today: NEEDS_VERIFICATION.

Target: reuse `TwoFactorController::challenge`. Add a freshness marker bound to the Sanctum token id with a TTL (proposed 5 minutes, decision Q5), written when the challenge succeeds, and a `step-up` route middleware that returns 403 `STEP_UP_REQUIRED` when the marker is absent or stale. Applied to: wallet adjust, withdrawal approve/process/complete/reject and bulk, deposit confirm and bulk, exchange approve/complete, force-complete and recovery actions, reconciliation resolve, role and permission changes, admin creation, provider/asset/currency/network configuration, webhook retry. Admin accounts must have 2FA enrolled to reach these routes. A replayed TOTP step is refused (AT-M09a-07).

#### 4.7.5 Eight fields for M09a

- **Current implementation status:** PARTIALLY_IMPLEMENTED for step-up (gap 9.15) and role library; MISSING for permission enforcement (gap 9.3) and Auditor (gap 9.10).
- **Target behaviour:** 4.7.2 to 4.7.4.
- **Existing components to reuse:** `spatie/laravel-permission`, `EnsureUserIsAdmin`, `Admin/RoleController`, the TwoFactor services and `challenge` endpoint, `RequestId` middleware, `activity_log` for role-change logging until M03.
- **Required changes:** permission and role seeder (additive), route classification table, `can:` middleware, Auditor method guard, step-up middleware and freshness marker, boot gate, service-token expiry and ability enforcement for the AGIO identity (INV-AGIO-1, audit M-22), role and permission change logging.
- **Dependencies:** H8 (so audit rows are clean), owner role-to-person mapping, Q5.
- **Risks:** admin lockout (mitigated by shadow period and the owner-held recovery procedure); step-up friction on bulk actions (R14); TOTP clock drift; the Auditor needing data it cannot see.
- **Tests and acceptance:** AT-M09a-01 to AT-M09a-14, AT-GATE-01, AT-GATE-02.
- **Human approval requirements:** G3 (security and privacy), owner written sign-off of the role-to-person mapping. G1 applies to thresholds only, which belong to M09b.
- **Protected module constraint (Guest Exchange):** admin routes for guest documents (`kyc/guest-documents`) are only re-permissioned with the same visible behaviour for authorized roles. A change in behaviour is GX-4 and REQUIRES EXPLICIT OWNER AUTHORIZATION. Regression: AT-M09a-14.

#### 4.7.6 M09b: maker-checker, segregation of duties, audit

Not in M09a; delivered in M09b after the gate.

| Item | Placement |
|---|---|
| Maker-checker | New `approval_requests` (type, subject, payload snapshot, amount, requested_by, status, decided_by, decided_at, reason, expires_at) and `approval_decisions`. A check constraint and a service rule reject `decided_by = requested_by`. Applies to: wallet adjustment, withdrawal approval above a threshold, contract-address and decimals change (`Admin/NetworkController::assetNetworkUpdate` has a comment deferring this, inv-money section 6), recovery-action `force_complete`, reconciliation adjustment, asset reclass journals, treasury sweeps, role grants, provider and asset configuration. Thresholds are owner decisions (Q5). |
| Segregation of duties | Approve, mark-processing and complete on a withdrawal require distinct actors above the threshold. Enforced in the service layer and logged. |
| Audit | Keep `spatie/laravel-activitylog` for user-facing history. Add an append-only `financial_audit_entries` table (hash-chained: `prev_hash`, `entry_hash`) for money, permission and config actions, written in the business transaction, with `request_id` (the `RequestId` middleware exists) and `correlation_id`. Activity-log PII: hotfix H8 replaces `logFillable()` with an explicit allow-list on `User`, `WithdrawRequest` and `DepositRequest` and masks credential keys when `ActivityLogController` returns `properties` (E2). Stored rows are NEEDS_VERIFICATION; scrubbing existing rows edits audit data and needs decision Q13. |
| Break-glass | A time-boxed, logged elevation that raises an alert and requires post-hoc review. Delivered in M09b (design only in this document). |
| Service tokens | Expiry, rotation and ability enforcement (audit M-22, H-14). |

### 4.8 Delete protection for posted financial records

Replace `ON DELETE CASCADE` with `RESTRICT` (or `SET NULL` where the column is nullable and the child is evidence that must survive) on:

`wallets`, `wallet_transactions`, `deposit_requests`, `withdraw_requests`, `orders`, `order_events`, `provider_executions`, `blockchain_deposits`, `blockchain_payouts`, `webhook_events` (via `provider_id`), `ledger_accounts`, `ledger_postings`, `journal_entries`, `balance_holds`, `reconciliation_cases`, `recovery_actions`, `quotes` to `provider_quotes`.

The full list with migration file names is in `inv-money.md` section 2.2. Users and currencies are retired by status (`status = disabled`, `deleted_at` soft delete on users where needed), never by deleting rows. `CurrencyController::destroy` (VERIFIED at line 72, `$currency->delete()`) is changed to a guarded disable that refuses when wallets, postings, requests or orders reference the currency. That is a behavior change for an admin endpoint, so it goes through the API-contract process in section 10.

### 4.9 Idempotency

| Layer | Design |
|---|---|
| HTTP | Keep `app/Http/Middleware/IdempotencyKey.php` but back it with a PostgreSQL `idempotency_keys` table: `(scope, key)` unique, `request_hash`, `status`, `response_code`, `response_body`, `locked_until`, `expires_at`. Redis may cache the lookup, but the table is the authority. Same key with a different request hash returns 422. Apply to withdrawals, deposits, exchange requests, wallet actions and every admin money action. The key is **required** on those routes only after a deprecation window (section 10). |
| Domain | Unique constraints on money-moving rows: `wallet_transactions (reference_type, reference_id, type)`, `journal_entries (idempotency_key)`, `provider_executions (provider_id, client_reference)`, `balance_holds (reference_type, reference_id, purpose)`, `blockchain_deposits (tx_hash, network_identifier, log_index or output index)`, and `orders (quote_id)`. |
| Provider calls | Commit a `provider_executions` intent row with a `client_reference` before the call, and pass the reference to the provider where its API accepts one (4.12, 6.8). ChangeNOW `createExecution` sends no client or idempotency reference today (VERIFIED, `ChangeNowProvider.php:215-266`); other adapters NEEDS_VERIFICATION (Q33). |
| Webhooks | `webhook_events (provider_id, provider_event_id)` unique (exists, VERIFIED by inv-providers F-12). Tatum ingress gets the same table (section 6.3). |

### 4.10 Invariant verifier

A scheduled, read-only job, separate from the writers, in `app/Domain/Invariants/` that checks and records results in `invariant_check_runs`:

1. Per currency, total debits equal total credits.
2. For each wallet, `wallets.balance` equals the ledger customer account balance.
3. For each hold, `0 <= consumed_amount + released_amount <= amount`. For each customer account, `Available = L - H` is recomputed and compared with the value the API returns; a posted settlement whose hold is still `active` is a double-reduction break (INV-HOLD-2). `wallets.frozen_balance` is not checked because it is not used (D-01).
4. No posted journal entry has changed (compare a rolling hash per day with the stored value).
5. Every completed order has the expected journal entries; every journal entry has a source reference.
6. No `money` column holds more decimals than its asset allows.
7. Outbox: no `pending` row older than the SLA; no `dead` row without an acknowledgement.

A failure raises `OperatorAlert` and opens a `ReconciliationCase`. It never fixes data.

### 4.11 Redis role

| Use | Allowed | Notes |
|---|---|---|
| Queues (Horizon) | Yes | Jobs are a delivery mechanism. Every job must be re-derivable from a PostgreSQL row (section 4.4). |
| Locks (`Cache::lock`) | Yes, as a performance guard only | Correctness comes from row locks and unique constraints. |
| Rate limits, throttles | Yes | |
| Idempotency response cache | Cache only | Authority is the `idempotency_keys` table. |
| Balances, reservations, order state, rates used for execution | **No** | |

Operational change: Redis eviction policy `allkeys-lru` (`docker-compose.yml`, VERIFIED by inv-providers F-05 at ~lines 82-86) is wrong for a Redis that holds a queue. Use `noeviction` for the queue Redis, or a second logical Redis instance for cache only. A second Redis container of the same product is configuration, not a new technology. The choice goes to the roadmap as a decision item.

### 4.12 Provider and chain boundary

| Item | Placement |
|---|---|
| Provider adapters | Keep `app/Exchange/Providers/*`, `LiquidityRouter`, `QuoteEngine` (`app/Exchange/QuoteEngine.php`). Add a response validator per adapter (schema, status whitelist, amount parse into `Money`, no `(float)` casts, such as `FixedFloatProvider.php:205,329`). |
| Chain verifier | New `app/Domain/Chain/ChainVerifier` interface. Implementation reuses `app/Services/Blockchain/TatumBlockchainScanner.php` and `BlockchainScannerManager`. It fetches a transaction by `(network, tx_hash)` from an independent read and returns asset, contract, amount in raw units, recipient, confirmations, block hash. Decimals come from the asset registry, not the payload. |
| Webhooks | Provider webhooks keep `app/Http/Middleware/VerifyProviderWebhook.php` and `Api/WebhookController.php`. Fix the `ltrim($candidate, 'sha256=')` character-list bug (inv-providers F-08 at line 111, NEEDS_VERIFICATION by test), bind the timestamp into the signed content where the provider allows it, and read `replay_window_seconds`. Webhook payloads are triggers. State changes use verified data (4.4, 6.2). |
| Tatum webhooks | `app/Http/Controllers/Webhooks/TatumWebhookController.php` gains durable persistence (6.3) and a signature check verified against a real delivery (D14, NEEDS_VERIFICATION). |
| Mock data | `app/Services/MarketService.php` simulated payouts and hard-coded values (inv-money 7.7, NEEDS_VERIFICATION whether reachable) must be removed from customer-reachable paths or labelled and gated (rule 14). |

#### 4.12.1 Provider execution safety invariant (correction 4; INV-PROV-1, D-05)

> **INV-PROV-1.** An unknown or ambiguous provider execution (timeout, connection reset, 5xx after the request was sent, lost or unparseable response, unknown status) is marked `unknown` and reconciled with the ORIGINAL provider by our client reference before ANY retry of the create call and before ANY routing to another provider. If the original provider cannot be queried or cannot answer, no automatic retry or failover happens: a `reconciliation_cases` record is opened and a human with permission `provider.execution.resolve` decides.

**Current implementation status: NEEDS_REFACTORING (gap 6.17, audit H-17).** Verified (E4):

1. Quote-time fan-out is read-only (`LiquidityRouter::fetchBestProviderQuote`, `app/Exchange/LiquidityRouter.php:55-120`); it is not an execution risk.
2. `LiquidityRouter::executeOrder` (`:188-250`) resolves only the quote's selected provider (`resolveProviderForOrder`, `:343-373`) and returns null (manual review) when it is not routable (`:361-362`). It wraps `createExecution` in `DB::transaction` (`:210-212`): a timeout rolls back, leaves no `ProviderExecution` row, and a retry posts again. No production caller was found by grep in `app/`; NEEDS_VERIFICATION outside `app/`. It is not the live path.
3. The live path is `OrderService.php:137-146` (`dispatch_sync(new ProvisionDepositAddress($order->id))`; on any `Throwable` except `ProviderFatalException` it re-dispatches) and `app/Jobs/ProvisionDepositAddress.php` (`$tries = 3`, backoff 10 s). The job calls `$adapter->createExecution($order)` (`:90`) before any local intent row and persists `ProviderExecution` with `firstOrCreate` keyed by the provider's returned id (`:127`). A timeout after the provider created the transaction leaves no local record, and the retry creates a second one.
4. No client reference: `ChangeNowProvider.php:215-266` sends none. `ChangellyProvider.php:163`, `FixedFloatProvider.php:305`, `SimpleSwapProvider.php:137` were not read in detail: NEEDS_VERIFICATION.
5. Adapters map `ConnectionException` and 5xx to a recoverable `ProviderException` and 4xx other than 429 to `ProviderFatalException` (`ChangeNowProvider.php:482-516`). They do not distinguish "request never sent" from "sent, outcome unknown".
6. Failover scenario: orders with a selected provider cannot fail over (`ProvisionDepositAddress.php:68-75`). Orders without one use `LiquidityProvider::routable()->orderBy('id')->first()` (`ProvisionDepositAddress.php:78`, `LiquidityRouter.php:366`), so a retry after provider A's breaker opens can choose provider B while A may already hold a live execution. Reproduction NEEDS_VERIFICATION.
7. Polling: `ExecuteProviderOrder` ignores unknown statuses (`:79-83`); `ChangeNowProvider` maps unknown raw statuses to `pending` (`:353`); `LiquidityRouter::normalizeProviderStatus` (`:302-318`) maps unknown to `reconciliation_required` but `ExecuteProviderOrder` does not use it.

**Target behaviour (reuse `provider_executions`; no new table):**

1. Before any create call, in its own committed transaction, insert a `provider_executions` row with `intent_state = intent`, a generated `client_reference` (UUID), `provider_id`, `order_id`. Unique `(provider_id, client_reference)` and unique `(order_id, provider_id, attempt)`.
2. Call `createExecution` and pass `client_reference` wherever the provider API accepts an external or client id. Per-provider support is Q33.
3. Outcomes: valid id returned means `submitted`; definitive rejection (4xx other than 429, `ProviderFatalException`) means `failed_definite`; ANY other outcome means `unknown`.
4. `unknown` blocks a second create on that provider and any routing to another provider. A job `ReconcileProviderExecution` queries the ORIGINAL provider by `client_reference` (new optional adapter method `findExecutionByClientReference`) with bounded backoff. Found: adopt the provider id and continue. Provider authoritatively reports "not found" after its documented visibility delay: `failed_safe`. Cannot answer: open a case for a human with `provider.execution.resolve`.
5. Only from `failed_safe` may a retry happen, first on the SAME provider with the same `client_reference`. Failover to a different provider requires `failed_safe` or `cancelled_at_original`, and for an order that already has a customer deposit also an explicit human decision (the existing `LiquidityRouter` docblock rule "explicit recovery flow required").
6. Where an adapter cannot look up by client reference, a weaker lookup (destination address, amount, time window) produces a candidate only; a human confirms. No automatic retry.
7. Unknown provider statuses map to `reconciliation_required` in every adapter; the `ExecuteProviderOrder` default branch opens a case.

```mermaid
stateDiagram-v2
  [*] --> intent
  intent --> submitted: valid id returned
  intent --> failed_definite: 4xx rejection
  intent --> unknown: timeout, 5xx, lost or unparseable response
  unknown --> submitted: found at original provider
  unknown --> failed_safe: provider reports not found
  unknown --> case_open: cannot be queried
  case_open --> submitted: human adopts
  case_open --> failed_safe: human confirms absent or cancelled
  failed_safe --> intent: retry same provider same reference
  submitted --> [*]
  failed_definite --> [*]
```

The sequence is in section 6.8.

**Existing components to reuse:** `provider_executions`, `ProvisionDepositAddress`, `ExecuteProviderOrder`, `LiquidityRouter`, `LiquidityProviderInterface` and the adapters, `LiquidityProvider::isRoutable`, `reconciliation_cases`, `OperatorAlert`, the `OrderService::transition` pattern.

**Required changes:** split across milestones. FE-M05: intent row, `client_reference`, `unknown` state, sweeper-driven retry limits instead of self-requeue. FE-M06: adapter lookup capability flag and method, `ReconcileProviderExecution`, router and job refusal while `unknown`, case workflow, status mapping fix.

**Dependencies:** M02 and M04 for M05; M01 and M05 for M06; M09a for the permission `provider.execution.resolve`; Q33.

**Risks:** a provider cannot be queried by our reference, so ambiguity needs humans (R15); the reconcile window delays a customer order; a changed retry path touches the shared guest order path (GX-2).

**Tests and acceptance:** AT-PROV-01 to AT-PROV-08, AT-M06-11 to AT-M06-13, AT-M05-05. The mandatory fault-injection test is AT-PROV-04: fake provider A accepts the create but replies after the client timeout; assert exactly one execution at A, zero create calls to provider B, state `unknown` then adopted after reconcile; repeat with A's breaker open.

**Human approval requirements:** G2 (independent review of the provider boundary), owner written approval of the failover rule, G1 for the policy when a provider does not support lookup. Operators: permission `provider.execution.resolve`.

**Protected module constraint (Guest Exchange):** guest live orders pass through `OrderService::createFromQuote(null, ...)` and `ProvisionDepositAddress` (E4, E9). Normal responses behave identically. Only the ambiguous-outcome path differs. Under flag `fintech.provider.reconcile_first` the default scope excludes orders with `user_id IS NULL` until the owner authorizes it (GX-2, REQUIRES EXPLICIT OWNER AUTHORIZATION). AT-PROV-07 proves guest creation, deposit address display and limits are unchanged. No guest controller, service or route is edited.

---

## 5. Module map: existing code to target component

| Target component | Existing code reused (path) | New or changed |
|---|---|---|
| Money / Asset | `app/Models/Currency.php`, `AssetNetwork.php`, `Network.php`, `database/seeders/NetworkSeeder.php`, `config/exchange.php` (confirmation thresholds) | `app/Domain/Money`, `rounding_policies`, columns on `asset_networks` and `networks` |
| Pricing and rate snapshots | `app/Services/FeeCalculator.php`, `QuoteService.php`, `app/Exchange/QuoteEngine.php`, `QuoteRevalidationService.php`, `ExchangeRateService.php`, `provider_quotes`, `exchange_rate_history`, `quotes.pricing_version` (`'v1'`, `QuoteService.php:31`) | `rate_snapshots`; remove `mt_rand` (D2); fix `getOriginal` ordering bug in `ExchangeRateService.php:86-96` (inv-money 7.3, NEEDS_VERIFICATION) |
| Ledger | `app/Services/LedgerService.php`, `app/Models/LedgerAccount.php`, `JournalEntry.php`, `LedgerPosting.php`, `BalanceHold.php`, `tests/Unit/LedgerServiceTest.php` | idempotency key, per-currency balance check, DB triggers and checks, accounting periods, FX clearing accounts |
| Wallet | `app/Services/WalletLedgerService.php`, `app/Models/Wallet.php`, `WalletTransaction.php`, `Api/WalletController.php`, `Admin/WalletController.php` | H1 `normalize()` fix; M02 stop swallowing errors; M04 off-ledger reservation via `balance_holds` and `HoldService` (4.3); M09b adjust becomes an approval flow |
| Withdrawal and deposit (legacy) | `Api/WalletWithdrawalController.php`, `Admin/WithdrawRequestController.php`, `Api/WalletFundingController.php`, `Admin/DepositRequestController.php`, `DepositRequest.php`, `WithdrawRequest.php` | H7 row-lock plus compare-and-set (deposit and withdraw controllers only); M04 reservation at submit; M05 idempotency; actual-received amount field; M09b approval requests |
| Legacy exchange | `app/Services/ExchangeService.php`, `ExchangeRequest.php`, `Api/ExchangeRequestController.php` | PROTECTED (shared with Guest Exchange). Row-lock transitions in `ExchangeService` and `Admin/ExchangeRequestController` are GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed. Rate snapshot id and held funds for buy requests only through behaviour-preserving changes with AT-M04-14 |
| Swap workflow | `app/Services/OrderService.php`, `app/Models/Order.php`, `OrderEvent.php`, `ProviderExecution.php`, `app/Jobs/ProvisionDepositAddress.php`, `ExecuteProviderOrder.php`, `SyncProviderStatuses.php`, `VerifyPayout.php` | M05 execution intent on `provider_executions` with `client_reference` and `unknown` state (4.12.1, no `workflow_steps` table), M06 reconcile-before-retry, deadline-driven sweeper, unique `orders.quote_id`, ledger errors propagate. Shared with Guest Exchange (GX-2: behaviour-preserving only, AT-PROV-07, AT-M06-14) |
| Blockchain deposit / payout | `app/Jobs/RecordBlockchainDeposit.php`, `app/Jobs/Blockchain/ScanPendingBlockchainDeposits.php`, `ReconcileBlockchainDeposits.php`, `BlockchainDeposit.php`, `BlockchainPayout.php`, `TatumBlockchainScanner.php`, `PayoutVerificationService.php` | chain verifier, asset and network match, raw-unit amounts, bounded polling |
| Webhooks | `Api/WebhookController.php`, `Middleware/VerifyProviderWebhook.php`, `Jobs/ProcessWebhookEvent.php`, `WebhookEvent.php`, `Webhooks/TatumWebhookController.php`, `TatumWebhookSubscription.php` | Tatum raw persistence, stale-event sweeper, `failed()` handler with alert |
| Outbox and messaging | `OutboxEvent.php`, `OutboxEventFactory.php`, `OutboxPublisherService.php`, `Console/Commands/PublishOutboxEvents.php`, `config/rabbitmq.php` | claim lease, status columns, dead state, new event types |
| Reconciliation | `ReconciliationService.php`, `SwapReconciliationService.php`, `Jobs/ReconcileWalletBalances.php`, `RunSwapReconciliation.php`, `DetectStuckSwaps.php`, `Admin/ReconciliationController.php`, `ReconciliationCasesController.php`, `RecoveryActionsController.php` | new scopes, numeric columns, adjustment via approval, dead-man switches |
| Governance | `Middleware/EnsureUserIsAdmin.php`, `Admin/RoleController.php`, spatie permission tables, `spatie/laravel-activitylog`, `Middleware/RequestId`, `Services/OperatorAlert.php`, `Services/Security/TwoFactor/*` | M09a: `app/Policies`, route-permission table, Auditor role, step-up middleware (4.7). M09b: `approval_requests`, `financial_audit_entries`, break-glass |
| Monitoring | `app/Metrics/AppMetricsCollector.php`, `config/prometheus.php`, `.docker/monitoring/*` | FE-QA: alert rule file, latency histogram, financial metrics, runbooks (section 18) |
| Hold service | `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold`, `LedgerAccount::computeAvailableBalance` | FE-M04: `HoldService`, partial consumption columns (4.3) |
| Asset registry | `currencies`, `networks`, `asset_networks` | FE-M01 and FE-M02: `asset_key`, normalized contract, native flag, pooled reclass (4.1.1) |
| Treasury and custody | `ledger_accounts` account types, `LedgerService` account helpers (`:217-269`), `provider_accounts` (writers NEEDS_VERIFICATION), `wallet_addresses` (customer deposit addresses only), `reconciliation_*` | FE-M12: `treasury_accounts`, `external_statements` (section 15) |
| MFS settlement | `payment_methods`, `exchange_requests` (read-only link, GX-3), `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, `LiquidityProviderInterface` pattern | FE-M13: `mfs_transactions`, `mfs_events`, `app/Domain/Settlement/Mfs/` (section 16) |
| Compliance | `KycController`, `Admin/KycController`, `ProcessKycDocument`, `ScreeningService`, `RiskCase`, `Admin/ComplianceController`, `JurisdictionService`, `CheckJurisdiction` (GX-4: not modified) | FE-M14: real screening adapter, monitoring rules, case escalation, retention (section 17) |
| AGIO (Laravel side) | `Api/Internal/InternalInvestigationController.php`, `Middleware/VerifyInternalServiceToken.php`, `Console/Commands/IssueInternalServiceToken.php`, `routes/api.php` (internal group) | M11 new evidence endpoints, resource classes with explicit fields, one narrow finding-ingest endpoint (inserts an `agio_finding` case only); M09a token expiry and ability enforcement (INV-AGIO-1) |
| AGIO (Python side) | `agio-investigation/app/messaging`, `investigation`, `integrations/laravel`, `workers/retention.py`, `database`, migrations | new rules, sweeper, retention decision (section 7) |
| Frontend | `frontend/lib/api/http.ts`, `frontend/lib/types.ts`, admin pages under `frontend/app/(admin)/admin/` | decimal-string handling, idempotency header, approval inbox, permission-aware menu |

---

## 6. Data flows

### 6.1 Customer withdrawal with reservation (legacy custodial flow)

The reservation is an off-ledger hold (4.3). Reserve posts no journal entry. The journal entry is posted once, at settlement, in the same transaction that consumes the hold.

```mermaid
sequenceDiagram
  participant U as Customer
  participant API as Withdrawal controller
  participant IDEM as idempotency_keys
  participant HS as HoldService
  participant LED as LedgerService
  participant DB as PostgreSQL
  participant OUT as outbox_events
  U->>API: POST withdraw (Idempotency-Key)
  API->>IDEM: claim key + request hash
  API->>DB: BEGIN
  API->>HS: reserve(amount, asset, request_id)
  HS->>DB: SELECT wallet FOR UPDATE
  HS->>DB: check Available = L - H >= amount
  HS->>DB: insert balance_hold (no journal entry)
  API->>DB: insert withdraw_request(pending)
  API->>OUT: insert withdrawal.submitted
  API->>DB: COMMIT
  API->>IDEM: store response
  Note over API,DB: Approve, process and complete are separate locked transitions.
  Note over HS,LED: Settle posts one journal entry and consumes the hold in one transaction.
```

Approval path: an `approval_request` is created by the maker (admin or approval policy) and decided by a different checker (M09b). Then the transition runs with the request row locked (`SELECT ... FOR UPDATE`) and a compare-and-set on `status = pending`. Payout creation commits an intent row before calling the provider or chain (4.12.1). `complete` requires a verified chain record (6.4); `HoldService::settle` posts the final entry (customer liability down, treasury down, fee revenue up) and consumes the hold in one transaction. `reject` releases the hold; there is no journal to reverse because none was posted. A refund after `processing` is blocked unless chain verification proves the funds were not sent (fixes the gap in inv-money 4.2). Lifecycle diagram and worked example: 4.3 and 6.9.

### 6.2 Deposit detection and crediting (swap flow and legacy)

```mermaid
sequenceDiagram
  participant TAT as Tatum or provider webhook
  participant IN as Webhook ingress
  participant WE as webhook_events
  participant Q as Job
  participant CV as ChainVerifier
  participant REG as Asset registry
  participant WF as Workflow
  participant LED as Ledger
  TAT->>IN: signed payload
  IN->>IN: verify signature, timestamp, replay window
  IN->>WE: insert raw body (unique event id)
  IN-->>TAT: 200
  Q->>WE: claim received event
  Q->>CV: fetch tx by network and hash
  CV-->>Q: asset, contract, raw amount, recipient, confirmations
  Q->>REG: resolve decimals and expected asset for order
  alt asset, network, recipient match
    Q->>WF: record deposit (locked transition)
    WF->>LED: post deposit entry (idempotent)
  else mismatch or unknown order
    Q->>WF: insert unmatched_deposits row (no credit)
  end
```

Differences from today (D8): the verifier result, not the payload, supplies amount, asset and confirmations. A missing amount never defaults to `orders.sell_amount` (`ProcessWebhookEvent`, inv-providers F-02). A transfer that matches no order, or whose asset, network or contract differs, is stored in `unmatched_deposits` (new, decided naming D-11) and opens a case, so funds received for an expired or cancelled order leave evidence (inv-providers F-13). Unmatched value is carried in the `suspense` account once posted (section 15). Decimals come from the asset registry (INV-ASSET-3), and the raw on-chain integer units are stored with the deposit.

### 6.3 Tatum webhook persistence

Add a `webhook_events` row for Tatum deliveries, keyed by the Tatum subscription id plus transaction hash (and log index where applicable). `TatumWebhookController` writes the row and returns 200 before any matching logic. The existing `blockchain_deposits (tx_hash, network_identifier)` unique key stays as the second line of defense.

### 6.4 Payout verification and completion

```mermaid
flowchart LR
  P[Provider reports settlement] --> V[VerifyPayout job]
  V --> C[ChainVerifier: read payout tx independently]
  C -->|matches address, asset, amount, confirmations| OK[blockchain_payouts verified]
  C -->|no evidence yet| W[next_check_at with backoff and deadline]
  C -->|mismatch| X[exception record + alert]
  OK --> D[OrderService::complete]
  D --> L[Ledger: settlement entry]
  D --> O[outbox: payout.verified]
```

Provider status alone cannot complete an order. `confirmations` has no default; a missing value is a failure to verify (fixes `VerifyPayout.php` `?? 1`, inv-providers F-03).

### 6.5 Exchange execution with rate snapshot

```mermaid
sequenceDiagram
  participant C as Client
  participant Q as QuoteService
  participant R as rate_snapshots
  participant O as OrderService
  participant L as Ledger
  C->>Q: request quote
  Q->>R: persist inputs (bid, ask, mid, provider rate, source, timestamp, spread, fee, policy)
  Q-->>C: executable quote with expiry
  C->>O: accept quote (Idempotency-Key)
  O->>Q: lock quote FOR UPDATE, check not expired
  O->>O: create order, copy snapshot id
  O->>L: post entries using snapshot amounts only
```

An executed order never reads current rates. Amounts come from the snapshot and the stored rounding policy; any rounding residual is posted to `rounding_adjustment` and recorded in `rounding_adjustments`. Existing columns `quotes.rate`, `fee_amount`, `provider_fee`, `network_cost`, `platform_fee`, `customer_output`, `pricing_version` are kept; the snapshot adds the missing timestamp, bid and ask, mid-market and spread fields.

### 6.6 Event flow to AGIO

```mermaid
flowchart LR
  BIZ[Business transaction] -->|same tx| OB[(outbox_events)]
  OB --> REL[Relay: claim with lease, publish with confirms]
  REL --> EX[[agio.events]]
  EX --> Q1[[agio.investigation]]
  EX -.fail.-> DLX[[agio.dlx / agio.dead_letters]]
  Q1 --> PYC[Python consumer]
  PYC --> INB[(event_inbox, idempotent)]
  PYC --> ORCH[Orchestrator]
  ORCH -- GET evidence --> LAR[Laravel internal API]
  ORCH --> FIND[(findings, reports)]
  FIND --> CASE[Case surfaced to Laravel operators]
```

Today the last arrow does not exist: findings never reach a Laravel-side case (inv-agio 3.2). The target exposes findings to operators through ONE narrow Laravel ingest endpoint, `POST /internal/investigation/v1/findings` (design only, no route exists today, E10). It can only insert a `reconciliation_cases` record of type `agio_finding` with evidence hashes that Laravel recomputes. It is authenticated with an expiring service token whose identity holds only `internal.read` and `findings.create`. It cannot change balances, post journals, approve anything or edit any other record (INV-AGIO-1, section 7 and 14). A human reviewer decides what happens to the case.

### 6.7 Reconciliation loop

```mermaid
flowchart TB
  S[Scheduler] --> RUN[ReconciliationRun]
  RUN --> A[wallet vs ledger]
  RUN --> B[ledger invariant]
  RUN --> C[reservation vs holds]
  RUN --> D[chain vs internal]
  RUN --> E[provider vs internal]
  A & B & C & D & E --> IT[reconciliation_items]
  IT -->|difference| CASE[reconciliation_cases]
  CASE --> REV[Reviewer investigates]
  REV -->|explained| CL[Close with reason]
  REV -->|needs money movement| AR[approval_request: reconciliation_adjustment]
  AR -->|checker approves| JE[New journal entry, linked to case]
```

No arrow leads from a reconciliation component to a direct balance update.

### 6.8 Provider unknown-outcome flow (INV-PROV-1)

The target sequence. The state machine is in 4.12.1.

```mermaid
sequenceDiagram
  participant J as Provision job
  participant DB as PostgreSQL
  participant A as Original provider
  participant R as Reconcile job
  participant H as Human with provider.execution.resolve
  J->>DB: insert intent with client_reference, commit
  J->>A: createExecution with client_reference
  A--xJ: timeout or 5xx after send
  J->>DB: mark unknown
  Note over J: no second create, no other provider
  R->>A: find by client_reference
  alt found
    A-->>R: execution
    R->>DB: adopt and mark submitted
  else authoritative not found
    A-->>R: not found
    R->>DB: mark failed_safe
    R->>A: retry once with same client_reference
  else cannot answer or no lookup capability
    R->>DB: open reconciliation case
    H->>DB: decide retry, adopt or cancel
  end
```

Order of rules: (1) never create twice at the same provider while `unknown`; (2) never route to a second provider while `unknown`; (3) the lookup goes to the provider that may hold the execution; (4) a human decision is recorded with actor and reason; (5) failover after `failed_safe` for an order that already has a customer deposit is an explicit human decision.

### 6.9 Hold lifecycle (INV-HOLD-1..3)

The lifecycle state diagram and the worked example (reserve 300, partial settle 120, release 180) are in 4.3. Reserve and release post nothing. Settle posts one journal entry and updates the hold in one transaction. The expiry job releases stale holds and raises an alert. Cut-over backfill creates holds for existing pending withdrawals; any account that cannot cover its hold becomes a reconciliation case and is never force-reserved.

---

## 7. AGIO integration target

Inherited from `inv-agio.md`. The investigation service stays a separate Python process with its own PostgreSQL database (`agio_investigation`). That is an existing service, not a new one.

| Concern | Target |
|---|---|
| Naming | No component called "AGIO Sentinel" exists in either repo (inv-agio section 1, git grep). Documents refer to the "AGIO investigation service". If Sentinel is a separate artifact, its location is NEEDS_VERIFICATION. |
| Data access | Read-only GET API stays. Replace raw Eloquent model returns with Laravel API Resources that list fields explicitly. Add evidence endpoints for: reservations, wallet movements, webhook events, reconciliation runs, treasury, approval requests, adjustments, config changes, and global duplicate lookups. Add pagination to unbounded lists. |
| New detections | Duplicate postings, duplicate provider and chain transactions (global), projection drift, negative balances, orphan reservations, asset and network mismatch, maker-checker violations, unexplained treasury movements. See the coverage table in `inv-agio.md` section 3.3. |
| Fail-closed engine | A rule that raises marks the investigation with a new `analysis_failed` status, not "clean" (same status as gap entry 11.18 and `inv-agio.md` section 5; source `P:app/investigation/rules/engine.py:110-115`). Finding dedup keys include the subject id, so a second imbalance in another journal is kept. |
| Sweeper | A scheduled scan so investigations do not depend on one trigger event per order (inv-agio 3.4). |
| Evidence retention | `agio-investigation/app/workers/retention.py` hard-deletes investigations at 90 days. Retention periods per record class are an open legal decision (Q10, counsel; blocks FE-M03, M07, M11, M14). Until Q10 is answered, treat the 90-day deletion as a risk. The proposed default is that Laravel remains the system of record for evidence and AGIO holds expendable copies. |
| Auth | Service token gets expiry, rotation and an owner type check. Internal API access is written to the audit log. |
| Authority | AGIO findings are advisory. They open cases. They do not correct data. LLM output stays non-authoritative (inv-agio 3.5). See "Authority enforcement" below. |

### 7.1 AGIO non-authoritative invariant and enforcement (correction 12; INV-AGIO-1, D-03)

> **INV-AGIO-1.** AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions.

**Current implementation status: PARTIALLY_IMPLEMENTED (gap 11.24).** Verified (E10):

- The Laravel internal group `routes/api.php:493-516` (prefix `internal/investigation/v1`, middleware `throttle:api` and `auth.internal`) has GET routes only (20 routes). `InternalInvestigationController` has no `create/update/delete/save` call.
- The Python client uses `httpx` GET calls only (`P:app/integrations/laravel/blockchain.py:18-42`); its own POST routes (`P:app/api/v1/investigations.py:312,370`) write only to its own database. Python has `investigation_database_url` for its own PostgreSQL (`P:app/core/config.py:27`) and no Laravel database URL.
- Gaps: `app/Console/Commands/IssueInternalServiceToken.php:17-28` creates a normal `users` row (`service-investigation@internal.agio`, no admin flag, no role) with a Sanctum token with ability `service:internal`. `VerifyInternalServiceToken` checks the ability but never `expires_at` (from notes). Sanctum does not enforce abilities on plain `auth:sanctum` routes unless an abilities middleware is added, so this token may authenticate on ordinary user routes (NEEDS_VERIFICATION by test; audit M-22). The `admin` middleware would still return 403 for it (no admin flag or role). No test proves the AGIO credential cannot reach a write route. Whether the broker user can publish to `agio.events` or other exchanges: NEEDS_VERIFICATION. The static `admin_api_key` is compared with `!=` (`P:app/api/dependencies.py:56-60`).

**Target behaviour.** Five enforcement layers, all required:

1. **No database path.** No Laravel DB credential and no DB role for AGIO. The Python service holds only its own database URL. (A read-only DB role is not applicable today because there is no DB path; if one is ever added it must be a read-only role.)
2. **API.** The internal group stays GET-only, plus ONE narrow ingest endpoint that can only insert a `reconciliation_cases` row of type `agio_finding` with evidence hashes. Laravel recomputes the hashes.
3. **Identity.** A dedicated service principal (a non-admin identity with no role) holding only `internal.read` and `findings.create`. It holds no `approval.*`, `adjustment.*`, `ledger.*`, `wallet.*` or admin permission. The token expires, is rotated, and its ability is enforced by middleware on every route it can reach (M-22).
4. **Broker.** The AGIO RabbitMQ user is consume-only on `agio.investigation`; it has no publish permission on money exchanges (NEEDS_VERIFICATION of today's permissions).
5. **Tests.** A route-introspection test: every route reachable with the AGIO credential is GET or the ingest route. A negative test per write route family returns 403. A static test shows the Python repository has no Laravel write client.

```mermaid
flowchart LR
  subgraph PE["PaymentExchange Laravel"]
    OB["Outbox events"]
    API["Internal GET API"]
    ING["Finding ingest, inserts agio_finding case only"]
    CASE["reconciliation_cases"]
    FIN["Wallets, ledger, orders, approvals"]
  end
  subgraph AG["AGIO Python service"]
    CON["Consumer"]
    RUL["Rule engine"]
    DBA["Own investigation database"]
  end
  OB --> CON
  CON --> RUL
  RUL --> API
  RUL --> DBA
  RUL --> ING
  ING --> CASE
  CASE --> HU["Human reviewer"]
  HU --> FIN
  ING -. "no path" .-> FIN
```

**Existing components to reuse:** the GET-only internal group, `VerifyInternalServiceToken`, `IssueInternalServiceToken`, `reconciliation_cases`, the Python client, outbox events.

**Required changes:** ingest endpoint (M11), service principal and permissions (M09a), token expiry and ability enforcement (M09a), broker permission check (M11 start), the three tests above.

**Dependencies:** M07, M08, M09a; Q1 (what "AGIO Sentinel" is, if a separate artifact).

**Risks:** the ingest endpoint becomes a write path (mitigated by case-only insert and hash recompute); a mis-scoped token (mitigated by AT-M09a-11); AGIO findings flood the case queue (rate limit and dedup key).

**Tests and acceptance:** AT-M09a-11, AT-M11-07, AT-M11-08, AT-M11-09, AT-M14-08 (AGIO cannot close a compliance case).

**Human approval requirements:** G3 for the service identity and the ingest endpoint; owner approval of Q1 and the evidence-retention policy (Q10). No financial decision is made by AGIO. A human with the right permission resolves every case.

---

## 8. PostgreSQL as consistency authority

1. Every financial fact is a PostgreSQL row. Redis and RabbitMQ can be emptied without losing a financial fact; recovery replays from PostgreSQL (outbox, workflow rows, webhook evidence).
2. All writes that must be consistent share one transaction on the **primary**: request row, reservation, journal entry, wallet projection, workflow step, outbox row, audit row.
3. Isolation: default `READ COMMITTED` plus explicit row locks (`FOR UPDATE`) and unique constraints. `SERIALIZABLE` is not required if the locking rules in 4.3 and 4.4 are followed. Where a balance check spans multiple rows, take locks in a fixed order (wallet id ascending) to avoid deadlocks. Adopting `SERIALIZABLE` anywhere is a later decision.
4. Constraints are the last line of defense: `CHECK` on amounts and balances, `UNIQUE` on idempotency keys and external references, `RESTRICT` FKs, immutability triggers.
5. Read replicas: `DB_READ_HOST_1/2` and `sticky=true` are configured (`config/database.php`, inv-platform section 5). Money checks, limit checks and reconciliation use the primary connection. Replica lag effect on current read paths is NEEDS_VERIFICATION. Reports and AGIO evidence reads may use replicas, with the lag disclosed in report metadata.
6. Money type: `decimal(p,s)` columns. Target precision is `numeric(38,18)` for on-chain asset amounts so 18-decimal tokens are not truncated; existing columns are `decimal(30,8)` and `decimal(24,8)` (VERIFIED by migrations as recorded in inv-money 2.1). Widening a column is non-destructive but rewrites the table on some PostgreSQL versions; the plan is in 9, stage 4.
7. Backups: a verified backup and a restore test precede every schema stage (section 10). Current deploy runs `migrate --force` without a pre-migration backup (inv-platform #18).

---

## 9. Infrastructure decisions

| Question | Decision |
|---|---|
| New microservice? | No. All new code is inside the Laravel monolith as modules. The Python service already exists. |
| New database? | No. One PostgreSQL cluster for Laravel. The Python service keeps its own database as today. |
| New message broker? | No. RabbitMQ stays. No Kafka, no SQS. |
| Event store product? | No. The outbox plus `order_events` plus ledger are the event record. |
| Search or OLAP store? | No. Reports run on PostgreSQL (replica allowed). Revisit only if measured load requires it. |
| Redis | Stays. Eviction policy changes for the queue (4.11). |
| Cache for ledger balances | Not introduced. Balances are computed from the wallet projection and verified, not cached elsewhere. |
| Libraries | BCMath is already used. `brick/money ^0.14.0` is already declared in `composer.json` (line 14) and `brick/math` is installed with it (`composer.lock`), but nothing under `app/` imports `Brick\` (gap analysis 0.1 item 16). Decided (D-10): the PHP `Money` type wraps `brick/money`; no new PHP dependency and no in-house BCMath wrapper alternative. Only the frontend decimal library choice stays open (Q7). |
| New treasury registry table? | Yes: `treasury_accounts` (new), because nothing equivalent exists (`wallet_addresses` holds customer deposit addresses only). Also `external_statements`, `external_statement_lines`, `mfs_transactions`, `mfs_events`, `unmatched_deposits`. All other treasury, MFS and compliance work extends existing tables (section 15 to 17). |
| New HTTP/gateway or custody product? | No. Key custody, any third-party custodian and any MFS aggregator are owner decisions (Q31, Q24). The design assumes none. |

---

## 10. Migration, backfill and rollback strategy

### 10.1 Ground rules

1. **Expand, migrate, contract.** First add (nullable columns, new tables, new code paths behind flags). Then backfill and dual-write. Then enforce. Remove old paths only in a later release, and only for items the user approves.
2. **Non-destructive.** No migration in this program drops a column, deletes a row, or edits a posted ledger row. Backfills only insert or fill new nullable columns.
3. **Backward-compatible API.** Existing request and response shapes are kept. New fields are additive. New required headers (for example `Idempotency-Key`) are optional first, logged when absent, and become required only after a documented window and a client update (the Next.js client sends none from admin money pages today, inv-platform section 7). Any breaking change needs an explicit migration plan and approval.
4. **Feature flags** (config-driven, default off) per behavior change. Each flag has an owner, a rollout plan, and a removal date.
5. **Shadow before enforce.** New invariants and reconciliation scopes run in report-only mode first and are tuned before they alert or block.
6. **One schema owner.** Migrations are written against PostgreSQL and run in a pgsql test run. The cleanup migration `2026_08_20_154038` has a MySQL branch (inv-money section 1), and a from-scratch run on PostgreSQL is NEEDS_VERIFICATION.
7. **No duplicate concepts.** The complete list of new tables, only where nothing exists: `rate_snapshots`, `rounding_policies`, `rounding_adjustments`, `idempotency_keys`, `accounting_periods`, `ledger_account_mappings`, `financial_audit_entries`, `approval_requests`, `approval_decisions`, `approval_limits`, `break_glass_grants`, `external_statements`, `external_statement_lines`, `provider_responses`, `unmatched_deposits`, `invariant_check_runs`, `treasury_accounts`, `mfs_transactions`, `mfs_events`. Extended existing tables: `currencies`, `networks`, `asset_networks`, `balance_holds`, `provider_executions`, `outbox_events`, `reconciliation_items`, `reconciliation_cases` (adds type `agio_finding`), `journal_entries`, `ledger_accounts`, `webhook_events`, `blockchain_deposits`, `blockchain_payouts`. Not used (decided): `assets`, `financial_audit_log`, `financial_findings`, `deposit_exceptions`, `workflow_steps`.

### 10.2 Stages

Stage 2 (governance minimum, M09a) is a hard gate before any stage that enables a new financial operation (INV-GATE-1, 4.7.1). Stages 3 to 5 may run in shadow before stage 2 is signed off, but nothing that moves, reserves, posts or approves money is switched on.

| Stage | Content | Behavior change for users | Gate to proceed |
|---|---|---|---|
| 0. Safety net | Backup and restore drill; pgsql test DB in CI; characterization tests for current money paths (wallet, withdrawal, deposit confirm, legacy exchange, order flow); guest regression baseline (AT-QA-08) | None | Tests green on a restored copy |
| 1. Hotfixes H1 to H9 (FE-M00.1, owner approval per item) | H1 `normalize()` (D1); H2 remove `mt_rand` (D2: keep last rate, mark stale, alert; default pending Q21); H3 `ltrim` signature bug; H4 currency-delete guard; H5 reject unsigned webhooks outside `local` and `testing`; H6 secret rotation by the owner; **H7** request-row locking in the deposit and withdraw controllers (D3; the `ExchangeService` part is GX-1, not proposed); **H8** activity-log allow-list and read-time masking (E2; existing-row scrub is Q13); **H9** outbox relay minimal fix (D10) | Bug fixes only. Rate staleness may surface as a stale flag instead of a drifting rate (visible, needs owner confirmation). H4 returns 409 instead of cascading | Characterization tests plus AT-H1 to AT-H9 |
| 2. **Governance minimum (M09a), hard gate** | Permissions seeded and enforced on every `/admin/*` route (deny by default), read-only Auditor role, step-up authentication reusing the 2FA challenge, AGIO service identity with expiry and ability enforcement, boot gate for financial-operation flags. Shadow period of two weeks first | Admins get roles from an owner-approved mapping; money actions need a fresh 2FA challenge. Existing admins are never mapped automatically to Super Admin | G3 signed; AT-M09a-01 to AT-M09a-14, AT-GATE-01, AT-GATE-02 |
| 3. Money type and registry | `Money` wrapping `brick/money`; canonical asset columns and S0 to S3 of 4.1.1; network canonicalisation; precision validation on input; rounding policies (default equals current behavior: truncation at scale 8) | None by default | Golden-value tests comparing old and new calculations; S0 audit clean |
| 4. Ledger hardening, shadow, then DB enforcement | Idempotency keys, per-currency balance check, errors propagate in a flagged mode; ledger-vs-wallet reconciliation in report-only mode; backfill missing journals as **new** entries flagged `backfill`; then `CHECK` constraints, immutability triggers, `RESTRICT` FKs, unique constraints on money-moving rows | Operations that relied on cascade delete or duplicates now fail with a clear error. `fintech.ledger.authoritative` needs stage 2 signed off | Drift report reviewed; pre-checks show zero violating rows; G2 |
| 5. Reservation and execution intent | Off-ledger holds (`HoldService`, 4.3); full request-row locking; provider execution intent and `unknown` state (4.12.1); bounded polling; Tatum persistence; pooled-balance reclass S4 and S5 (4.1.1) | Withdrawal submit reduces available balance immediately; users see the reserved amount (visible, needs owner confirmation). `fintech.reservations.enabled` needs stage 2 signed off | Concurrency tests; fault-injection tests (AT-PROV-04); G1, G2 |
| 6. Maker-checker and audit (M09b) | Approval requests, `financial_audit_entries`, break-glass, thresholds | Adjustments and large withdrawals need a second approver | G1 thresholds; AT-M09b-01 to AT-M09b-08 |
| 7. Outbox and AGIO | Relay status columns, replay and ordering (M07); new event types; evidence endpoints; AGIO rules and sweeper; narrow finding-ingest endpoint | None for customers | Consumer contract tests; AT-M11-07, AT-M11-09 |
| 8. Treasury, MFS, compliance | FE-M12 treasury and custody, FE-M13 BDT/MFS settlement, FE-M14 fraud, AML and compliance (sections 15 to 17) | New admin workflows; legal answers needed first | G1, G2, G3, G4 as listed in each section |
| 9. Monitoring and NFR | Alert rules, dead-man switches, latency histogram, backup and restore automation, drills, financial reports, runbooks (section 18) | None | Alert test fire; AT-NFR-01 to AT-NFR-08 |

Stage order is the proposal that matches the Roadmap section 2 order table. The Roadmap owns sequencing and effort.

### 10.3 Backfill design

1. **Wallet to ledger.** For each wallet, compare `wallets.balance` with the ledger customer account balance. Where they differ, do not change either. Produce a drift report. The reviewed outcome becomes an `opening_balance` or `reconciliation_adjustment` journal entry through maker-checker. Unknown history stays `NEEDS_VERIFICATION` until a human decides.
2. **Missing journals for historical orders and requests.** Generate entries from the existing rows with `entry_type = backfill`, `source_reference` pointing to the original row, and the original timestamp in `effective_at`. They post in the current accounting period.
3. **Rate snapshots for historical orders.** Build from `quotes` and `provider_quotes.raw_response` where present. Rows without evidence get `snapshot_status = unavailable`. No rate is fabricated or recomputed with today's data.
4. **Idempotency and reference uniqueness.** Before adding a unique index, run a duplicate scan. Duplicates are listed for review. They are not deleted.
5. **Asset identity.** Follow stages S0 to S3 of 4.1.1: read-only audit first; then backfill `asset_key`, `asset_type`, normalized contract (per network family, D-16) and canonical network codes from existing rows. Ambiguous live-synced codes (truncated at 30 characters in `Jobs/SyncChangeNowCurrencies.php` and `SyncSimpleSwapCurrencies.php`, inv-money section 6) and contracts failing validation are listed for manual mapping, never changed automatically. Additive columns only; no `currencies` row is renamed or deactivated (GX-5).
6. **Outbox.** Backfill the new columns from the JSON payload for rows not yet published. Published rows keep their payload.
7. **Holds at cut-over.** Create holds for existing pending withdrawals. Failures (insufficient balance) become cases; no hold is forced and `wallets.frozen_balance` is never written (AT-M04-13).
8. **Pooled USDT.** Follow S4 and S5 of 4.1.1: a shadow attribution report first, then approved `asset_reclass` journals per user and asset through maker-checker. The unattributed remainder follows the owner decision Q22 (recommended: legacy pooled bucket with an aggregate reserve check and a sunset date). No balance is updated directly.
9. Backfills run in batches, are resumable (progress recorded per batch), run with a statement timeout, and are re-runnable without side effects.

### 10.4 Rollback strategy

| Layer | Rollback |
|---|---|
| Code path | Feature flag off returns the previous behavior. The old code stays until the contract step. |
| Additive schema (new tables, nullable columns) | Left in place. They are harmless when unused. Down migrations drop nothing that holds data. |
| Constraints and triggers | Each is a separate migration with a tested down step. Constraints are first created `NOT VALID` and then validated, so a failure does not block writes. A trigger can be disabled by the schema owner role during an incident. Every disable is logged. |
| Reservation (stage 5) | Flag off stops new holds. Existing holds are released by a reviewed script through `HoldService::release` (a release posts no journal entry because the reserve posted none); settled amounts stay posted and are corrected only by reversing entries; balances are not edited directly. |
| Backfilled entries | Reversed with `reverse()`, not deleted. |
| Data repair | If a deployment corrupts data, restore from the pre-stage backup into a **separate** instance, compare, and apply a reviewed correction. No in-place `UPDATE` of balances or ledger rows. |
| Release | Deploy is blocked until backup, migration dry run on a restored copy, and tests pass. This also requires changing the current workflow, which has no test gate and runs `migrate --force` (inv-platform #18). The deploy change goes through the roadmap. |
| Decision points | After each stage, a go or no-go review using the stage's gate in 10.2. |

Every migration carries a rollback note: what it changes, how to reverse it, and whether reversal loses information (the target is "no").

---

## 11. Verification strategy (summary)

Detailed test requirements are in `FINTECH_GAP_ANALYSIS.md`. Architectural requirements:

1. A pgsql test database for any test that exercises constraints, triggers, locking or `decimal` rounding. The test base class uses `DatabaseTransactions` on one connection (inv-platform section 3), which cannot reproduce real concurrency, so concurrency tests use separate connections and processes.
2. Property tests for `Money` (commutativity of addition, no value created by split and sum, rounding residual recorded).
3. Ledger tests that bypass Eloquent (`DB::table()->update`) and assert the trigger blocks them.
4. Crash tests that kill a job between each workflow step and assert resumption without a duplicate provider call or ledger entry.
5. Duplicate delivery tests for webhooks, outbox messages and HTTP retries.
6. Authorization tests: every `/admin/*` route returns 403 for a non-admin and for an admin missing the permission.
7. Contract tests for the internal investigation API, shared with the Python repo.
8. A CI job that runs the suite. None exists today; `.github/workflows/deploy.yml` is the only workflow (inv-platform section 3).

---

## 12. Spot-verification record

Checked in this step against the working tree:

| Claim | Result |
|---|---|
| `WalletLedgerService::normalize()` is `rtrim(rtrim($value,'0'),'.') ?: '0'` | VERIFIED, `WalletLedgerService.php:216-218` |
| Journal and ledger failures are caught and only logged | VERIFIED: `WalletLedgerService.php:209`, `OrderService.php:260` and `:422` use `catch (\Throwable $e)`. Log-only behavior at those sites was taken from the investigation notes. |
| `ExchangeRateService` applies `mt_rand` drift | VERIFIED, `ExchangeRateService.php:81` |
| `CurrencyController::destroy` calls `$currency->delete()` with no guard | VERIFIED call at `Admin/CurrencyController.php:72`; "no guard" taken from the note |
| Files cited in section 5 exist | VERIFIED by existence check for services, controllers, middleware, models, jobs and config. One correction: `RecordBlockchainDeposit` is `app/Jobs/RecordBlockchainDeposit.php`, not under `app/Jobs/Blockchain/`. `ScanPendingBlockchainDeposits` and `ReconcileBlockchainDeposits` are under `app/Jobs/Blockchain/`. |
| `agio-investigation` layout: `app/{api,core,database,integrations,intelligence,investigation,messaging,models,schemas,workers}`, `migrations/versions` | VERIFIED by directory listing |
| `app/Policies` does not exist | VERIFIED in revision 2 (directory check false; `app/` contains Console, Contracts, Exceptions, Exchange, Http, Jobs, Mail, Metrics, Models, Notifications, Providers, Services). Re-confirm at the M09a start gate |
| Request-row concurrency pattern (D3) | VERIFIED in source (E1), race outcomes not executed |
| Outbox relay defects (D10) | VERIFIED in `app/Console/Commands/PublishOutboxEvents.php:25-32,55-76` (E3) |
| Activity-log exposure (H8) | VERIFIED in code: `User.php:78-80` uses `logFillable()`, fillable includes `password` and `two_factor_secret`, `ActivityLogController` returns `properties` unfiltered (E2). Stored rows NEEDS_VERIFICATION |
| Provider retry path (D15) | VERIFIED in code (E4); reproduction NEEDS_VERIFICATION |
| Holds are off-ledger (D18) | VERIFIED: `LedgerService.php:149-181`, `LedgerAccount.php:83-112`, `BalanceHold.php:57-66` (E6) |
| Asset schema (D16) | VERIFIED migrations (E5); data NEEDS_VERIFICATION |
| MFS is manual only | VERIFIED by grep over `app/`, `config/`, `database/`, `routes/`, `tests/` (E7); no bKash, Nagad or Rocket API client |
| Screening stub | VERIFIED: `ScreeningService.php:162-167` always returns `clear` (E8) |
| 2FA challenge without freshness | VERIFIED: `TwoFactorController.php:275-310`; no middleware consumes it (E8). Test results not run |
| AGIO GET-only access | VERIFIED: `routes/api.php:493-516` and Python client GET calls (E10) |
| No backup or latency metric configuration in the repository | VERIFIED by grep (absence only); production setup NEEDS_VERIFICATION (E11) |
| Gap-analysis reference | Corrected from "gap analysis 0.16" to "gap analysis 0.1 item 16" (section 9) |

Facts not verified in this step and carried as NEEDS_VERIFICATION: PostgreSQL migration run from scratch; the test suite is green; concurrency outcomes; the Tatum signature scheme against a live delivery; whether `MarketService` simulated data is customer-reachable; `composer.json` dependencies; the role and grant setup in `init-db.sh`; which deployment path (GitHub Actions or Ansible) is live; consumer ordering assumptions in the Python service; existence of "AGIO Sentinel" outside the two repositories.

---

## 13. Decisions

Decided items are stated as facts in the sections above, with their D-ID. The open questions are kept only in the Roadmap decisions register (Roadmap section 9: 16 DECIDED, D-01 to D-16; 32 OPEN, Q1 to Q5, Q7 to Q14, Q16 to Q34; Q6 and Q15 are closed). This document does not repeat the option lists.

Decided and applied here: D-01 reserved funds are computed from active holds and `wallets.frozen_balance` is unused (Q15 closed; 4.3); D-02 holds are off-ledger encumbrances (4.3); D-03 AGIO is non-authoritative (7.1); D-04 M09a is mandatory (4.7.1); D-05 INV-PROV-1 (4.12.1); D-06 Guest Exchange is protected (1.1); D-07 reservations reuse `balance_holds`; D-08 one canonical asset per `currencies` row (4.1.1, Q6 closed); D-09 reuse existing tables and services; D-10 `Money` wraps `brick/money` (section 9); D-11 naming (`financial_audit_entries`, `unmatched_deposits`, intent on `provider_executions`); D-12 no new microservice, database or broker; D-13 reconciliation never auto-corrects; D-14 FE-M00.1 is H1 to H9 per item; D-15 `asset_networks.decimals` is the source of truth; D-16 per-family contract normalisation.

Open questions that affect this architecture (answers by the named owner, in writing, before the milestone that is blocked):

| Question | Affects section | Blocks |
|---|---|---|
| Q1 what "AGIO Sentinel" is | 7.1 | FE-M11 |
| Q2 custody model | 4.8, 15 | FE-M02 design, M04, M08, M12 |
| Q3 settlement arrangements | 15, 16 | FE-M02, M08, M12 |
| Q4 rounding policy | 4.1 | FE-M01 |
| Q5 maker-checker thresholds, role-to-person mapping, step-up TTL | 4.7 | FE-M09a (mapping, TTL), FE-M09b |
| Q7 frontend decimal library | 9 | FE-M10 |
| Q9 backfill versus opening balances | 10.3 | FE-M02 |
| Q10 retention and erasure law | 7, 17 | FE-M03, M07, M11, M14 |
| Q12 infrastructure (DB roles, queue Redis eviction, broker HA, Alertmanager, TLS) | 4.11, 18 | FE-M02, M05, M07, QA |
| Q13 scrub of existing activity-log rows | 4.7.6 | FE-M03 |
| Q21 rate staleness behaviour (default: keep last rate, stale flag, alert) | 10.2 stage 1 | H2 |
| Q22 pooled USDT unattributed remainder | 4.1.1 | FE-M02 reclass |
| Q23 wrapped and bridged assets | 4.1.1 | FE-M01 data model only |
| Q24 MFS providers and API terms | 16 | FE-M13 |
| Q25 MFS settlement cycle, fees, reversal liability | 16 | FE-M13 |
| Q26 KYC vendor and tiers | 17 | FE-M14 |
| Q27 sanctions and screening vendor and lists | 17 | FE-M14 |
| Q28 Travel Rule applicability | 17 | FE-M14 |
| Q29 approval of NFR values | 18 | FE-QA, activation of M02, M04, M05, M07 |
| Q30 hosting facilities (managed PostgreSQL, PITR, replicas, regions) | 18 | FE-QA, FE-M12 |
| Q31 key custody and treasury policy | 15 | FE-M12 |
| Q32 chart-of-accounts approval by a qualified accountant | 15 | FE-M02, M12, M13 |
| Q33 per-provider lookup by client reference | 4.12.1 | FE-M06 |
| Q34 reject of a withdrawal after processing | 4.3 | FE-M05, FE-M09b |

---

## 14. Invariants and enforcement

Twelve invariants. Each has an enforcement mechanism, an independent detector and acceptance tests. "Verifier" is the read-only job in 4.10. "AGIO" is advisory only.

| ID | Statement | Enforcement | Detector | Acceptance tests | Owner |
|---|---|---|---|---|---|
| INV-GATE-1 | No new financial operation is enabled before M09a (minimum permissions, read-only Auditor role, step-up authentication) is enforced and signed off (G3). Shadow computation with no effect on balances is not a financial operation. H1 to H9 are not new operations | `config/fintech.php` boot validation refuses `true` for any financial-operation flag while `fintech.governance.enforce` is false; CI check; roadmap start-gate item | CI flag-list test | AT-GATE-01, AT-GATE-02, AT-M09a-12 | Security lead |
| INV-PROV-1 | An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider (marked `unknown`, looked up by client reference). If the provider cannot answer, a human with `provider.execution.resolve` decides | Intent row with `client_reference` committed before the call; adapter `findExecutionByClientReference`; router and job refuse create-retry and alternate provider while `unknown`; unique `(provider_id, client_reference)` | Verifier: executions in `unknown` older than the window; AGIO | AT-PROV-01 to AT-PROV-08 | Engineering lead |
| INV-AGIO-1 | AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions. | No DB credential; GET-only API plus one narrow case-only ingest endpoint; dedicated service principal with `internal.read` and `findings.create`; consume-only broker user; route test in both repositories | Route-introspection CI test | AT-M09a-11, AT-M11-07, AT-M11-09 | Security lead |
| INV-GUEST-1 | Guest Exchange (legacy manual guest flow and guest live orders) is unchanged by any milestone: same routes, same limits, same provider behaviour | Protected-module rule; no edits to the files in 1.1; guest regression in every milestone | Hash check of the protected files; `GuestLiveOrderTest` | AT-H7-05, AT-M01-10, AT-M02-14, AT-M04-14, AT-PROV-07, AT-M06-14, AT-M12-08, AT-M13-10, AT-M14-09, AT-M09a-14, AT-QA-08 | Project owner |
| INV-REC-1 | Reconciliation never auto-corrects. A discrepancy becomes a case; money moves only through an approved, ledger-posted adjustment | Static test that reconciliation code never writes `wallets.balance` or posts a journal without `approval_id`; split permissions | Static test | AT-M08-06 | Finance owner |
| INV-HOLD-1 | A hold is an off-ledger encumbrance. Reserving posts no journal entry. The journal entry is posted once, at settlement | `HoldService` is the only writer of `balance_holds`; reserve never calls `LedgerService::post` | Posting count before and after reserve | AT-M04-02 | Finance owner |
| INV-HOLD-2 | `Available = L - H` where H is the sum of remaining active hold amounts. A settlement posts the journal and consumes the hold in one transaction, so available is never reduced twice. A settlement without a hold must satisfy amount <= available | `HoldService::settle` single transaction | Verifier recomputes Available; fault-injection test | AT-M04-03, AT-M04-08, AT-M04-10 | Finance owner |
| INV-HOLD-3 | `0 <= consumed_amount + released_amount <= amount`; terminal when equal; expiry releases the remainder; release after full consumption is rejected | CHECK constraint, service guard, unique `(reference_type, reference_id, purpose)` | Verifier | AT-M04-05, AT-M04-06 | Finance owner |
| INV-ASSET-1 | One canonical asset has one `asset_key`, unique by (network, normalized contract address or native sentinel). No two `currencies` rows share an `asset_key` | Unique index on `currencies.asset_key`; unique `(network_id, contract_address_normalized)` on `asset_networks`; per-family normalisation | S0 audit queries; verifier | AT-M01-05 | Engineering lead |
| INV-ASSET-2 | Assets with different `asset_key` are never fungible: no netting, no pooled balance, no implicit conversion. A wrapped or bridged asset is distinct and linked to its underlying. The legacy pooled bucket is the only named exception | Ledger accounts and wallets keyed by canonical asset; reclass only by approved journals | Verifier: aggregate treasury at least aggregate liability for the legacy bucket | AT-M01-09, AT-M02-12 | Finance owner |
| INV-ASSET-3 | Decimals and contract address come only from verified registry metadata (maker-checker), never from a webhook or provider payload | `asset_networks.decimals` is the source; payload decimals are ignored or compared, and a mismatch opens a case | Case count | AT-M01-06, AT-M06-10 | Engineering lead |
| INV-LEDGER-1 | A posted journal entry is immutable; errors are corrected by a reversing entry; no cascade delete reaches posted financial rows | DB trigger, RESTRICT FKs, revoked privileges (M02) | Daily hash comparison in the verifier | AT-M02-03, AT-M02-10 | Finance owner |

---

## 15. Treasury and custody architecture (correction 7; FE-M12, gate G1, G2, G4 where licensing applies)

**Eight fields.**

- **Current implementation status:** MISSING for the registry, bank and MFS balances, statement reconciliation (gap 12.2, 12.4); PARTIALLY_IMPLEMENTED for customer liabilities (12.1), funds in transit and settlement receivable/payable (12.5), suspense (12.6); NEEDS_VERIFICATION for provider balances (12.3). Verified: ledger account types `customer_asset, customer_liability, platform_treasury, provider_receivable, provider_payable, fee_revenue, network_expense, provider_expense, refund_liability, suspense` exist (`2026_08_31_140000_create_ledger_tables.php:31-62`) with helpers at `app/Services/LedgerService.php:217-269`. `wallet_addresses` holds customer deposit addresses only. Writers of `provider_accounts.current_balance` were not found (NEEDS_VERIFICATION). Key custody facts are not known from code (NEEDS_VERIFICATION, Q31). Audit M-25.
- **Target behaviour:** below.
- **Existing components to reuse:** `ledger_accounts`, `journal_entries`, `ledger_postings`, `outbox_events`, `WalletLedgerService`, `LedgerService`, `LedgerAccount::findOrCreateFor`, `ReconciliationService`, `reconciliation_*`, `recovery_actions`, `provider_accounts`, `wallet_addresses`, `OperatorAlert`, `TatumBlockchainScanner` for an independent chain read (with M06 fixes).
- **Required changes:** new `treasury_accounts` registry (kind `hot`, `warm`, `cold`, `bank`, `mfs`, `provider`; network; address or account reference; custodian; signer policy; one ledger account each), new `external_statements` and `external_statement_lines` (immutable, source file hash), new ledger account types `funds_in_transit`, `bank_mfs_clearing`, optional `settlement_receivable`; proof-of-reserves check in the verifier; sweep workflow with maker-checker; no new service.
- **Dependencies:** M02, M04, M08 (statements), M09b (maker-checker), Q2, Q3, Q30, Q31, Q32.
- **Risks:** custody or wallet facts differ from the assumptions (R17); chart-of-accounts errors (needs accountant review, G1); statement formats unknown (Q3). The design assumes nothing about custody or the legal status of the business (Q2, Q17 are legal).
- **Tests and acceptance:** AT-M12-01 to AT-M12-08.
- **Human approval requirements:** G1 (chart of accounts, policy), G2 (independent custody and ledger review), G4 where custody or licensing applies; owner written approval before `fintech.treasury.enabled` leaves shadow; INV-GATE-1 applies (treasury transfers are a financial operation).
- **Protected module constraint (Guest Exchange):** guest live orders are non-custodial with no ledger legs (`user_id NULL`). Treasury accounting reads them only. No change to guest orders (AT-M12-08).

### 15.1 Balance classes

| Class | Meaning | Sub-ledger and source of truth | Ledger account (PROPOSAL, needs accounting review, G1) | Reconciled against | Owner role | Approval |
|---|---|---|---|---|---|---|
| Customer liabilities | What the platform owes customers, per canonical asset | `wallets` and `wallet_transactions` (projection), later the ledger | `customer_liability` (existing) per user and asset; a control account per asset | Sum of wallets; proof of reserves | Finance Admin | G1 |
| Provider balances | Prefunded or receivable balances at liquidity providers | `provider_accounts` (writers NEEDS_VERIFICATION) | `provider_receivable`, `provider_payable` (existing) | Provider balance API or statement | Treasury Operator | G1, G2 |
| Treasury wallets (hot, warm, cold) | Platform-controlled on-chain funds | `treasury_accounts` (new): kind, network, address, custodian, signer policy | `platform_treasury` per treasury account and asset | Independent chain balance query; custodian statement | Treasury Operator; approver Finance Admin | G2; G4 where licensing applies |
| Bank and MFS balances | Fiat settlement accounts (BDT and others) | `treasury_accounts` kind `bank` or `mfs`, plus `external_statements` | `bank_mfs_clearing` (new type) per account | Bank or MFS statement lines | Finance Admin | G1, G2 |
| Funds in transit | Value sent but not yet confirmed at the destination (sweeps, payouts, MFS in flight) | In-transit rows tied to a journal and a reference | `funds_in_transit` (new type) | Confirmation within the SLA; aged items open cases | Treasury Operator | G1 |
| Settlement receivables and payables | Amounts owed by or to providers and MFS operators | Provider and MFS settlement records | `provider_receivable`, `provider_payable`, and `settlement_receivable` only if the accountant requires it | Settlement statements | Finance Admin | G1, G2 |
| Suspense | Unmatched or unexplained funds | `suspense` (exists) and `unmatched_deposits` evidence | `suspense` per asset | Cases; maximum age SLA | Reconciliation Operator; closure by Finance | G1 |

### 15.2 Rules

1. **Proof of reserves (monitoring, not correction).** For each asset, customer liability must be covered by treasury plus provider-held assets plus recorded in-transit. A shortfall raises an alert and opens a case. It never auto-corrects (INV-REC-1).
2. Every treasury movement is a journal entry linked to a reference, an on-chain hash or statement line, and an approval. Hot-to-cold and cold-to-hot sweeps need maker-checker (M09b).
3. Sub-ledger to general-ledger control: wallet totals per asset equal the customer liability control account, checked daily (AT-M12-05).
4. External statement reconciliation uses `external_statements` and `external_statement_lines` (immutable, with a source file hash), per-asset tolerances, and cases for breaks (M08, AT-M12-06, AT-M08-07).
5. Key custody (who holds keys, signing policy, any custodian) is not known from the code. The design does not assume it (Q31).
6. These documents never assert the custodial status of the business. Q2 and Q17 are legal questions for counsel.
7. No new service. `treasury_accounts` is added only because nothing equivalent exists.
8. Funds in transit older than the SLA open a case (AT-M12-04). Suspense items age and alert (AT-M12-07).

### 15.3 Proposed chart-of-accounts mapping (needs human accounting review, Q32, G1)

| Event | Debit | Credit |
|---|---|---|
| Customer deposit confirmed | treasury account, or `funds_in_transit` until confirmed | `customer_liability` |
| Swap leg | as in the M02 posting design, through `fx_clearing` | |
| Withdrawal settled at broadcast | `customer_liability` | `platform_treasury` |
| Sweep between platform accounts, at send | `funds_in_transit` | source treasury account |
| Sweep, at confirmation | destination treasury account | `funds_in_transit` |
| Provider prefund | `provider_receivable` | treasury |
| MFS collection | `bank_mfs_clearing` | `customer_liability` |
| MFS settlement received at the bank | bank account | `bank_mfs_clearing` |
| Unmatched deposit | treasury | `suspense` |
| Fees | | `fee_revenue`, `network_expense` |

These are proposals. No posting design is final until G1 and an accountant sign off.

### 15.4 Flow

```mermaid
flowchart LR
  CU["Customer liabilities per asset"] --- PR{"Proof of reserves check"}
  HW["Hot wallets"] --> PR
  WW["Warm wallets"] --> PR
  CW["Cold wallets"] --> PR
  PB["Provider prefunded balances"] --> PR
  BK["Bank and MFS balances"] --> PR
  IT["Funds in transit"] --> PR
  PR -->|"shortfall"| CS["Reconciliation case, no auto-correction"]
  HW -->|"sweep, maker-checker"| IT
  IT --> CW
  CH["Chain balance query"] -.-> HW
  CH -.-> CW
  ST["Bank and MFS statements"] -.-> BK
  PA["Provider balance API"] -.-> PB
  SU["Suspense"] --> CS
```

---

## 16. BDT/MFS settlement architecture (correction 8; FE-M13, gates G1, G2, G3, G4)

**Verified current state (E7).** There is no API integration with bKash, Nagad or Rocket. bKash and Nagad exist as static merchant account numbers seeded as payment methods (`database/seeders/DatabaseSeeder.php:56-70`) and in subscription tables (`2026_08_17_231932_create_subscription_payment_methods_table.php`, `2026_08_06_141240_create_subscription_orders_table.php`, `app/Http/Controllers/Api/SubscriptionOrderController.php:33-47`). `payment_methods.type` includes `mobile_wallet` (`2026_07_29_101300_create_agio_core_tables.php:47-55`). The user uploads a proof file (`Api/ExchangeRequestController.php:66`) and an admin approves manually through `ExchangeService::approve`. "Rocket" has no match anywhere. There is no webhook route, signature check, statement import, API client or TrxID uniqueness. `exchange_requests.transaction_reference` is a nullable string with no unique index (`2026_08_15_000000_add_transaction_fields_to_exchange_requests.php:15`). `ExchangeRequest::$fillable` lists `transaction_ref`; no migration creating that column was found (NEEDS_VERIFICATION). BDT/MFS settlement today is MANUAL. Which providers will be integrated, directly or through an aggregator, is Q24; until it is answered every adapter name below is a placeholder (NEEDS_VERIFICATION).

**Eight fields.**

- **Current implementation status:** MISSING for adapters (gap 13.1), idempotency (13.3), reversals (13.5), settlement matching (13.6), outage recovery (13.7); PARTIALLY_IMPLEMENTED for transaction references (13.2) and the manual status flow (13.4). Audit M-24.
- **Target behaviour:** 16.1 to 16.7.
- **Existing components to reuse:** `payment_methods`, `exchange_requests` (read-only link; GX-3 forbids changing it), `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, the `ProviderAdapterFactory` and `app/Contracts/LiquidityProviderInterface.php` pattern, `reconciliation_*`, `recovery_actions`, `OperatorAlert`, `LedgerService::reverse()`, `idempotency_keys` (M05).
- **Required changes:** `MfsProviderInterface` with adapters under `app/Domain/Settlement/Mfs/` (no change to `app/Exchange/Providers/*`), new tables `mfs_transactions` and `mfs_events`, statement import into `external_statements`, scheduler sweep, runbook.
- **Dependencies:** M05, M06, M08, M09b, M12, Q24, Q25, Q32.
- **Risks:** provider terms or APIs unavailable (R18); regulatory scope of collecting and paying out BDT (legal question for counsel, G4, Q17); the manual flow must keep working during any rollout.
- **Tests and acceptance:** AT-M13-01 to AT-M13-10.
- **Human approval requirements:** G1 (fees, settlement cycle, chart mapping), G2 (independent review), G3 (credentials and webhook security), G4 (legal scope); owner written approval; INV-GATE-1 applies (MFS collection and payout are financial operations); `fintech.mfs.enabled` stays off until then.
- **Protected module constraint (Guest Exchange):** the legacy guest flow uses `payment_methods` and `exchange_requests`. M13 adds nothing to them (GX-3, REQUIRES EXPLICIT OWNER AUTHORIZATION for any change). Regression AT-M13-10.

### 16.1 Provider adapters

`MfsProviderInterface` offers collect, payout, status by our reference, refund and statement fetch. One adapter per provider or aggregator. HTTP timeouts and the circuit breaker follow M06. Credentials live only in the environment.

### 16.2 Transaction references

Our `client_reference` (UUID) per attempt. The provider's transaction id is stored as `provider_trx_id`. Unique `(provider, provider_trx_id)` and unique `(provider, client_reference)`. A user-supplied TrxID is evidence to match, never a basis to credit. Crediting needs a verified amount (Q16).

### 16.3 Idempotency

Create and refund calls carry `client_reference`. Webhook events dedupe through the existing `webhook_events (provider_id, provider_event_id)`. The HTTP layer uses the M05 `idempotency_keys`. Ambiguous outcomes follow INV-PROV-1: status `unknown`, query the original provider first, never retry blindly.

### 16.4 Status state machine

Allowed transitions go through one service with a row lock and an append-only `mfs_events` row. Terminal states are immutable (same pattern as `OrderService::transition`).

```mermaid
stateDiagram-v2
  [*] --> initiated
  initiated --> pending_provider: request sent with client_reference
  pending_provider --> confirmed: provider confirms
  pending_provider --> failed: definite rejection
  pending_provider --> expired: timeout window passed
  pending_provider --> unknown: ambiguous outcome
  unknown --> confirmed: found at original provider
  unknown --> failed: provider reports not found
  confirmed --> settled: settlement matched
  confirmed --> reversal_requested: refund approved
  settled --> reversal_requested: refund approved
  reversal_requested --> reversed: provider refund confirmed
  settled --> [*]
  reversed --> [*]
  failed --> [*]
  expired --> [*]
```

### 16.5 Reversals

A provider refund call plus a reversing ledger entry through `LedgerService::reverse()`. Approval by maker-checker above a threshold (M09b). Refund evidence is stored. A reversal never edits history.

### 16.6 Settlement matching

Provider settlement files or API lines are imported into `external_statements` and matched to `mfs_transactions` by `provider_trx_id` and amount. Bank credit lines are matched to settlement batches. Unmatched items go to `suspense` and open cases. Tolerance and fee rules per provider (Q25). Matching never changes a balance (INV-REC-1).

### 16.7 Outage recovery

Per-provider circuit breaker. Pending items are polled by a scheduler sweep, not by self-requeue. The existing manual proof-upload flow remains available as the fallback and is not removed or changed. Backlog replay re-queries idempotently by `client_reference`. An incident runbook and a status note are part of the milestone (AT-M13-09).

---

## 17. Fraud, AML and compliance architecture (correction 9; FE-M14, gates G3 and G4)

This is a separately defined scope. It is distinct from M09 (access control) and M11 (AGIO). **No legal conclusion is asserted anywhere in these documents.** Every item marked LEGAL is a legal or business decision that needs counsel (gate G4) and, where relevant, the licensing answer of Q17.

**Eight fields.**

- **Current implementation status:** PARTIALLY_IMPLEMENTED for KYC (gap 14.1), risk limits (14.5), suspicious-activity case handling (14.6), jurisdiction controls (14.8); MISSING for real screening (14.2, audit H-19), transaction monitoring (14.3), Travel Rule (14.4), evidence retention (14.7).
- **Target behaviour:** 17.1 to 17.3.
- **Existing components to reuse:** `KycController`, `Admin/KycController`, `KycDocument`, `ProcessKycDocument`, `ScreeningService`, `ScreeningResult`, `RiskCase`, `Admin/ComplianceController`, `JurisdictionService`, `JurisdictionRule`, outbox events, `reconciliation_cases` pattern, `financial_audit_entries`.
- **Required changes:** real screening adapter with fail-closed behaviour; deterministic monitoring rules producing `RiskCase`; escalation workflow with four-eyes closure; retention schedule job and legal-hold flag; Travel Rule data capture only where counsel says it applies; limit enforcement with hold-for-review.
- **Dependencies:** M03, M09b, G4, Q10, Q17, Q26, Q27, Q28.
- **Risks:** legal answers change scope (R19); a vendor outage blocking customers (fail-closed means review, not silent pass); false positives; PII handling under erasure rules (Q10).
- **Tests and acceptance:** AT-M14-01 to AT-M14-09.
- **Human approval requirements:** G3 (security and privacy), G4 (legal and regulatory counsel). Thresholds and typologies are owned by the compliance officer. Filing and tipping-off rules belong to counsel.
- **Protected module constraint (Guest Exchange):** `CheckJurisdiction`, `GuestLimitService` caps and the guest KYC document flow are not modified (GX-4, REQUIRES EXPLICIT OWNER AUTHORIZATION). Compliance rules apply to registered users. Extending them to guests needs owner authorization. Regression AT-M14-09.

### 17.1 Scope table

| Item | Current status (evidence) | Target behaviour | Legal or business decision | Milestone, gate |
|---|---|---|---|---|
| KYC | PARTIALLY_IMPLEMENTED: user routes `routes/api.php:227-229`, `Admin/KycController.php:75-124` (approve and reject set `users.kyc_status`), `ProcessKycDocument`; no tests found (E8) | Document review workflow with audit, maker-checker for overrides, tiers drive limits | LEGAL: which documents, tiers, retention (Q10, Q26) | M14, G4 |
| Sanctions and address screening | MISSING in effect: `ScreeningService` records results with `provider = 'internal_stub'` and `stubScreeningResult` always returns `clear`, risk score 0 (`app/Services/ScreeningService.php:54,81,110,162-167`) | Real screening adapter. **Fail closed:** in production a stub or an unavailable provider yields `review_required`, never `clear`. Results are immutable | LEGAL: lists, vendor, jurisdictions (Q27) | M14, G3, G4 |
| Transaction monitoring | MISSING (no velocity, structuring or monitoring code found, E8) | Deterministic rules (velocity, structuring-like patterns, high-risk counterparties, first large withdrawal) that open `RiskCase`. Thresholds are data owned by the compliance officer. Shadow first | LEGAL and BUSINESS: thresholds and typologies | M14, G4 |
| Travel Rule | MISSING; no code found | Capture and store originator and beneficiary data fields where applicable. The transport protocol is decided later | LEGAL: applicability, thresholds, jurisdictions (Q28). No protocol design until counsel answers. Capture point candidate `withdraw_requests.withdrawal_details` (NEEDS_VERIFICATION) | M14, G4 |
| Risk limits | PARTIALLY_IMPLEMENTED: `JurisdictionService::assertTransactionLimit` (`:122`), currency daily limit columns; enforcement scope NEEDS_VERIFICATION | Limits per user tier, asset, jurisdiction and velocity; a breach holds the action for review and opens a case; changes under maker-checker | BUSINESS: limit values | M14, G1 |
| Suspicious-activity escalation | PARTIALLY_IMPLEMENTED: `RiskCase` list, review, resolve (`Admin/ComplianceController`, routes `:342-351`) | Escalation levels, four-eyes closure, immutable case notes. External filing is done by the designated officer outside the system. The system records the decision and the evidence | LEGAL: filing duty, authority, timelines, tipping-off rules | M14, G4 |
| Evidence retention | MISSING: no policy, job or config found; AGIO deletes at 90 days (`P:app/workers/retention.py`) | Retention schedule per record class, legal-hold flag, write-once-capable storage, erasure-versus-retention rule | LEGAL: periods per jurisdiction (Q10) | M14, M03, M11, G4 |

### 17.2 Flow and AGIO boundary

AGIO proposes `agio_finding` cases through the narrow ingest endpoint (7.1). A compliance officer triages them. AGIO never decides, never files and never blocks a customer.

```mermaid
flowchart LR
  EV["User and transaction events"] --> TM["Monitoring rules, thresholds owned by compliance"]
  KY["KYC review"] --> RC["RiskCase queue"]
  SC["Screening adapter, fail closed"] --> RC
  TM --> RC
  AF["AGIO finding case"] --> RC
  RC --> CO["Compliance officer decision, four-eyes closure"]
  CO --> EXT["External filing by designated officer, outside the system"]
  CO --> ER["Evidence retention and legal hold"]
```

### 17.3 Verified facts for the record

Admin compliance routes sit under the flat admin gate (`routes/api.php:342-351`): jurisdiction rules, risk cases, screening results, manual `screen-user/{user}`. Automatic screening on withdrawal or exchange was not found (NEEDS_VERIFICATION). Configurable integration seams and a fail-closed screening gate (off by default, guest-order hook only, registered-user wiring design-only) are described in `COMPLIANCE_INTEGRATIONS.md`; no compliance claim is made there. `ScreeningService::screenKycDocument` is called by `ProcessKycDocument.php:35`, whose docblock states that the stub returns `clear`. The AGIO read side exposes `users/{id}/compliance` and `risk-cases/{uuid}` (`routes/api.php:502,513`) with no write path.

---

## 18. Non-functional targets, resilience and recovery (correction 10; FE-QA, decision Q29)

**All values below are PROPOSED and need owner approval (Q29).** The baseline for every target is NEEDS_VERIFICATION: nothing is measured today. Verified (E11): `app/Metrics/AppMetricsCollector.php` registers gauges only (no histogram, so API latency percentiles are not measured); rate limits in `app/Providers/AppServiceProvider.php:97-152` are abuse limits, not capacity targets; Horizon supervisors and `waits` thresholds exist (`config/horizon.php`, values NEEDS_VERIFICATION) with Redis `allkeys-lru` shared with the queue (audit H-9); load scripts `tests/stress/scenarios/*.js` exist and results were never recorded; no backup job, WAL archive or restore runbook was found in the repository (grep of non-vendor config, scripts and docs); deploy runs `migrate --force` with no backup step (from notes); only two scheduled jobs ping an external health check (from notes). Hosting capabilities (managed PostgreSQL, point-in-time recovery, replicas) decide whether RPO and RTO are reachable (Q30).

**Eight fields.**

- **Current implementation status:** NEEDS_VERIFICATION for throughput, latency, availability (gap N.1, N.2, N.4); PARTIALLY_IMPLEMENTED for queue and outbox lag (N.3); MISSING for RTO, RPO, backup restoration, DR drills (N.5 to N.8). Audit M-23.
- **Target behaviour:** the table below.
- **Existing components to reuse:** `AppMetricsCollector`, `config/prometheus.php`, `.docker/monitoring/*` (Grafana dashboards), Horizon, `tests/stress/scenarios/*.js`, `OperatorAlert`, the healthchecks.io pings.
- **Required changes:** latency histogram, outbox lag gauges, alert rules file, dead-man switch per scheduled financial job, synthetic probe, backup and WAL archive configuration, automated restore job, drill reports.
- **Dependencies:** Q12, Q29, Q30; owner milestone FE-QA. The targets are acceptance gates for production activation of M02, M04, M05 and M07, not for shadow runs.
- **Risks:** targets unreachable on current hosting (R20); load tests need a staging copy with anonymised data (Q19).
- **Tests and acceptance:** AT-NFR-01 to AT-NFR-08.
- **Human approval requirements:** owner written approval of values (Q29); G2 reviews drill results and open actions; Engineering lead owns Q30.
- **Protected module constraint (Guest Exchange):** load tests include the existing `guest_exchange.js` scenario read-only. No guest limit, throttle or route changes (AT-QA-08).

| ID | Target | Proposed value | Measurement method | Acceptance test | Current state |
|---|---|---|---|---|---|
| NFR-01 | Transaction throughput | Sustained 10 order creations/s and 100 ledger journal postings/s for 30 min; peak 50 order creations/s for 5 min; zero lost or duplicated financial rows; error rate under 0.1% | k6 scripts (extend `tests/stress/scenarios/*.js`) against a staging copy with production-like data; correctness check after the run: trial balance zero, holds consistent, no duplicate references | AT-NFR-01 | NEEDS_VERIFICATION (scripts exist, results never recorded) |
| NFR-02 | API latency (server side, excluding provider calls) | Reads: p50 <= 150 ms, p95 <= 400 ms, p99 <= 1 s. Money writes: p50 <= 300 ms, p95 <= 800 ms, p99 <= 2 s. Quote endpoint (provider bound): p95 <= 3 s within the existing 8 s provider cap | Prometheus histogram `http_request_duration_seconds` by route class (new, FE-QA), 28-day window; load test confirms | AT-NFR-02 | NEEDS_VERIFICATION (no histogram) |
| NFR-03 | Queue and outbox lag | Horizon queue wait p95: `critical` <= 10 s, `high` <= 30 s, `default` <= 60 s. Oldest unpublished outbox row: warn at 120 s, page at 300 s. Reconciliation run starts within 5 min of schedule | Horizon metrics plus new gauges (oldest unpublished age, failed count); alert rules file; dead-man switch on each scheduled financial job | AT-NFR-03 | PARTIALLY_IMPLEMENTED (`waits` configured, values NEEDS_VERIFICATION; no outbox lag metric) |
| NFR-04 | Availability | Customer API 99.9% monthly (about 43 min downtime); admin API 99.5%; planned maintenance announced 48 h ahead is excluded | External synthetic probe every 60 s on `/health` plus an authenticated read; monthly report; error-budget policy | AT-NFR-04 | NEEDS_VERIFICATION (no SLO) |
| NFR-05 | Recovery time objective (RTO) | Full service restored within 4 h of a declared disaster; database failover within 30 min where a promotable replica exists (compose shows two streaming replicas: topology NEEDS_VERIFICATION) | Timed restore and failover exercises (NFR-07, NFR-08); measured time recorded in `docs/fintech/reviews/` | AT-NFR-05 | MISSING |
| NFR-06 | Recovery point objective (RPO) | PostgreSQL: <= 5 min of committed data (continuous WAL archiving with point-in-time recovery). Redis and RabbitMQ: no financial fact depends on them; losses are rebuilt from PostgreSQL (outbox, intent rows, webhook evidence) | Archive lag metric; restore to a chosen timestamp and compare with the source (row counts, last journal id, trial balance) | AT-NFR-06 | MISSING |
| NFR-07 | Backup restoration testing | Daily full backup plus continuous WAL; automated restore to an isolated instance weekly with integrity checks (row counts, trial balance zero, checksum of ledger postings); a timed full restore monthly checked against RTO; every migration preceded by a verified backup | Scheduled restore job and report; failure pages the on-call; backup-age gauge | AT-NFR-07 | MISSING |
| NFR-08 | Disaster-recovery drills | Tabletop twice a year; full failover exercise once a year; game days for provider outage, broker loss, Redis flush and database restore, each with a written result and tracked fixes | Drill reports in `docs/fintech/reviews/`; open actions reviewed at G2 | AT-NFR-08 | MISSING |

Proposal note: the throughput and latency values are starting points chosen to be tighter than the abuse limits (user 600 requests/min, admin 1000 requests/min) so they are testable. The owner should replace them with business volumes.

```mermaid
flowchart LR
  PG["PostgreSQL primary"] -->|"continuous WAL archive"| WAL["Archive storage"]
  PG -->|"daily full backup"| BAK["Backup storage"]
  WAL --> RS["Weekly automated restore to isolated instance"]
  BAK --> RS
  RS --> CK["Checks: row counts, trial balance zero, ledger checksum"]
  CK -->|"fail"| AL["Page on-call"]
  CK --> RP["Report in docs/fintech/reviews"]
  RP --> DR["Annual failover drill compared with RTO and RPO"]
```

---

## Sign-off

This document is design only and is presented for owner review and WRITTEN approval together with the other three FE-M00 documents. Approval is recorded in the Roadmap sign-off block. No implementation, migration, configuration change, test change or infrastructure change starts before that approval. Guest Exchange remains unchanged.
