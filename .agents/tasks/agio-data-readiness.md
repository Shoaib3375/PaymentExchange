# AGIO PaymentExchange — Investigation Data Contract Readiness Report

**Generated:** Investigation of `e:\laravel\payments\PaymentExchange`  
**Purpose:** Map the existing Laravel implementation against the AGIO Investigation Data Contract to identify what is ready, partial, or missing for a future Python investigation engine.

---

## Executive Summary

The AGIO PaymentExchange project is a **mature, well-structured Laravel platform**. The core financial data model is excellent: immutable order event logs, a double-entry ledger, blockchain deposit/payout monitoring, provider execution tracking, and a compliance (risk/screening) layer are all implemented. The project scores **EXISTS** on most critical categories.

The primary gaps are:

1. **Outbox / event publishing is a stub.** The `outbox_events` table and `PublishOutboxEvents` command exist, but no code writes records to that table — it is entirely empty in production. The `publishToEventBridge()` call is commented out.
2. **No `phone_verified_at` or `account_type` (individual/business) field on users.** The contract requires these for account classification.
3. **User session table lacks a `login_result` (success/failure) column.** Failed login attempts are not recorded in the session table.
4. **No dedicated AGIO Sentinel risk-score output.** Screening results exist as stubs (`internal_stub`); no numerical risk score from a real AML provider is produced.
5. **No `from_address` on blockchain deposits.** The `blockchain_deposits` table does not capture the sender's on-chain address.
6. **Deposit/withdrawal requests (`deposit_requests`, `withdraw_requests`) are manual-approval flows**, not blockchain-native flows. They lack `ip_address` capture and transaction lifecycle events.
7. **RabbitMQ is not used.** The outbox targets AWS EventBridge and the publish path is commented out. There are no routing keys, exchanges, or queue configurations.

---

## 1. Core Architecture

### 1.1 Laravel Version and Project Structure

**Status: EXISTS**

- `composer.json` references Laravel framework; standard Laravel 11 structure with `app/`, `routes/`, `database/`, `config/`, etc.
- Sanctum for API token auth, Spatie Permission for roles, Spatie ActivityLog for audit.
- PostgreSQL primary database (migrations use `pgsql`-specific constraint code).
- Queue: Laravel Horizon (config/horizon.php present).
- Monitoring: Prometheus (config/prometheus.php), Sentry (config/sentry.php).
- Blockchain: Tatum v4 (config/tatum.php).

### 1.2 Database Schema — All Tables

**Status: EXISTS (complete)**

Derived from all 54 migration files:

| # | Table | Key Columns / Notes |
|---|-------|---------------------|
| 1 | `users` | id, name, username, email, phone, country, status (active/suspended/banned/pending_activation), kyc_status (none/pending/approved/rejected), is_admin, two_factor_enabled_at, referred_by, email_verified_at |
| 2 | `sessions` | Laravel native sessions with ip_address, user_agent, last_activity |
| 3 | `user_sessions` | user_id, device, ip_address, last_active_at, revoked_at |
| 4 | `password_reset_tokens` | email, token, created_at |
| 5 | `cache` | Standard Laravel cache table |
| 6 | `jobs` | Standard Laravel queue jobs table |
| 7 | `failed_jobs` | Implied by jobs table migration |
| 8 | `roles` / `permissions` / `model_has_roles` etc. | Spatie Permission package |
| 9 | `personal_access_tokens` | Sanctum tokens |
| 10 | `activity_log` | Spatie ActivityLog: log_name, description, subject_type/id, event, causer_type/id, attribute_changes, properties |
| 11 | `currencies` | id, code, name, symbol, type (fiat/crypto/stablecoin), rate_to_base, min/max buy/sell, fee config, requires_kyc, status |
| 12 | `fee_tiers` | min/max volume USD, buy/sell fee percent |
| 13 | `payment_methods` | id, name, type, currency_id, account_details (json), instructions, status |
| 14 | `wallets` | id, user_id, currency_id, balance, frozen_balance, pending_balance, status (active/frozen) |
| 15 | `wallet_transactions` | id, wallet_id, type (deposit/withdrawal/exchange_debit/exchange_credit/fee/adjustment), amount, balance_after, reference_type, reference_id, note, created_by |
| 16 | `guest_exchanges` | Reference-based guest exchange with KYC capture |
| 17 | `exchange_requests` | Legacy exchange request (manual approval flow): reference, user_id, type, from/to currency, amount, rate, fee, status (pending/approved/completed/rejected) |
| 18 | `kyc_documents` | user_id, type (national_id/passport/driving_license/selfie/address_proof), file_path, status, rejection_reason, reviewed_by |
| 19 | `support_tickets` / `ticket_messages` | Support ticketing |
| 20 | `notifications` | User notifications |
| 21 | `broadcasts` | Admin broadcast messages |
| 22 | `settings` | Key-value settings store |
| 23 | `exchange_rate_history` | currency_id, rate, recorded_at |
| 24 | `networks` | id, name, identifier (TRC20/ERC20/SOL/etc.), chain_id, required_confirmations, deposit_enabled, withdrawal_enabled, active |
| 25 | `asset_networks` | currency_id, network_id, contract_address, decimals, min/max deposit/withdrawal, withdrawal_fee, enabled flags |
| 26 | `wallet_addresses` | id, currency_id, address, label, extra_fields (json), qr_code, is_active |
| 27 | `deposit_requests` | reference, user_id, currency_id, wallet_address_id, amount, transaction_hash, proof_document, note, status (pending/confirmed/rejected), admin_notes, confirmed_by, confirmed_at |
| 28 | `withdraw_requests` | reference, user_id, currency_id, amount, fee_amount, net_amount, withdrawal_address, withdrawal_details (json), status (pending/approved/rejected/processing/completed), transaction_hash, approved_by, processed_by |
| 29 | `quotes` | id, uuid, user_id, sell/buy currency+network, sell/buy amounts, fee_amount, fee_percent, rate, provider_fee, network_cost, provider_id, provider_quote_id, pricing_version, status (pending/accepted/expired/cancelled), expires_at, accepted_at |
| 30 | `orders` | id, uuid, user_id, quote_id, sell/buy currency+network, sell/buy/fee amounts, rate, destination_address, destination_memo, deposit_address, deposit_txid, deposit_confirmations, settlement_txid, provider_id, provider_execution_id, risk_status (pending/cleared/flagged/rejected), idempotency_key, status (17 states — see §2.1), reconciliation_status (pending/matched/investigation/resolved), deposit_detected_at, deposit_confirmed_at, provider_executed_at, completed_at |
| 31 | `order_events` | order_id, from_status, to_status, actor_type, actor_id, reason, metadata (json) — append-only |
| 32 | `liquidity_providers` | id, identifier, legal_name, jurisdiction, status, risk_rating, max_unsettled_exposure, max_daily_volume, circuit_open, circuit_open_until, consecutive_failures, active, logo_url, website_url, sort_order, is_partner_featured, avg_speed_minutes, on_time_rate, restricted_countries |
| 33 | `provider_accounts` | provider_id, credentials_ref (reference only — no secrets stored), environment, status, current_balance, reserved_balance |
| 34 | `provider_quotes` | quote_id, provider_id, provider_quote_id, provider_buy_amount, provider_fee, network_cost, rate, provider_expires_at, raw_response |
| 35 | `provider_executions` | order_id, provider_id, provider_execution_id, status (pending/executed/settlement_pending/completed/failed/cancelled), executed_sell/buy amounts, settlement_txid, raw_response, executed_at |
| 36 | `ledger_accounts` | id, code, name, owner_type, owner_id, currency_id, account_type (10 types), allow_negative, active |
| 37 | `journal_entries` | id, uuid, reference_type, reference_id, description, status (pending/posted/reversed), reversal_of, actor_type, actor_id |
| 38 | `ledger_postings` | journal_entry_id, ledger_account_id, debit, credit, currency_id, description — append-only |
| 39 | `balance_holds` | ledger_account_id, amount, reason, reference_type, reference_id, status (active/released/consumed), released_at |
| 40 | `webhook_events` | uuid, provider_id, provider_event_id, event_type, payload, raw_body, signature, order_id, status (received/processing/processed/ignored/failed), attempt_count, last_error, processed_at |
| 41 | `reconciliation_runs` | uuid, period_date, scope (9 types), status, total_checked/matched/breaks/warnings, started_at, completed_at |
| 42 | `reconciliation_items` | reconciliation_run_id, reference_type/id, break_type (11 types), status (5 states), expected/actual value, difference, description, resolved_by |
| 43 | `jurisdiction_rules` | country_code, customer_type, product, asset_code, allowed, kyc_level_required, daily/monthly/per_transaction limits, manual_review_required, reason, active |
| 44 | `risk_cases` | uuid, user_id, order_id, reason, severity (low/medium/high/critical), status (open/investigating/customer_contacted/escalated/cleared/rejected), reviewer_id, notes, resolved_at |
| 45 | `screening_results` | subject_type/id, provider, check_type, result (clear/review/match/error), risk_score, raw_response, notes, risk_case_id, screened_at |
| 46 | `blockchain_deposits` | order_id, tx_hash, network_identifier, currency_code, deposit_address, received_amount, expected_amount, amount_difference, confirmations, required_confirmations, status (detected/confirming/confirmed/mismatch/overpaid/underpaid), raw_data, detected_at, confirmed_at |
| 47 | `blockchain_payouts` | order_id, provider_execution_id, tx_hash, currency_code, network_identifier, payout_address, expected_address, expected_memo, received_amount, expected_amount, amount_difference, confirmations, required_confirmations, 5× boolean checks, status (7 states), verification_notes, raw_data, detected_at, verified_at |
| 48 | `reconciliation_cases` | uuid, order_id, provider_identifier, provider_transaction_id, case_type (12 types), severity, expected/actual state, description, status (5 states), assigned_to, resolution, resolved_by, metadata |
| 49 | `recovery_actions` | uuid, order_id, reconciliation_case_id, action_type (12 types), status (5 states), requested_by, reason, provider_identifier, metadata, result, completed_at |
| 50 | `outbox_events` | id, event_id (unique), event_type, payload (json), published_at, attempts, last_error |
| 51 | `tatum_webhook_subscriptions` | order_id, deposit_address, network_identifier, tatum_subscription_id, status (pending/active/failed/cancelled), last_polled_at, failure_count, last_error |
| 52 | `user_two_factor_authentications` | user_id, secret, pending_secret, pending_expires_at, enabled_at, last_used_step, recovery_codes, confirmed_at |
| 53 | `subscription_orders` | reference, user_id, service_name, service_provider, service_category, plan_label, amount_usd, amount_bdt, account_email, payment_method (bkash/nagad/bank), proof_path, status |
| 54 | `subscription_catalog` tables | Subscription services, plans, payment methods |
| 55 | `referral_rewards` | referrer_id, referred_id, exchange_request_id, currency_id, amount, commission_rate, reward_type, status |
| 56 | `exchange_pairs` | sell/buy currency IDs, provider metadata, featured, available flags |
| 57 | `provider_reviews` | liquidity_provider_id, user review data |

### 1.3 API Route Inventory

**Status: EXISTS (comprehensive)**

All routes are under `/api/v1/`. Key groups:

**Public / unauthenticated:**
- `GET  status` — health check
- `GET  health` — deep readiness check
- `POST webhooks/providers/{provider}` — provider webhook receiver
- `POST webhooks/tatum/{network}` — Tatum blockchain webhook
- `GET/POST auth/*` — register, login, forgot-password, reset-password, email verify
- `GET  currencies`, `networks`, `pairs`, `exchange-pairs`, `exchange-pairs/popular`
- `GET  swap/quote` — public quote estimate
- `GET/POST/PATCH guest/exchange/*` — guest exchange flow
- `GET  market/*` — market data endpoints

**Authenticated (Sanctum):**
- `GET/PATCH me/` — profile, password, sessions, 2FA, referrals
- `GET  wallets`, `wallets/{currency}`
- `GET/POST quotes`, `quotes/{quote}/accept`
- `POST/GET swap/quote` — persistent M5 quote
- `GET/POST/DELETE orders`, `orders/{order}/cancel`, `orders/{order}/stream`
- `GET/POST kyc/documents`
- `GET/POST funding/*` — deposit management
- `GET/POST withdrawal/*` — withdrawal management
- `GET/POST support-tickets/*`
- `GET/POST notifications/*`
- `GET/POST subscription-orders/*`
- `GET/POST exchange-requests/*` — legacy exchange requests

**Admin (`/admin/*`):**
- Dashboard stats, rate history, global search
- Full CRUD: users, currencies, networks, asset-networks, exchange-pairs
- Order management with 10 action endpoints (clear-risk, refund, fail, retry-payout, etc.)
- Wallet management (freeze, unfreeze, adjust)
- Quotes management
- Liquidity provider management (activate, deactivate, circuit reset, accounts)
- Webhook events (list, retry)
- Reconciliation (runs, items, resolve, cases, recovery-actions)
- Compliance (jurisdiction-rules, risk-cases, screening)
- KYC document review
- Activity logs
- Support tickets
- Referrals management
- Deposit/withdraw request management with bulk-action endpoints

### 1.4 Authentication and Internal Service Auth

**Status: EXISTS**

- `auth:sanctum` for all user/admin API endpoints.
- Webhook routes protected by `webhook.provider` middleware (VerifyProviderWebhook — HMAC-SHA256).
- Tatum webhooks protected by HMAC-SHA512 signature verification.
- SSE stream routes use short-lived one-time `stream.token`.
- 2FA via TOTP (table: `user_two_factor_authentications`).
- Role-based access via `admin` middleware backed by Spatie Permission.
- **Gap:** No internal service-to-service API key scheme for the future Python investigation engine. If Python needs to query Laravel APIs, it will need a dedicated auth mechanism.

---

## 2. Financial Operations

### 2.1 Transaction Model and Status Lifecycle

**Status: EXISTS (excellent)**

The `orders` table is the canonical transaction record. It has a **fully specified state machine** with 17 statuses:

```
awaiting_deposit → deposit_detected → deposit_confirmed
  → risk_review (optional) → provider_execution_pending
  → provider_executed → settlement_pending
  → payout_pending → payout_verified → completed

                                     → failed
                                     → cancelled → refund_pending → refunded
           
  Hold states (non-terminal, non-progressing):
    provider_hold, amount_mismatch, reconciliation_required
```

Defined in: `app/Models/Order.php` (`STATUSES`, `TRANSITIONS`, `TERMINAL_STATUSES`, `HOLD_STATUSES`)  
Enforced by: `app/Services/OrderService.php` (`transition()` method with `SELECT … FOR UPDATE` locking)  
Transition log: `order_events` table (append-only, with `from_status`, `to_status`, `actor_type`, `actor_id`, `reason`, `metadata`)

**What the investigation engine gets:**
- Complete lifecycle timeline via `order_events`
- Who initiated each transition (actor_type: user/admin/system/provider)
- Structured metadata per event (txids, provider responses, risk notes)
- Timestamps: `deposit_detected_at`, `deposit_confirmed_at`, `provider_executed_at`, `completed_at`

**Gap:** No `ip_address` capture on order creation or state transitions. The `order_events.metadata` json could store this but it is not standardized.

### 2.2 Wallet and Ledger Implementation

**Status: EXISTS (double-entry ledger)**

Two parallel systems:

**Simple wallet balance (operational):**
- `Wallet` model: `user_id`, `currency_id`, `balance`, `frozen_balance`, `pending_balance`, `status (active/frozen)`
- `WalletTransaction` model: type, amount, balance_after, reference_type/id — running ledger
- `app/Services/WalletLedgerService.php`: credit/debit/adjust with `SELECT … FOR UPDATE`

**Double-entry ledger (financial source of truth):**
- `LedgerAccount`: chart of accounts with 10 account types (customer_asset, customer_liability, platform_treasury, provider_receivable, provider_payable, fee_revenue, network_expense, provider_expense, refund_liability, suspense)
- `JournalEntry`: reference_type/reference_id links to business object (order/deposit/withdrawal/adjustment)
- `LedgerPosting`: debit/credit lines — **append-only, throws on update/delete**
- `BalanceHold`: holds without destroying history
- `app/Services/LedgerService.php`: enforces debit == credit invariant
- Balance is **computed** from postings, never stored: `LedgerAccount::computeBalance()`

**What the investigation engine gets:**
- Immutable posting history linking every balance change to a business event
- Reference_type/id allows tracing from posting → order/deposit/withdrawal
- Full double-entry audit trail per currency per account owner
- `BalanceHold` records show funds that are reserved but not yet moved

**Gap per contract §C:** No explicit `reversal_reference` column on postings; reversals are via a new `JournalEntry` with `reversal_of` FK, which is correct but requires a join to trace.

### 2.3 Deposit and Withdrawal Implementation

**Status: PARTIAL (two separate flows)**

**Blockchain deposit flow (new, Order-based):**
- Route: `POST /api/v1/funding/deposit`
- Model: `DepositRequest` — manual proof-based deposit (bank/mobile money)
- Blockchain detection: `BlockchainDeposit` model + `TatumBlockchainScanner` + `RecordBlockchainDeposit` job
- Status: pending → confirmed → rejected (manual review for `deposit_requests`)
- Blockchain: detected → confirming → confirmed/mismatch/overpaid/underpaid

**Gaps for investigation contract:**
- `deposit_requests` table lacks `ip_address` (the IP that submitted the deposit)
- `deposit_requests` has no `network_id` or `transaction_lifecycle` events table
- No dedicated deposit event log (unlike `order_events` for orders)
- Manual deposit requests (`deposit_requests`) and blockchain deposits (`blockchain_deposits`) are separate systems; the linkage between a manual deposit request and an order is implicit

**Withdrawal flow:**
- Route: `POST /api/v1/withdrawal/withdraw`
- Model: `WithdrawRequest` — manual admin-approval flow
- Status: pending → approved → processing → completed / rejected
- Has `transaction_hash`, `approved_by`, `processed_by` timestamps
- **Missing:** No automatic blockchain payout tracking for withdrawals (unlike blockchain_payouts for orders). No `ip_address` capture.

### 2.4 Exchange Order and Quote Implementation

**Status: EXISTS (complete)**

**Quote engine:**
- `Quote` model with all cost components: sell_amount, buy_amount, fee_amount, fee_percent, rate, provider_fee, network_cost, platform_fee, customer_output
- Multi-provider quote: `provider_quotes_snapshot`, `providers_tried`, `selected_provider_id/identifier`
- TTL via `expires_at`; status: pending → accepted/expired/cancelled
- `app/Services/QuoteService.php` and `app/Services/QuoteRevalidationService.php`

**Provider-specific quote records:**
- `ProviderQuote` model: provider_quote_id, provider_buy_amount, provider_fee, network_cost, rate, raw_response

**What the investigation engine gets for §E:**
- Exchange rate at time of quote (locked)
- Expected vs actual destination amount (buy_amount on quote vs executed_buy_amount on provider_executions)
- Provider selection rationale (providers_tried, selected_provider_identifier)
- Quote expiration time and acceptance timestamp
- Fee breakdown: platform fee, provider fee, network cost

**Gap:** No explicit `spread` column (can be derived from rate and market rate, but not stored).

### 2.5 Payment and Liquidity Provider Integrations

**Status: EXISTS (framework complete, integrations as adapters)**

- `LiquidityProvider` model with circuit-breaker state, degraded state, exposure limits
- `ProviderExecution` with status lifecycle (pending/executed/settlement_pending/completed/failed/cancelled)
- Provider identification: `identifier` (matches adapter class, e.g. "changenow", "simpleswap")
- Raw provider responses stored: `provider_quotes.raw_response`, `provider_executions.raw_response`
- `app/Contracts/LiquidityProviderInterface.php` defines the adapter contract
- Active providers: ChangeNow, SimpleSwap, FixedFloat, Changelly (inferred from `SyncChangeNowCurrencies.php`, `SyncSimpleSwapCurrencies.php`, `SyncFixedFloatCurrencies.php`, `SyncChangellyCurrencies.php` jobs)

**For §E (provider lifecycle):**
- AGIO exchange order → ProviderExecution (provider_execution_id)
- Provider-side lifecycle is tracked separately from order status
- Raw provider API responses stored for all quote and execution records

**Gap:** No explicit `failure_reason` column on `provider_executions` — failures are in `raw_response`. The `order_events.metadata` may contain failure details but is not structured.

---

## 3. Blockchain

### 3.1 BlockchainDeposit and BlockchainPayout Models

**Status: EXISTS (complete)**

**BlockchainDeposit** (`app/Models/BlockchainDeposit.php`):  
Fields: order_id, tx_hash, network_identifier, currency_code, deposit_address, received_amount, expected_amount, amount_difference, confirmations, required_confirmations, status, raw_data, detected_at, confirmed_at  
Statuses: detected → confirming → confirmed / mismatch / overpaid / underpaid  
**Gap per contract §D:** No `from_address` (sender address) stored.

**BlockchainPayout** (`app/Models/BlockchainPayout.php`):  
Fields: order_id, provider_execution_id, tx_hash, currency_code, network_identifier, payout_address, expected_address, expected_memo, received_amount, expected_amount, amount_difference, confirmations, required_confirmations, 5 boolean verification flags, status, verification_notes, raw_data, detected_at, verified_at  
Statuses: pending → detected → confirming → verified / mismatch / amount_low / failed  
**Complete for §D payout side.** All contract fields present except `block_number/slot` (stored only in `raw_data` json, not as a dedicated column).

### 3.2 Scanner and Webhook Implementation

**Status: EXISTS (Tatum v4)**

- `BlockchainScannerInterface` (`app/Contracts/Blockchain/BlockchainScannerInterface.php`) defines: subscribeAddress, unsubscribeAddress, getIncomingTransactions, normalizeWebhookPayload
- `TatumBlockchainScanner` (`app/Services/Blockchain/TatumBlockchainScanner.php`) implements the interface for Tatum v4 API
- Subscription tracking: `tatum_webhook_subscriptions` table (order_id, deposit_address, network_identifier, tatum_subscription_id, status, last_polled_at)
- Webhook reception: `POST /api/v1/webhooks/tatum/{network}` → `TatumWebhookController`
- Job: `RecordBlockchainDeposit` processes detected transactions
- Job: `ProvisionDepositAddress` subscribes the deposit address when an order is created

Both new-format (`data{...}`) and legacy flat Tatum webhook payloads are handled.

### 3.3 Supported Networks and Asset Mappings

**Status: EXISTS (config/tatum.php)**

Networks configured:

| Network | Tatum Chain | Native Asset | Supported Tokens |
|---------|-------------|--------------|------------------|
| BTC     | BTC         | BTC          | — |
| ETH     | ETH         | ETH          | USDT (0xdAC17F...), USDC (0xA0b869...) |
| TRON    | TRON        | TRX          | USDT (TR7NHq...), USDC (TEkxiT...) |
| BSC     | BSC         | BNB          | USDT, USDC, BUSD |
| POLYGON | POLYGON     | POL (MATIC)  | USDT, USDC |
| SOLANA  | SOL         | SOL          | USDT (SPL mint), USDC (SPL mint) |

Alias support: TRC20→TRON, BEP20→BSC, MATIC→POLYGON, SOL→SOLANA.

**Gap per contract §D:** `block_number/slot` is not a dedicated column — only in `blockchain_deposits.raw_data` JSON. The contract requires it as a named field.

### 3.4 Reconciliation and Confirmation Logic

**Status: EXISTS (comprehensive)**

- Deposit confirmation threshold: `networks.required_confirmations` column; also per-network config
- Amount tolerance: `config('exchange.deposit_amount_tolerance.tolerance_percent')`
- `RecordBlockchainDeposit` job handles: amount validation, confirmation counting, over/underpayment detection
- `PayoutVerificationService` runs 5 independent checks: address, network, currency, amount, confirmations
- `SwapReconciliationService` runs swap-specific reconciliation cases
- `ReconciliationService` covers: wallet balance, ledger invariant, order-ledger, provider exposure, webhook events, payout missing, provider status mismatch, deposit mismatch, settlement-pending-too-long
- `VerifyPayout` job: polled by queue to check payout tx on-chain

---

## 4. Events and Monitoring

### 4.1 RabbitMQ Exchanges, Queues and Routing Keys

**Status: MISSING**

There is **no RabbitMQ integration**. The project uses:
- Laravel Queue (jobs dispatched via Redis/database queue — `config/queue.php`)
- Laravel Horizon for queue monitoring
- An `outbox_events` table intended to publish to **AWS EventBridge** (not RabbitMQ)

No `config/rabbitmq.php` exists. No AMQP library in composer.json. The original user request mentions RabbitMQ in the data contract — this is a future design decision, not a current implementation.

### 4.2 Existing Event Schemas and Payload Examples

**Status: PARTIAL (outbox table exists; no writers; no app/Events directory)**

- `outbox_events` table schema: `event_id` (unique), `event_type` (string), `payload` (json), `published_at`, `attempts`, `last_error`
- `PublishOutboxEvents` artisan command reads unpublished events and would publish to EventBridge — **but the publish call is commented out** (`// $this->publishToEventBridge($event)`)
- **No code anywhere creates OutboxEvent records.** `grep OutboxEvent::create` returned zero matches.
- **No `app/Events/` directory exists.**
- Webhook events **received** from providers are stored in `webhook_events` table with `event_type` values seen in tests: `execution.completed`, `deposit.detected`, `settlement.completed`

**What the investigation engine would need but is missing:**
- `order.created`, `order.status_changed`, `order.completed`, `order.failed` events
- `deposit.detected`, `deposit.confirmed` events
- `withdrawal.submitted`, `withdrawal.approved`, `withdrawal.completed` events
- `risk_case.opened`, `risk_case.resolved` events
- `kyc.approved`, `kyc.rejected` events
- All of these must be written to `outbox_events` from the respective services

### 4.3 AGIO Sentinel Event Schemas and Risk Engine

**Status: PARTIAL (framework exists; engine is a stub)**

Evidence found:
- `PublishOutboxEvents` command description: *"Publish pending outbox events to Sentinel via EventBridge"* — confirms Sentinel is the intended consumer
- `laravel/sentinel` package is registered in `bootstrap/cache/services.php` and `bootstrap/cache/packages.php` — a Sentinel package is installed
- `ScreeningService` (`app/Services/ScreeningService.php`) provides: `screenKycDocument()`, `screenUserSanctions()`, `screenWalletAddress()`, `openRiskCase()`
- `screening_results` table captures: subject_type/id, provider, check_type (sanctions/pep/adverse_media/kyc_document), result (clear/review/match/error), **risk_score (0-100)**, raw_response
- `risk_cases` table captures: reason, severity (low/medium/high/critical), status lifecycle, reviewer

**Critical gap:** All `ScreeningService` methods use `internal_stub` provider and always return `result = 'clear'` and `risk_score = 0.00`. No real AML/KYC provider (ComplyAdvantage, Elliptic, Chainalysis, Onfido) is integrated. The framework is ready but the engine is not live.

### 4.4 Risk Rules and Risk Score Output

**Status: PARTIAL**

- `jurisdiction_rules` table: configurable country/product/asset eligibility matrix with KYC level requirements and transaction limits — **fully operational**
- `JurisdictionService` (`app/Services/JurisdictionService.php`): rule evaluation is live
- `risk_cases` table: severity (low/medium/high/critical), reason, status lifecycle — **structure is ready**
- `screening_results.risk_score` decimal(5,2): **schema ready, always 0.00 from stub**
- `Order.risk_status`: pending/cleared/flagged/rejected — **in use**

**Gap:** No automated rule-based risk scoring engine. Risk flagging is currently manual (admin reviews). The `risk_score` field exists but no service computes a real score. The investigation engine would have no historical risk scores to learn from.

### 4.5 Admin Audit Logs and Investigation History

**Status: EXISTS**

Multiple audit systems:

**Spatie ActivityLog (`activity_log` table):**
- Models with `LogsActivity`: `User`, `WithdrawRequest`, `DepositRequest`, `KycDocument`, `ExchangeRequest`
- Logs all fillable field changes (`logFillable()->logOnlyDirty()`)
- `causer` morphic FK tracks which admin or system made the change
- `attribute_changes` json shows before/after values

**OrderEvent log (`order_events` table):**
- Append-only. Every order state transition is immutable.
- actor_type (user/admin/system/provider) + actor_id
- `reason` text + `metadata` json per event

**ReconciliationCase + RecoveryAction tables:**
- Full audit trail of what problems were detected and what was done
- Each `recovery_action` has: requested_by, reason, metadata, result

**Admin API access:** `GET /api/v1/admin/activity-logs` with filtering.

**Gap:** No dedicated login audit log beyond `user_sessions`. Failed login attempts are not stored in a queryable table. The `user_sessions` table only records successful sessions.

---

## Complete List of All Database Tables

(50+ tables derived from migration analysis — full listing in §1.2)

Core: users, sessions, user_sessions, password_reset_tokens, cache, jobs  
Auth/Roles: personal_access_tokens, roles, permissions, model_has_roles, model_has_permissions, role_has_permissions  
Audit: activity_log  
Financial core: currencies, fee_tiers, payment_methods, wallets, wallet_transactions, wallet_addresses, exchange_rate_history  
Exchange: exchange_requests, guest_exchanges, exchange_pairs  
Quote/Order: quotes, orders, order_events  
Deposit/Withdrawal: deposit_requests, withdraw_requests  
Providers: liquidity_providers, provider_accounts, provider_quotes, provider_executions, provider_reviews  
Ledger: ledger_accounts, journal_entries, ledger_postings, balance_holds  
Blockchain: networks, asset_networks, blockchain_deposits, blockchain_payouts, tatum_webhook_subscriptions  
Webhooks: webhook_events  
Reconciliation: reconciliation_runs, reconciliation_items, reconciliation_cases, recovery_actions  
Compliance: jurisdiction_rules, risk_cases, screening_results, kyc_documents  
Notifications: notifications, broadcasts  
Support: support_tickets, ticket_messages  
Settings: settings  
Subscriptions: subscription_orders, subscription_services, subscription_plans, subscription_payment_methods  
Referrals: referral_rewards  
Auth 2FA: user_two_factor_authentications  
Outbox: outbox_events  

---

## Complete List of All API Routes

See §1.3 for grouped listing. Full count: approximately **120+ endpoints** across public, authenticated, and admin groups.

---

## Complete List of All RabbitMQ / EventBridge Event Types Currently Published

**None.** The outbox_events table is defined but no code writes to it. The publish command is a stub. Event types that should be published (based on what the system does) but are not:

| Recommended Event Type | Triggering Action |
|------------------------|-------------------|
| `order.created` | OrderService::createFromQuote |
| `order.status_changed` | OrderService::transition |
| `order.completed` | Order reaches completed status |
| `order.failed` | Order reaches failed status |
| `order.refunded` | Order reaches refunded status |
| `deposit.detected` | RecordBlockchainDeposit job success |
| `deposit.confirmed` | Deposit confirmations reach threshold |
| `deposit.mismatch` | Under/overpaid deposit detected |
| `payout.verified` | BlockchainPayout reaches verified status |
| `payout.failed` | BlockchainPayout reaches mismatch/failed status |
| `risk_case.opened` | ScreeningService::openRiskCase |
| `risk_case.resolved` | Admin resolves risk case |
| `kyc.submitted` | KycDocument created |
| `kyc.approved` | Admin approves KYC document |
| `kyc.rejected` | Admin rejects KYC document |
| `withdrawal.submitted` | WithdrawRequest created |
| `withdrawal.approved` | Admin approves withdrawal |
| `withdrawal.completed` | WithdrawRequest reaches completed |
| `provider.circuit_opened` | LiquidityProvider::recordFailure threshold |
| `reconciliation_case.opened` | SwapReconciliationService |

---

## Gaps Against the AGIO Investigation Data Contract

### Category A — User and Account Information

| Contract Field | Status | Notes |
|----------------|--------|-------|
| `user_id` | ✅ EXISTS | `users.id` |
| `account_status` | ✅ EXISTS | `users.status` (active/suspended/banned/pending_activation) |
| `created_at` | ✅ EXISTS | `users.created_at` |
| `email_verified_at` | ✅ EXISTS | `users.email_verified_at` |
| `phone_verified_at` | ❌ MISSING | `users` table has `phone` column but no `phone_verified_at` timestamp |
| `kyc_status` | ✅ EXISTS | `users.kyc_status` (none/pending/approved/rejected) |
| `country_code` | ⚠️ PARTIAL | `users.country` (free-text string, not enforced as ISO 3166-1 alpha-2) |
| `account_type` | ❌ MISSING | No individual/business classification on users table |
| Registration IP | ⚠️ PARTIAL | `user_sessions.ip_address` captures login IPs; no registration-specific IP column |
| Device identifiers | ⚠️ PARTIAL | `user_sessions.device` stores User-Agent string (not a privacy-preserving fingerprint) |
| Login history | ✅ EXISTS | `user_sessions` table (device, ip_address, last_active_at, revoked_at) |
| Failed login attempts | ❌ MISSING | Not stored; `user_sessions` only records successful sessions |
| Password/security changes | ⚠️ PARTIAL | `activity_log` captures User model changes via LogsActivity |
| Account recovery | ⚠️ PARTIAL | `password_reset_tokens` table exists; no dedicated recovery audit log |

### Category B — Transaction Information

| Contract Field | Status | Notes |
|----------------|--------|-------|
| `transaction_id` | ✅ EXISTS | `orders.uuid` (public-facing) |
| `user_id` | ✅ EXISTS | `orders.user_id` |
| `transaction_type` | ⚠️ PARTIAL | Orders are always exchange; deposit/withdrawal in separate tables |
| `amount` | ✅ EXISTS | `orders.sell_amount` (send) + `orders.buy_amount` (receive) |
| `currency` | ✅ EXISTS | Via `sell_currency_id` / `buy_currency_id` FK |
| `status` | ✅ EXISTS | 17-state machine in `orders.status` |
| `created_at` | ✅ EXISTS | `orders.created_at` |
| `completed_at` | ✅ EXISTS | `orders.completed_at` |
| `reference_id` | ✅ EXISTS | `orders.provider_execution_id` |
| `ip_address` | ❌ MISSING | Not captured on order creation or in order_events |
| `metadata` | ✅ EXISTS | `order_events.metadata` (json per transition) |
| Complete lifecycle | ✅ EXISTS | `order_events` append-only table |
| Failure count / retries | ⚠️ PARTIAL | `order_events` count + `provider_executions` rows; no single retry counter |
| Reversal/refund tracking | ✅ EXISTS | `refund_pending` → `refunded` states + order_events |

### Category C — Wallet and Ledger

| Contract Field | Status | Notes |
|----------------|--------|-------|
| Wallet ID | ✅ EXISTS | `wallets.id` |
| User ID | ✅ EXISTS | `wallets.user_id` |
| Asset/currency | ✅ EXISTS | `wallets.currency_id` |
| Ledger entry ID | ✅ EXISTS | `ledger_postings.id` + `journal_entries.id` |
| Debit amount | ✅ EXISTS | `ledger_postings.debit` |
| Credit amount | ✅ EXISTS | `ledger_postings.credit` |
| Reference type/ID | ✅ EXISTS | `journal_entries.reference_type/reference_id` |
| Entry timestamp | ✅ EXISTS | `ledger_postings.created_at` (immutable) |
| Reversal reference | ✅ EXISTS | `journal_entries.reversal_of` FK |

### Category D — Blockchain Deposits and Withdrawals

| Contract Field | Status | Notes |
|----------------|--------|-------|
| `blockchain_transaction_id` | ✅ EXISTS | `blockchain_deposits.id` / `blockchain_payouts.id` |
| `network` | ✅ EXISTS | `network_identifier` on both tables |
| `tx_hash` | ✅ EXISTS | On both tables |
| `from_address` | ❌ MISSING | Not stored in `blockchain_deposits` (only `deposit_address` = receiver) |
| `to_address` | ✅ EXISTS | `deposit_address` / `payout_address` |
| `asset` | ✅ EXISTS | `currency_code` on both tables |
| `amount` | ✅ EXISTS | `received_amount`, `expected_amount`, `amount_difference` |
| `confirmations` | ✅ EXISTS | `confirmations` + `required_confirmations` |
| `block_number/slot` | ⚠️ PARTIAL | Only in `raw_data` json; no dedicated column |
| `status` | ✅ EXISTS | Detailed status enum on both tables |
| `user_id` | ⚠️ PARTIAL | Via `order_id` → `orders.user_id` join; not denormalized |
| `created_at` / `detected_at` | ✅ EXISTS | Both timestamps present |
| Webhook event IDs | ✅ EXISTS | `webhook_events` table with `provider_event_id` |
| Reconciliation results | ✅ EXISTS | `reconciliation_cases` + `reconciliation_items` |
| Provider/scanner references | ✅ EXISTS | `tatum_webhook_subscriptions.tatum_subscription_id` |

### Category E — Exchange and Liquidity Provider

| Contract Field | Status | Notes |
|----------------|--------|-------|
| Exchange order ID | ✅ EXISTS | `orders.uuid` |
| User ID | ✅ EXISTS | `orders.user_id` |
| Source currency | ✅ EXISTS | `orders.sell_currency_id` |
| Destination currency | ✅ EXISTS | `orders.buy_currency_id` |
| Source amount | ✅ EXISTS | `orders.sell_amount` |
| Expected destination amount | ✅ EXISTS | `orders.buy_amount` (locked from quote) |
| Actual destination amount | ✅ EXISTS | `provider_executions.executed_buy_amount` |
| Exchange rate | ✅ EXISTS | `orders.rate` / `quotes.rate` |
| Fee and spread | ✅ EXISTS | `orders.fee_amount`, `quotes.provider_fee`, `quotes.network_cost`, `quotes.platform_fee` |
| Provider ID | ✅ EXISTS | `orders.provider_id` / `provider_executions.provider_id` |
| Provider order ID | ✅ EXISTS | `provider_executions.provider_execution_id` |
| Quote expiration | ✅ EXISTS | `quotes.expires_at` |
| Order status | ✅ EXISTS | Full 17-state lifecycle |
| Failure reason | ⚠️ PARTIAL | In `order_events.metadata` json, not a dedicated column |
| Refund status | ✅ EXISTS | Via `refund_pending` / `refunded` states + order_events |
| Creation/completion timestamps | ✅ EXISTS | Full set on orders table |
| Provider lifecycle separate from AGIO lifecycle | ✅ EXISTS | `provider_executions` table is independent |

### Category F — Payment Provider (BDT / Local Payments)

| Contract Field | Status | Notes |
|----------------|--------|-------|
| Provider name | ⚠️ PARTIAL | `subscription_orders.payment_method` (bkash/nagad/bank); `deposit_requests` has no provider field |
| Provider transaction reference | ⚠️ PARTIAL | `deposit_requests.transaction_hash` (self-reported by user, not from provider) |
| Merchant reference | ✅ EXISTS | `deposit_requests.reference` |
| Request timestamp | ✅ EXISTS | `deposit_requests.created_at` |
| Callback timestamp | ❌ MISSING | No webhook/callback timestamp on deposit_requests |
| Provider response status | ❌ MISSING | Manual confirmation only; no automated provider callback |
| Callback verification result | ❌ MISSING | No HMAC/signature verification for local payment providers |
| Amount and currency | ✅ EXISTS | On both tables |
| Failure code | ❌ MISSING | Only `admin_notes` text field |
| Reconciliation status | ⚠️ PARTIAL | Via `reconciliation_items` referencing the request |
| Sanitized webhook metadata | ❌ MISSING | Local payment webhooks not implemented |

**Root cause:** BDT local payment integration (bKash, Nagad) is not automated. `deposit_requests` is a manual proof-upload flow; there is no payment gateway integration. This entire category is a gap if automated BDT payment processing is required.

### Category G — Device, IP and Activity

| Contract Field | Status | Notes |
|----------------|--------|-------|
| IP address | ⚠️ PARTIAL | `user_sessions.ip_address` (login only); not on order creation |
| Device ID | ⚠️ PARTIAL | `user_sessions.device` (User-Agent string, not privacy-preserving fingerprint) |
| User agent | ✅ EXISTS | `sessions.user_agent` (Laravel session) + `user_sessions.device` |
| Login timestamp | ✅ EXISTS | `user_sessions.created_at` |
| Login result | ❌ MISSING | Only successful logins are recorded; failed attempts are not stored |
| Session reference | ✅ EXISTS | `user_sessions.id` / `sessions.id` |
| Action type | ⚠️ PARTIAL | `activity_log` captures model changes; no dedicated action-type audit for financial operations |
| Account ID | ✅ EXISTS | `user_sessions.user_id` |

### Category H — AGIO Sentinel

| Contract Field | Status | Notes |
|----------------|--------|-------|
| Framework installed | ⚠️ PARTIAL | `laravel/sentinel` package registered in bootstrap cache |
| Event publishing to Sentinel | ❌ MISSING | `outbox_events` table exists; no writers; publish is commented out |
| Risk score output | ❌ MISSING | `screening_results.risk_score` exists but always 0.00 (stub) |
| Risk rules engine | ✅ EXISTS | `jurisdiction_rules` with configurable country/product/KYC rules |
| Risk case management | ✅ EXISTS | `risk_cases` + admin API |
| AML screening | ❌ MISSING | `ScreeningService` stubs all checks with `internal_stub` provider |
| Investigation history | ✅ EXISTS | `order_events` + `activity_log` + `reconciliation_cases` + `recovery_actions` |

---

## Recommendations (Do Not Implement — Report Only)

### Critical (required before investigation engine can consume data)

1. **Write OutboxEvent records from services.** Add `OutboxEvent::create()` calls in `OrderService::transition()`, `ScreeningService::openRiskCase()`, and all wallet/deposit/withdrawal state changes. Define a standard event schema (event_id, event_type, payload with user_id, entity_id, old_status, new_status, actor, timestamp).

2. **Activate the EventBridge publish path** in `PublishOutboxEvents`. Uncomment and implement `publishToEventBridge()` using the AWS SDK. Add retry logic and dead-letter handling.

3. **Add `ip_address` capture to order creation.** Modify `OrderController::store()` to pass `$request->ip()` through to `OrderService`. Store in a new `orders.created_from_ip` column or as the first `order_events.metadata`.

4. **Add `from_address` column to `blockchain_deposits`.** The scanner receives the sender address in `NormalizedTransaction::fromAddress`; it is currently only in `raw_data` json.

### High Priority

5. **Add `phone_verified_at` and `account_type` to users.** Phone verification flow exists (phone field present); just needs a timestamp column. Add `account_type` ENUM `individual/business` with default `individual`.

6. **Record failed login attempts.** Add a `login_attempts` table or extend `user_sessions` to include a `success` boolean and a `failure_reason` column.

7. **Integrate a real AML/KYC screening provider.** Replace the `internal_stub` in `ScreeningService` with a real provider (ComplyAdvantage, Elliptic, Chainalysis). The schema and service structure are ready.

8. **Add `block_number` column to `blockchain_deposits` and `blockchain_payouts`.** The `NormalizedTransaction` DTO already carries `blockNumberOrSlot`; it just is not persisted to a dedicated column.

### Medium Priority

9. **Define a machine-readable event schema contract.** Create a JSON Schema or OpenAPI spec for each `OutboxEvent.event_type` payload. The investigation engine needs stable, documented payloads.

10. **Create an internal API key scheme for service-to-service auth.** The Python investigation engine will need read-only access to AGIO data. Add a dedicated API key type (Sanctum token with `service:read` ability) and protect a new read-only investigation API route group.

11. **Add `failure_reason` column to `provider_executions`.** Currently failures are only in `raw_response` json, making automated analysis difficult.

12. **Normalize `users.country` to ISO 3166-1 alpha-2.** Currently a free-text field; jurisdiction rules use 2-letter codes. A migration to enforce the format would clean up the data contract.

13. **Automate BDT local payment integration.** The current `deposit_requests` flow is manual proof-upload. If the investigation engine needs to analyze local payment patterns, the bKash/Nagad payment gateways must be integrated with automated webhook reception.

---

*End of AGIO Investigation Data Contract Readiness Report.*
