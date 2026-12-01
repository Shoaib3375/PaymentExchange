# FE-M00 Investigation: Money, Wallet, Ledger, Exchange, Asset Registry

Scope: Laravel structure, migrations/tables, wallets, deposits/withdrawals, exchange engine, quote/rate handling, ledger, asset/network registry, rounding, idempotency, state machines, money arithmetic.
Method: read-only source inspection. One safe `php -r` bcmath probe (no DB, no app code). No code, config, migration or test changed. No `.env` values read or printed.
All paths are relative to `e:/laravel/payments/PaymentExchange`. Line numbers come from the source as it stands now.

Evidence legend: **VERIFIED** (read in source), **PROBED** (confirmed by running a pure PHP expression), **NEEDS_VERIFICATION** (inferred, not executed).
Status legend as in the master instruction: IMPLEMENTED / PARTIALLY_IMPLEMENTED / MISSING / NEEDS_REFACTORING / NEEDS_VERIFICATION / NOT_APPLICABLE.

---

## 0. Headline summary

Two parallel money systems exist and are only loosely coupled:

1. **Legacy custodial flow**: `wallets` / `wallet_transactions`, `deposit_requests`, `withdraw_requests`, `exchange_requests`. Admin-approved, manual. Wallet balance is the source of truth.
2. **Quote/Order swap flow** (non-custodial, provider-routed): `quotes` -> `orders` -> `provider_executions` -> `blockchain_deposits` / `blockchain_payouts`. Durable state machine with `order_events` and outbox events.

A **double-entry ledger** (`ledger_accounts`, `journal_entries`, `ledger_postings`, `balance_holds`) exists and is partly good, but it is written as a best-effort side effect (errors swallowed) and is not authoritative. There is no wallet reservation model, no accounting period, no maker-checker, and no DB-level immutability.

Top five risks (details in section 12):

| # | Severity | Finding |
|---|----------|---------|
| 1 | CRITICAL | `WalletLedgerService::normalize()` strips trailing zeros of integer strings (`'100'` -> `'1'`). Legacy "sell" exchange debits the wrong amount and a later reject refunds the full amount (mints money). PROBED. |
| 2 | CRITICAL | `ExchangeRateService` writes a random rate drift (`mt_rand`) into `currencies.rate_to_base`/`conversion_rate` when no rate source exists. Invented prices feed `FeeCalculator`. |
| 3 | HIGH | Check-then-act races: deposit confirm, withdrawal approve, exchange approve/complete/reject read status outside any lock. Concurrent calls double-credit or double-debit. No unique key on wallet_transactions/journal references. |
| 4 | HIGH | Ledger writes are swallowed on failure (`WalletLedgerService`, `OrderService`). The swap-flow ledger legs probably always fail for customer accounts. Ledger and wallets can drift silently. |
| 5 | HIGH | Withdrawals have no fund reservation (`frozen_balance` unused). Balance is only debited at admin approval, so many pending requests can exceed the balance. |

---

## 1. Laravel structure and service boundaries

- Laravel 13/PHP app under `app/`. No `app/Modules` or domain folders. Layout is by technical type: `Models`, `Services`, `Jobs`, `Exchange` (provider adapters/router/quote engine), `Http/Controllers/Api{,/Admin,/Guest,/Internal}`, `Http/Middleware`, `Metrics`.
- Routes: `routes/api.php` (public, auth:sanctum, `admin` group at ~line 272, internal service-token group at ~line 495).
- Money-relevant services:
  - `app/Services/WalletLedgerService.php` (wallet credit/debit + optional journal bridge)
  - `app/Services/LedgerService.php` (double-entry)
  - `app/Services/ExchangeService.php` (legacy `exchange_requests` flow)
  - `app/Services/FeeCalculator.php` (legacy pricing, cross rate via `currencies.conversion_rate`)
  - `app/Services/QuoteService.php`, `app/Exchange/QuoteEngine.php`, `app/Exchange/LiquidityRouter.php`, `app/Services/QuoteRevalidationService.php` (swap quotes)
  - `app/Services/OrderService.php` (swap state machine)
  - `app/Services/ReconciliationService.php`, `SwapReconciliationService.php`, `PayoutVerificationService.php`
  - `app/Services/ExchangeRateService.php` (rate sync), `ReferralService.php` (credits wallets)
- DI wiring: `app/Providers/AppServiceProvider.php:24-54` registers `LedgerService` as a singleton and injects it into `WalletLedgerService` and `OrderService`.
- Authorization: `app/Http/Middleware/EnsureUserIsAdmin.php` checks `is_admin` or role `admin`/`super-admin`. All admin routes use one flat `admin` group. No per-action permission checks found (grep for `can(`, `authorize(`, `hasPermissionTo` in app/routes found no money-route usage). `spatie permission` tables exist (`2026_07_29_101203_create_permission_tables.php`). Status: NEEDS_REFACTORING for fine-grained control.
- Tests: `tests/Unit/LedgerServiceTest.php` (12 tests), `QuoteServiceTest`, `OrderServiceTest`, `Feature/SwapLifecycleTest`, `SwapFailureTest`, `WebhookTest`, `QuoteOrderFlowTest`, `ExchangeEstimateTest`, `OutboxEventTest`. No tests for `WalletLedgerService`, withdrawals, deposit confirm, `ExchangeService`, `FeeCalculator`, concurrency, rounding, `ExchangeRateService`. (Grep of `tests/` for `lockForUpdate|concurren|race` found nothing.)
- Dev DB driver: migration `2026_08_20_154038_cleanup_duplicate_currencies_and_restore_unique_constraint.php` has MySQL (`SHOW INDEX`) and pg branches. Production target is PostgreSQL per instruction. NEEDS_VERIFICATION that the full migration set runs on PostgreSQL from scratch (not run here).

---

## 2. Tables and migrations (all 62 files in `database/migrations/`)

Money column types: **every money column is `decimal`**. No `float`/`double` column was found. No integer minor-unit storage. Precision: legacy tables `decimal(24,8)`, newer tables `decimal(30,8)`, fee tiers `decimal(24,2)`, rates `decimal(20,8)`/`(30,8)`.
No `CHECK` constraints on money (no `balance >= 0`, `debit >= 0`, `debit XOR credit`, `amount > 0`). No DB triggers. Only Laravel `enum()` string checks. (grep `CHECK|TRIGGER` in migrations found none for money.)

### 2.1 Core financial tables

| Table | Migration | Money columns | Unique / index | FKs and delete behaviour |
|---|---|---|---|---|
| `currencies` | `2026_07_29_101300_create_agio_core_tables.php:11`; altered by `2026_07_31_175249...`, `2026_08_16_005648...` (`conversion_rate`, `buy_at`, `sell_at` dec(20,8)), `2026_08_21_092547...`, `2026_09_01_000000_widen_currencies_code_column.php` (code varchar 30), `2026_09_01_100000_add_source...` | `rate_to_base` 24,8; `reserve`, `min_reserve`, `min_buy/max_buy/min_sell/max_sell`, daily limits 24,8; `*_fixed_charge` 24,8; `*_percent_charge` 10,2; `percent_decrease_for_buy`/`percent_increase_for_sell`/`add_automatic_rate` 10,2; `decimal_places` int | `code` unique (restored by `2026_08_20_154038...`) | none |
| `wallets` | agio_core:56 | `balance`, `frozen_balance`, `pending_balance` 24,8 | unique(user_id, currency_id) | user_id **CASCADE**, currency_id **CASCADE** |
| `wallet_transactions` | agio_core:68 | `amount`, `balance_after` 24,8 | index(reference_type, reference_id) only; **no unique on reference** | wallet_id **CASCADE**, created_by nullOnDelete |
| `exchange_requests` | agio_core:104 (+ `2026_08_15...`, `2026_08_21_084008...`, `2026_08_21_092558...`) | `amount`, `rate`, `fee`, `receive_amount` 24,8 | reference unique, idempotency_key unique | from/to currency restrict, user nullOnDelete |
| `deposit_requests` | `2026_08_27_161626_create_deposit_requests_table.php` | `amount` 24,8 | reference unique; indexes (user,status),(currency,status); **no unique on transaction_hash** | user_id, currency_id, wallet_address_id all **CASCADE** |
| `withdraw_requests` | `2026_08_27_161630_create_withdraw_requests_table.php` | `amount`, `fee_amount`, `net_amount` 24,8 | reference unique; indexes (user,status),(currency,status); **no unique on transaction_hash, no idempotency key** | user_id, currency_id **CASCADE** |
| `wallet_addresses` | `2026_08_27_161622...`, `2026_08_31_100001_add_network_to_wallet_addresses.php` | none | unique(address, network_id) (was unique(address)) | currency_id **CASCADE**, network_id nullOnDelete (nullable) |
| `guest_exchanges` | agio_core:82 | `amount` 24,8 | reference unique | currencies restrict |
| `exchange_rate_history` | agio_core:183 | `rate` 24,8 | index(currency_id, recorded_at) | currency_id CASCADE |
| `fee_tiers` | agio_core:37 | `min/max_volume_usd` 24,2; fee percents 6,3 | none | none |
| `networks` | `2026_08_31_100000_create_networks_and_asset_networks_tables.php:25` | none | `identifier` unique | none |
| `asset_networks` | same file:37 | `min/max_deposit`, `min/max_withdrawal`, `withdrawal_fee` 30,8; `decimals` tinyint; `contract_address` string | unique(currency_id, network_id); **no unique on (network_id, contract_address)** | currency_id, network_id **CASCADE** |
| `quotes` | `2026_08_31_110000_create_quotes_table.php`, `2026_09_02_000000...`, `2026_09_29_000001_add_quote_engine_columns_to_quotes_table.php`, `2026_11_14_000001...` | `sell_amount`, `buy_amount`, `fee_amount`, `provider_fee`, `network_cost`, `rate` 30,8; `fee_percent` 10,4; `platform_fee`, `customer_output`, `best_provider_raw_output` 30,8 | uuid unique; indexes (user,status), expires_at | user_id was CASCADE (later nullable); currencies/networks restrict/nullOnDelete |
| `provider_quotes` | `2026_08_31_130000_create_liquidity_providers_tables.php:69` | `provider_buy_amount`, `provider_fee`, `network_cost`, `rate` 30,8; `raw_response` json | index(provider_quote_id) | quote_id **CASCADE** |
| `orders` | `2026_08_31_120000_create_orders_and_order_events_tables.php:31` + `2026_09_29_000002`, `000006`, `2026_11_12_000001`, `2026_11_20_000001` | `sell_amount`, `buy_amount`, `fee_amount`, `rate` 30,8 | uuid unique, idempotency_key unique, provider_execution_id unique; indexes (user,status), status, reconciliation_status, created_at; **no unique on quote_id** (one order per quote enforced only in code, `OrderService.php` ~line 85) | user_id **CASCADE**; quote_id restrict |
| `order_events` | same file:114 | none (json metadata) | index(order_id, created_at) | order_id **CASCADE** |
| `provider_executions` | liquidity_providers file:84 (+ `2026_11_12_000004`) | `executed_sell_amount`, `executed_buy_amount` 30,8 | provider_execution_id unique | order_id **CASCADE** |
| `provider_accounts` | liquidity_providers file:50 | `current_balance`, `reserved_balance` 30,8 | unique(provider_id, environment) | provider_id CASCADE |
| `liquidity_providers` | liquidity_providers file:26 (+ `2026_09_29_000009`, `2026_10_14_*`, `2026_10_18_143000`) | `max_unsettled_exposure`, `max_daily_volume` 30,2 | identifier unique | none |
| `blockchain_deposits` | `2026_09_29_000003_create_blockchain_deposits_table.php:33` (+ `2026_11_12_000002`) | `received_amount`, `expected_amount`, `amount_difference` 30,8 | **unique(tx_hash, network_identifier)**; indexes order_id, deposit_address, (status,confirmations) | order_id **CASCADE** |
| `blockchain_payouts` | `2026_09_29_000004...:37` (+ `2026_11_12_000003`) | `received_amount`, `expected_amount`, `amount_difference` 30,8 | **unique(tx_hash, network_identifier)** | order_id **CASCADE** |
| `webhook_events` | `2026_08_31_150000_create_webhook_events_table.php:29` | none (raw_body text kept verbatim) | **unique(provider_id, provider_event_id)**; uuid unique | provider_id **CASCADE**, order_id nullOnDelete (not verified) |
| `outbox_events` | `2026_10_18_181524_create_outbox_events_table.php` | none | event_id unique; index(published_at, created_at) | none |
| `ledger_accounts` | `2026_08_31_140000_create_ledger_tables.php:31` | none | code unique; indexes (owner_type, owner_id), (currency_id, account_type); **no unique on (owner_type, owner_id, currency_id, account_type)** (uniqueness only through the generated code string) | currency_id **CASCADE** |
| `journal_entries` | same file:68 | none | uuid unique; indexes (reference_type, reference_id), status; **no unique on reference** | reversal_of self-FK (check: delete rule not captured) |
| `ledger_postings` | same file:99 | `debit`, `credit` 30,8 | indexes (ledger_account_id, created_at), (currency_id, created_at); **no CHECK debit/credit >= 0; no CHECK one side zero** | journal_entry_id **CASCADE**, ledger_account_id **CASCADE**, currency_id restrict |
| `balance_holds` | same file:125 | `amount` 30,8 | indexes (account,status), (reference) | ledger_account_id **CASCADE** |
| `reconciliation_runs` / `reconciliation_items` | `2026_08_31_160000_create_reconciliation_tables.php` (+ `2026_09_29_000007`) | `expected_value`, `actual_value`, `difference` stored as **string** | indexes on status/scope | items.run_id CASCADE |
| `reconciliation_cases`, `recovery_actions` | `2026_09_29_000005`, `000008` | none | uuid unique | order_id CASCADE |
| `jurisdiction_rules`, `risk_cases`, `screening_results` | `2026_08_31_170000_create_compliance_tables.php` | limits 30,2 | unique rule key | risk_cases.user_id CASCADE |
| `referral_rewards` | `2026_09_10_000002_create_referral_rewards_table.php` | (not read in detail) NEEDS_VERIFICATION | | |
| `subscription_*` tables | `2026_08_06_*`, `2026_08_17_*` | out of scope (not read) NEEDS_VERIFICATION | | |
| `exchange_pairs` | `2026_09_05_000000...` (+ `2026_09_08_*`) | `estimated_rate` 30,8 | unique(sell_currency_id, buy_currency_id) | currencies CASCADE |

### 2.2 Cascade deletes on financial tables (violates rule 10)

Verified cascades that remove financial rows when a parent is deleted:
- `users` -> `wallets` -> `wallet_transactions`; `users` -> `deposit_requests`, `withdraw_requests`, `orders` (-> `order_events`, `provider_executions`, `blockchain_deposits`, `blockchain_payouts`, `reconciliation_cases`, `recovery_actions`).
- `currencies` -> `wallets`, `deposit_requests`, `withdraw_requests`, `ledger_accounts`, `asset_networks`, `exchange_pairs`.
- `ledger_accounts` -> `ledger_postings`, `balance_holds`; `journal_entries` -> `ledger_postings`.
- `quotes` -> `provider_quotes`; `webhook_events` via `liquidity_providers` CASCADE.

Reachability:
- `app/Http/Controllers/Api/Admin/CurrencyController.php:69-76` `destroy()` calls `$currency->delete()` with no guard. Deleting a currency cascades to every wallet and wallet transaction in it, and to deposit/withdraw requests. `ledger_postings.currency_id` has no cascade, so the delete fails only when postings exist for that currency. Wallets that hold funds but have no postings are wiped. Severity HIGH. Evidence: VERIFIED by source; runtime outcome NEEDS_VERIFICATION.
- The `Currency` model has no `deleting` guard or soft delete (grep for `deleting|booted` returned nothing).
- User deletion in `Admin/UserController` only revokes tokens; `ExpireGuestAccount` was grepped for delete and found none. User hard delete reachability otherwise NEEDS_VERIFICATION.

### 2.3 Other schema observations
- `wallets.frozen_balance` and `pending_balance` exist but nothing reads or writes them (grep `frozen_balance|pending_balance` in app: only creation defaults and `WalletResource`). They are not used as reservation.
- `exchange_requests` has no `rate` source/timestamp/snapshot id. `orders` has no FK to a rate snapshot; the pricing inputs live on `quotes` + `provider_quotes.raw_response` only.
- `rate_to_base`/`conversion_rate` is a single mutable value per currency; history is recorded in `exchange_rate_history` (but see bug in 7.3).
- `quotes.pricing_version` = `'v1'` (`QuoteService.php:31`), a useful hook for versioned pricing.
- Currency has no `network_id`, `contract_address`, `asset_type` column. See section 6.

---

## 3. Wallet implementation

Files: `app/Models/Wallet.php`, `app/Services/WalletLedgerService.php`, `app/Http/Controllers/Api/WalletController.php`, `Admin/WalletController.php`.

| Aspect | Finding | Evidence | Status |
|---|---|---|---|
| Total/reserved/available | Only `balance` is used. `frozen_balance` and `pending_balance` unused. No "available = total - reserved". | `WalletLedgerService.php:42-90`; grep | MISSING |
| Row locking | `record()` locks the wallet row with `lockForUpdate()` inside `DB::transaction` and recomputes `balance` from the locked value. This part is correct. | `WalletLedgerService.php:44-46` | IMPLEMENTED |
| Overwrite of balance | `record()` writes `balance = locked.balance + amount` (computed, not client supplied). No endpoint accepts an absolute balance. | `WalletLedgerService.php:47-60` | IMPLEMENTED |
| Negative balances | Blocked in `record()` when `newBalance < 0` (`:49-52`). No DB check constraint. | | PARTIALLY_IMPLEMENTED |
| Frozen wallet | Blocks debits only (`:55`). Credits still allowed. | | IMPLEMENTED |
| Wallet txn immutability | `WalletTransaction` has no immutability guard; table has no trigger. | `app/Models/WalletTransaction.php` | MISSING |
| Idempotency per operation | None. No unique (reference_type, reference_id, type) on `wallet_transactions`. | migration agio_core:68-79 | MISSING |
| Wallet creation | `firstOrCreate` relies on unique(user_id, currency_id). Safe against duplicates but can throw on concurrent insert. | `WalletLedgerService.php:32-37` | OK |
| Wallet vs ledger sync | Journal entry emitted after the wallet write inside the same transaction, but wrapped in `try/catch (\Throwable)` that only logs (`:209-213`). A failed post leaves wallet changed and ledger missing. | | NEEDS_REFACTORING |
| Admin adjust | `Admin/WalletController.php:61` `adjust()`: any admin, any amount (`numeric`, `not_in:0`), no second approver, no reason requirement (note optional), no cap. Uses `activity()` log. Passes `(string) $data['amount']`, which for JSON floats can become `1.0E-5` and break bcmath. | | HIGH (maker-checker MISSING) |
| Referral rewards | `ReferralService` credits wallets via `WalletLedgerService::credit`, amount from `number_format((float) ...)` (float path). | `ReferralService.php:63-72` | MEDIUM |

Wallet reads for reconciliation: `ReconciliationService::reconcileWalletBalances` (`:120`) compares `wallets.balance` to `SUM(wallet_transactions.amount)`, not to the ledger customer account balance. Wallet-vs-ledger reconciliation: MISSING (NEEDS_VERIFICATION in `reconcileOrderLedger`, `:204`, not read in depth).

---

## 4. Deposits and withdrawals (legacy custodial flow)

### 4.1 Deposits
- User submits `deposit_requests` at `WalletFundingController::submitDeposit` (route `POST deposit`, `api.php:255`). Amount `numeric`, min `0.00000001`; limit checks use PHP loose compare: `$request->amount < $currency->min_buy` (`:88`) and `> max_buy` (`:94`). That is a string-vs-string numeric comparison that PHP converts to float. Should use `bccomp`. MEDIUM.
- No idempotency key; no unique on `transaction_hash`. The same on-chain tx can be submitted many times and each request can be confirmed. HIGH. (An admin has to confirm each. Manual control reduces, but does not remove, the risk.)
- Admin confirm: `Admin/DepositRequestController::confirm` (`:90`). The `status !== 'pending'` check at `:96` happens **before** `DB::transaction` and without `lockForUpdate` on the request. Two concurrent confirms both pass and both credit the wallet (wallet row lock only serializes the credit, not the check). Same pattern in `bulkAction` (`:173`). HIGH, VERIFIED by source; race outcome NEEDS_VERIFICATION (not executed).
- Credited amount = the user-declared `deposit_requests.amount`; there is no admin-entered "actual received amount" and no on-chain verification in this flow. The blockchain scanner (Tatum) is wired only to swap `orders`. NEEDS_REFACTORING.
- Deposit confirm does not record an outbox event (the withdrawal flow does). Journal entry is emitted via the wallet bridge (treasury DR, customer CR).

### 4.2 Withdrawals
- Submit: `WalletWithdrawalController::submitWithdrawal` (`:124`). Locks the wallet row (`:182`), checks `bccomp($amount, $wallet->balance, 8) > 0` (`:185`), then creates a `pending` request. **It does not debit or reserve funds.** Two pending requests of 100 against a balance of 100 are both accepted. HIGH.
- Min/max limits again use loose PHP comparison (`:150`, next lines). MEDIUM.
- `$amount = $request->amount` is the raw validated string. The `numeric` rule accepts `1e3` and `0.5e-3`; bcmath then throws or mis-parses. MEDIUM.
- Fee: `bcmul(amount, bcdiv(percent,'100',8), 8)` truncates (no rounding policy); fee revenue is not posted anywhere. The debit at approval is the gross `amount`, and the fee stays in treasury as part of `platform_treasury` credit (no `fee_revenue` posting). NEEDS_REFACTORING.
- No idempotency key on `POST withdrawal/withdraw` (route group `api.php:261-266` does not use the `idempotency` middleware). Double click creates two requests. HIGH.
- Approve: `Admin/WithdrawRequestController::approve` (`:93`). Status check at `:99` outside the transaction and without locking the request row (wallet row is locked at `:109`). Concurrent approves both pass the status check; the second debit succeeds if balance allows. HIGH. The approve also debits at "approve" time, not at "complete" time, which is closest to a hold, but there is no on-chain broadcast tracking.
- `markProcessing` (`:157`) and `complete` (`:190`) take only a free-text `transaction_hash`. No verification against a blockchain, no outbox event, no ledger step. `complete` can be called by the same admin that approved (no segregation of duties). `reject` (`:223`) refunds when status is `approved` or `processing`, so an admin can refund after funds were really sent (status `processing` with a `transaction_hash`). HIGH (control gap).
- The refund credit uses `type: 'adjustment'` and `refType: 'withdraw_request_refund'`; it is a new journal entry, not a reversal link (`LedgerService::reverse` is not used).
- `bulkAction` (`:283`): per-item `try/catch (\Exception)` (`:342`) inside one `DB::transaction`. Errors are swallowed and the transaction still commits other items. A DB-level error on PostgreSQL would abort the transaction and make later statements fail. Bulk reject does not call the refund path (only pending items are selected, so no refund is needed). No outbox events from bulk. MEDIUM.
- Withdrawal address validation: `withdrawal_address` is a free string up to 255 chars; no network or checksum validation. NEEDS_REFACTORING.
- Tests: none for deposit confirm, withdraw submit/approve/reject.

---

## 5. Exchange engine, quotes, rates and snapshots

### 5.1 Legacy exchange (`exchange_requests`)
- Entry: `POST exchange-requests` (`api.php:203`) -> `ExchangeRequestController::store` -> `ExchangeService::createForUser` (`ExchangeService.php:37`).
- Pricing: `FeeCalculator::calculate` (`FeeCalculator.php:14`). Cross rate = `from.conversion_rate / to.conversion_rate` via `bcdiv(...,8)` (`crossRate`, `:57`). Adjustments `percent_decrease_for_buy` / `percent_increase_for_sell` applied with `bcmul(...,8)`. Fee = `amount * percent/100 + fixed`, receive = `(amount - fee) * rate`, all `bcmul/bcdiv` scale 8 (truncating).
- Rate is stored per request as a number only (`exchange_requests.rate`). No rate source, no timestamp, no bid/ask, no spread, no snapshot reference, no pricing version. The amounts are fixed at creation and not recalculated on completion (`complete()` uses `receive_amount`), which is correct for "do not reprice completed exchanges".
- Sell type: debits the wallet at creation (`ExchangeService.php:71`) with note "Pending exchange hold". Buy type: debits only at `complete()` (`:174`), so a buy request has no funds held between creation and completion and `complete()` can fail on insufficient balance after the admin has approved. NEEDS_REFACTORING.
- Idempotency: `Cache::get(idempotencyKey)` check at `:62` (Redis/cache), outside the DB transaction; the DB unique on `exchange_requests.idempotency_key` is the real backstop (a unique violation rolls back the whole transaction including the wallet debit). The cache check is a read-then-write race but is backed by the DB unique. PARTIALLY_IMPLEMENTED. The route does not use the `idempotency` middleware.
- `approve()` (`:104`), `reject()` (`:122`), `complete()` (`:154`): status read from the (possibly stale) model with no `lockForUpdate` on `exchange_requests`. Concurrent `complete` can credit the to-wallet twice (wallet row is locked per credit but the status check is not). Concurrent `reject` can refund twice. HIGH. VERIFIED by source.
- `FeeCalculator::tierFeePercent(string, ?float $volumeUsd)` (`:124`): volume is a PHP float coming from `ExchangeCalculateController.php:35` `(float) $data['volume_usd']`, used to pick the fee tier. LOW-MEDIUM.
- No FX direction object, no bid/ask. One conversion rate per currency plus admin percent tweaks.

### 5.2 Swap quotes (`quotes` -> `orders`)
- `QuoteService::requestQuote` (`QuoteService.php:52`) resolves assets and networks, validates amount against `asset_networks` limits, then:
  - classic currencies: `FeeCalculator`;
  - live currencies: placeholder 1:1 values, then `LiquidityRouter::fetchBestProviderQuote` overwrites with provider quote.
  Quote TTL from `config('exchange.quote_ttl_seconds')`, default 30 s (`config/exchange.php`).
- `QuoteEngine::customerNetOutput` (`QuoteEngine.php:~570`): `to_amount - network_fee - platform_fee`, `bcsub(...,8)`, clamped at 0. `PLATFORM_FEE_PERCENT` default `'0'` (`QuoteEngine.php:55`), so platform fee is off by default.
- `QuoteEngine::persistSnapshots` (`:606`) stores one `provider_quotes` row per valid provider quote, including `raw_response`. This is a real provider-rate snapshot. It is in a `try/catch` that only logs a warning (`:621`), so a snapshot write failure is silent. MEDIUM.
- Quote acceptance locks the quote row (`QuoteService.php:223-227`). Good.
- `OrderService::createFromQuote` (`:~48`): copies `sell_amount`, `buy_amount`, `fee_amount`, `rate` from the quote ("immutable"). Idempotency: DB lookup by `idempotency_key` (`:~54`) plus `Order::where('quote_id')->exists()` check; these are read-then-write with no unique on `orders.quote_id`. The `idempotency_key` unique column is the backstop. PARTIALLY_IMPLEMENTED.
- `QuoteRevalidationService` (`:51`, `:138`): bcmath drop percent vs tolerance (default 1%); uses `(float)` only for log formatting (`:148-157`). OK.
- `normalizeAmount` (`QuoteService.php:439`) pads to 8 dp but does not reject or round input with more than 8 dp and does not check numeric format. Postgres `decimal(30,8)` then **rounds** an over-precise value on insert, so what is stored can differ from what was validated. MEDIUM. Also not validated against `asset_networks.decimals` (e.g. USDT 6 dp) or `currencies.decimal_places`.
- Rate snapshot persistence for swaps: quote fields (`rate`, `buy_amount`, `fee_amount`, `provider_fee`, `network_cost`, `platform_fee`, `customer_output`, `quote_source`, `providers_tried`, `best_provider_raw_output`, `pricing_version`, `expires_at`) + `provider_quotes.raw_response`. Missing: explicit rate timestamp, bid vs ask, mid-market reference, spread, rate source id per executed order. Status: PARTIALLY_IMPLEMENTED.
- `networkWithdrawalFee` (`QuoteService.php:431`) stores the sell asset's **withdrawal** fee as `quotes.network_cost`. Semantics look inverted for a deposit (sell) leg. NEEDS_VERIFICATION.
- Min-amount fetch: `QuoteService.php:404-407` `(float) $min * 1.01` then `number_format`. Float arithmetic on a provider-supplied minimum, used for validation. MEDIUM.

### 5.3 Rate sync (`ExchangeRateService`, `Jobs/SyncExchangeRates.php`)
- `app/Services/ExchangeRateService.php:78-84` (see 7.1/7.2).
- Provider adapter calls pass amounts as floats: `Exchange/Providers/FixedFloatProvider.php:205` and `:329` `(float) $request['sell_amount']` / `(float) $order->sell_amount`. The amount sent to an external provider can differ from the DB amount for values beyond float precision (more than ~15 significant digits). MEDIUM. (Provider scope is covered by another investigator; noted here for money arithmetic.)

---

## 6. Asset, currency and network registry

Question: is USDT on Tron/ETH/BSC/Polygon/Solana distinct?

Answer: **partly, through two incompatible mechanisms**.

1. **Classic/seeded model**: one `currencies` row `USDT` plus `asset_networks` rows (currency_id, network_id, contract_address, decimals, min/max, fee). Seeder `database/seeders/NetworkSeeder.php` seeds networks `TRC20`, `ERC20`, `BEP20`, `SOL` (`:28-56`) and asset-networks for USDT and USDC on TRC20 and ERC20 only (`:131-182`, contract addresses marked "verify"). Distinct per (currency, network) in `asset_networks`, with unique(currency_id, network_id). But `currency_id` alone identifies the asset elsewhere (wallets, ledger accounts, quotes sell/buy currency, wallet_addresses, `deposit_requests`). `wallets` are unique per (user, currency) with **no network dimension**, so a customer's USDT wallet pools funds from all networks. NEEDS_REFACTORING.
2. **Live/synced model**: `SyncChangeNowCurrencies.php:80-104` and `SyncSimpleSwapCurrencies.php:114-134` create separate `currencies` rows with a network-suffixed code, e.g. `USDT-TRC20`, `USDT-ERC20`. So live USDT per network is distinct by row. Issues: code is truncated to 30 chars (`substr($internalCode,0,30)`); existing code is skipped (`exists()` check), so two different provider assets that map to the same truncated code collapse silently; no contract address stored for these rows; `asset_networks` rows are not created by the sync (grep of `AssetNetwork::` found no writes in the sync jobs), while `QuoteService::assertDepositSupported` (`:294`) requires an enabled `asset_networks` row when a network is passed. NEEDS_VERIFICATION how live quotes pass without a network.

Registry attribute coverage versus the recommended list:

| Attribute | Present? | Where |
|---|---|---|
| Asset ID | `currencies.id` | yes |
| Asset type | `currencies.type` enum `fiat/crypto/stablecoin` only. No native/token/wrapped/bridged. | PARTIAL |
| Symbol / name | yes | `currencies.symbol`, `name` |
| Network ID | on `asset_networks`, not on `currencies` | PARTIAL |
| Contract address | `asset_networks.contract_address`, nullable, no unique, no format validation | PARTIAL |
| Decimals | `asset_networks.decimals` (default 6) and `currencies.decimal_places` (int, default 2). Two sources of truth. | PARTIAL |
| Min deposit / withdrawal | `asset_networks.min_*` and `currencies.min_buy/min_sell` | PARTIAL (duplicated) |
| Deposit/withdraw enabled | `asset_networks`, `networks` | yes |
| Trading enabled | `currencies.available_for_buy/sell`, `status` | yes |
| Confirmation policy | `networks.required_confirmations` and `config/exchange.php confirmation_thresholds` (keys `BTC, ETH, ERC20, TRC20, BEP20, SOL, MATIC, ...`). Two sources; `RecordBlockchainDeposit::requiredConfirmations` (`:~265`) uses config, not the DB column. | PARTIAL |
| Status / metadata | `currencies.status`; no metadata json | PARTIAL |

Network coverage versus the required list (Bitcoin, Ethereum, Tron, BSC, Polygon, Solana):
- `networks` seeder: TRC20, ERC20, BEP20, SOL. **No Bitcoin, no Polygon** network rows seeded. `Seeders/NetworkSeeder.php` NEEDS_VERIFICATION whether other seeders/admin add them.
- Tatum scanner supports `BTC`, `ETH`, `POLYGON`, `SOLANA`, `TRC20/TRON`, `BEP20/BSC` and `MATIC` (`app/Services/Blockchain/TatumBlockchainScanner.php:41-53`, `:440-443`). Config thresholds include MATIC=128.
- Network identity inconsistency: `networks.identifier` uses `TRC20/ERC20/BEP20/SOL`; the scanner canonicalises to `TRON/BSC/POLYGON/SOLANA` (`:440-443`); `blockchain_deposits.network_identifier` is a free string. Uniqueness `(tx_hash, network_identifier)` only works if the same spelling is always used. NEEDS_VERIFICATION.
- Precision validation against trusted metadata: not enforced on user amounts (`QuoteService::validateAmount`, `:321`, checks min/max only). The scanner converts raw on-chain units using decimals from the webhook payload first (`TatumBlockchainScanner.php:213`, `:360`), falling back to config. A malicious/odd payload `tokenMetadata.decimals` could change the parsed amount. NEEDS_VERIFICATION (the "no trust" principle).
- `rawToDecimal` (`:511-518`) returns up to 18 dp for ETH/ERC20; downstream `bcsub(...,8)` truncates and DB `decimal(30,8)` rounds, so on-chain wei beyond 8 dp are not preserved in `blockchain_deposits.received_amount`. The raw value remains only in `raw_data` json. MEDIUM.
- `normalizeAmountStr` (`:524-527`): when the amount string has an exponent, it does `number_format((float) $amount, 8, ...)`. Float parse of an on-chain amount. MEDIUM.
- `Admin/NetworkController::assetNetworkUpdate` allows contract address changes with a code comment saying dual approval is "a production hardening step" (`:143-147`). Not implemented. HIGH (maker-checker MISSING).

---

## 7. Unsafe monetary patterns (ranked)

### 7.1 CRITICAL: integer-string trailing-zero strip in wallet debit
- `app/Services/WalletLedgerService.php:98-110` `debit()` calls `normalize($amount)`; `:216-219` `normalize()` is `rtrim(rtrim($value, '0'), '.') ?: '0'`.
- PROBED: `bcsub('0', rtrim(rtrim('100','0'),'.') ?: '0', 8)` returns `-1.00000000`. Strings with a decimal point work (`'100.00000000'` -> `'100'`), integers without a point do not (`'100'`->`'1'`, `'1000'`->`'1'`, `'10'`->`'1'`).
- Reachable: `ExchangeService.php:71` passes `$amount = (string) $data['amount']` straight from the validated multipart form (`ExchangeRequestController.php:35`, rule `numeric`, `gt:0`). A "sell" request with amount `100` debits the wallet by `1`. `reject()` then credits `(string) $request->amount` (`'100.00000000'`, which normalises correctly because `credit()` does not call `normalize`), so the user nets +99. Also `exchange_requests.amount`=100 is stored, so completion/receive_amount logic uses 100.
- Also affects `buy` completion (`ExchangeService.php:174`) where the amount comes from the stored decimal string (has a point, so safe). Withdrawal approve passes `(string) $withdrawRequest->amount` (Eloquent decimal string with point, so safe). Risk is therefore concentrated in input from request strings.
- Mitigations in place: sell debit is capped by `record()` so it cannot make the balance negative, but it can under-debit. Admin approval of the exchange request is manual, which may catch it. Tests: none.
- Evidence: VERIFIED (source + PHP probe). Runtime end-to-end through the route: NEEDS_VERIFICATION (not executed against a DB).
- A separate implementation of the same idiom: `app/Models/Currency.php:~212-218` `normalize` only strips zeros when a `.` is present, so it is safe.

### 7.2 CRITICAL: fabricated rate drift in production code
- `app/Services/ExchangeRateService.php:78-84`: when no external rate is found (`$newRate === null`), the code computes `mt_rand(-50, 50) / 100000` and applies it to the current rate, then writes `rate_to_base` and `conversion_rate`. Applies to classic stablecoins (the comment at `:46-49` says they are "not overwritten", but `$newRate` stays null so the fallback still runs), classic fiat custom gateways, and any currency not in the API result.
- These values feed `FeeCalculator::crossRate`, i.e. the customer-facing legacy exchange rate. This breaks "no invented data". Evidence: VERIFIED. Whether the job runs on a schedule in production: NEEDS_VERIFICATION (`Jobs/SyncExchangeRates.php`, `routes/console.php`).

### 7.3 HIGH: rate-history snapshot never fires; float math in change detection
- `ExchangeRateService.php:86-96`: `$oldRate = getOriginal('rate_to_base')` is read **after** `$currency->update(...)`. After a save, Eloquent syncs the original attributes, so `$oldRate` equals the new rate and `abs(new-old)` is 0. Snapshots are recorded only when old is `0`. `exchange_rate_history` is therefore mostly empty. The change test also uses `(float)` and passes float to `bcdiv`. NEEDS_VERIFICATION by running the job against a test DB.
- `(float)` parse and `1.0 / $perUsd` at `:61-63`, `:72-74`, `:82`, `:217-225` compute stored FX rates in floating point, then `number_format(...,8)`. Rounding is half-up via `number_format`, not a declared policy.

### 7.4 HIGH: check-then-act races (see sections 4 and 5)
Locations: `Admin/DepositRequestController.php:96,150,173`; `Admin/WithdrawRequestController.php:99,223,283`; `ExchangeService.php:106,122,154`; `Admin/ExchangeRequestController`. Fix would need `lockForUpdate` on the request row and unique `(reference_type, reference_id, type)` on money movements. Not executed. NEEDS_VERIFICATION under concurrency.

### 7.5 HIGH: ledger failures swallowed
- `WalletLedgerService.php:209-213`: journal post failure logged only.
- `OrderService.php:~246-262` (sell leg) and `:~410-427` (buy leg): `catch (\Throwable)` logs only.
- Consequence for the swap flow (derived from code, NEEDS_VERIFICATION by test): `recordOrderSellLeg` debits `customer_asset`. `LedgerAccount::NEGATIVE_ALLOWED_TYPES` (`LedgerAccount.php:~28-37`) does not include `customer_asset`, and in the swap flow nothing credits the customer account first, so `LedgerService::post` throws "would make account negative" (`LedgerService.php:80-88`), and the exception is swallowed. The ledger therefore likely records no swap activity for registered users. The buy leg debits `provider_receivable` in the buy currency (never funded, but that type is allowed negative) and credits `customer_asset`, which would post, leaving one-sided currency exposure with no matching entry. `providerId` falls back to `0` (`OrderService.php:255,417`), creating accounts for a non-existent provider. Guests are skipped entirely (`:~232-235`).
- Tests: `tests/Unit/OrderServiceTest.php` was not read for ledger assertions. NEEDS_VERIFICATION.

### 7.6 HIGH: no withdrawal reservation (see 4.2)

### 7.7 MEDIUM: float use in money-adjacent code
From grep of `app/` (excluding MarketService display data and TOTP):
- `Models/Currency.php:224-256` `convertToBdt(float)`, `convertFromBdt(float)`: float multiplication/division of currency amounts. Usage: NEEDS_VERIFICATION (grep callers).
- `ExchangeRateService.php` (above), `QuoteService.php:404-407`, `ReferralService.php:41,63-64,72` (`(float)` settings, `number_format((float)$flat, 8)`), `FeeCalculator.php:124` (`?float $volumeUsd`), `ExchangeCalculateController.php:35,45,47` (API responses cast rate/fee to float, so API consumers lose precision), `ExchangeEstimateController.php:40,74`, `ExchangeMinAmountController.php:73`, `FixedFloatProvider.php:205,329`, `TatumBlockchainScanner.php:527`, `Jobs/SyncSimpleSwapCurrencies.php:185`, `Admin/DashboardController.php:30,115` (`(float)` sum and `number_format($wallet->balance, 2)` for display), `Api/SettingController.php:17` (float rate), `Guest/GuestOrderController.php:96`.
- `MarketService.php` uses floats for market data and `:656-686` computes simulated quote payouts with floats and hardcoded numbers (`3.321183`, `4.8` rating defaults). This looks like fabricated/demo output; NEEDS_VERIFICATION whether it is reachable from a customer endpoint (`Api/MarketController.php:57` uses `(float) $request->get('amount', 0.1)`). Flag for the provider/AGIO investigators as "mock data in production code" (rule 14).
- bcmath is used widely and consistently with scale 8 in `LedgerService`, `FeeCalculator`, `QuoteEngine`, `QuoteRevalidationService`, `RecordBlockchainDeposit`, `WalletLedgerService`, `ReconciliationService`. No project-wide `Money` class, no `brick/math` or `moneyphp` (composer.json not inspected line by line; NEEDS_VERIFICATION).

### 7.8 MEDIUM: truncating bcmath, no rounding policy
- `bcmul/bcdiv/bcsub(...,8)` truncates toward zero. Examples: `FeeCalculator.php` fee/receive, `QuoteEngine.php:583`, `WalletWithdrawalController.php` fee, `RecordBlockchainDeposit.php` tolerance. Truncation residuals are discarded. No `HALF_UP/HALF_EVEN/FLOOR/CEILING` setting, no per-asset/operation policy, no rounding-adjustment record. Intermediate precision: `bcdiv($percent,'100',8)` is applied before multiplying (`FeeCalculator.php:~28`), which loses precision for small percent values (e.g. 0.0000001%). The provider path uses scale 10 for ratios (`QuoteEngine.php:583`, `QuoteRevalidationService.php:138`). Status: MISSING.
- Postgres `decimal(30,8)` rounds half away from zero when inserting over-precise values; PHP truncates. The mixture can produce 1 unit-of-8dp differences between computed and stored values.
- `LedgerService::normalize` (`:460-472`) pads but does not truncate/round or validate input. A 9-dp amount would pass `assertBalanced` (bc scale 8 truncates inside comparisons) but be stored rounded by the DB, so debit and credit rows could each round differently. NEEDS_VERIFICATION.

### 7.9 MEDIUM: frontend number handling (Next.js)
- Only display, sorting and comparison use `parseFloat`/`Number`/`toFixed`: `frontend/components/shared/QuoteWizardParts.tsx:10-20`, `QuoteExchangeWizard.tsx:75-80,515-535,573-575,825,894,935,1258-1260,1316-1320`, `PairCard.tsx:35-43`, `CurrencyChip.tsx:45`, `AuthenticatedExchangeWizard.tsx:338-342,366,555` (local estimated cross rate from `rate_to_base`), `app/(admin)/admin/referrals/page.tsx:233-234` (parseFloat of settings sent to API).
- Amounts submitted to the API appear to be sent as the raw input string (the search pattern for `amount: parseFloat|Number` found none for order/quote submit). NEEDS_VERIFICATION by reading the request builders in `frontend/lib/`.
- `QuoteExchangeWizard.tsx:935` compares `parseFloat(result.receive_amount) !== parseFloat(shown)` to detect rate change; comparison of floats of up to 8 dp is acceptable for a UI hint but not authoritative.
- `frontend/lib/types.ts:691-692,754` type some money-like fields as `number` (admin dashboards `pending_amount`, `completed_amount`). The backend returns `->sum()` values from Eloquent; JSON may deliver numbers. LOW.

### 7.10 MEDIUM: order state machine details
- Transition table `Order::TRANSITIONS` (`Order.php:~100-122`) guarded by `OrderService::transition` which locks the order row (`OrderService.php:170`) and writes `order_events` and an outbox row in the same transaction. This is good: durable, locked, audited. IMPLEMENTED.
- `TERMINAL_STATUSES = completed, failed, refunded` (`Order.php:78`) but `failed -> refund_pending` is allowed, and `cancelled` is not terminal. `isTerminal()` is used by `RecordBlockchainDeposit` to skip work (`:~62`), so late deposits after `failed` are ignored, while a refund is still possible. NEEDS_VERIFICATION of the late-deposit path.
- Refund: `initiateRefund` / `markRefunded` (`OrderService.php:473-500`) only change status. No refund transaction record, no ledger entry, no on-chain payout record. The refund is a manual operator action recorded by `markRefunded`. Status: PARTIALLY_IMPLEMENTED (state only).
- `RecordBlockchainDeposit` evaluates each tx against the whole `expected_amount` (`:~64-75`). Two partial deposits to the same order are not summed; each shows as `underpaid`. NEEDS_VERIFICATION.
- Crash recovery: `RecordBlockchainDeposit` re-dispatches itself every 30 s while unconfirmed (`:~170-180`) with no cap beyond job `tries`. `SyncProviderStatuses`, `DetectStuckSwaps`, `ReconcileBlockchainDeposits`, `recovery_actions` table exist (other investigators cover details).
- Internal transfers: no internal transfer concept (NOT_APPLICABLE or MISSING). Fiat flows: only manual deposit/withdraw requests.

---

## 8. Ledger / accounting concepts

Present:
- Chart-of-accounts-like `ledger_accounts` with `owner_type` (user/platform/provider), `account_type` (customer_asset, customer_liability, platform_treasury, fee_revenue, provider_receivable, provider_expense, network_expense, refund_liability, suspense, provider_payable).
- `journal_entries` (uuid, status pending/posted/reversed, `reversal_of`, actor_type/actor_id, reference_type/reference_id) and `ledger_postings` (debit/credit decimal 30,8, per-currency).
- `LedgerService::post` (`:48`): asserts `sum(debit)==sum(credit)` with bcmath (`:442-455`), single DB transaction, negative-balance guard for non-allowed account types (`:78-90`). `reverse()` (`:111`) creates mirror entry, marks original `reversed`, refuses double reversal. `verifyGlobalBalance()` per currency. `ReconciliationService::reconcileLedgerInvariant` (`:161`) runs it daily via `Jobs/ReconcileWalletBalances.php` and alerts through `OperatorAlert`.
- Model-level immutability: `LedgerPosting::booted` throws on update and delete (`LedgerPosting.php`), `JournalEntry` blocks changes to reference/description when posted (`JournalEntry.php`, `booted`), status change allowed.
- Holds: `BalanceHold` + `LedgerService::placeHold` (checks available balance via `computeAvailableBalance`), `release`, `consume`. Not used by any production flow (grep for `placeHold` shows only tests).

Gaps:
- Immutability is only Eloquent events. `DB::table('ledger_postings')->update/delete`, `Model::query()->delete()`, `truncate`, and cascade deletes bypass it. No DB triggers or revokes. NEEDS_REFACTORING.
- Cross-currency entries: postings carry `currency_id` per account, but `assertBalanced` sums across currencies. A conversion entry that debits USDT and credits BTC at nominal amounts would "balance" numerically and then fail `verifyGlobalBalance` per currency. No FX/conversion clearing accounts in `LedgerService` helpers (`recordOrderSellLeg` and `recordOrderBuyLeg` are separate single-currency entries). NEEDS_VERIFICATION and design work.
- Idempotency: `post()` has no idempotency key, and `journal_entries` has no unique reference. Calling `recordDeposit` twice creates two entries.
- `computeBalance()` runs without a lock inside `post()` (`:80`). Concurrent postings on a non-negative account can overdraw (check-then-write). The `LedgerService` has no account-level row lock or running balance column.
- Accounting periods / period close / trial balance / balance sheet: MISSING (no table or code).
- Sign convention is unconventional: balance = credit - debit for all accounts, and treasury is debited on deposit; account `normal_balance` side is not modelled. The docblock in `recordDeposit` (`LedgerService.php:~238-246`) is internally contradictory. The doc comment of `recordOrderSellLeg` (`:~270-282`) lists legs that do not match the code. NEEDS_REFACTORING.
- Fees: no fee revenue posting for withdrawals; swap `fee_amount` is posted only in `recordOrderSellLeg`.
- Reversal reasons are stored in the description only; no `reversed_by`, `reversed_at`, or approver fields; reversing a reversal entry is not prevented.
- `ProviderAccount` reserved/current balances are updated where? Not verified (`grep` found only model definitions). NEEDS_VERIFICATION.
- Audit trail: `order_events` (strong), `activity()` log used in admin wallet adjust, `wallet_transactions.created_by`. Withdrawal/deposit controllers do not call `activity()` (grep not exhaustive). NEEDS_VERIFICATION.

---

## 9. Idempotency inventory

| Operation | Mechanism | Strength |
|---|---|---|
| `POST quotes` (auth) and `POST orders` | `idempotency` middleware (`app/Http/Middleware/IdempotencyKey.php`), cache-only, keyed user+key, replays cached 2xx for 24h; lock via `Cache::add` for 30 s (`:~65-75`) | Medium. No request-body fingerprint (same key with different body replays the old response). Cache eviction/Redis flush removes protection. Lock is released before the response is cached (small window). Only registered on `quotes` and `orders` routes (`api.php:213,218`). |
| `OrderService::createFromQuote` | DB lookup by `orders.idempotency_key` + unique column; `quote_id` existence check | Medium (no unique on quote_id) |
| `exchange_requests` | Cache pre-check + DB unique `idempotency_key` | Medium |
| Webhooks | `webhook_events` unique(provider_id, provider_event_id), raw body stored | Good (other investigator covers verification) |
| `blockchain_deposits/payouts` | unique(tx_hash, network_identifier), `firstOrNew` in transaction | Good for record creation; the order state machine is guarded by the order lock |
| `provider_executions` | unique `provider_execution_id`, `firstOrCreate` (`ProvisionDepositAddress.php:127`) | Good |
| Outbox | unique `event_id`; `PublishOutboxEvents` selects with `lockForUpdate` but the lock is released when the first transaction ends (`:24-32`), before publish. Two publisher processes can publish the same event (at-least-once with no consumer dedupe claim). | Medium |
| Deposit confirm / withdrawal submit/approve / admin adjust / referral rewards / exchange approve-complete-reject | None, or check-then-act on status | Weak |
| Journal posting / wallet txn | None | Missing |

---

## 10. Feature inventory (this investigator's scope)

| # | Feature | Status | Notes |
|---|---|---|---|
| 1 | Money value object | MISSING | strings + bcmath only |
| 2 | Asset registry (types, network-aware) | PARTIALLY_IMPLEMENTED | `asset_networks` exists; wallets/ledger are currency-only; two models (classic vs live) |
| 3 | Network-distinct USDT | PARTIALLY_IMPLEMENTED | distinct in live codes and in `asset_networks`; wallets pool by currency |
| 4 | Precision validation vs asset metadata | MISSING | min/max only |
| 5 | FX direction / bid-ask / spread / mid | MISSING | single `conversion_rate` per currency |
| 6 | Quote expiry | IMPLEMENTED | TTL 30 s, `expires_at`, `ExpireQuotes`, accept under lock |
| 7 | Rate snapshot per executed exchange | PARTIALLY_IMPLEMENTED | swaps: quote + `provider_quotes.raw_response`; legacy: rate number only |
| 8 | Rounding policies | MISSING | truncating bcmath |
| 9 | Double-entry ledger | PARTIALLY_IMPLEMENTED | tables, service, tests; not authoritative, errors swallowed |
| 10 | Immutable ledger | PARTIALLY_IMPLEMENTED | Eloquent events only |
| 11 | Wallet fund reservation | MISSING | `frozen_balance`/`pending_balance` unused; `balance_holds` unused |
| 12 | Financial invariants | PARTIALLY_IMPLEMENTED | ledger balance check, daily recon; no wallet-vs-ledger, no DB CHECKs |
| 13 | Idempotent operations | PARTIALLY_IMPLEMENTED | see section 9 |
| 14 | Durable state machine (swap orders) | IMPLEMENTED | `OrderService::transition` |
| 15 | State machine (deposit/withdraw/exchange requests) | NEEDS_REFACTORING | status checks without row lock |
| 16 | Refund | PARTIALLY_IMPLEMENTED | status only for orders; wallet refund via adjustment credit |
| 17 | Maker-checker / segregation of duties | MISSING | single admin can approve, process, complete, adjust |
| 18 | Fine-grained financial permissions | MISSING | flat admin gate |
| 19 | Audit trail | PARTIALLY_IMPLEMENTED | `order_events`, `wallet_transactions`, activity log in some actions |
| 20 | Financial reporting / accounting periods | MISSING | `Admin/ReportController` and dashboard not reviewed here |
| 21 | Financial correctness tests | PARTIALLY_IMPLEMENTED | ledger unit tests only |
| 22 | Internal transfers | MISSING / NOT_APPLICABLE (no user-to-user transfer found) | |
| 23 | Fiat flows | PARTIALLY_IMPLEMENTED | manual deposit/withdraw requests, `payment_methods`, no bank reconciliation |

---

## 11. Gap summary for this scope

| Gap | Existing tables | Required DB changes (proposal) | Risk | Test requirements |
|---|---|---|---|---|
| Money abstraction + rounding | none | none (add config table for policies) | Existing truncation behaviour changes; need migration plan for stored values | Property tests on bcmath, rounding modes, 8-vs-18 dp |
| Wallet reservations | `wallets`, `balance_holds` | Use `frozen_balance` or a `wallet_holds` table with unique (reference) | Changes withdrawal semantics | Concurrency tests, double-submit |
| Idempotent money movements | `wallet_transactions`, `journal_entries` | Unique (reference_type, reference_id, type) on wallet_transactions and journal entries; `idempotency_key` on withdraw/deposit requests | Existing duplicates may block migration; audit first | Duplicate-call tests |
| Row-lock status checks | request tables | none (code) | Low | Parallel confirm/approve tests |
| Ledger authoritative / unswallowed | ledger tables | none initially | Behavioural change: operations would fail if ledger post fails | Failure-injection tests |
| DB-level immutability and no cascade | ledger, wallet tables | Replace CASCADE with RESTRICT; add triggers or revoke UPDATE/DELETE | Needs migration with data check and backup | Migration tests, delete-guard tests |
| Asset registry model | `currencies`, `networks`, `asset_networks` | Add asset type, canonical network ID, unique (network, contract), wallets keyed by asset-network | High: touches wallets, ledger, quotes | Data migration tests per network |
| Rate snapshot per exchange | `quotes`, `provider_quotes`, `exchange_requests` | Add rate snapshot FK/ columns to `exchange_requests` and `orders` | Medium | Snapshot immutability test |
| Fix `normalize()` and rate fallback | none | none | Low | Unit tests for integer strings; job test with no rate source |
| Maker-checker | `activity_log`, permissions tables | approval table | Medium | Authorization tests |

---

## 12. Unsafe patterns ranked by severity

| Rank | Sev | Pattern | Location | Evidence | Tests exist? |
|---|---|---|---|---|---|
| 1 | CRITICAL | Integer string trailing-zero strip in `debit()` | `WalletLedgerService.php:98-110,216-219`; caller `ExchangeService.php:71` | PROBED + source | No |
| 2 | CRITICAL | Random rate drift written to live rates | `ExchangeRateService.php:78-84` | Source | No |
| 3 | HIGH | Status check outside lock, double credit/debit | `Admin/DepositRequestController.php:96`, `Admin/WithdrawRequestController.php:99,223`, `ExchangeService.php:106,122,154` | Source (race not executed) | No |
| 4 | HIGH | No withdrawal reservation; no idempotency on withdrawal/deposit submit | `WalletWithdrawalController.php:124-200`, `api.php:255,261-266` | Source | No |
| 5 | HIGH | Ledger errors swallowed; swap legs likely always rejected for customer accounts; provider id 0 | `WalletLedgerService.php:209`, `OrderService.php:~246-262,~410-427` | Source (outcome NEEDS_VERIFICATION) | Partial (`LedgerServiceTest` only on the service) |
| 6 | HIGH | Cascade deletes on wallets/postings; currency delete unguarded | migrations (section 2.2), `Admin/CurrencyController.php:69-76` | Source | No |
| 7 | HIGH | Admin wallet adjust and withdrawal reject-after-processing without dual control | `Admin/WalletController.php:61`, `Admin/WithdrawRequestController.php:223` | Source | No |
| 8 | HIGH | Duplicate deposit claims: no unique `transaction_hash`, amount is user-declared | `deposit_requests` migration, `WalletFundingController.php` | Source | No |
| 9 | MEDIUM | Over-precision inputs (>8 dp) rounded by Postgres, truncated by PHP; no decimals validation vs asset | `QuoteService.php:439`, `LedgerService.php:460`, `TatumBlockchainScanner.php:511` | Source | No |
| 10 | MEDIUM | Float conversions: `Currency::convertToBdt/FromBdt`, provider amount floats, `ReferralService`, API responses cast to float | see 7.7 | Source | No |
| 11 | MEDIUM | Rate history snapshot never recorded (original read after update) | `ExchangeRateService.php:86-96` | Source | No |
| 12 | MEDIUM | Loose numeric comparison for limits | `WalletWithdrawalController.php:150`, `WalletFundingController.php:88,94` | Source | No |
| 13 | MEDIUM | `numeric` rule accepts exponent notation; strings passed to bcmath | withdraw/deposit/adjust/exchange controllers | Source | No |
| 14 | MEDIUM | Ledger balance check not locked (`computeBalance` then insert) | `LedgerService.php:78-90` | Source | No |
| 15 | MEDIUM | Outbox publisher lock released before publish | `Console/Commands/PublishOutboxEvents.php:24-32` | Source | `OutboxEventTest` (not reviewed for concurrency) |
| 16 | LOW | Frontend `parseFloat` for display/sorting | section 7.9 | Source | No |
| 17 | LOW | Duplicate network/config sources for confirmations | section 6 | Source | No |

---

## 13. Items marked NEEDS_VERIFICATION (not guessed)

1. Whether `ExchangeRateService` / `SyncExchangeRates` runs in production and which currencies hit the drift fallback (scheduler config `routes/console.php`, `Jobs/SyncExchangeRates.php`).
2. End-to-end HTTP behaviour of finding 7.1 against a test DB (sell amount `100`).
3. Whether swap-flow ledger legs fail for customer accounts (run `OrderServiceTest` assertions or a test with a user order).
4. Race outcomes in 7.4 under concurrent requests.
5. Whether migrations run cleanly on PostgreSQL from empty, and the real cascade/delete rule on `journal_entries.reversal_of`, `webhook_events.order_id`.
6. Where `Currency::convertToBdt/convertFromBdt` are called.
7. `MarketService` simulated payouts (`:656-686`): whether any customer-facing route returns them.
8. Whether live-currency quoting works without `asset_networks` rows.
9. Frontend request builders for amount serialisation (`frontend/lib/*`).
10. `referral_rewards`, `subscription_*` tables and `Admin/ReportController` (not read).
11. Existing `.agents/tasks/*.md` notes were not used as evidence; `reconciliation-review.md`, `m18-gap-analysis.md` and the AGIO notes should be cross-checked by the integrator after this file.
12. Whether `composer.json` includes a decimal library besides ext-bcmath.

---

## 14. Method notes and limits
- Reads: migrations listed above, `LedgerService`, `WalletLedgerService`, `ExchangeService`, `FeeCalculator`, `OrderService` (lines 30-480 plus grep), `QuoteService` (52-200, 425-455), `QuoteEngine` (560-630), `Order` model, `LedgerAccount`, `JournalEntry`, `LedgerPosting` (via grep), `RecordBlockchainDeposit`, `ExchangeRateService` (30-120), deposit/withdraw controllers, admin wallet/currency controllers, `IdempotencyKey`, `AppServiceProvider` (via grep), `config/exchange.php` (via grep), and targeted frontend greps.
- Not read in depth: `ProcessWebhookEvent`, `SyncProviderStatuses`, `VerifyPayout`, `ExecuteProviderOrder`, provider adapters, `SwapReconciliationService`, `ReconciliationService::reconcileOrderLedger`, `PayoutVerificationService`, outbox factory, AGIO/Investigation code. These belong to the other investigators.
- No tests or migrations were run. The only executed code was `php -r` bcmath probes (no DB, no app).
