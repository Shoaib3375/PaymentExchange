# FE-M00 Fintech Engineering Audit (1 of 4)

Scope: PaymentExchange (Laravel 13, Next.js, PostgreSQL, Redis, RabbitMQ) and `agio-investigation` (Python).
Status: audit only. REVISION 2. DRAFT FOR OWNER REVIEW AND WRITTEN APPROVAL. No application code, migration, config, test, infrastructure or production data was changed.
Companion documents: `FINTECH_GAP_ANALYSIS.md`, `FINTECH_ARCHITECTURE.md`, `FINTECH_IMPLEMENTATION_ROADMAP.md` (the Roadmap carries the master revision log RL-01..RL-21 and the traceability table).

## Revision log (revision 2, owner review 2026-11-16)

This table lists only the sections of THIS document. Source for every row: `owner review 2026-11-16`.

| Correction | Source | Sections changed in this document | Summary |
|---|---|---|---|
| 1. Reconcile Gap Analysis and Roadmap | owner review 2026-11-16 | 9 (finding IDs complete, 57), 9.1, 9.2, 8 | Every finding has an ID that the Roadmap traceability table (Roadmap section 11) maps to a milestone and acceptance tests. New findings H-17, H-18, H-19, M-21..M-25 added (49 -> 57). |
| 2. FE-M00.1 covers request-row concurrency, activity-log PII, outbox relay | owner review 2026-11-16 | 7.20 (new verified evidence), 9 (H-1, H-10, H-12 rewritten), 9.2 | Evidence for hotfixes H7, H8, H9 written with file paths and NEEDS_VERIFICATION markers. |
| 3. M09a mandatory before new financial operations | owner review 2026-11-16 | 7.11, 9 (C-6), 9.1 (INV-GATE-1) | Minimum permission, Auditor and step-up facts added; step-up building block verified, enforcement absent. |
| 4. Provider execution safety invariant | owner review 2026-11-16 | 7.19 (new), 9 (H-8, H-17), 9.1 (INV-PROV-1) | Current retry and failover behaviour on ambiguous executions assessed from source. |
| 5. Canonical asset identity, pooled USDT | owner review 2026-11-16 | 7.2, 9 (H-18), 9.1 (INV-ASSET-1..3) | Current schema relation of currency, network, contract, decimals and asset type documented; pooled USDT gap stated. |
| 6. Accounting treatment of holds | owner review 2026-11-16 | 7.3, 7.4, 9 (M-21), 9.1 (INV-HOLD-1..3) | Current hold behaviour documented as off-ledger; double-reduction hazard recorded. |
| 7. Treasury and custody | owner review 2026-11-16 | 7.15 (new), 9 (M-25), 8 (row 21) | Current state of treasury, provider balances, statements and suspense. |
| 8. BDT/MFS settlement | owner review 2026-11-16 | 7.16 (new), 9 (M-24), 8 (row 22) | Manual-only current state documented. |
| 9. Fraud, AML, compliance | owner review 2026-11-16 | 7.17 (new), 9 (H-19), 8 (row 23) | KYC, screening stub, monitoring, Travel Rule, limits, escalation, retention state. |
| 10. Measurable non-functional targets | owner review 2026-11-16 | 7.13, 7.18 (new), 9 (M-23), 8 (row 24) | Current-state baseline; nothing measured is NEEDS_VERIFICATION. |
| 11. Resolve contradictions and decided options | owner review 2026-11-16 | 0, 3, 7.3, 11, 12 | Q6 and Q15 treated as decided (D-08, D-01); no open alternative remains in this document. |
| 12. AGIO non-authoritative | owner review 2026-11-16 | 6, 7.12, 9 (M-22), 9.1 (INV-AGIO-1), 8 (row 25) | AGIO read and write access verified; enforcement gaps listed. |
| Protected module rule (owner instruction) | owner review 2026-11-16 | 0.1 (new), 7.19, 7.20 | Guest Exchange boundary and shared files stated; no change proposed. |
| Extra consistency fixes | owner review 2026-11-16 | 9.1 | INV-GATE-1, INV-PROV-1, INV-AGIO-1 wording aligned with the other documents; AT-M09a-14 added to INV-GUEST-1. |

## 0. Method and evidence rules

- Sources: four read-only investigations in `.agents/tasks/fintech-m00/` (`inv-money.md`, `inv-providers.md`, `inv-platform.md`, `inv-agio.md`), plus a spot-verification pass against source (section 12).
- Paths are relative to `PaymentExchange/` unless prefixed `P:` (`agio-investigation/`).
- Labels: **VERIFIED** (read in source by the investigator or re-checked in the spot-check), **PROBED** (a pure PHP expression was executed), **NEEDS_VERIFICATION** (inferred, or not executed). Feature status words follow the master instruction.
- No test suite, migration, job or HTTP request was run. Runtime behaviour of races, ledger failures and webhook signatures is therefore NEEDS_VERIFICATION unless stated.
- Existing notes under `.agents/tasks/*.md` and `docs/` were treated as claims, not evidence. Several are stale (see `inv-agio.md` section 0 and `inv-providers.md` section 0).
- No secret values appear in this document. Where a committed credential exists, only its location is given.
- Revision 2 added a second source: `.agents/tasks/fintech-m00/rev2-evidence.md` (files opened and read during the revision). Items there marked "I" (taken from the older notes) stay labelled as such. Nothing was run: no test, query, job or HTTP request.
- Every added requirement or item states eight fields in this order: current implementation status; target behaviour; existing components to reuse; required changes; dependencies; risks; tests and acceptance criteria; human approval requirements. Test IDs (`AT-...`) are defined in Roadmap section 10 and traced in Roadmap section 11.
- Decided items are stated as facts with their decision ID (D-01..D-16). Open items appear only as a Q-ID in the Roadmap decisions register.

### 0.1 Protected modules

> **Guest Exchange is an existing, implemented feature and is PROTECTED.** Its limitations are intentionally set by provider capabilities. No proposal in these documents modifies, refactors, replaces or extends it. Every fintech change must preserve its behaviour. Any change that touches it REQUIRES EXPLICIT OWNER AUTHORIZATION. None is proposed by default. This audit observes Guest Exchange read-only.

Two features share the name (VERIFIED by file reads in revision 2):

- **A. Legacy manual guest exchange** (`guest_exchanges` plus `exchange_requests.guest_exchange_id`): `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, routes `routes/api.php:147-151`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, admin guest documents in `Admin/KycController::guestDocuments`.
- **B. Guest live orders** (provider-backed, no account): `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, routes `routes/api.php:153-161`, migration `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `tests/Feature/GuestLiveOrderTest.php` (19 tests per `.agents/tasks/guest-live-exchange/report.md`, not re-run), `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`.
- **Shared files** (any change must be behaviour-preserving for guests, or it REQUIRES EXPLICIT OWNER AUTHORIZATION): `OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, provider adapters, `QuoteService`, `ExchangeService` approve/reject/complete, `exchange_requests`, `FeeCalculator`, `CheckJurisdiction`, the outbox, `orders`.
- **Preserved behaviour** (from the guest report): limits come from the provider `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD`; no ledger legs for `user_id NULL`; server-derived idempotency key `guest-{quote uuid}`; single-use quote UUID and per-order token; throttles `guest-order-create`, `guest-order-read`; kill switch `guest_exchange_enabled`.
- **Owner-authorization register** (none proposed by default): GX-1 request-row locking in `ExchangeService` and `Admin/ExchangeRequestController`; GX-2 any change to `ProvisionDepositAddress`, `OrderService::createFromQuote`, `LiquidityRouter::executeOrder` or adapter `createExecution` that alters guest-visible behaviour; GX-3 changes to `exchange_requests`, `payment_methods`, `FeeCalculator`; GX-4 changes to `CheckJurisdiction`, `GuestLimitService` caps, guest KYC document handling; GX-5 changes to `currencies` rows used by guest quotes (renaming or deactivating).

Findings in section 9 that touch these files carry the GX id. Guest regression test IDs: AT-H7-05, AT-M01-10, AT-M02-14, AT-M04-14, AT-PROV-07, AT-M06-14, AT-M09a-14, AT-M12-08, AT-M13-10, AT-M14-09, AT-M09a-14, AT-QA-08.

---

## 1. Current architecture

Laravel is a monolith organised by technical type (`app/Models`, `app/Services`, `app/Jobs`, `app/Exchange`, `app/Http/Controllers/Api{,/Admin,/Guest,/Internal}`, `app/Http/Middleware`). There is no `app/Modules` or domain folder structure. Two money systems run side by side (`inv-money.md` section 0):

1. **Legacy custodial flow**: `wallets`, `wallet_transactions`, `deposit_requests`, `withdraw_requests`, `exchange_requests`. Admin approved. The wallet balance is the source of truth.
2. **Quote/Order swap flow** (provider routed): `quotes`, `orders`, `provider_executions`, `blockchain_deposits`, `blockchain_payouts`, `order_events`. Durable state machine in `app/Services/OrderService.php`.

A double-entry ledger (`ledger_accounts`, `journal_entries`, `ledger_postings`, `balance_holds`) exists but is a best-effort side effect, not the system of record.

```mermaid
flowchart LR
  subgraph Clients
    FE[Next.js 14 frontend<br/>frontend/]
    ADM["Admin UI<br/>frontend/app/(admin)"]
    EXT[External providers<br/>ChangeNOW, Changelly,<br/>SimpleSwap, FixedFloat]
    TAT[Tatum<br/>webhooks + scanner]
  end
  subgraph Laravel["Laravel 13 app (php-fpm + nginx + Horizon + scheduler, one container)"]
    API[routes/api.php<br/>public / sanctum / admin / internal]
    SVC[Services<br/>Order, Quote, Ledger,<br/>WalletLedger, Reconciliation]
    JOBS[Jobs<br/>ProvisionDepositAddress,<br/>RecordBlockchainDeposit,<br/>ProcessWebhookEvent,<br/>SyncProviderStatuses,<br/>VerifyPayout,<br/>ExecuteProviderOrder]
    EXCH[app/Exchange<br/>QuoteEngine, LiquidityRouter,<br/>Provider adapters]
    OUTB[PublishOutboxEvents<br/>+ OutboxPublisherService]
  end
  PG[(PostgreSQL 16<br/>primary + 2 read replicas)]
  RD[(Redis 7<br/>queue, cache, idempotency, locks)]
  MQ[(RabbitMQ 3.13<br/>exchange agio.events)]
  subgraph AGIO["agio-investigation (Python, FastAPI)"]
    CONS[aio-pika consumer]
    ORCH[InvestigationOrchestrator<br/>+ RuleEngine + optional LLM]
    PDB[(PostgreSQL<br/>agio_investigation)]
  end
  FE --> API
  ADM --> API
  EXT <--> EXCH
  EXT -- webhooks --> API
  TAT -- webhooks --> API
  API --> SVC --> PG
  SVC --> JOBS
  JOBS --> RD
  JOBS --> EXCH
  SVC -- outbox row in txn --> PG
  OUTB --> PG
  OUTB --> MQ
  MQ --> CONS --> ORCH --> PDB
  ORCH -- GET /api/internal/investigation/v1 --> API
```

Evidence: `routes/api.php` (admin group at line 275, internal group at ~491-516), `docker-compose.yml` (db, replicas, redis, rabbitmq, app, frontend), `.docker/supervisor/supervisord.conf` (php-fpm, nginx, horizon, schedule:run), `P:pyproject.toml`, `P:app/messaging/consumer.py`. Deployment path (GitHub Actions + compose vs Ansible) is NEEDS_VERIFICATION (`inv-platform.md` section 5).

### 1.1 Technology facts

| Item | Fact | Evidence |
|---|---|---|
| Money storage | Every money column is `decimal`; legacy `(24,8)`, newer `(30,8)`. No float columns, no integer minor units. | migrations listed in section 3 |
| Money arithmetic | `bcmath` strings, scale 8, truncating. No `Money` class, no rounding policy. Float casts exist (section 10). | `app/Services/FeeCalculator.php`, `LedgerService.php` |
| DB constraints | No `CHECK` on money columns, no triggers. | grep of migrations (`inv-money.md` section 2) |
| Queue | Redis in `.env.docker`, `database` in `.env.example`. Redis runs `allkeys-lru`. | `docker-compose.yml` lines 85-88, `.env.docker` |
| Broker | RabbitMQ, single node, classic queues. | `docker-compose.yml`, `app/Services/OutboxPublisherService.php` |
| Auth | Sanctum tokens, `expiration => null`. | `config/sanctum.php:53` |

---

## 2. Module dependency diagram

```mermaid
flowchart TD
  C[Controllers<br/>Api / Admin / Guest / Webhooks / Internal] --> S
  subgraph S[Services]
    OS[OrderService]
    QS[QuoteService]
    ES[ExchangeService legacy]
    FC[FeeCalculator]
    WLS[WalletLedgerService]
    LS[LedgerService]
    RS[ReconciliationService]
    SRS[SwapReconciliationService]
    PVS[PayoutVerificationService]
    ERS[ExchangeRateService]
    RF[ReferralService]
    OEF[OutboxEventFactory]
  end
  QS --> QE[Exchange/QuoteEngine]
  QE --> LR[Exchange/LiquidityRouter]
  LR --> PA[Exchange/Providers/*]
  QS --> FC
  ES --> FC
  ES --> WLS
  RF --> WLS
  WLS --> LS
  OS --> LS
  OS --> OEF
  OS --> J[Jobs]
  J --> PA
  J --> PVS
  J --> OS
  C --> WLS
  OEF --> OB[(outbox_events)]
  OS --> OB
  PUB[PublishOutboxEvents] --> OB
  RS --> WLS
  RS --> LS
  SRS --> OS
  ERS --> CUR[(currencies)]
  FC --> CUR
```

Wiring: `app/Providers/AppServiceProvider.php:24-54` registers `LedgerService` as a singleton and injects it into `WalletLedgerService` and `OrderService`. Controllers also call `WalletLedgerService` directly (`Admin/WithdrawRequestController.php:120`, `Admin/DepositRequestController.php`, `ReferralService`). The ledger is reached only through `WalletLedgerService` (legacy) or `OrderService` (swap).

---

## 3. Database relationship diagram (financial tables)

Column lists are reduced to keys and money fields. Delete rules are from migrations (section 4.3).

```mermaid
erDiagram
  users ||--o{ wallets : "CASCADE"
  currencies ||--o{ wallets : "CASCADE"
  wallets ||--o{ wallet_transactions : "CASCADE"
  users ||--o{ deposit_requests : "CASCADE"
  users ||--o{ withdraw_requests : "CASCADE"
  currencies ||--o{ deposit_requests : "CASCADE"
  currencies ||--o{ withdraw_requests : "CASCADE"
  users ||--o{ exchange_requests : "nullOnDelete"
  currencies ||--o{ exchange_requests : "restrict"
  currencies ||--o{ asset_networks : "CASCADE"
  networks ||--o{ asset_networks : "CASCADE"
  users ||--o{ quotes : "was CASCADE, later nullable"
  quotes ||--o{ provider_quotes : "CASCADE"
  quotes ||--o| orders : "restrict, no unique on quote_id"
  users ||--o{ orders : "CASCADE"
  orders ||--o{ order_events : "CASCADE"
  orders ||--o{ provider_executions : "CASCADE"
  orders ||--o{ blockchain_deposits : "CASCADE"
  orders ||--o{ blockchain_payouts : "CASCADE"
  orders ||--o{ reconciliation_cases : "CASCADE"
  orders ||--o{ recovery_actions : "CASCADE"
  liquidity_providers ||--o{ webhook_events : "CASCADE"
  liquidity_providers ||--o{ provider_accounts : "CASCADE"
  currencies ||--o{ ledger_accounts : "CASCADE"
  ledger_accounts ||--o{ ledger_postings : "CASCADE"
  journal_entries ||--o{ ledger_postings : "CASCADE"
  journal_entries ||--o| journal_entries : "reversal_of, nullOnDelete"
  ledger_accounts ||--o{ balance_holds : "CASCADE"
  reconciliation_runs ||--o{ reconciliation_items : "CASCADE"
  wallets {
    bigint id PK
    decimal balance "24,8"
    decimal frozen_balance "24,8 unused"
    decimal pending_balance "24,8 unused"
  }
  wallet_transactions {
    bigint id PK
    decimal amount "24,8"
    decimal balance_after "24,8"
    string reference_type "index only, no unique"
  }
  orders {
    uuid uuid UK
    string idempotency_key UK
    decimal sell_amount "30,8"
    decimal buy_amount "30,8"
    decimal rate "30,8"
  }
  blockchain_deposits {
    string tx_hash "UK with network_identifier"
    string network_identifier "free string"
    decimal received_amount "30,8"
  }
  ledger_postings {
    decimal debit "30,8, no CHECK"
    decimal credit "30,8, no CHECK"
  }
  outbox_events {
    uuid event_id UK
    json payload
    timestamp published_at
    int attempts
  }
  webhook_events {
    uuid provider_id_event_id UK "provider_id + provider_event_id"
    text raw_body
  }
```

Evidence: `database/migrations/2026_07_29_101300_create_agio_core_tables.php:57-80`, `2026_08_27_161626_create_deposit_requests_table.php`, `2026_08_27_161630_create_withdraw_requests_table.php`, `2026_08_31_100000_create_networks_and_asset_networks_tables.php`, `2026_08_31_110000_create_quotes_table.php`, `2026_08_31_120000_create_orders_and_order_events_tables.php`, `2026_08_31_130000_create_liquidity_providers_tables.php`, `2026_08_31_140000_create_ledger_tables.php`, `2026_08_31_150000_create_webhook_events_table.php`, `2026_08_31_160000_create_reconciliation_tables.php`, `2026_09_29_000003_create_blockchain_deposits_table.php`, `2026_09_29_000004_*` (payouts), `2026_10_18_181524_create_outbox_events_table.php`. Full per-table column and index inventory: `inv-money.md` section 2.1.

Schema observations (all VERIFIED unless noted):
- `wallet_transactions` has index `(reference_type, reference_id)` only. No unique key, so the same movement can be recorded twice.
- `journal_entries` has index on reference only. No unique key.
- `ledger_accounts` has no unique `(owner_type, owner_id, currency_id, account_type)`. Uniqueness depends on the generated `code`.
- `orders` has no unique `quote_id`. One-order-per-quote is enforced in code only (`app/Services/OrderService.php` ~line 85).
- `asset_networks` has no unique `(network_id, contract_address)`.
- `deposit_requests` and `withdraw_requests` have no unique `transaction_hash` and no `idempotency_key`.
- `wallets.frozen_balance` and `pending_balance` are only written as `0` defaults and returned in `WalletResource` (grep of `app/`). They are not a reservation mechanism.
- `balance_holds` and `LedgerService::placeHold` are used only in tests (`inv-money.md` section 8).
- `outbox_events` columns: `event_id`, `event_type`, `payload`, `published_at`, `attempts`, `last_error`. Aggregate id, schema version and correlation id exist only inside the JSON payload (`inv-providers.md` section 5).

---

## 4. Financial transaction flows

### 4.1 Deposit

Two independent mechanisms exist. They are not linked.

**A. Legacy custodial deposit request** (manual, admin confirmed).

```mermaid
sequenceDiagram
  participant U as User
  participant API as WalletFundingController::submitDeposit
  participant DB as PostgreSQL
  participant A as Admin
  participant DC as Admin/DepositRequestController::confirm
  participant W as WalletLedgerService
  U->>API: POST deposit (amount, transaction_hash)
  API->>DB: insert deposit_requests (pending), no idempotency key, no unique tx hash
  A->>DC: confirm
  DC->>DB: read status (outside lock)
  DC->>DB: BEGIN
  DC->>W: credit(wallet, declared amount)
  W->>DB: lock wallet row, update balance, insert wallet_transactions
  W-->>DB: try journal entry (errors swallowed)
  DC->>DB: set status confirmed, COMMIT
```

Evidence: `app/Http/Controllers/Api/WalletFundingController.php` (route `api.php:255`), `app/Http/Controllers/Api/Admin/DepositRequestController.php:96` (status check before `DB::transaction` at line 102), `app/Services/WalletLedgerService.php:42-60,209-213`. The credited amount is the user-declared `deposit_requests.amount`. No on-chain verification in this flow (`inv-money.md` section 4.1). No outbox event on confirm.

**B. Swap-order deposit** (provider issued address, chain detected).

```mermaid
sequenceDiagram
  participant U as User
  participant OS as OrderService::createFromQuote
  participant PD as ProvisionDepositAddress
  participant P as Provider adapter
  participant T as Tatum / provider webhook
  participant R as RecordBlockchainDeposit
  participant O as Order state machine
  U->>OS: POST orders (idempotency middleware)
  OS->>PD: dispatch_sync
  PD->>P: createExecution (no idempotency key)
  PD->>P: getDepositInstructions
  PD->>O: update provider_execution_id, deposit_address
  T-->>R: amount, confirmations, tx hash (payload claims)
  R->>R: compare received vs expected amount only
  R->>O: transition deposit_detected / deposit_confirmed
  O->>O: ExecuteProviderOrder
```

Evidence: `app/Services/OrderService.php` (createFromQuote, `transition` with row lock at line ~170), `app/Jobs/ProvisionDepositAddress.php:90-135`, `app/Jobs/RecordBlockchainDeposit.php:83-110`, `app/Http/Controllers/Webhooks/TatumWebhookController.php:87-90`, `app/Jobs/ProcessWebhookEvent.php:223-227`.

### 4.2 Withdrawal (legacy custodial)

```mermaid
sequenceDiagram
  participant U as User
  participant WC as WalletWithdrawalController::submitWithdrawal
  participant DB as PostgreSQL
  participant A as Admin
  participant WR as Admin/WithdrawRequestController
  U->>WC: POST withdrawal/withdraw (no idempotency middleware)
  WC->>DB: lock wallet, bccomp(amount, balance)
  WC->>DB: insert withdraw_requests (pending). Balance NOT debited, nothing reserved
  WC->>DB: outbox withdrawal.submitted
  A->>WR: approve
  WR->>DB: read status (no lock on request row)
  WR->>DB: BEGIN, lock wallet, debit gross amount, set approved, outbox, COMMIT
  A->>WR: markProcessing / complete (free-text transaction_hash)
  A->>WR: reject (refunds if approved or processing)
```

Evidence: `app/Http/Controllers/Api/WalletWithdrawalController.php:124-202`, `app/Http/Controllers/Api/Admin/WithdrawRequestController.php:99` (status check), `:105-123` (transaction and debit), `:164`, `:235-243` (refund on `approved`/`processing`), `:305-325` (bulk). No on-chain broadcast, no verification of the transaction hash, no ledger step beyond the `WalletLedgerService` bridge.

### 4.3 Exchange

**Legacy exchange** (`exchange_requests`): `ExchangeRequestController::store` -> `ExchangeService::createForUser` -> `FeeCalculator::calculate` (rate = `from.conversion_rate / to.conversion_rate`, bcmath scale 8) -> sell type debits wallet at creation, buy type debits only at `complete()`. Admin `approve`/`complete`/`reject` read status without a row lock. Evidence: `app/Services/ExchangeService.php:37,62-96,104-174`, `app/Services/FeeCalculator.php:14,57`.

**Swap exchange**: quote then order.

```mermaid
flowchart LR
  Q[POST swap/quote<br/>QuoteService::requestQuote] --> QE[QuoteEngine<br/>parallel-intent provider quotes<br/>8s budget]
  QE --> PQ[(provider_quotes<br/>raw_response)]
  QE --> QT[(quotes<br/>rate, fees, expires_at 30s,<br/>pricing_version v1)]
  QT --> ACC[Accept: lock quote row]
  ACC --> OR[(orders<br/>copies quote amounts)]
  OR --> SM[OrderService::transition<br/>row lock + order_events + outbox]
  SM --> DEP[deposit] --> EXE[ExecuteProviderOrder] --> SET[settlement pending]
  SET --> VP[VerifyPayout] --> DONE[completed]
  SM -. best effort .-> LED[(ledger legs)]
```

Evidence: `app/Services/QuoteService.php:52,223-227`, `app/Exchange/QuoteEngine.php:606-621`, `app/Services/OrderService.php:~170-262,~410-427`, `app/Models/Order.php` (`TRANSITIONS`, `TERMINAL_STATUSES`). The swap order state machine is the best-built part of the system: row lock, event row, outbox row in one transaction (`inv-money.md` section 7.10). Ledger legs are wrapped in `catch (\Throwable)` that only logs (`OrderService.php:260-263`, `:422-425`).

---

## 5. Provider integration diagram

```mermaid
flowchart TD
  QS[QuoteService / QuoteEngine] --> LR[LiquidityRouter<br/>fetchBestProviderQuote,<br/>normalizeProviderStatus]
  LR --> F[ProviderAdapterFactory<br/>ADAPTERS map]
  F --> CN[ChangeNowProvider]
  F --> CG[ChangellyProvider]
  F --> SS[SimpleSwapProvider]
  F --> FF[FixedFloatProvider]
  F --> SB[SandboxProvider<br/>gated by providers.sandbox.enabled]
  CN & CG & SS & FF --> HTTP["Http client<br/>timeout 10s, no retry call"]
  LP[(liquidity_providers<br/>circuit_open, consecutive_failures)] --- LR
  EP[ProvisionDepositAddress / ExecuteProviderOrder] --> F
  SY[SyncProviderStatuses<br/>every minute, sequential] --> F
  VP[VerifyPayout] -->|getSettlementStatus| F
  WH[POST /v1/webhooks/providers/provider] --> MW[VerifyProviderWebhook]
  MW --> WC[Api/WebhookController::receive]
  WC --> WE[(webhook_events<br/>raw_body, unique provider+event)]
  WE --> PWE[ProcessWebhookEvent]
  PWE --> RBD[RecordBlockchainDeposit]
  TW[POST /v1/webhooks/tatum/network] --> TWC[TatumWebhookController]
  TWC --> RBD
  TS[ScanPendingBlockchainDeposits 2 min<br/>ReconcileBlockchainDeposits 10 min] --> TAT[TatumBlockchainScanner]
  TAT --> RBD
```

Evidence: `app/Exchange/Providers/*`, `app/Exchange/ProviderAdapterFactory.php:30`, `app/Models/LiquidityProvider.php:153-250`, `routes/console.php:49-87`, `app/Http/Middleware/VerifyProviderWebhook.php`, `app/Http/Controllers/Api/WebhookController.php`, `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Services/Blockchain/TatumBlockchainScanner.php:41-53`. Per-provider webhook signature schemes and the `createExecution` bodies of Changelly, SimpleSwap and FixedFloat were not individually reviewed (NEEDS_VERIFICATION).

---

## 6. Existing event flow (outbox -> RabbitMQ -> consumers)

```mermaid
flowchart LR
  subgraph TX[Business DB transaction]
    BIZ[Business write] --> OBX[(outbox_events row)]
  end
  OBX --> SCH[Scheduler every minute<br/>app:publish-outbox-events<br/>withoutOverlapping 1min]
  SCH --> SEL["select 100 rows<br/>attempts below 5<br/>lockForUpdate in a txn that ends immediately"]
  SEL --> PUB[OutboxPublisherService<br/>confirm_select, batch wait 30s]
  PUB --> EX[[agio.events topic exchange]]
  EX --> Q[agio.investigation]
  Q --> CONS[Python consumer<br/>handlers.py]
  CONS --> INB[(event_inbox<br/>idempotent insert)]
  CONS -->|ACK after commit| ORCH[asyncio task: orchestrator]
  ORCH -->|GET| INT[/api/internal/investigation/v1/]
  Q -. dead-letter .-> DLX[[agio.dlx]] --> DLQ[agio.dead_letters]
  RT[[agio.retry]] --> R60[agio.retry.60s TTL] -.-> EX
```

Facts:
- Write sites (8 files): `OrderService.php:126,184`, `ScreeningService.php:146`, `Admin/KycController.php:99,134`, `Admin/WithdrawRequestController.php:138,263`, `AuthController.php:89,117,164`, `WalletWithdrawalController.php:202` (`inv-agio.md` section 0).
- Wired event types: `order.created`, `order.status_changed`, `risk_case.opened`, `user.login.succeeded/failed`, `withdrawal.submitted/approved/rejected`, `kyc.approved/rejected`. Factory methods for `deposit.*` and `payout.verified` exist (`app/Services/OutboxEventFactory.php:74-150`) and have no call sites (`P:app/schemas/events.py:44-62` agrees).
- Never emitted: ledger journals, wallet movements and reservations, blockchain deposit/payout records, webhook receipt, provider execution changes, reconciliation, adjustments, config and permission changes, treasury.
- Topology declared on connect: `agio.events`, `agio.dlx`, `agio.retry`, queues `agio.investigation`, `agio.dead_letters`, `agio.retry.60s` (`app/Services/OutboxPublisherService.php:90-149`, `config/rabbitmq.php`). Nothing in `app/` publishes to `agio.retry`. Consumer retry behaviour is NEEDS_VERIFICATION.
- AGIO read API is GET-only, so the Python service never writes to Laravel and no finding becomes a Laravel case (`P:app/api/v1/investigations.py`, `P:app/integrations/laravel/client.py:134-138`). AGIO is therefore non-authoritative today by construction; the enforcement and tests that keep it so are missing (section 7.12, M-22, INV-AGIO-1).
- No component named "AGIO Sentinel" exists in either repository (`inv-agio.md` section 1). The AGIO pieces are the outbox, publisher, internal API and the Python investigation service.

---

## 7. Subsystem descriptions (evidence based)

Status uses only what source shows. Name or documentation alone is never taken as proof.

### 7.1 Money and arithmetic
- **No Money abstraction**: MISSING. Amounts are strings with `bcmath`, scale 8, truncating (`FeeCalculator.php`, `QuoteEngine.php:583`, `WalletWithdrawalController.php`). `brick/money ^0.14.0` is declared in `composer.json:14` (with `brick/math` in `composer.lock`) but nothing under `app/` imports `Brick\`, so it is an unused dependency (VERIFIED; gap analysis 0.1 #16).
- **Rounding policy**: MISSING. Postgres `decimal(30,8)` rounds on insert while PHP truncates, so computed and stored values can differ by one unit at 8 dp (`inv-money.md` section 7.8).
- **Float use in money-adjacent code**: VERIFIED, see section 10 item 15.

### 7.2 Asset and network registry: PARTIALLY_IMPLEMENTED

**Current relation of currency, network, contract, decimals and asset type (VERIFIED in migrations, data NEEDS_VERIFICATION):**

| Concept | Where it lives today | Gap |
|---|---|---|
| Currency / asset | `currencies` (`2026_07_29_101300_create_agio_core_tables.php:11-38`): `code` (widened to 30 by `2026_09_01_000000_widen_currencies_code_column.php`), `type` enum `fiat/crypto/stablecoin`, `source` enum `classic/live`, `decimal_places` default 2 | No `asset_key`, no native/token/wrapped/bridged type, no link from a wrapped or bridged asset to its underlying asset |
| Network | `networks`: `identifier` unique string 32 (`TRC20`, `ERC20`, `BEP20`, `SOL`), `chain_id`, `required_confirmations` | Three spellings of one network exist: `networks.identifier`, scanner canonical (`TRON`) and the free string `blockchain_deposits.network_identifier` |
| Deployment of an asset on a network | `asset_networks`: `currency_id`, `network_id`, nullable `contract_address`, `decimals` default 6, limits, `unique(currency_id, network_id)` | No unique `(network_id, contract_address)`, no format validation, no native marker |
| Decimals | `asset_networks.decimals` and `currencies.decimal_places`, plus money columns fixed at scale 8 | Two sources; payload decimals are not compared |
| Balance | `wallets` unique `(user_id, currency_id)` (`:68-79`), `wallet_transactions`, `ledger_accounts` (`2026_08_31_140000_create_ledger_tables.php:31-62`) | No network column on any of them |
| Order level | `orders` carries sell and buy `currency_id` and `network_id` | The swap flow is network-aware at order level only |

**Pooled USDT (VERIFIED schema; amounts and coverage NEEDS_VERIFICATION):** the classic seeded `USDT` row has several `asset_networks` rows, so one `wallets` row per user holds value of unknown network origin. `Admin/DepositRequestController::confirm` credits `Wallet(user_id, currency_id)` (`:104-121`). The network of an individual credit is recoverable only through `deposit_requests.wallet_address_id -> wallet_addresses.network_id` (nullable) or free text in `withdraw_requests.withdrawal_details`. Live-synced rows such as `USDT-TRC20` coexist with the classic row for the same real-world asset. How many users hold both and how much value is unattributed: NEEDS_VERIFICATION (read-only data queries, owner run).

Decided: a canonical asset is one `currencies` row per `asset_key`, `asset_networks` is its trusted metadata, decimals come from `asset_networks.decimals` only, contract normalisation is per network family (D-08, D-15, D-16). The unattributed remainder of pooled balances is Q22 (owner decision).

**Eight fields (item: canonical asset identity and pooled-balance resolution)**
1. Current implementation status: PARTIALLY_IMPLEMENTED (gap 1.12); MISSING for pooled-balance resolution (gap 1.13). Evidence above.
2. Target behaviour: one `asset_key` per asset (`fiat:BDT`, `ETH:native`, `TRON:<contract>`); assets with different keys never net or pool (INV-ASSET-2); decimals and contract only from approved registry metadata (INV-ASSET-3); pooled balances reclassified by approved journals, never by edits.
3. Existing components to reuse: `currencies`, `networks`, `asset_networks`, `wallets`, `ledger_accounts`, `wallet_addresses`, `NetworkSeeder`, `TatumBlockchainScanner` network map. No new `assets` table.
4. Required changes: additive columns and unique indexes (`asset_key`, `asset_type`, `underlying_currency_id`, `legacy_pooled`, `contract_address_normalized`, `is_native`, `networks.code`, `networks.family`), staged S0..S5 migration, reclass journals (M02). Owned by the Roadmap and Architecture; this audit records only the current state.
5. Dependencies: M02 (journals), M09a and M09b (approval), Q22, Q23, Q32.
6. Risks: unattributable balances (R16); renaming or deactivating live-synced rows would affect Guest quotes (GX-5, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed); code truncation collisions at 30 characters.
7. Tests and acceptance criteria: AT-M01-05..AT-M01-10, AT-M02-12, AT-M06-10.
8. Human approval requirements: G1 (financial policy), G2 (ledger review for reclass), owner written approval of Q22 and of each network row added.

- `currencies.type` is `fiat/crypto/stablecoin` only. No native, token, wrapped or bridged type.
- `asset_networks` links currency and network with `contract_address`, `decimals`, limits. Wallets, ledger accounts, quotes and requests identify the asset by `currency_id` only, so a user's USDT wallet pools every network (`inv-money.md` section 6).
- Live synced currencies use network-suffixed codes such as `USDT-TRC20`, truncated to 30 chars, and skipped when the code exists (`app/Jobs/SyncChangeNowCurrencies.php:80-104`, `SyncSimpleSwapCurrencies.php:114-134`). The sync does not create `asset_networks` rows, while `QuoteService::assertDepositSupported` (`:294`) needs one when a network is passed. How live quotes pass is NEEDS_VERIFICATION.
- Seeded networks: `TRC20`, `ERC20`, `BEP20`, `SOL` (`database/seeders/NetworkSeeder.php:28-56`). No Bitcoin or Polygon network rows seeded. The Tatum scanner handles BTC, ETH, POLYGON, SOLANA, TRON, BSC (`TatumBlockchainScanner.php:41-53`).
- Network identifiers differ between `networks.identifier`, scanner canonical names and the free string in `blockchain_deposits.network_identifier`. Uniqueness works only if the spelling is consistent (NEEDS_VERIFICATION).
- Confirmation policy has two sources (`networks.required_confirmations` and `config/exchange.php`); the deposit job uses config.

### 7.3 Wallets: PARTIALLY_IMPLEMENTED
- `WalletLedgerService::record` locks the wallet row with `lockForUpdate`, computes the new balance from the locked value and rejects a negative result (`app/Services/WalletLedgerService.php:44-60`). VERIFIED. No endpoint accepts an absolute balance.
- No available/reserved split and no reservation in the wallet flow (section 4.2). `wallets.frozen_balance` is never used as a reservation (decided: it is neither read nor written by the target design, D-01). No idempotency per movement. `WalletTransaction` has no immutability hook (`app/Models/WalletTransaction.php`, grep found no `booted`).
- Admin adjust (`Admin/WalletController.php:61`) is single actor, amount `numeric` and non-zero, note optional, no cap.

### 7.4 Ledger: PARTIALLY_IMPLEMENTED
- `LedgerService::post` asserts debits equal credits, runs in one transaction, blocks negative balances for non-allowed account types. `reverse()` creates a mirror entry and refuses double reversal. `verifyGlobalBalance()` runs through the daily `ReconcileWalletBalances` job (`app/Services/LedgerService.php:48-111`, `ReconciliationService.php:161`). `tests/Unit/LedgerServiceTest.php` covers it (11-12 tests, not executed here).
- Immutability exists only as Eloquent hooks on `LedgerPosting`, `JournalEntry` (posted entries), `OrderEvent` (VERIFIED in `booted()` of each model). No DB trigger, REVOKE or CHECK. Hooks do not fire for query-builder writes, raw SQL or FK cascades.
- Swap-flow ledger legs likely fail for registered customers because `customer_asset` is not allowed negative and is debited first. The exception is swallowed. Outcome NEEDS_VERIFICATION; the swallow itself is VERIFIED.
- **Holds and reservations (VERIFIED in source, not live):** `LedgerService::placeHold` states in its docblock that it does not affect the posting history (`app/Services/LedgerService.php:149-181`, docblock `:153`). It computes `computeAvailableBalance()` (`:162`) and inserts a `BalanceHold` row. No journal entry is posted. `LedgerAccount::computeHeldAmount()` sums active holds and `computeAvailableBalance() = computeBalance() - computeHeldAmount()` (`app/Models/LedgerAccount.php:83-112`). `BalanceHold::release()` and `consume()` only change `status` (`app/Models/BalanceHold.php:57-66`); neither posts a journal and neither records a partial amount. `balance_holds` has no `consumed_amount`, no expiry and no unique reference (`2026_08_31_140000_create_ledger_tables.php:125-141`). Only tests call `placeHold` (`tests/Unit/LedgerServiceTest.php:171,175,191`). The existing code therefore already encodes an off-ledger encumbrance. Decided (D-02, INV-HOLD-1, INV-HOLD-2): reserving posts nothing; the journal is posted once at settlement, in the same transaction that consumes the hold; `Available = L - H`. Double-reduction hazard today: posting a settlement debit while the hold stays `active` reduces available twice (finding M-21).

**Eight fields (item: hold accounting and available-balance invariant)**
1. Current implementation status: PARTIALLY_IMPLEMENTED (gap 4.5); unused in production; no partial consumption.
2. Target behaviour: reservations are off-ledger encumbrances; `Available = L - H` where `H` is the sum of remaining amounts of active holds; settle posts one journal and consumes in one transaction; release returns the remainder; `wallets.frozen_balance` untouched.
3. Existing components to reuse: `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold`, `LedgerAccount::computeHeldAmount/computeAvailableBalance`, `WalletLedgerService`.
4. Required changes: add `consumed_amount`, `released_amount`, `purpose`, `expires_at`, statuses `partially_consumed` and `expired`, unique `(reference_type, reference_id, purpose)`, CHECKs, a single `HoldService`. (M04)
5. Dependencies: M01, M02, M09a (INV-GATE-1).
6. Risks: double reduction if settle and consume are not atomic; deadlock if lock order differs (request row, wallet row, hold rows).
7. Tests and acceptance criteria: AT-M04-01..AT-M04-10 (worked example L 1000, reserve 300, settle 120, release 180).
8. Human approval requirements: G1 (reservation timing and timeouts, Q5), G2 (independent ledger review), owner written approval.
- No idempotency key on `post()`. No accounting periods, trial balance or period close. Posting balance is checked across currencies together (NEEDS_VERIFICATION of effect on conversion entries). `computeBalance()` runs without an account lock.

### 7.5 Exchange engine and quotes
- Quote snapshot per swap: PARTIALLY_IMPLEMENTED. `quotes` stores rate, amounts, fees, `quote_source`, `pricing_version`, `expires_at`. `provider_quotes.raw_response` stores provider output. Missing: rate timestamp, bid/ask, mid-market reference, spread, rate source id per executed order.
- Legacy exchange stores `rate` only, with no source or timestamp. Completion uses the stored `receive_amount`, so it does not reprice (good).
- `QuoteService::normalizeAmount` pads to 8 dp, does not reject over-precise input, and does not validate against `asset_networks.decimals` (`QuoteService.php:439`).

### 7.6 Order state machine: IMPLEMENTED (swap flow)
`Order::TRANSITIONS`, `OrderService::transition` takes a row lock and writes `order_events` and an outbox row in the same transaction (`OrderService.php:~170`). Refund is state-only (`OrderService.php:473-500`). Two partial deposits to one order are not summed (NEEDS_VERIFICATION). Legacy request tables have status columns checked without row locks.

### 7.7 Blockchain deposits and payouts: NEEDS_REFACTORING
- `blockchain_deposits` and `blockchain_payouts` have `unique(tx_hash, network_identifier)`. `RecordBlockchainDeposit` uses `firstOrNew` in a transaction.
- Deposit validation compares amount only; `currencyCode` and `networkIdentifier` are stored, never compared with the order's sell asset and network (`app/Jobs/RecordBlockchainDeposit.php:94-98`; grep finds no reference to the order's sell currency or network in that file).
- Payout verification takes its data from the provider's own settlement response (`app/Jobs/VerifyPayout.php:~240-265`, `confirmations` defaults to 1 at line 260). No on-chain payout lookup: MISSING.
- Self-requeue loops without a cap or re-read: `RecordBlockchainDeposit.php:173-182`, `VerifyPayout.php:161,223`, `ExecuteProviderOrder.php:106,145`.
- Reorg guard checks 20 deposits within 2 hours and opens no case (`ReconcileBlockchainDeposits.php:195-260`).

### 7.8 Webhooks: PARTIALLY_IMPLEMENTED
- Provider webhooks: raw body persisted, deduped by `(provider_id, provider_event_id)`, fast 200, async processing. IMPLEMENTED as a base (`Api/WebhookController.php`).
- Signature middleware has a prefix-stripping bug (section 9, F-08). Sandbox bypass when no secret is set (`VerifyProviderWebhook.php:48-58`).
- Tatum webhook: no raw persistence, no dedupe table, secret optional outside production (`TatumWebhookController.php:149-156`), HMAC-SHA512 hex (`:167-170`).
- No sweeper for stale `received` events found; only an admin retry route (`Admin/WebhookEventController.php:67-81`). `RunSwapReconciliation` and `DetectStuckSwaps` were not read (NEEDS_VERIFICATION).

### 7.9 Idempotency: PARTIALLY_IMPLEMENTED
- HTTP middleware `app/Http/Middleware/IdempotencyKey.php` stores responses in cache. It is applied only to `swap/quote` and `orders` POST (`routes/api.php:213,218`).
- DB backstops: `orders.idempotency_key` unique, `exchange_requests.idempotency_key` unique, `webhook_events` unique, `blockchain_*` unique, `provider_executions.provider_execution_id` unique.
- None for deposit confirm, withdrawal submit/approve, admin adjust, referral rewards, journal posting, wallet transactions.

### 7.10 Reconciliation: PARTIALLY_IMPLEMENTED
- Jobs: `ReconcileWalletBalances` (daily, scopes `wallet_balance`, `ledger_invariant`, `order_ledger`, `provider_exposure`, `webhook_events`), `RunSwapReconciliation` (5 min), `DetectStuckSwaps` (5 min), `ReconcileBlockchainDeposits` (10 min), `SyncProviderStatuses` (1 min). Schedules in `routes/console.php`.
- Wallet check compares `wallets.balance` with `SUM(wallet_transactions.amount)`, not with ledger balances (`ReconciliationService.php:120`). Comparison against external statements (bank, chain, provider balance): NEEDS_VERIFICATION.
- Resolve actions set status and notes only; they do not change balances (`Models/ReconciliationItem.php:64-72`, `ReconciliationCase.php:150-162`). Single actor. The only test that calls `ReconciliationService` is a smoke test that runs `ReconcileWalletBalances` and asserts `true` (`tests/Feature/BackendArchitectureJobsTest.php:154-160`); no scope result is asserted.
- Only two scheduled jobs ping healthchecks.io. The daily reconciliation has no dead-man switch.

### 7.11 Authorization, maker-checker, audit
- `app/Http/Middleware/EnsureUserIsAdmin.php:15` allows `is_admin` or role `admin`/`super-admin`. One flat admin group (`routes/api.php:275`) covers all `/admin/*` routes.
- Spatie permission tables and 9 seeded permissions exist (`database/seeders/DatabaseSeeder.php:25-44`). No code enforces them (grep in `app/`, `routes/`, `bootstrap/` found none beyond the admin gate, Horizon gate and service-token ability).
- Roles Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor, Support Operator: MISSING. Maker-checker, segregation of duties, dual approval, break-glass, permission history: MISSING.
- `app/Policies` does not exist: VERIFIED in revision 2 (directory check; `app/` holds Console, Contracts, Exceptions, Exchange, Http, Jobs, Mail, Metrics, Models, Notifications, Providers, Services). Re-confirm at the M09a start gate.
- **Step-up facts (VERIFIED):** `POST auth/2fa/challenge` (`app/Http/Controllers/Api/TwoFactorController.php:275-310`) verifies a TOTP for the signed-in user with replay protection (`last_used_step`) and returns `verified_at`. It stores no server-side freshness marker, and no middleware under `app/Http/Middleware` references it, so step-up is enforced on no admin money route. Services exist at `app/Services/Security/TwoFactor/{TotpService,TwoFactorService,TwoFactorChallengeService,RecoveryCodeService}.php`, model `UserTwoFactor`, routes `routes/api.php:168-184`, tests `tests/Feature/TwoFactor/*` (not run, pass status NEEDS_VERIFICATION). A legacy `app/Services/TwoFactorService.php` and `ProfileController` 2FA routes (`routes/api.php:193-195`) coexist; which is live is NEEDS_VERIFICATION. `.agents/tasks/2fa-task/task.json` says `pending` while `features/FEAT-001..004.json` say `completed`; the task note is stale. Whether admin accounts are required to enrol in 2FA: NEEDS_VERIFICATION.

**Eight fields (item: M09a minimum governance gate, mandatory before any new financial operation, INV-GATE-1)**
1. Current implementation status: MISSING for enforced permissions (gap 9.3) and the Auditor role (gap 9.10); PARTIALLY_IMPLEMENTED for step-up (gap 9.15, building block only). Evidence: above and `routes/api.php:275`.
2. Target behaviour: every `/admin/*` route maps to a named permission (unclassified routes denied); a read-only Auditor role; a step-up middleware requiring a fresh 2FA challenge on money, role and configuration routes; admins without 2FA refused on those routes; shadow mode before enforcement; no financial-operation flag may be `true` while `fintech.governance.enforce` is false.
3. Existing components to reuse: `spatie/laravel-permission` (installed, 9 permissions seeded, none enforced), `EnsureUserIsAdmin`, `TwoFactorController::challenge` and the TwoFactor services, `activity_log`.
4. Required changes: permission catalogue and route classification table, `can:` middleware, Auditor non-GET deny middleware, step-up freshness marker bound to the token, boot check in `config/fintech.php`, AGIO service identity with only `internal.read` and `findings.create`.
5. Dependencies: H8 (clean audit rows), owner-approved role-to-person mapping (never automatic Super Admin), Q5.
6. Risks: admin lockout, friction on bulk actions (R14), TOTP clock drift, Auditor needing data it cannot see.
7. Tests and acceptance criteria: AT-M09a-01..AT-M09a-14, AT-GATE-01, AT-GATE-02.
8. Human approval requirements: G3 (security and privacy) sign-off and owner written approval of the role mapping. Maker-checker thresholds stay in M09b (G1).

- Audit: Spatie activity log is partial (`activity()` calls for wallet adjust, settings, referrals, KYC, reconciliation case actions, 2FA). Not found for withdrawal approve/reject/complete, deposit confirm, wallet freeze/unfreeze, admin creation, role assignment (NEEDS_VERIFICATION per controller). `OrderEvent` and `journal_entries.actor_*` give actor data for orders and ledger. No hash chain. No request or correlation id columns on audit, journal or outbox rows.

### 7.12 AGIO investigation service
- Python service has its own PostgreSQL, reads Laravel only through the internal GET API, and runs a deterministic `RuleEngine` (five analyzers, rule codes in `inv-agio.md` section 3.3). LLM is `disabled` by default and only writes a versioned report (`P:app/core/config.py:55`, `P:app/investigation/orchestrator.py:133-150`). RAG: MISSING (`P:README.md:48-56`).
- Detection coverage against the required list is mostly MISSING or PARTIAL (`inv-agio.md` section 3.3 table): no duplicate-posting, duplicate-webhook, projection-drift, negative-balance, orphan-reservation, asset/network-mismatch, maker-checker, config-change or treasury rules.
- No scheduled global scan, no write-back to Laravel, no CI.

**AGIO read/write access (correction 12; VERIFIED unless marked):**
- Laravel side: prefix `internal/investigation/v1`, middleware `['throttle:api','auth.internal']`, GET routes only (`routes/api.php:493-516`; `auth.internal` is `VerifyInternalServiceToken`, `bootstrap/app.php:38`). `InternalInvestigationController` contains no `create`, `update`, `delete` or `save` call (count 0).
- `app/Http/Middleware/VerifyInternalServiceToken.php` requires ability `service:internal` and sets the user from the token. It does not check `expires_at` (from the older notes, NEEDS_VERIFICATION by test).
- `app/Console/Commands/IssueInternalServiceToken.php:17-28` creates or reuses a normal `users` row and issues a Sanctum token with ability `service:internal`. Sanctum does not enforce abilities on plain `auth:sanctum` routes unless an abilities middleware is present, so the token may authenticate on ordinary user routes (NEEDS_VERIFICATION by test). The `admin` gate (`EnsureUserIsAdmin.php:15`) would return 403 because the row has no admin flag or role.
- Python side: `P:app/integrations/laravel/client.py` uses GET calls only; no `post/put/patch/delete` call to Laravel found. Its own POST routes (`P:app/api/v1/investigations.py:312` feedback, `:370` request-review) write only to its own database. Config holds `investigation_database_url` for its own PostgreSQL (`P:app/core/config.py:27`), `rabbitmq_url`, `laravel_service_token` and a static `admin_api_key`. No Laravel database URL exists in its config.
- Broker permissions of the AGIO user (consume-only or also publish): NEEDS_VERIFICATION.
- No Laravel route accepts findings. The proposed ingest endpoint is design only.
- Not present: a route-introspection test proving the AGIO credential reaches only GET routes, token expiry enforcement, a non-user principal, and a static test that the Python code has no Laravel write client.

**Eight fields (item: AGIO non-authoritative enforcement, INV-AGIO-1)**
1. Current implementation status: PARTIALLY_IMPLEMENTED (gap 11.24). Non-authoritative by construction; not enforced or tested.
2. Target behaviour: AGIO may detect, investigate and propose cases. It never modifies balances, posts journals, approves transactions or changes any financial record.
3. Existing components to reuse: GET-only internal API group, `VerifyInternalServiceToken`, `reconciliation_cases`, Python consumer and orchestrator.
4. Required changes: dedicated principal with only `internal.read` and `findings.create`; expiring tokens with ability enforcement; one narrow ingest endpoint that can only insert an `agio_finding` case with evidence hashes recomputed by Laravel; consume-only broker user; route-introspection and static tests in both repositories.
5. Dependencies: M09a (identity), M07 (event contract), M08 (cases), M11.
6. Risks: token reuse on user routes (M-22); retention deletes AGIO evidence at 90 days (M-20); ingest endpoint becomes a write path if mis-scoped.
7. Tests and acceptance criteria: AT-M09a-11, AT-M11-07, AT-M11-08, AT-M11-09.
8. Human approval requirements: G3 (security and privacy); owner written approval of the ingest endpoint design; a human decides every case.
- Python tests: 236 `test_*` functions by grep. Not run (pytest not installed in the default interpreter): NEEDS_VERIFICATION.

### 7.13 Infrastructure and observability
- `docker-compose.yml`: `db` (postgres:16-alpine) with two streaming replicas, `redis:7-alpine` (AOF, `allkeys-lru`), `rabbitmq:3.13-management`, `app`, `mailpit`, `frontend` (`npm run dev`). Prometheus, Grafana, Loki exist in `docker-compose.monitoring.yml` and `.docker/monitoring/`. Alert rule files and Alertmanager are not in git (`prometheus.yml:9` declares `rule_files`).
- Metrics: `app/Metrics/AppMetricsCollector.php` registers gauges only (VERIFIED by grep for `addGauge`); no latency histogram and no outbox lag metric found. Measured targets and baseline: section 7.18.
- `docker-compose.prod.yml` exists; whether deployment uses it is NEEDS_VERIFICATION. `.github/workflows/deploy.yml` has no test gate (`inv-platform.md` finding 18).
- Test infrastructure: `phpunit.xml` forces PostgreSQL `paymentexchange_test`; `tests/TestCase.php` uses `DatabaseTransactions`. About 119 Feature and 188 Unit test methods (regex count). No test for wallet adjust/withdraw/deposit confirm, `FeeCalculator`, `ExchangeService`, `ExchangeRateService`, concurrency, non-admin 403 on `/admin/*`, maker-checker, `IdempotencyKey` middleware, internal API or token middleware.

### 7.14 Frontend
Next.js 14.2.5, React 18, axios, zustand. No decimal library in `package.json`. `parseFloat`/`Number`/`toFixed` appear in wizards and admin pages for display and comparison (`inv-money.md` section 7.9, `inv-platform.md` section 7). Whether request payloads send the original amount string is NEEDS_VERIFICATION. `middleware.ts` checks only that a cookie exists; admin gating is UI-only with the backend as the real gate. No `X-Idempotency-Key` is sent from admin money pages.

### 7.15 Treasury and custody (correction 7)

Current state (VERIFIED absence by file and grep review; custody facts NEEDS_VERIFICATION):
- Customer liabilities: `wallets` and `wallet_transactions` are the projection; the ledger account type `customer_liability` exists. No control check that the wallet total per asset equals a ledger control account.
- Provider balances: `provider_accounts` exists (`liquidity_providers ||--o{ provider_accounts`, section 3). Writers of `current_balance` were not found (NEEDS_VERIFICATION). The `provider_exposure` reconciliation scope exists (section 7.10); its comparison against a provider balance API or statement is NEEDS_VERIFICATION.
- Treasury wallets hot/warm/cold: no registry. `wallet_addresses` holds customer deposit addresses only (`2026_08_27_161622_create_wallet_addresses_table.php`, `2026_08_31_100001_add_network_to_wallet_addresses.php`). Who holds keys, the signing policy and any custodian: NEEDS_VERIFICATION (Q31).
- Bank and MFS balances: no model.
- Funds in transit and settlement receivables/payables: account types `provider_receivable` and `provider_payable` exist (`2026_08_31_140000_create_ledger_tables.php`); swap ledger legs are swallowed on failure (C-7), so the balances are unproven.
- Suspense: account type `suspense` and helper `LedgerService::suspenseAccount` exist (`app/Services/LedgerService.php:217-269`). Late deposits to non-waiting orders are dropped instead (M-11).
- External statement reconciliation: none found for bank, chain or provider statements (section 7.10).

**Eight fields (item: treasury and custody accounting)**
1. Current implementation status: PARTIALLY_IMPLEMENTED for customer liabilities, funds in transit and suspense (gap 12.1, 12.5, 12.6); MISSING for the treasury wallet inventory and bank/MFS balances (12.2, 12.4); NEEDS_VERIFICATION for provider balances (12.3).
2. Target behaviour: seven balance classes (customer liabilities, provider balances, treasury wallets, bank/MFS balances, funds in transit, settlement receivables/payables, suspense), each with an owner, ledger mapping, independent source and reconciliation. Proof-of-reserves is a monitored check that opens a case on shortfall and corrects nothing (INV-REC-1).
3. Existing components to reuse: `ledger_accounts`, `journal_entries`, `ledger_postings`, `ReconciliationService`, `reconciliation_*`, `recovery_actions`, `provider_accounts`, `wallet_addresses`, `OperatorAlert`, `TatumBlockchainScanner`.
4. Required changes: new `treasury_accounts` registry (nothing equivalent exists), account types for in-transit and bank/MFS clearing, statement import tables (M08). Chart-of-accounts mapping is a proposal for accountant review.
5. Dependencies: M02, M04, M08, M09b, Q2, Q3, Q31, Q32.
6. Risks: custody facts differ from assumptions (R17); the documents assert no custodial or licensing status (Q2, Q17).
7. Tests and acceptance criteria: AT-M12-01..AT-M12-08.
8. Human approval requirements: G1, G2, and G4 where licensing applies; owner written approval of the chart of accounts.

### 7.16 BDT/MFS provider integration (correction 8)

Current state (VERIFIED by grep of `app/`, `config/`, `database/`, `routes/`, `tests/` for `bkash|nagad|rocket|upay|sslcommerz|aamarpay|shurjo|mobile_wallet`):
- No API integration for bKash, Nagad or Rocket. Rocket is not referenced anywhere.
- `database/seeders/DatabaseSeeder.php:56-70` seeds payment-method rows for bKash and Nagad as static merchant account numbers (values not reproduced).
- `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php` and `2026_08_06_141240_create_subscription_orders_table.php` (`payment_method` enum `bkash/nagad/bank`, `amount_bdt decimal(10,2)`, `proof_path`). Controllers: `app/Http/Controllers/Api/SubscriptionOrderController.php:33-47`, `Admin/SubscriptionPaymentMethodController.php`.
- `payment_methods.type` includes `mobile_wallet`; `exchange_requests.payment_method_id` and `proof_path`. The user uploads proof (`app/Http/Controllers/Api/ExchangeRequestController.php:66`) and an admin approves manually through `ExchangeService::approve`.
- Reference fields: `exchange_requests.transaction_reference` nullable string, no unique index (`2026_08_15_000000_add_transaction_fields_to_exchange_requests.php:15`). `ExchangeRequest::$fillable` lists `transaction_ref` (`app/Models/ExchangeRequest.php:13`); no migration creating that column was found (NEEDS_VERIFICATION: dead attribute or column created elsewhere).
- No webhook route, signature check, statement import, API client or TrxID uniqueness for MFS.
- Conclusion: BDT/MFS settlement is MANUAL (static numbers, proof upload, admin approval). `ExchangeService` and `exchange_requests` also serve Guest Exchange; any MFS work that edits them REQUIRES EXPLICIT OWNER AUTHORIZATION (GX-3). Not proposed.

**Eight fields (item: BDT/MFS settlement scope)**
1. Current implementation status: MISSING for adapters, idempotency, reversals, settlement matching and outage recovery (gap 13.1, 13.3, 13.5, 13.6, 13.7); PARTIALLY_IMPLEMENTED for transaction references and status transitions (13.2, 13.4, manual only).
2. Target behaviour: provider adapters behind a contract; our `client_reference` per attempt and unique `(provider, provider_trx_id)`; idempotent create and refund; state machine `initiated -> pending_provider -> confirmed -> settled` with `failed`, `expired`, `unknown`, `reversal_requested`, `reversed`; reversals through a reversing ledger entry with approval; settlement lines matched to transactions; outage recovery by polling sweeps with the manual proof flow kept as fallback; ambiguous outcomes follow INV-PROV-1.
3. Existing components to reuse: `payment_methods`, `exchange_requests` (read-only link), `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, `ProviderAdapterFactory` and `LiquidityProviderInterface` pattern, `reconciliation_*`, `recovery_actions`.
4. Required changes: new `mfs_transactions` and `mfs_events` tables and a new service; no change to `Exchange/Providers/*`, `exchange_requests`, `payment_methods` or `FeeCalculator`.
5. Dependencies: M05, M06, M08, M09b, M12, Q24, Q25.
6. Risks: provider terms or APIs unavailable (R18); reversal and chargeback liability unknown (Q25).
7. Tests and acceptance criteria: AT-M13-01..AT-M13-10.
8. Human approval requirements: G1, G2, G3 and G4; owner written approval of the provider choice (Q24). Provider names are placeholders until Q24 is answered (NEEDS_VERIFICATION).

### 7.17 Fraud, AML and compliance (correction 9)

This scope is separate from access control (M09) and AGIO (M11). No legal conclusion is asserted. Items marked LEGAL need counsel (G4) and, where relevant, the licensing answer in Q17.

| Item | Current state (evidence) | Legal/business decision |
|---|---|---|
| KYC | PARTIALLY_IMPLEMENTED: user routes `routes/api.php:227-229` (`app/Http/Controllers/Api/KycController.php`), admin `kyc/*` (`routes/api.php:378-381`, `Admin/KycController.php:75-124` sets `users.kyc_status`), `app/Jobs/ProcessKycDocument.php`. Gates at `ExchangeService.php:43,54`. No tests found for `KycDocument` or `ScreeningService` beyond two smoke files whose content is NEEDS_VERIFICATION | LEGAL: documents, tiers, retention (Q10, Q26) |
| Sanctions and address screening | Stub. `ScreeningService` writes `ScreeningResult` rows with provider `internal_stub` and `stubScreeningResult` always returns `clear`, risk score `0.00` (`app/Services/ScreeningService.php:54,81,110,162-167`; `ProcessKycDocument.php:17-18`). Real provider: MISSING | LEGAL: lists, vendor, jurisdictions (Q27) |
| Transaction monitoring | MISSING: a case-insensitive search of `app/`, `config/`, `routes/`, `database/` PHP for `travel rule`, `structuring`, `suspicious activity`, `transaction monitor`, `SAR` found only two unrelated comments | LEGAL and BUSINESS: thresholds, typologies |
| Travel Rule | MISSING: no code found. Possible capture point `withdraw_requests.withdrawal_details` (NEEDS_VERIFICATION) | LEGAL: applicability, thresholds, jurisdictions (Q28) |
| Risk limits | PARTIALLY_IMPLEMENTED: `JurisdictionService::assertTransactionLimit` (`:122`), currency `daily_buy_limit`/`daily_sell_limit` columns; enforcement scope of `ExchangeService::validateLimits` (`:23`) NEEDS_VERIFICATION | BUSINESS: limit values |
| Suspicious-activity escalation | PARTIALLY_IMPLEMENTED: `RiskCase`, admin `risk-cases` and `screening-results`, `screen-user/{user}` (`routes/api.php:342-351`, `Admin/ComplianceController.php`). Auto-triggering on withdrawal or exchange not found. No filing workflow. All under the flat admin gate | LEGAL: filing duty, authority, timelines, tipping-off |
| Evidence retention | MISSING: no policy or job found. AGIO deletes completed investigations after 90 days (M-20). `config/activitylog.php` `clean_after_days = 365`, no scheduled prune found | LEGAL: periods per jurisdiction (Q10) |
| Jurisdiction and geo controls | PARTIALLY_IMPLEMENTED: `app/Services/JurisdictionService.php`, `app/Http/Middleware/CheckJurisdiction.php`, `tests/Unit/JurisdictionServiceTest.php`. Rule content is business and legal owned | LEGAL |

AGIO read access to compliance data: `GET internal/investigation/v1/users/{id}/compliance` and `risk-cases/{uuid}` (`routes/api.php:502,513`). AGIO has no write path to cases today. Guest Exchange: `CheckJurisdiction`, `GuestLimitService` caps and guest KYC document handling are not modified (GX-4, REQUIRES EXPLICIT OWNER AUTHORIZATION for any change).

**Eight fields (item: fraud, AML and compliance programme)**
1. Current implementation status: MISSING for real screening, monitoring, Travel Rule and retention (gap 14.2, 14.3, 14.4, 14.7); PARTIALLY_IMPLEMENTED for KYC, limits, escalation and jurisdiction (14.1, 14.5, 14.6, 14.8).
2. Target behaviour: screening adapter that FAILS CLOSED (a stub or unavailable provider yields `review_required`, never `clear`); deterministic monitoring rules with thresholds as data owned by the compliance officer, shadow first; limits with hold-for-review; escalation with four-eyes closure and immutable notes; external filing done by the designated officer outside the system; retention schedule with legal hold.
3. Existing components to reuse: `KycDocument`, `ScreeningResult`, `RiskCase`, `ScreeningService`, `JurisdictionService`, `JurisdictionRule`, `reconciliation_cases` pattern, outbox events, `financial_audit_entries` (M03).
4. Required changes: real screening adapter, monitoring rules, case workflow, retention job, Travel Rule capture only if counsel says it applies.
5. Dependencies: M03, M09b, G4, Q10, Q17, Q26, Q27, Q28.
6. Risks: legal answers change scope (R19); false clears from the stub today (H-19).
7. Tests and acceptance criteria: AT-M14-01..AT-M14-09.
8. Human approval requirements: G3 and G4; the compliance officer owns thresholds; owner written approval.

### 7.18 Non-functional baseline (correction 10)

Nothing below is a measured result. Proposed target values are owned by the Roadmap (NFR-01..NFR-08, Q29).

| Area | Current state | Status |
|---|---|---|
| Throughput | `tests/stress/scenarios/*.js` exist (`guest_exchange.js` confirmed present); no recorded results in the repo | NEEDS_VERIFICATION |
| API latency | `app/Metrics/AppMetricsCollector.php` registers gauges only; no histogram, so p50/p95/p99 are not measured. Rate limits are abuse limits, not capacity targets (`app/Providers/AppServiceProvider.php:97-152`: `api` 600/min per user or 120/min per IP, `quotes` 30/min user, `auth` 10/min per IP, `admin` 1000/min) | NEEDS_VERIFICATION |
| Queue lag | Horizon supervisors per queue (`config/horizon.php:123-147`, queues `critical`, `high`, `default`, `low`), `waits` thresholds configured (`:50`), values NEEDS_VERIFICATION. No outbox lag metric. Redis `allkeys-lru` is shared with the queue (H-9) | PARTIALLY_IMPLEMENTED |
| Availability | No SLO, no uptime measurement. Only two scheduled jobs ping healthchecks.io | NEEDS_VERIFICATION |
| RTO / RPO | No backup job, WAL archive or restore runbook found in the repo (grep of non-vendor config, scripts, docs for `pg_dump|wal_level|archive_mode|pgbackrest|barman|RPO|RTO` found no operational configuration). Compose shows two streaming replicas; promotion procedure not found. Hosting provider and managed-database features unknown (Q30) | MISSING (in repo), hosting NEEDS_VERIFICATION |
| Backup restoration | `backup.sql` exists as a gitignored file on disk (from the older notes; contents unread). `.github/workflows/deploy.yml` runs `migrate --force` with no backup step (from the older notes) | MISSING |
| Disaster recovery | No drill record or runbook found | MISSING |

**Eight fields (item: measurable non-functional targets)**
1. Current implementation status: NEEDS_VERIFICATION (throughput, latency, availability), PARTIALLY_IMPLEMENTED (queue lag), MISSING (RTO, RPO, restore testing, DR drills); gap N.1..N.8.
2. Target behaviour: eight owner-approved targets with named measurement methods (Roadmap section 8 and FE-QA).
3. Existing components to reuse: `tests/stress/scenarios/*.js`, Horizon, `AppMetricsCollector`, Prometheus and Grafana config under `.docker/monitoring/`, healthchecks.io pings.
4. Required changes: latency histogram, outbox lag gauges, alert rules, synthetic probe, backup and restore automation, drill reports.
5. Dependencies: Q29, Q30; production activation of M02, M04, M05, M07 is gated by the targets, not shadow runs.
6. Risks: targets unreachable on current hosting (R20).
7. Tests and acceptance criteria: AT-NFR-01..AT-NFR-08.
8. Human approval requirements: owner approves values (Q29); G2 reviews drill results.

### 7.19 Provider execution safety assessment (correction 4, INV-PROV-1)

Invariant (decided, D-05): an unknown or ambiguous provider execution is reconciled with the original provider before any retry or any routing to another provider. Assessment of the current code (VERIFIED by reading the cited files; no reproduction was executed, so the failure scenario is NEEDS_VERIFICATION):

1. **Quoted orders cannot fail over.** `LiquidityRouter::executeOrder` resolves only the quote's selected provider (`resolveProviderForOrder`, `app/Exchange/LiquidityRouter.php:343-373`) and returns `null` for manual review when it is not routable (`:361-362`). `ProvisionDepositAddress` returns for manual review on the same condition (`app/Jobs/ProvisionDepositAddress.php:68-75`).
2. **The unsafe path is retry after an ambiguous create.** The live path is `OrderService.php:137` `dispatch_sync(new ProvisionDepositAddress(...))`; on any `Throwable` except `ProviderFatalException` it logs and re-dispatches to the queue (`:144-146`). The job has `$tries = 3` (`:37`) and calls `$adapter->createExecution($order)` (`:90`) before any local intent row exists. The local `ProviderExecution` is written afterwards with `firstOrCreate` keyed by the provider's returned id (`:127`). If the provider created the transaction and the response was lost, no local record exists and the retry posts a second create.
3. **No client reference.** `ChangeNowProvider` builds the `/exchange` body from currencies, amount, addresses, flow and optional refund address and rate id; it sends no client or idempotency reference (`app/Exchange/Providers/ChangeNowProvider.php:215-266`), so the provider cannot dedupe and there is nothing to query by. The other adapters (`ChangellyProvider.php:163`, `FixedFloatProvider.php:305`, `SimpleSwapProvider.php:137`) were not read in detail: NEEDS_VERIFICATION (Q33).
4. **No distinction between "never sent" and "sent, outcome unknown".** Adapters map `ConnectionException` and 5xx to a recoverable `ProviderException` and 4xx other than 429 to `ProviderFatalException` (`ChangeNowProvider.php:482-490,508-516`). Timeout comes from `config/providers.php` `timeout_ms` (default 10000).
5. **Failover for orders without a selected provider.** `ProvisionDepositAddress.php:78` picks `LiquidityProvider::routable()->orderBy('id')->first()` and the router has the same fallback (`LiquidityRouter.php:366`). A retry after provider A's breaker opens can pick provider B while A may hold a live execution. `ProvisionDepositAddress` does not call `recordFailure` (`app/Models/LiquidityProvider.php:153-250`).
6. **`executeOrder` wraps the create in `DB::transaction`** (`LiquidityRouter.php:210-212`): a timeout rolls back and leaves no `ProviderExecution`. No production caller of `executeOrder` was found by grep in `app/` (callers outside `app/`: NEEDS_VERIFICATION). It is not the live path.
7. **Unknown statuses are not escalated.** `ExecuteProviderOrder` has `default => null` and returns (`app/Jobs/ExecuteProviderOrder.php:79-83`). `LiquidityRouter::normalizeProviderStatus` maps unknown to `reconciliation_required` (`:302-318`) but `ExecuteProviderOrder` does not use it, and `ChangeNowProvider` maps unknown raw statuses to `pending` (`ChangeNowProvider.php:353`).

Guest Exchange interplay (read-only observation): guest live orders use the same path (`GuestOrderController.php:121` calls `OrderService::createFromQuote(null, ...)`). They inherit the risk and would inherit a fix. Any change to the shared files must be behaviour-preserving for guests; a guest-visible change REQUIRES EXPLICIT OWNER AUTHORIZATION (GX-2). Under the proposed flag `fintech.provider.reconcile_first` the default scope excludes orders with `user_id IS NULL` until the owner authorizes it.

Current timeout path (as read from source):

```mermaid
sequenceDiagram
  participant O as OrderService
  participant J as ProvisionDepositAddress
  participant A as Provider A
  participant B as Provider B
  O->>J: dispatch_sync
  J->>A: createExecution, no client reference
  A-->>A: transaction created
  A--xJ: response lost, client timeout
  J-->>O: exception
  O->>J: re-dispatch to queue
  J->>A: createExecution again
  Note over J,B: orders without a selected provider may pick the first routable provider, so B can be chosen if the breaker of A opens
  J->>B: createExecution
```

**Eight fields (item: provider execution safety, INV-PROV-1)**
1. Current implementation status: NEEDS_REFACTORING (gap 6.17). Code V; reproduction NEEDS_VERIFICATION.
2. Target behaviour: before any create, a committed `provider_executions` intent row with `client_reference`; ambiguous outcomes set `unknown`; `unknown` blocks a second create and any other provider; the original provider is queried by `client_reference`; if it cannot answer, a case opens and a human with `provider.execution.resolve` decides; unknown statuses map to `reconciliation_required` in every adapter.
3. Existing components to reuse: `provider_executions`, `ProviderAdapterFactory`, `LiquidityRouter`, `ReconciliationCase`, `recovery_actions`, `OperatorAlert`. No new table and no `workflow_steps`.
4. Required changes: intent state and `client_reference` (M05); adapter `findExecutionByClientReference`, reconcile job, router refusal, sweeper-driven retry limits (M06).
5. Dependencies: M02, M04 (for M05); M01, M05 (for M06); Q33.
6. Risks: a provider that cannot be queried by our reference means human resolution (R15); behaviour change on the ambiguous path for guest orders (GX-2).
7. Tests and acceptance criteria: AT-PROV-01..AT-PROV-08 (including the timeout-then-failover fault injection, AT-PROV-04), AT-M06-11..AT-M06-13.
8. Human approval requirements: G2; owner written approval; GX-2 authorization if guest-visible behaviour changes.

### 7.20 Verified evidence for hotfix items H7, H8, H9

These three sections feed finding rows H-1, H-10, H-12 and hotfixes H7, H8, H9. All code facts were read in revision 2. Runtime effects were not executed (NEEDS_VERIFICATION).

**7.20.1 Request-row concurrency (H-1, hotfix H7).** The request status is read from the route-bound model and checked before `DB::transaction`. The transaction locks the wallet row only, never the request row.

| Where | Status check (outside any lock) | Transaction and lock actually taken |
|---|---|---|
| `Admin/DepositRequestController::confirm` | `:96` `status !== 'pending'` | `:102` transaction, wallet `firstOrCreate`; no `lockForUpdate` in the file |
| same, `reject` | `:150` | none (plain update) |
| same, `bulkAction` | pre-filter `status = pending` before the transaction | `:194` one transaction around the loop |
| `Admin/WithdrawRequestController::approve` | `:99` | `:105` transaction, `:109` `lockForUpdate` on the wallet only; debit via `WalletLedgerService::debit` |
| same, `markProcessing` | `:164` | none |
| same, `complete` | `:197` | none |
| same, `reject` | `:229` (blocks only `completed` and `rejected`) | `:235` transaction, `:240` wallet lock; refunds when status is `approved` or `processing` |
| same, `bulkAction` | pre-filter before the transaction | `:305` one transaction; `:308` `try/catch (\Exception)` inside it, which on PostgreSQL leaves the transaction aborted after a failed statement |
| `ExchangeService` approve, reject, complete | `:106`, `:124`, `:156` | `:128`, `:160` transactions; no request-row lock |

Possible outcomes (not executed): double credit on deposit confirm; double debit on withdrawal approve (the wallet lock serialises the debits, but both calls already read `pending`); an approve-then-reject race that refunds a debit another call re-applies.

Guest boundary: `GuestExchangeController.php:108-111` creates `exchange_requests` rows with `guest_exchange_id`, and admin approval of those rows runs through `Admin/ExchangeRequestController.php:43-78` and `ExchangeService.php:105-174`. The `ExchangeService` part of the fix is therefore GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, and is not proposed. Hotfix H7 covers the deposit and withdraw controllers only. `WalletWithdrawalController::submitWithdrawal` has no debit or reservation (H-2); that is M04, not a hotfix.

**Eight fields (hotfix H7)**
1. Current implementation status: NEEDS_REFACTORING (races NEEDS_VERIFICATION).
2. Target behaviour: exactly-once state transition per request under concurrency, with the same messages and HTTP codes.
3. Existing components to reuse: `WalletLedgerService` (unchanged), `DB::transaction`, Eloquent `lockForUpdate`.
4. Required changes: open the transaction first, re-read the request row with `lockForUpdate`, re-check status on the locked row, then act; bulk items lock and re-check each, using a nested transaction (savepoint) so one failing item cannot abort the outer transaction. No new table.
5. Dependencies: none.
6. Risks: deadlock if lock order differs (request row first, wallet row second, everywhere; R13); bulk semantics change slightly (partial success was already possible).
7. Tests and acceptance criteria: AT-H7-01..AT-H7-05; parallel-connection tests AT-M04-11.
8. Human approval requirements: separate written owner approval for H7; reviewer who did not write the code. GX-1 excluded.

**7.20.2 Activity-log PII and credential exposure (H-12, hotfix H8).** Code VERIFIED; stored rows NEEDS_VERIFICATION.
- `app/Models/User.php:21` uses `LogsActivity`; `:78-80` returns `LogOptions::defaults()->logFillable()->logOnlyDirty()`.
- `User::$fillable` (`:23-42`) includes `password` (`:29`), `two_factor_secret` (`:36`), `email`, `phone`, `address`, `country`, `kyc_status`. `$hidden` (`:43-47`) governs serialisation, not the log. With `logFillable()` every fillable attribute that changes, and on create every attribute, can be written to `activity_log.properties`. Whether stored rows contain a password hash or TOTP secret is NEEDS_VERIFICATION (read-only count query below, owner run).
- Two more models log all fillable attributes with the same options: `app/Models/WithdrawRequest.php:45-49` (fillable includes `withdrawal_address`, `withdrawal_details`, `note`, `admin_notes`, `transaction_hash`) and `app/Models/DepositRequest.php:37-41` (`wallet_address_id`, `transaction_hash`).
- Exposure path: `GET /admin/activity-logs` (`routes/api.php:411`, inside the flat admin group at `:275`) to `Admin/ActivityLogController.php`, which returns `properties` unfiltered to any admin.
- Retention: `config/activitylog.php` `clean_after_days = 365`; no scheduled prune found (from the older notes). Scrubbing existing rows edits audit data and needs owner decision Q13; it is not part of the hotfix.
- Token logging in Sanctum and password-reset flows was not read (NEEDS_VERIFICATION).
- Owner-run read-only query (not run by any agent; column types NEEDS_VERIFICATION): `SELECT count(*) AS total, count(*) FILTER (WHERE properties::text ~* '(password|two_factor_secret|remember_token)') AS credential_rows FROM activity_log WHERE subject_type = 'App\Models\User';`

**Eight fields (hotfix H8)**
1. Current implementation status: NEEDS_REFACTORING (code V, rows NEEDS_VERIFICATION).
2. Target behaviour: no credentials or destination addresses in new `activity_log` rows; masked values on read for old rows.
3. Existing components to reuse: Spatie `LogOptions`, `ActivityLogController`.
4. Required changes: replace `logFillable()` with an explicit `logOnly([...])` allow-list on `User`, `WithdrawRequest`, `DepositRequest`; mask credential keys and address patterns in the controller output. No row edited or deleted.
5. Dependencies: none; the row scrub depends on Q13.
6. Risks: loss of audit detail on user changes (mitigated by keeping `status`, `kyc_status` and `account_type` changes in the allow-list); old rows remain until Q13.
7. Tests and acceptance criteria: AT-H8-01..AT-H8-04, AT-M03-03.
8. Human approval requirements: owner written approval; G3 for the allow-list contents; Q13 for any scrub.

**7.20.3 Outbox relay defects (H-10, hotfix H9).** File `app/Console/Commands/PublishOutboxEvents.php`, scheduled at `routes/console.php:84-87` (`app:publish-outbox-events`, every minute, `withoutOverlapping(1)`). VERIFIED:
1. `:25-32` the select with `lockForUpdate` runs in a transaction whose closure returns, so the lock is released before publishing (`:55`). Only `withoutOverlapping(1)` (a cache mutex) prevents two relays selecting the same rows. No `SKIP LOCKED`.
2. `:61-63` on success `attempts` is incremented, so it counts successes as well as failures.
3. `:26` `attempts < 5`: a row that failed five times is never selected again. No failed status, alert or replay command.
4. `:55-75` the batch is all-or-nothing: `publishBatch` throws on any NACK (`OutboxPublisherService.php:121-124`), so one NACK marks all 100 rows failed even if the broker accepted the others, which are then re-published.
5. `:21` ordering is by `created_at` only, with no per-aggregate guarantee.
6. Latency floor is about 60 s (every minute). Supervisor runs `schedule:run` as a long-lived program (from the older notes); timing NEEDS_VERIFICATION.
7. `OutboxEventFactory.php:289-295` builds `event_id` and `correlation_id` as fresh UUIDs per event; `causation_id` is always `null`. The row-level `event_id` set by callers differs from `payload.event_id` (from the older notes).
8. Write side: `withdrawal.approved` is written in the same transaction as the debit (`WithdrawRequestController.php:105-148`). Deposit confirm writes no outbox row.

**Eight fields (hotfix H9)**
1. Current implementation status: NEEDS_REFACTORING (VERIFIED).
2. Target behaviour: no concurrent double publish, accurate attempt counts, no silent dead rows.
3. Existing components to reuse: `PublishOutboxEvents`, `OutboxPublisherService`, `OperatorAlert` (`app/Services/OperatorAlert.php`).
4. Required changes: one transaction selects with `FOR UPDATE SKIP LOCKED` and holds the lock until after publish and mark; `attempts` incremented on failure only; per-row ACK/NACK handling; rows at the cap raise one `OperatorAlert` and keep `last_error`. No schema change, no new event types, no status column (those stay in M07).
5. Dependencies: none.
6. Risks: per-row publish lowers throughput; duplicate publication remains possible after a crash between ACK and mark, so consumers must dedupe (Python inbox does, NEEDS_VERIFICATION); first run may alert for existing rows with `attempts >= 5`.
7. Tests and acceptance criteria: AT-H9-01..AT-H9-04, AT-M07-01..AT-M07-04. Owner pre-count query (not run by any agent): `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`
8. Human approval requirements: separate written owner approval for H9; G3 reviewer for alert content (no PII).

---

## 8. Feature inventory summary (existing-system view)

| # | Master objective | Status |
|---|---|---|
| 1 | Accurate monetary representation | PARTIALLY_IMPLEMENTED (decimal columns and bcmath, no Money type, float leaks) |
| 2 | Multi-currency, multi-network assets | PARTIALLY_IMPLEMENTED |
| 3 | Double-entry accounting | PARTIALLY_IMPLEMENTED |
| 4 | Immutable ledger | PARTIALLY_IMPLEMENTED (app layer only) |
| 5 | Complete audit trail | PARTIALLY_IMPLEMENTED |
| 6 | Wallet reservation and release | MISSING (holds exist off-ledger and unused, see M-21) |
| 7 | Financial invariants | PARTIALLY_IMPLEMENTED |
| 8 | Idempotent operations | PARTIALLY_IMPLEMENTED |
| 9 | Durable state machines | IMPLEMENTED (swap orders), NEEDS_REFACTORING (legacy requests) |
| 10 | Crash recovery | PARTIALLY_IMPLEMENTED |
| 11 | Defensive provider integration | PARTIALLY_IMPLEMENTED |
| 12 | Secure webhooks | PARTIALLY_IMPLEMENTED |
| 13 | Outbox and reliable messaging | PARTIALLY_IMPLEMENTED |
| 14 | Reconciliation | PARTIALLY_IMPLEMENTED |
| 15 | Maker-checker | MISSING (engine in M09b; M09a is the mandatory minimum gate) |
| 16 | Fine-grained access control | MISSING (M09a, mandatory before any new financial operation) |
| 17 | Financial reports and monitoring | PARTIALLY_IMPLEMENTED (monitoring present, accounting reports MISSING) |
| 18 | Financial correctness tests | PARTIALLY_IMPLEMENTED |
| 19 | AGIO integration | PARTIALLY_IMPLEMENTED |
| 20 | Provider execution safety (INV-PROV-1) | NEEDS_REFACTORING (gap 6.17; section 7.19, H-17) |
| 21 | Treasury and custody | PARTIALLY_IMPLEMENTED (gap 12.x; section 7.15, M-25) |
| 22 | BDT/MFS settlement | MISSING (manual only; gap 13.x; section 7.16, M-24) |
| 23 | Fraud, AML and compliance | PARTIALLY_IMPLEMENTED (screening is a stub; gap 14.x; section 7.17, H-19) |
| 24 | Measurable non-functional targets | MISSING (gap N.x; section 7.18, M-23) |
| 25 | AGIO non-authoritative enforcement | PARTIALLY_IMPLEMENTED (gap 11.24; section 7.12, M-22) |

Rows 20-25 were added by owner review 2026-11-16.

Full per-feature tables and gap detail belong to `FINTECH_GAP_ANALYSIS.md`. This table and the section 7 headings rate whole objectives or subsystems. Some features inside them carry a different status in the gap analysis: the Money type (1.1) is MISSING; network-specific asset identity (1.3), ledger immutability (2.3), the idempotency middleware (5.1), webhook signature verification (6.9) and the outbox relay (7.3) are NEEDS_REFACTORING. HTTP timeouts (6.2) and metrics (O.1) are PARTIALLY_IMPLEMENTED because no test covers them.

---

## 9. Unsafe patterns, ranked by severity

Each item lists the evidence status. "Spot-checked" means the audit author re-read the cited lines (section 12).

Total: **57 findings** (CRITICAL 7: C-1..C-7; HIGH 19: H-1..H-19; MEDIUM 25: M-1..M-25; LOW 6: L-1..L-6). Revision 2 added H-17, H-18, H-19, M-21, M-22, M-23, M-24, M-25 (before: 49). Each finding maps to a milestone and acceptance tests in the Roadmap traceability table (Roadmap section 11); the eight-field detail for the new and rewritten findings is in sections 7.2, 7.4, 7.11, 7.12, 7.15 to 7.20 and summarised in 9.2.

### CRITICAL

| ID | Pattern | Citation | Evidence |
|---|---|---|---|
| C-1 | **Debit amount corrupted for integer strings.** `normalize()` is `rtrim(rtrim($value,'0'),'.') ?: '0'`, so `'100'` becomes `'1'`. `debit()` calls it. The legacy sell exchange passes the request string directly, so a sell of `100` debits `1`, while a later reject refunds the full stored amount. | `app/Services/WalletLedgerService.php:98-110,217-219`; caller `app/Services/ExchangeService.php:71` | PROBED by investigator; `normalize()` line spot-checked. End-to-end HTTP NEEDS_VERIFICATION. No test. |
| C-2 | **Invented exchange rates.** When no rate source is found, `ExchangeRateService` applies `mt_rand(-50,50)/100000` drift to the current rate and writes it to `currencies`. The rate feeds `FeeCalculator::crossRate`. | `app/Services/ExchangeRateService.php:80-84` | Spot-checked. Whether the job runs in production: NEEDS_VERIFICATION (`Jobs/SyncExchangeRates.php`, `routes/console.php`). |
| C-3 | **Deposit accepted for the wrong asset or network.** `RecordBlockchainDeposit` compares only the amount with `orders.sell_amount`. Tatum path finds the order by `deposit_address` only. EVM addresses are identical across ETH, BSC, Polygon. Scanner accepts tokens that are not on its whitelist. | `app/Jobs/RecordBlockchainDeposit.php:83-110`, `app/Http/Controllers/Webhooks/TatumWebhookController.php:87-90`, `app/Services/Blockchain/TatumBlockchainScanner.php:468-478` | Job and controller spot-checked. Scanner line from investigator. |
| C-4 | **Deposit amount invented when absent.** `ProcessWebhookEvent` substitutes `orders.sell_amount` when the payload has no amount, then records a deposit. Amount and confirmations otherwise come from the payload with no independent chain check. | `app/Jobs/ProcessWebhookEvent.php:223-227`, `app/Jobs/RecordBlockchainDeposit.php:50-54` | Spot-checked. |
| C-5 | **Payout "verification" is circular.** Data comes from the same provider's settlement response; `confirmations` defaults to 1 when missing. | `app/Jobs/VerifyPayout.php:~240-265` (`:260`) | Line 260 spot-checked. |
| C-6 | **Flat admin gate for all money actions; no maker-checker.** Any admin can adjust balances, approve and bulk-approve withdrawals, force-complete orders, resolve reconciliation items and create admins. | `routes/api.php:275`, `app/Http/Middleware/EnsureUserIsAdmin.php:15`, `app/Http/Controllers/Api/Admin/WalletController.php:61`, `Admin/RoleController.php:35-60` | Gate spot-checked. Per-action absence of checks is from the investigator's grep. Step-up facts (section 7.11): `POST auth/2fa/challenge` exists and returns `verified_at`, stores no freshness marker, and no middleware consumes it. M09a is the mandatory gate (INV-GATE-1). |
| C-7 | **Ledger is not authoritative and failures are swallowed.** Journal failure after a wallet write is caught and logged. Swap legs are also swallowed. | `app/Services/WalletLedgerService.php:209-213`, `app/Services/OrderService.php:260-263,422-425` | Spot-checked. Drift outcome NEEDS_VERIFICATION. |

### HIGH

| ID | Pattern | Citation | Evidence |
|---|---|---|---|
| H-1 | **Check-then-act races on money movements (hotfix H7).** Status is read before `DB::transaction` and without locking the request row; only the wallet row is locked. Concurrent confirm, approve, complete or reject can double credit or double debit. Bulk withdrawal action catches exceptions inside one PostgreSQL transaction. Full location table in section 7.20.1. `ExchangeService` also approves guest-linked `exchange_requests`, so the fix there is GX-1 (REQUIRES EXPLICIT OWNER AUTHORIZATION), not proposed. | `Admin/DepositRequestController.php:96,102,150,194`, `Admin/WithdrawRequestController.php:99,105,109,164,197,229,235,240,305,308`, `ExchangeService.php:106,124,128,156,160` | Re-read in revision 2. Race outcome not executed (NEEDS_VERIFICATION). |
| H-2 | **No withdrawal reservation.** Submit checks balance but does not debit or hold. Many pending requests can each pass. Debit happens at admin approval. | `app/Http/Controllers/Api/WalletWithdrawalController.php:182-190` | Investigator VERIFIED. |
| H-3 | **No idempotency on money-moving endpoints** (withdraw submit, deposit submit, admin adjust, deposit confirm, referral rewards); no unique reference on `wallet_transactions` or `journal_entries`; no unique tx hash on request tables. | `routes/api.php:255,261-266`, migrations in section 3 | Middleware route list spot-checked (only `swap/quote` and `orders`). |
| H-4 | **Cascade deletes on financial rows.** `users`/`currencies` cascade to wallets, wallet transactions, requests, orders and children. `ledger_accounts` cascades to `ledger_postings` and `balance_holds`. `journal_entries` cascades to `ledger_postings`. `webhook_events` and `blockchain_deposits` cascade from parents. `CurrencyController::destroy` deletes a currency with no guard. | `2026_08_31_140000_create_ledger_tables.php:41,103,106,129`, `2026_07_29_101300_create_agio_core_tables.php:58-59,70`, `2026_08_31_150000_create_webhook_events_table.php:36`, `2026_09_29_000003_create_blockchain_deposits_table.php:39`, `2026_08_31_120000_create_orders_and_order_events_tables.php:37,116`, `Admin/CurrencyController.php:72` | Spot-checked. Runtime effect NEEDS_VERIFICATION (`ledger_postings.currency_id` has no cascade, so a currency delete may fail only when postings exist). |
| H-5 | **Immutability only in Eloquent hooks.** `LedgerPosting`, `JournalEntry`, `OrderEvent` have hooks. `WalletTransaction` has none. No trigger, REVOKE or CHECK. | `app/Models/LedgerPosting.php:50-59`, `JournalEntry.php:52-65`, `OrderEvent.php:52-62`, `WalletTransaction.php` | Spot-checked. |
| H-6 | **Tatum webhook signature scheme disagrees with Tatum's documentation** (code: hex HMAC-SHA512 over the raw body; documentation: base64 over compact JSON). Genuine deliveries may be rejected, tests sign with the same scheme as the code. Secret optional outside production. No replay protection, no raw persistence. | `TatumWebhookController.php:149-170`, `tests/Feature/Blockchain/TatumWebhookControllerTest.php:136` | Code spot-checked. Documentation claim per `inv-providers.md` F-04 (link: https://docs.tatum.io/docs/authenticating-notification-webhooks). Live behaviour NEEDS_VERIFICATION. |
| H-7 | **Provider webhook signature middleware bug.** `ltrim($candidate, 'sha256=')` strips a character set, not a prefix, and can corrupt a valid hex digest whose first characters are in `s,h,a,2,5,6,=`. Timestamp header is not covered by the HMAC. `replay_window_seconds` (`config/providers.php:157`) is unused. Sandbox bypass with no secret. | `app/Http/Middleware/VerifyProviderWebhook.php:96,111-113,48-58` | `ltrim` line spot-checked. Failure rate NEEDS_VERIFICATION by test. |
| H-8 | **Provisioning is not crash-safe.** Non-idempotent `createExecution` runs before durable local state; a retry after a later failure creates another provider transaction. Extended by H-17. | `app/Jobs/ProvisionDepositAddress.php:90-135`, `app/Services/OrderService.php:~140-150` | Investigator VERIFIED; re-read in revision 2. |
| H-9 | **Redis eviction on the queue and idempotency store.** `allkeys-lru` with `QUEUE_CONNECTION=redis` can evict jobs and idempotency keys. Self-requeue chains have no durable fallback. | `docker-compose.yml:85-88`, `.env.docker`, `app/Http/Middleware/IdempotencyKey.php`, `ExchangeService.php:61-96` | Compose policy spot-checked. Eviction effect NEEDS_VERIFICATION under load. |
| H-10 | **Outbox relay (hotfix H9 for the minimal fix, M07 for the rest).** Seven defects (section 7.20.3): row lock released before publish and no `SKIP LOCKED`; `attempts` incremented on success; rows with `attempts >= 5` silently stop; batch all-or-nothing so one NACK fails 100 rows and causes re-publication; ordering by `created_at` only; about 60 s latency floor; row `event_id` differs from payload `event_id`, correlation id random and causation id null. No DLQ, replay, status or lag metric. | `app/Console/Commands/PublishOutboxEvents.php:21,25-32,55-76`, `routes/console.php:84-87`, `app/Services/OutboxPublisherService.php:121-124`, `app/Services/OutboxEventFactory.php:289-295` | Re-read in revision 2. |
| H-11 | **Committed secrets.** `.env.docker` and `docs/security_issues.md` are tracked by git. `docker-compose.yml` contains literal database passwords (lines 10, 30, 55, 142). RabbitMQ and AGIO compose files carry default credentials. Rotation and history purge needed. | `.env.docker`, `docs/security_issues.md`, `docker-compose.yml`, `P:docker-compose.yml`, `.env.example:215-216` | Tracking spot-checked with `git ls-files`; passwords in compose spot-checked and not reproduced. Correction: `REDIS_PASSWORD` in compose is the literal string `"null"` (line 151), not a secret. |
| H-12 | **PII and credentials in the audit log (hotfix H8).** `User` uses `logFillable()`; `password`, `two_factor_secret`, `email`, `phone`, `address` are in `$fillable`. `WithdrawRequest` and `DepositRequest` also log all fillable attributes, including `withdrawal_address`, `withdrawal_details`, `note`, `transaction_hash`. `GET /admin/activity-logs` returns `properties` unfiltered to any admin. | `app/Models/User.php:21,23-42,43-47,78-80`, `app/Models/WithdrawRequest.php:45-49`, `app/Models/DepositRequest.php:37-41`, `Admin/ActivityLogController.php`, `routes/api.php:411`, `config/activitylog.php` | Code re-read in revision 2. Stored row content NEEDS_VERIFICATION (owner-run query in section 7.20.2). |
| H-13 | **Force-complete fabricates a settlement id** (`FORCE_<timestamp>`) when none is given and runs in the same request as creation. | `Admin/RecoveryActionsController.php:260` | Spot-checked. |
| H-14 | **Sanctum tokens never expire; service token acts as a user row.** See M-22. | `config/sanctum.php:53`, `app/Http/Middleware/VerifyInternalServiceToken.php`, `Console/Commands/IssueInternalServiceToken.php` | `expiration` spot-checked. |
| H-15 | **Duplicate deposit claims.** `deposit_requests` credit the user-declared amount, no unique tx hash, no chain verification. | `2026_08_27_161626_create_deposit_requests_table.php`, `Admin/DepositRequestController.php:90-102` | Investigator VERIFIED. |
| H-16 | **AGIO detection is fail-open and drops findings.** Analyzer exceptions are logged and swallowed; findings are deduped by code only. | `P:app/investigation/rules/engine.py:110-115,125-155`, `P:app/investigation/orchestrator.py:129-131` | Investigator VERIFIED. |
| H-17 | **Unknown provider outcome is retried, not reconciled (INV-PROV-1).** `createExecution` is called before any local intent row exists and without a client reference; a timeout after the provider created the transaction rolls back or leaves no local record, and a retry re-posts. Orders without a selected provider can be re-routed to another provider on retry. No reconcile-with-original step exists. Extends H-8. Section 7.19. | `app/Jobs/ProvisionDepositAddress.php:37,78,90,127`, `app/Services/OrderService.php:137-146`, `app/Exchange/LiquidityRouter.php:188-250,366`, `app/Exchange/Providers/ChangeNowProvider.php:215-266,482-490` | Code VERIFIED; reproduction NEEDS_VERIFICATION. Quoted orders with a selected provider cannot fail over (`ProvisionDepositAddress.php:68-75`, `LiquidityRouter.php:361`). `executeOrder` has no production caller found. Guest orders share the path (GX-2). |
| H-18 | **No canonical asset identity; balances pool across networks.** `wallets` unique `(user_id, currency_id)`; no network on wallet, wallet transaction or ledger account; `asset_networks.contract_address` has no uniqueness or format check; the classic `USDT` row coexists with live-synced `USDT-<NET>` rows. Promoted from gap 1.3. Section 7.2. | `database/migrations/2026_07_29_101300_create_agio_core_tables.php:68-79`, `2026_08_31_100000_create_networks_and_asset_networks_tables.php`, `2026_08_31_140000_create_ledger_tables.php:31-62` | Schema VERIFIED; data NEEDS_VERIFICATION. |
| H-19 | **Sanctions, KYC-document and wallet-address screening are an internal stub that always returns `clear`.** Risk cases and an admin trigger exist, but no real screening happens. Section 7.17. | `app/Services/ScreeningService.php:54,81,110,162-167`, `app/Jobs/ProcessKycDocument.php:17-18` | VERIFIED. |

### MEDIUM

| ID | Pattern | Citation |
|---|---|---|
| M-1 | Loose PHP comparison for limits (`$request->amount < $currency->min_buy`). | `WalletFundingController.php:88,94`, `WalletWithdrawalController.php:150` |
| M-2 | `numeric` validation accepts exponent notation; strings go to bcmath. | withdraw, deposit, adjust, exchange controllers (`inv-money.md` 7.4) |
| M-3 | Amounts over 8 dp are truncated in PHP and rounded by Postgres; no check against asset decimals. 18-decimal tokens lose digits. | `QuoteService.php:439`, `LedgerService.php:460-472`, `TatumBlockchainScanner.php:511-527`, `blockchain_deposits` `decimal(30,8)` |
| M-4 | Float math in money paths: `ExchangeRateService.php:61-96`, `QuoteService.php:404-407`, `ReferralService.php:41,63-72`, `FeeCalculator.php:124`, `ExchangeCalculateController.php:35,45,47`, `FixedFloatProvider.php:205,329`, `TatumBlockchainScanner.php:527`, `Models/Currency.php:224-256`, `Admin/DashboardController.php:30,115`. |
| M-5 | Rate history snapshot reads `getOriginal` after `update`, so history is mostly not written (`ExchangeRateService.php:86-96`). NEEDS_VERIFICATION by run. |
| M-6 | `provider_executions.raw_response` is overwritten on each status change; earlier evidence is lost (`SyncProviderStatuses::applyStatus`). Requests to providers are not stored. |
| M-7 | Circuit breaker: non-atomic failure counter, no real half-open, read scope writes, counts business errors (`app/Models/LiquidityProvider.php:153-250`, `SyncProviderStatuses.php:128-131`, `ExecuteProviderOrder.php:87`). |
| M-8 | No HTTP retry with backoff or jitter anywhere in `app/` (grep for `->retry(`). Fixed queue backoff only. |
| M-9 | Ledger `computeBalance` before insert is not locked (`LedgerService.php:78-90`). |
| M-10 | Withdrawal reject after `processing` refunds without proof the transfer did not happen (`Admin/WithdrawRequestController.php:235-243`). Reject overwrites `approved_by`. Fee revenue not posted. |
| M-11 | Tatum webhook ignores orders not in `awaiting_deposit`/`deposit_detected`; late or top-up deposits leave no record (`TatumWebhookController.php:87-96`). |
| M-12 | `ProcessWebhookEvent` marks events processed after dispatching a job; no `failed()` handler; no sweeper for stale `received` events. |
| M-13 | Admin wallet freeze/unfreeze, admin creation, role assignment write no audit entry (`WalletController.php:38-49`, `RoleController.php:35-60`). NEEDS_VERIFICATION per controller. |
| M-14 | CI and deploy: no test gate, `StrictHostKeyChecking=no`, `git reset --hard` on the server, `migrate --force` without backup, `npm run build \|\| true` (`.github/workflows/deploy.yml`). |
| M-15 | Supervisor runs `schedule:run` as a long-lived program with `autorestart=true` (`.docker/supervisor/supervisord.conf`). Timing accuracy NEEDS_VERIFICATION. |
| M-16 | No alert rules or Alertmanager in git; no dead-man switch for reconciliation (`.docker/monitoring/prometheus/prometheus.yml:9`, `routes/console.php`). |
| M-17 | Sandbox adapter is registered in the production adapter factory and the router has a "first routable provider" fallback (`ProviderAdapterFactory.php:30`, `LiquidityRouter.php:365-368`). Seed and env state NEEDS_VERIFICATION. `MarketService.php` holds hard-coded simulated payout data (`:656-686`); reachability NEEDS_VERIFICATION (master rule 14). |
| M-18 | `QuoteEngine` timeout of 8 s uses fibers that do not make `Http` calls concurrent (`QuoteEngine.php:49,279,339`). NEEDS_VERIFICATION by test. |
| M-19 | Outbox: row id and payload id differ; correlation id is random per event; causation id is always null (`OutboxEventFactory.php:~289`). AGIO internal API returns raw Eloquent models, so exposure depends on `$hidden` (`InternalInvestigationController.php:231-300`). |
| M-20 | AGIO retention hard-deletes completed investigations after 90 days (`P:app/workers/retention.py:99-156`). Conflicts with "preserve evidence" unless Laravel holds originals. Admin API uses one shared static key compared with `!=` (`P:app/api/dependencies.py:37-63`). LLM sanitizer redacts `raw_data` and secret-like keys but not addresses or PII (`P:app/intelligence/llm/prompt_builder.py:28-32,145-170`). |
| M-21 | **Hold accounting is undefined and has a double-reduction hazard.** `placeHold` posts nothing (off-ledger encumbrance); `consume()` and `release()` only flip status and track no amount; available = balance minus active holds. Settling by posting a debit while the hold stays `active` reduces available twice. Not live: only tests call it. Evidence VERIFIED: `app/Services/LedgerService.php:149-195`, `app/Models/LedgerAccount.php:98-112`, `app/Models/BalanceHold.php:57-66`, `tests/Unit/LedgerServiceTest.php:171,175,191`. Section 7.4. |
| M-22 | **AGIO service credential is a normal Sanctum token on a `users` row; abilities are not enforced on ordinary `auth:sanctum` routes; no expiry check.** No test proves the AGIO credential cannot reach write routes. Ties to H-14 and INV-AGIO-1. Code VERIFIED, effect NEEDS_VERIFICATION: `app/Console/Commands/IssueInternalServiceToken.php:17-28`, `app/Http/Middleware/VerifyInternalServiceToken.php`, `routes/api.php:173,493-495`. Section 7.12. |
| M-23 | **No measurable non-functional targets, no backup, restore or DR configuration in the repository, no latency histogram.** Absence VERIFIED: `app/Metrics/AppMetricsCollector.php` (gauges only), `.github/workflows/deploy.yml` (no backup step, from the older notes). Production setup NEEDS_VERIFICATION. Section 7.18. |
| M-24 | **BDT/MFS settlement is manual only.** bKash and Nagad exist as static merchant numbers plus proof upload and admin approval. No adapter, no transaction-reference uniqueness, no idempotency, no reversal or settlement matching, no outage handling. Rocket is not referenced. VERIFIED: `database/seeders/DatabaseSeeder.php:56-70`, `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php`, `app/Http/Controllers/Api/ExchangeRequestController.php:66`, `app/Models/ExchangeRequest.php:13`. Section 7.16. |
| M-25 | **Treasury and custody are not modelled.** No registry of hot, warm or cold wallets, bank or MFS balances, funds in transit or statement reconciliation; `provider_accounts.current_balance` writers not found. Key custody unknown. Absence VERIFIED: `app/Services/LedgerService.php:217-269` (account helpers only), `database/migrations/2026_08_27_161622_create_wallet_addresses_table.php` (deposit addresses only). Custody facts NEEDS_VERIFICATION. Section 7.15. |

### LOW

| ID | Pattern | Citation |
|---|---|---|
| L-1 | Frontend `parseFloat`, `Number`, `toFixed` on amounts (display and compare). Admin withdrawals page `frontend/app/(admin)/admin/withdraw-requests/page.tsx:139-140,218-220`. |
| L-2 | `bcabs()` global function defined inside a model file (`app/Models/BlockchainDeposit.php:~158`). |
| L-3 | Changelly unit test embeds an RSA private key fixture (`tests/Unit/ChangellyProviderTest.php:44`). Confirm it is a throwaway. |
| L-4 | Nginx without TLS, HSTS or CSP; `/@vite` proxy leftover (`.docker/nginx/app.conf`). Dev compose publishes DB, Redis and RabbitMQ ports. |
| L-5 | Default seeded admin account (`database/seeders/DatabaseSeeder.php:277-289`). Production state NEEDS_VERIFICATION. |
| L-6 | Untracked or unknown repo artefacts: `backup.sql` (gitignored, on disk), `liqudityPaymentExchange` (tracked, content unknown). |

### Pattern checklist from the brief

| Pattern | Present? | Items |
|---|---|---|
| Float money | Yes | M-4, L-1 |
| Balance overwrite | No client-supplied overwrite found; balance is computed under lock in `record()`. The `normalize()` bug under-debits (C-1). | C-1 |
| Missing idempotency | Yes | H-3, H-8, H-9 |
| Missing locks | Yes | H-1, M-9, M-7 |
| Cascade deletes on financial rows | Yes | H-4 |
| Unverified webhooks | Partial | H-6, H-7, C-4 |
| Secrets in logs | No direct hit in `Log::*` calls (investigator grep). Exception messages from HTTP clients may embed URLs or API keys (SimpleSwap sends `api_key` as a query parameter per `config/providers.php`). Activity log holds PII (H-12). | NEEDS_VERIFICATION |
| Mock data in production code | Possible | M-17 |
| Unbounded retry or loops | Yes | `inv-providers.md` F-06 |
| Retry or failover on an ambiguous provider outcome | Yes (code path read, not reproduced) | H-8, H-17 |
| Pooled balances across networks | Yes (schema) | H-18 |

### 9.1 Invariants and the findings they cover

Invariants are decided (D-02, D-03, D-04, D-05, D-06, D-08, D-13, D-15). Enforcement design is in the Architecture; this table records which current findings each invariant answers.

| Invariant | Statement (short) | Findings covered | Acceptance tests |
|---|---|---|---|
| INV-GATE-1 | No new financial operation is enabled before M09a (minimum permissions, read-only Auditor role, step-up authentication) is enforced and signed off (G3). Fixes to existing behaviour (H1..H9) are not new operations. | C-6, H-13, H-14, M-22, L-5 | AT-GATE-01, AT-GATE-02, AT-M09a-12 |
| INV-PROV-1 | An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider. | H-8, H-17, M-7, M-8 | AT-PROV-01..AT-PROV-08 |
| INV-AGIO-1 | AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions. | M-20, M-22, H-14, H-16 | AT-M11-07, AT-M09a-11, AT-M11-09 |
| INV-GUEST-1 | Guest Exchange is unchanged by any milestone | none (protected module; boundary in 0.1) | AT-H7-05, AT-M01-10, AT-M02-14, AT-M04-14, AT-PROV-07, AT-M06-14, AT-M12-08, AT-M13-10, AT-M14-09, AT-M09a-14, AT-QA-08 |
| INV-REC-1 | Reconciliation never auto-corrects; a discrepancy becomes a case | C-7, M-10 | AT-M08-06 |
| INV-HOLD-1 | A hold is an off-ledger encumbrance; reserving posts nothing | H-2, M-21 | AT-M04-02 |
| INV-HOLD-2 | `Available = L - H`; settle posts and consumes in one transaction, so available is never reduced twice | H-2, M-21 | AT-M04-03, AT-M04-08, AT-M04-10 |
| INV-HOLD-3 | `0 <= consumed + released <= amount` per hold | M-21 | AT-M04-05, AT-M04-06 |
| INV-ASSET-1 | One canonical asset per `asset_key`, unique `(network, normalized contract)` | H-18, C-3 | AT-M01-05 |
| INV-ASSET-2 | Assets with different `asset_key` are never fungible, pooled or netted | H-18 | AT-M01-09, AT-M02-12 |
| INV-ASSET-3 | Decimals and contract come only from approved registry metadata | M-3, C-3 | AT-M01-06, AT-M06-10 |
| INV-LEDGER-1 | A posted journal entry is immutable; corrections are reversing entries; no cascade delete reaches posted rows | H-4, H-5 | AT-M02-03, AT-M02-10 |

### 9.2 Summary of new and rewritten findings

Eight-field items are expanded in the section named in the last column.

| Finding | Current status | Hotfix / milestone | Acceptance tests | Human approval | Detail |
|---|---|---|---|---|---|
| H-1 | NEEDS_REFACTORING | H7; FE-M04 (GX-1 for exchange) | AT-H7-01..05, AT-M04-11 | owner per item; independent reviewer | 7.20.1 |
| H-10 | NEEDS_REFACTORING | H9; FE-M07 | AT-H9-01..04, AT-M07-01..06 | owner per item; G3 for alert content | 7.20.3 |
| H-12 | NEEDS_REFACTORING | H8; FE-M03 | AT-H8-01..04, AT-M03-03 | owner per item; G3; Q13 for scrub | 7.20.2 |
| H-17 | NEEDS_REFACTORING | FE-M05, FE-M06 | AT-PROV-01..08, AT-M06-11, AT-M06-12 | G2; owner; GX-2 if guest-visible | 7.19 |
| H-18 | PARTIALLY_IMPLEMENTED | FE-M01, FE-M02 | AT-M01-05..09, AT-M02-12 | G1, G2; Q22 | 7.2 |
| H-19 | MISSING (stub) | FE-M14 | AT-M14-01, AT-M14-02 | G3, G4 | 7.17 |
| M-21 | PARTIALLY_IMPLEMENTED | FE-M04 | AT-M04-08, AT-M04-10 | G1, G2 | 7.4 |
| M-22 | PARTIALLY_IMPLEMENTED | FE-M09a, FE-M11 | AT-M09a-11, AT-M11-07 | G3 | 7.12 |
| M-23 | MISSING / NEEDS_VERIFICATION | FE-QA | AT-NFR-01..08 | owner (Q29) | 7.18 |
| M-24 | MISSING (manual only) | FE-M13 | AT-M13-01..09 | G1..G4; Q24 | 7.16 |
| M-25 | MISSING | FE-M12 | AT-M12-01..07 | G1, G2, G4 | 7.15 |
| C-6 | MISSING | FE-M09a, FE-M09b | AT-M09a-02..08, AT-M09b-01 | G3; owner role mapping | 7.11 |

---

## 10. Float and loose-number locations (consolidated)

Backend: `app/Models/Currency.php:224-256`, `app/Services/ExchangeRateService.php:61-96,217-225`, `QuoteService.php:404-407`, `ReferralService.php:41,63-72`, `FeeCalculator.php:124`, `app/Http/Controllers/Api/ExchangeCalculateController.php:35,45,47`, `ExchangeEstimateController.php:40,74`, `ExchangeMinAmountController.php:73`, `app/Exchange/Providers/FixedFloatProvider.php:205,329`, `app/Services/Blockchain/TatumBlockchainScanner.php:527`, `app/Jobs/SyncSimpleSwapCurrencies.php:185`, `Admin/DashboardController.php:30,115`, `Api/SettingController.php:17`, `Guest/GuestOrderController.php:96`, `app/Services/MarketService.php`, `Api/MarketController.php:57`. Source: `inv-money.md` section 7.7. Not all re-read in the spot-check.

Frontend: `frontend/components/shared/QuoteWizardParts.tsx:10-20`, `QuoteExchangeWizard.tsx`, `PairCard.tsx`, `CurrencyChip.tsx`, `AuthenticatedExchangeWizard.tsx`, `frontend/app/(admin)/admin/referrals/page.tsx:233-234`, `frontend/lib/types.ts:691-692,754` (money typed as `number`).

---

## 11. NEEDS_VERIFICATION register

1. Whether `SyncExchangeRates` runs in production and which currencies reach the random-drift fallback.
2. End-to-end HTTP behaviour of C-1 (sell amount `100`).
3. Whether swap-flow ledger legs fail for registered users, and whether `OrderServiceTest` asserts ledger rows.
4. Race outcomes in H-1 under concurrent requests on PostgreSQL.
5. Whether all migrations run on empty PostgreSQL. `2026_08_20_154038_cleanup_duplicate_currencies_and_restore_unique_constraint.php` has a MySQL `SHOW INDEX` branch.
6. Tatum signature scheme against a live or testnet delivery. Provider webhook signature schemes per adapter.
7. `config/exchange.php` confirmation thresholds, `Order` status constants and `scopeMonitorable`.
8. Content of `activity_log` rows, `send_default_pii` in Sentry config, per-controller audit coverage.
9. Seed data for the `sandbox` liquidity provider and production env flags (`PROVIDER_SANDBOX_ENABLED`).
10. Which deployment path is live (GitHub Actions or Ansible) and whether `docker-compose.prod.yml` is used.
11. Test suite pass/fail status for both repositories (nothing was run).
12. Reachability of `MarketService` simulated payouts and `Currency::convertToBdt/FromBdt` callers.
13. AGIO: consumer ack/nack on DB failure, recovery of stuck investigations, which events create investigations, default report version, evidence-table protections, Alembic execution in deployment, `/ready` target, Sanctum expiry for the service token and exclusion of the service user from listings.
14. Whether `referral_rewards`, `subscription_*` tables and `Admin/ReportController` handle money safely (not read).
15. Contents of `backup.sql`, `liqudityPaymentExchange`, `scripts/fix-providers.php`.
16. Whether the Redis container enforces authentication (compose command shows no `--requirepass`; base compose sets `REDIS_PASSWORD` to the literal `"null"`).
17. Outbox write transaction scope for `AuthController`, `WalletWithdrawalController`, `KycController`.
18. Stored `activity_log` rows: whether they contain password hashes, TOTP secrets, addresses (owner-run read-only query in 7.20.2).
19. Concurrency outcome of H-1 (double credit, double debit, double refund) on PostgreSQL.
20. Timeout-then-failover reproduction for H-17 (fault injection, AT-PROV-04).
21. Which adapters can look up an execution by our client reference (ChangeNOW, Changelly, SimpleSwap, FixedFloat; Q33).
22. Pooled USDT: number of users holding both the classic `USDT` row and live-synced `USDT-<NET>` rows, total per asset, and attribution coverage through `wallet_addresses.network_id` (H-18).
23. Whether admin accounts are required to enrol in 2FA, and which of the two TwoFactor service sets is live.
24. Whether the AGIO service token can reach ordinary `auth:sanctum` user routes, and the broker permissions of the AGIO user.
25. Key custody, treasury wallet inventory and signing policy (Q31); writers of `provider_accounts.current_balance`.
26. Backup, PITR, replica promotion and hosting facilities of the production platform (Q30).
27. MFS provider choice and API terms (Q24); whether `exchange_requests.transaction_ref` is a real column.

---

## 12. Spot-verification log

Re-read in source by the audit author on this run (read-only grep and file reads):

| Claim | Result |
|---|---|
| `normalize()` uses `rtrim(rtrim($value,'0'),'.') ?: '0'` | Confirmed, `WalletLedgerService.php:218` |
| `mt_rand` drift fallback | Confirmed, `ExchangeRateService.php:81-84` |
| `ltrim($candidate, 'sha256=')` | Confirmed, `VerifyProviderWebhook.php:111` |
| Tatum HMAC-SHA512 hex, secret optional outside production | Confirmed, `TatumWebhookController.php:149-170` |
| Outbox lock inside a transaction that returns immediately; `attempts` incremented on success | Confirmed, `PublishOutboxEvents.php:25-32,61-62` |
| Redis `allkeys-lru` | Confirmed, `docker-compose.yml:86` |
| Literal DB passwords in compose | Confirmed at lines 10, 30, 55, 142. Values not reproduced. `REDIS_PASSWORD` is `"null"`, correcting `inv-platform.md` finding 8 |
| `.env.docker` and `docs/security_issues.md` tracked | Confirmed with `git ls-files` |
| `RecordBlockchainDeposit` does not compare asset or network with the order | Confirmed. File is `app/Jobs/RecordBlockchainDeposit.php` (not under `Jobs/Blockchain/`). `currencyCode` and `networkIdentifier` are stored only |
| Tatum controller finds order by `deposit_address` and status only | Confirmed, `:87-90` |
| `ProcessWebhookEvent` substitutes `sell_amount` | Confirmed, `:223-227` |
| `VerifyPayout` `confirmations ?? 1` | Confirmed, `:260` |
| Withdraw approve and deposit confirm check status before the transaction | Confirmed, `WithdrawRequestController.php:99,105`; `DepositRequestController.php:96,102` |
| Ledger errors swallowed | Confirmed, `WalletLedgerService.php:209-213`, `OrderService.php:260-263,422-425` |
| Cascade deletes in ledger and core migrations; unguarded currency delete | Confirmed |
| `journal_entries.reversal_of` delete rule | `nullOnDelete` (`2026_08_31_140000_create_ledger_tables.php:86`), resolving the investigator's open check |
| Model hooks on `LedgerPosting`, `JournalEntry`, `OrderEvent`; none on `WalletTransaction` | Confirmed |
| Idempotency middleware only on `swap/quote` and `orders` | Confirmed, `routes/api.php:213,218` |
| Flat admin gate | Confirmed, `routes/api.php:275`, `EnsureUserIsAdmin.php:15` |
| `FORCE_` txid | Confirmed, `RecoveryActionsController.php:260` |
| `User` `logFillable()` with `password`, `email` fillable | Confirmed |
| Sanctum `expiration => null` | Confirmed, `config/sanctum.php:53` |
| `wallets.frozen_balance` not used as reservation | Confirmed by grep; only defaults and resource output |

Added in revision 2 (files opened and read; nothing executed):

| Claim | Result |
|---|---|
| Request-row status checks precede the transaction; request row never locked (E1) | Confirmed, `DepositRequestController.php:96,102,150,194`, `WithdrawRequestController.php:99,105,109,164,197,229,235,240,305,308`, `ExchangeService.php:106,124,128,156,160` |
| Guest-linked `exchange_requests` approved through `ExchangeService` | Confirmed, `GuestExchangeController.php:108-111`, `Admin/ExchangeRequestController.php:43-78` |
| `User`, `WithdrawRequest`, `DepositRequest` log all fillable attributes; `password` and `two_factor_secret` fillable; properties returned unfiltered | Confirmed, `User.php:21-47,78-80`, `WithdrawRequest.php:45-49`, `DepositRequest.php:37-41`, `ActivityLogController.php`, `routes/api.php:411` |
| Outbox relay lock released before publish, `attempts` incremented on success, cap skips silently, all-or-nothing batch | Confirmed, `PublishOutboxEvents.php:21-32,55-76`, `OutboxPublisherService.php:121-124` |
| `createExecution` before any local intent row; retry re-dispatches; `$tries = 3` | Confirmed, `ProvisionDepositAddress.php:37,90,127`, `OrderService.php:137-146` |
| First-routable-provider fallback for orders without a selected provider | Confirmed, `ProvisionDepositAddress.php:78`, `LiquidityRouter.php:366` |
| ChangeNOW sends no client reference; unknown raw status maps to `pending` | Confirmed, `ChangeNowProvider.php:215-266,353` |
| `placeHold` posts no journal; available = balance minus active holds; release and consume change status only | Confirmed, `LedgerService.php:149-181`, `LedgerAccount.php:83-112`, `BalanceHold.php:57-66` |
| No bKash, Nagad or Rocket API integration; static numbers and proof upload only | Confirmed by grep (section 7.16) |
| Screening stub always returns `clear` | Confirmed, `ScreeningService.php:162-167` |
| `POST auth/2fa/challenge` returns `verified_at`, stores no freshness, no middleware consumes it | Confirmed, `TwoFactorController.php:275-310`, `app/Http/Middleware` |
| Internal investigation API is GET-only; controller has no write call | Confirmed, `routes/api.php:493-516`, `InternalInvestigationController` (count 0) |
| AGIO Python client makes GET calls only to Laravel | Confirmed, `P:app/integrations/laravel/client.py`, `P:app/integrations/laravel/blockchain.py:18-42` |
| `app/Policies` does not exist | Confirmed (directory check) |
| Metrics are gauges only; no backup or WAL configuration in the repo | Confirmed by grep (section 7.18) |

Not re-verified (taken from investigations): items marked NEEDS_VERIFICATION above, `inv-agio.md` Python-side line references, frontend line references, test counts.

## 13. Stop gate
This document is audit only. No application code, migration, configuration, test, infrastructure or production data was changed. FE-M00.1 and FE-M01 are not started. Approval is recorded in the Roadmap sign-off block (section 12). Guest Exchange remains unchanged.
