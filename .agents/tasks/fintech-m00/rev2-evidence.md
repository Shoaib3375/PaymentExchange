# FE-M00 revision 2: verified code evidence (owner review 2026-11-16)

Purpose: factual base for the four document editors. Every item cites a file path. Line numbers are from a read in this step (V = opened and read here; I = taken from the older `inv-*.md` notes and not re-read; NV = NEEDS_VERIFICATION). No application code, migration, config, test or data was changed. No secret value is reproduced. The test suite was not run.

Paths are relative to `e:/laravel/payments/PaymentExchange` unless prefixed `P:` (= `e:/laravel/payments/agio-investigation`).

---

## E1. Request-row concurrency defect (finding H-1) — V

Pattern: the request status is read from the route-bound model and checked BEFORE `DB::transaction`. The transaction locks the wallet row only, never the request row. Two concurrent admin calls can both pass the check.

| Where | Status check (outside any lock) | Transaction / lock actually taken |
|---|---|---|
| `app/Http/Controllers/Api/Admin/DepositRequestController.php` `confirm` | `:96` `status !== 'pending'` | `:102` `DB::transaction`, wallet `firstOrCreate` (no lock on the request row, no `lockForUpdate` in the file) |
| same, `reject` | `:150` | none (plain `update`) |
| same, `bulkAction` | pre-filter `where status = pending` before the transaction | `:194` one transaction around the whole loop |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` `approve` | `:99` `status !== 'pending'` | `:105` transaction, `:109` `lockForUpdate` on the **wallet** only; debit via `WalletLedgerService::debit` |
| same, `markProcessing` | `:164` | none |
| same, `complete` | `:197` | none |
| same, `reject` | `:229` (blocks only `completed`/`rejected`) | `:235` transaction, `:240` wallet lock; refunds when status is `approved`/`processing` |
| same, `bulkAction` | pre-filter before the transaction | `:305` one transaction; `:308` `try { ... } catch (\Exception)` inside the transaction, which on PostgreSQL leaves the transaction aborted after a failed statement |
| `app/Services/ExchangeService.php` `approve` / `reject` / `complete` | `:106`, `:124`, `:156` | `:128` and `:160` transactions; no request-row lock |

Consequences (race outcomes NOT executed, so NV): double credit on deposit confirm, double debit on withdrawal approve (the wallet lock serialises the two debits but both pass because each call has already read `pending`), approve-then-reject race that refunds a debit that a parallel call re-applies.

GUEST EXCHANGE BOUNDARY (V): the legacy guest flow creates `exchange_requests` rows with `guest_exchange_id` (`app/Http/Controllers/Api/Guest/GuestExchangeController.php:108-111`), and admin approval of those rows runs through `ExchangeService::approve/reject/complete` (`app/Http/Controllers/Api/Admin/ExchangeRequestController.php:43-78`, `ExchangeService.php:105-174`). Therefore any change to `ExchangeService` or `Admin/ExchangeRequestController` touches a code path that also serves Guest Exchange. Default for FE-M00.1 H7: Deposit and Withdraw controllers only. The ExchangeService part is listed as **REQUIRES EXPLICIT OWNER AUTHORIZATION** and is not proposed.

Not in scope of the hotfix: `WalletWithdrawalController::submitWithdrawal` has no debit or reservation (I, `inv-money.md` 4.2). That is FE-M04 work, not a hotfix.

---

## E2. Activity-log PII and credential exposure (finding H-12) — V (code); stored rows NV

- `app/Models/User.php:21` uses `LogsActivity`. `:78-80` `getActivitylogOptions()` returns `LogOptions::defaults()->logFillable()->logOnlyDirty()`.
- `User::$fillable` (`:23-42`) includes `password` (`:29`), `two_factor_secret` (`:36`), `email`, `phone`, `address`, `country`, `kyc_status`. `$hidden` (`:43-47`) lists `password`, `remember_token`, `two_factor_secret`, but `$hidden` governs serialisation, not the activity log. With `logFillable()` every fillable attribute that changes, and on create every attribute, is written to `activity_log.properties`. Whether the stored rows really contain a password hash or TOTP secret: NV (needs a read-only count query on `activity_log`; query text is in the plan).
- Two more models log all fillable attributes with the same options: `app/Models/WithdrawRequest.php:45-49` (fillable includes `withdrawal_address`, `withdrawal_details` (array), `note`, `admin_notes`, `transaction_hash`) and `app/Models/DepositRequest.php:37-41` (fillable includes `wallet_address_id`, `transaction_hash`). These put destination addresses and free text into the log.
- Exposure path: `GET /admin/activity-logs` (`routes/api.php:411`, inside the flat admin group at `:275`) -> `app/Http/Controllers/Api/Admin/ActivityLogController.php` returns `'properties' => $a->properties` unfiltered to any admin.
- Retention: `config/activitylog.php` has `clean_after_days = 365`. No scheduled prune found (I).
- Existing rows: scrubbing edits audit data, so it needs owner decision Q13. Not part of the default hotfix.
- Related: Sanctum token model and password reset flows were not read for logging of tokens (NV).

---

## E3. Outbox relay defects (finding H-10) — V

File: `app/Console/Commands/PublishOutboxEvents.php`, scheduled in `routes/console.php:84-87` (`app:publish-outbox-events`, `everyMinute()`, `withoutOverlapping(1)`).

1. `:25-32` `DB::transaction(fn () => OutboxEvent::whereNull('published_at')->where('attempts','<',5)->orderBy('created_at')->limit(100)->lockForUpdate()->get())`. The closure returns, the transaction commits, and the row locks are released BEFORE publishing (`:55`). The lock protects nothing. Only `withoutOverlapping(1)` (a cache mutex, not a DB guarantee) prevents two relays selecting the same rows. There is no `SKIP LOCKED`.
2. `:61-63` on success `attempts` is incremented (`$event->attempts + 1`), so `attempts` counts successes as well as failures.
3. `:26` `where('attempts','<',5)` means a row that failed five times is never selected again. There is no `failed` status, no alert, no replay command. It is silently dead.
4. `:55-75` the batch is all-or-nothing: `publishBatch($envelopes)` throws on any NACK (`OutboxPublisherService.php:121-124` docblock), so one NACK marks all 100 rows as failed (`:70-76`) even if the broker accepted the others, which then get re-published (duplicates for consumers).
5. `:21` ordering is by `created_at` only; there is no per-aggregate ordering guarantee (and ties on `created_at` are unordered).
6. Latency: scheduled every minute (floor of about 60 s). Supervisor runs `schedule:run` as a long-lived program (I, `.docker/supervisor/supervisord.conf`), timing NV.
7. Identity: `app/Services/OutboxEventFactory.php:289-295` builds `event_id` and `correlation_id` as fresh `Str::uuid()` per event; `causation_id` is always `null`. The row-level `event_id` set by callers (`Str::uuid()` in controllers, for example `WithdrawRequestController.php` approve block) differs from `payload.event_id` (I, `inv-agio.md` 2.2).
8. Write side: `withdrawal.approved` outbox row is written inside the same transaction as the debit (V, `WithdrawRequestController.php:105-148`); `deposit.confirm` writes no outbox row (V, no `OutboxEvent` in the `confirm` block).

Minimal hotfix scope (H9, no schema change): select-and-publish inside one transaction using `FOR UPDATE SKIP LOCKED` (or an advisory lock), increment `attempts` on failure only, per-row result handling, rows reaching the retry cap are logged and raised through `OperatorAlert` (existing, `app/Services/OperatorAlert.php`) instead of silently skipped. Event schema, new columns, status machine, replay and per-aggregate sequence stay in FE-M07.

---

## E4. LiquidityRouter and provider failover on timeouts — V

Findings (feeds new finding H-17 and invariant INV-PROV-1):

1. Quote-time routing: `LiquidityRouter::fetchBestProviderQuote` fans out via `QuoteEngine` and persists `quotes.selected_provider_id` (`app/Exchange/LiquidityRouter.php:55-120`). Quotes are read-only calls; fan-out here is not an execution risk.
2. `LiquidityRouter::executeOrder` (`:188-250`): idempotency is `ProviderExecution::where('order_id')->first()` (`:191`). It resolves only the quote's selected provider (`resolveProviderForOrder`, `:343-373`) and returns `null` (manual review) when that provider is not routable (`:361-362`). It does not fail over for quoted orders. BUT `createExecution` runs inside `DB::transaction` (`:210-212`). If the HTTP call times out after the provider has created the transaction, `ProviderException` propagates (`:219-223`), the transaction rolls back, no `ProviderExecution` row exists, and a retry re-posts `createExecution`. No production caller of `executeOrder` was found by grep in `app/` (only definition and comments); NV whether any path outside `app/` calls it. It is therefore not the live path.
3. Live path: `app/Services/OrderService.php:137` `dispatch_sync(new ProvisionDepositAddress($order->id))`; on any `Throwable` other than `ProviderFatalException` it logs and re-dispatches the same job to the queue (`:144-146`). `app/Jobs/ProvisionDepositAddress.php:37` `$tries = 3`, backoff 10 s. The job calls `$adapter->createExecution($order)` (`:90`) BEFORE any local intent row is written, then persists `ProviderExecution` with `firstOrCreate` keyed by the provider's returned id (`:127`). A timeout after the provider created the transaction yields no local record and a second `createExecution` on retry.
4. No client reference: `app/Exchange/Providers/ChangeNowProvider.php:215-266` builds the `/exchange` body from currencies, amount, addresses, flow, optional `refundAddress`/`rateId`. It sends no client or idempotency reference, so the provider cannot dedupe and there is nothing to query by. Other adapters (`ChangellyProvider.php:163`, `FixedFloatProvider.php:305`, `SimpleSwapProvider.php:137`) were not read in detail: NV.
5. Timeout handling: each adapter maps `ConnectionException` to a recoverable `ProviderException` (`ChangeNowProvider.php:482-490`, `:508-516`; similar in the other adapters, `->timeout()` from `config/providers.php` `timeout_ms` default 10000). A 5xx maps to recoverable (`ChangeNowProvider.php` `assertSuccess`), a 4xx other than 429 maps to `ProviderFatalException`. No distinction between "request never sent" and "sent, outcome unknown".
6. Failover possibility: for orders WITHOUT a selected provider (legacy or sandbox, no quote), the job picks `LiquidityProvider::routable()->orderBy('id')->first()` (`ProvisionDepositAddress.php:78`) and the router has the same fallback (`LiquidityRouter.php:366`). A retry after provider A's circuit opens could choose provider B while A may already hold an execution. This is the timeout-then-failover double-execution scenario. Reproduction not executed: NV. Orders with a selected provider cannot fail over (`ProvisionDepositAddress.php:68-75` returns for manual review).
7. Status polling: `ExecuteProviderOrder` (`app/Jobs/ExecuteProviderOrder.php`) polls the stored `provider_execution_id`; unknown statuses fall to `default => null` (`:79-83`) and the job returns without escalation. `LiquidityRouter::normalizeProviderStatus` (`:302-318`) maps unknown to `reconciliation_required` (V), but `ChangeNowProvider` maps unknown raw statuses to `pending` (`ChangeNowProvider.php:353` `default => 'pending'`, V) and `ExecuteProviderOrder` does not use the router's normaliser (V, it matches on the adapter's status directly).
8. Circuit breaker: `LiquidityProvider::recordFailure/recordSuccess/isRoutable/scopeRoutable` at `app/Models/LiquidityProvider.php:153-250` (non-atomic counters, I). `ProvisionDepositAddress` does not call `recordFailure`.

GUEST EXCHANGE INTERPLAY (V): guest LIVE orders use the same path: `GuestOrderController` (`app/Http/Controllers/Api/Guest/GuestOrderController.php`) calls `OrderService::createFromQuote(null, ...)` (`:121`), which triggers `ProvisionDepositAddress`. Guest orders therefore inherit the unknown-outcome risk and would also inherit any fix. The guest feature's limits come from provider capabilities (`liquidity_providers.no_kyc_limit_usd`, `.agents/tasks/guest-live-exchange/decisions.md` O1) and from guest-specific controllers. Rule for the revision: INV-PROV-1 is specified at the shared adapter/job/router layer and its tests treat the guest path as READ-ONLY regression ("guest orders still create, still show the provider deposit address, same limits"). Any change to `GuestOrderController`, `GuestExchangeController`, `GuestLimitService`, `GuestExchange*` or the guest routes is flagged REQUIRES EXPLICIT OWNER AUTHORIZATION and none is proposed. A change to the shared files (`OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, adapters) that alters guest-visible behaviour also needs that authorization; the plan proposes behaviour-preserving changes only and says so.

---

## E5. Asset, network and pooled-balance model — V (schema), NV (data)

Tables and columns:

| Table | Source | Relevant columns / keys |
|---|---|---|
| `currencies` | `database/migrations/2026_07_29_101300_create_agio_core_tables.php:11-38`, later migrations | `id`, `code` (widened to 30 by `2026_09_01_000000_widen_currencies_code_column.php`), `name`, `symbol`, `type` enum `fiat/crypto/stablecoin`, `source` enum `classic/live` (`2026_09_01_100000_add_source_to_currencies_table.php`), `decimal_places` int default 2 (`2026_07_31_175249_...:34`), `gateway`, `wallet_id`, `wallet_fields` json, `rate_to_base`, limits. Uniqueness of `code`: restored by `2026_08_20_154038_cleanup_duplicate_currencies_and_restore_unique_constraint.php` (content NV, has MySQL branch) |
| `networks` | `2026_08_31_100000_create_networks_and_asset_networks_tables.php` | `id`, `name`, `identifier` (unique, string 32: `TRC20`, `ERC20`, `BEP20`, `SOL`), `chain_id`, `required_confirmations`, `deposit_enabled`, `withdrawal_enabled`, `active` |
| `asset_networks` | same migration | `currency_id` FK cascadeOnDelete, `network_id` FK cascadeOnDelete, `contract_address` nullable string (no unique, no format check), `decimals` tinyint default 6, min/max deposit and withdrawal `decimal(30,8)`, `withdrawal_fee`, enable flags, `unique(currency_id, network_id)` |
| `wallets` | `2026_07_29_101300_create_agio_core_tables.php:68-79` | `user_id`, `currency_id` (both cascadeOnDelete), `balance`, `frozen_balance`, `pending_balance` `decimal(24,8)`, `status`; `unique(user_id, currency_id)`. No network column |
| `wallet_transactions` | same file | `wallet_id`, `type` enum, `amount`, `balance_after`, `reference_type`, `reference_id`; no network, no unique reference |
| `wallet_addresses` | `2026_08_27_161622_create_wallet_addresses_table.php`, `2026_08_31_100001_add_network_to_wallet_addresses.php` | `currency_id`, nullable `network_id` (nullOnDelete), `address`; unique `(address, network_id)` |
| `deposit_requests` | `2026_08_27_161626_...` | `currency_id`, `wallet_address_id` (so network is derivable where the address row has `network_id`), `amount`, `transaction_hash` |
| `withdraw_requests` | `2026_08_27_161630_...`, model `app/Models/WithdrawRequest.php:15-30` | `currency_id`, `amount`, `withdrawal_address`, `withdrawal_details` json (network may live here: NV) |
| `ledger_accounts` | `2026_08_31_140000_create_ledger_tables.php:31-62` | `code` unique, `owner_type`, `owner_id`, `currency_id` (cascadeOnDelete), `account_type` enum (10 values: `customer_asset, customer_liability, platform_treasury, provider_receivable, provider_payable, fee_revenue, network_expense, provider_expense, refund_liability, suspense`), `allow_negative`. No network column |
| `balance_holds` | same migration `:125-141` | `ledger_account_id` FK cascadeOnDelete, `amount decimal(30,8)`, `reason`, `reference_type/id`, `status` enum `active/released/consumed`, `released_at`. No `consumed_amount`, no expiry, no unique reference |
| `blockchain_deposits` | `2026_09_29_000003_create_blockchain_deposits_table.php` | free string `network_identifier`, `currency_code`, `unique(tx_hash, network_identifier)` |
| `orders` | `2026_08_31_120000_...` | sell/buy `currency_id` and `network_id` (so the swap flow is network-aware at order level) |

Facts:
- Seeded model: one `USDT` currency row plus `asset_networks` rows (`database/seeders/NetworkSeeder.php`, I). Live-synced model: separate `currencies` rows with a network suffix such as `USDT-TRC20` (`app/Jobs/SyncChangeNowCurrencies.php`, `SyncSimpleSwapCurrencies.php`, code truncated to 30 chars, I). Both can coexist for the same real-world asset.
- Pooled balances: a user's USDT `wallets` row has no network attribution. Funds deposited via `deposit_requests` (manual, custodial flow) are credited by `Admin/DepositRequestController::confirm` to `Wallet(user_id, currency_id)` (V, `:104-121`). The network of an individual credit is recoverable only through `deposit_requests.wallet_address_id -> wallet_addresses.network_id` (nullable) or free text; there is no per-network sub-balance. `wallet_transactions` carries no network.
- Hence the pooled-USDT question: balances for classic `USDT` hold value of unknown network origin. Which of those users also hold `USDT-TRC20` style wallet rows is NV (data query needed). Owner decision items: see plan decisions D-ASSET-*.
- `Currency::normalize` is safe while `WalletLedgerService::normalize` is not (I, `inv-money.md` 7.1).
- Network spelling: `networks.identifier` (`TRC20`) vs scanner canonical (`TRON`) vs `blockchain_deposits.network_identifier` free string (I, `TatumBlockchainScanner.php:440-443`). No Bitcoin or Polygon network rows are seeded (I).
- Config thresholds: `config/exchange.php` `confirmation_thresholds` keyed by asset/network names (I).
- Guest Exchange: guest live orders carry `orders.user_id = NULL` and have no wallet or ledger legs (`guest-live-exchange/report.md`: "ledger legs skipped for user_id NULL (non-custodial)"). Asset identity changes must not alter guest order creation. The legacy guest flow uses `guest_exchanges` plus `exchange_requests` with `give_currency_id`/`receive_currency_id` (V, `2026_07_29_101300_create_agio_core_tables.php` guest_exchanges block).

---

## E6. Holds and available balance (correction 6) — V

- `app/Services/LedgerService.php:149-181` `placeHold`: docblock says it "Does not affect the posting history" (`:153`). It computes `$account->computeAvailableBalance()` (`:162`) and creates a `BalanceHold` row. No journal entry.
- `app/Models/LedgerAccount.php:98-103` `computeHeldAmount()` sums `balance_holds.amount` where `status = active`. `:110-112` `computeAvailableBalance() = computeBalance() - computeHeldAmount()` (bcsub scale 8). `computeBalance()` is the sum of postings (`:83-96`).
- `app/Models/BalanceHold.php:57-66` `release()` sets `status = released`; `consume()` sets `status = consumed` (stores `released_at`). Neither posts a journal entry and neither records a partial amount.
- Existing evidence therefore already encodes the OFF-LEDGER ENCUMBRANCE model (no journal at reserve). Double-reduction hazard (not yet live because only tests call `placeHold`: `tests/Unit/LedgerServiceTest.php:171,175,191`): if settlement posts a debit while the hold is still `active`, available = (balance − debit) − hold reduces twice. The invariant needs the posting and the hold status change in one DB transaction, and a partial-consumption amount column.
- `wallets.frozen_balance` is used nowhere except defaults and `WalletResource` (V grep: `app/Models/Wallet.php:12,19`, `WalletLedgerService.php:35`, `Admin/DepositRequestController.php` `firstOrCreate` defaults). Decision Q15 already chose "compute reserved from active holds, drop use of `frozen_balance`" (roadmap section 9, Q15, owner confirmed in the review text).
- Contradictions to remove: roadmap FE-M04 scope line "Reuse `wallets.frozen_balance` as a cached projection ... or drop it from use and compute (Q15)"; architecture 4.3 "`wallets.frozen_balance` is repurposed as the cached sum of active holds ... Available balance = `balance - frozen_balance`" and the `CHECK (frozen_balance >= 0 AND frozen_balance <= balance)` guard; architecture 4.2 optional `reserved_funds` account; architecture 6.1 "place ... consume ... each step is a ledger entry or a state change" wording; roadmap FE-M04 acceptance criterion wording "Sum of active holds plus available equals ledger balance" (keep, but state the formula); gap 4.1/4.2 text referencing `frozen_balance`. Ledger text in FE-M02 must say reservations post nothing.

---

## E7. BDT/MFS providers actually integrated — V

- No API integration for bKash, Nagad or Rocket. Grep of `app/`, `config/`, `database/`, `routes/`, `tests/` (PHP) for `bkash|nagad|rocket|upay|sslcommerz|aamarpay|shurjo|mobile_wallet` finds only:
  - `database/seeders/DatabaseSeeder.php:56-70` seeds payment-method rows for `bkash` and `nagad` as static merchant account numbers (values not reproduced here).
  - `database/migrations/2026_08_17_231932_create_subscription_payment_methods_table.php` (`method_type` enum `bkash/nagad/bank`) and `2026_08_06_141240_create_subscription_orders_table.php` (`payment_method` enum `bkash/nagad/bank`, `amount_bdt decimal(10,2)`, `proof_path`, status `pending/processing/completed/rejected`).
  - `app/Http/Controllers/Api/SubscriptionOrderController.php:33-47` and `Admin/SubscriptionPaymentMethodController.php` (admin CRUD of those rows).
  - `payment_methods.type` enum includes `mobile_wallet` (`2026_07_29_101300_create_agio_core_tables.php:47-55`); `exchange_requests.payment_method_id` and `proof_path` (V). The user uploads a proof file (`ExchangeRequestController.php:66`) and an admin approves manually (`ExchangeService::approve`).
  - Frontend admin pages for subscription payment methods only (`frontend/app/(admin)/admin/subscription-*`).
- "Rocket": no match anywhere. No webhook route, no signature check, no statement import, no API client, no TrxID uniqueness.
- Reference fields: `exchange_requests.transaction_reference` nullable string, no unique index (`2026_08_15_000000_add_transaction_fields_to_exchange_requests.php:15`). `ExchangeRequest::$fillable` also lists `transaction_ref` (`app/Models/ExchangeRequest.php:13`); no migration creating a `transaction_ref` column was found: NV (possible dead attribute or column created elsewhere).
- Conclusion: BDT/MFS settlement today is MANUAL: static receiving numbers + proof upload + admin approval. Everything about adapters, idempotency, reversals, settlement matching and outage recovery is a new scope and depends on a business decision about which MFS provider/aggregator and API contract (decision Q-MFS-1). Reuse points: `payment_methods`, `exchange_requests` (+ `ExchangeService`), `webhook_events` + `VerifyProviderWebhook` + `ProcessWebhookEvent` (generic provider webhook pipeline), `ProviderAdapterFactory`/`LiquidityProviderInterface` pattern, `reconciliation_*`, `recovery_actions`, `provider_accounts` (NV). NOTE: `ExchangeService` and `exchange_requests` also serve Guest Exchange; any MFS work that edits them needs owner authorization.

---

## E8. KYC, 2FA and compliance code — V

KYC:
- User-side: `routes/api.php:227-229` `GET/POST kyc/documents` (`app/Http/Controllers/Api/KycController.php`), model `KycDocument`, job `app/Jobs/ProcessKycDocument.php` (calls `ScreeningService::screenKycDocument`, `:35`; docblock `:17-18` says the stub returns `clear` for all documents).
- Admin-side: `routes/api.php:378-381` `kyc`, `kyc/guest-documents`, `kyc/{doc}/approve|reject` (`Admin/KycController.php:75-124`, sets `users.kyc_status`). Guest KYC documents: `Admin/KycController::guestDocuments` (`:35`) belongs to the legacy Guest Exchange flow (national ID and document path are stored in `guest_exchanges`).
- Gate use: `ExchangeService.php:43` (`kyc_required_before_exchange` setting) and `:54` (`currency.requires_kyc`).

Screening and cases:
- `app/Services/ScreeningService.php`: `screenKycDocument` (`:40`), `screenUserSanctions` (`:71`), `screenWalletAddress` (`:100`), `openRiskCase` (`:129`) each write `ScreeningResult` rows with `provider = 'internal_stub'` (`:54,81,110`). `stubScreeningResult` (`:162-167`) always returns `result = 'clear'`, `risk_score = '0.00'`. There is therefore NO working sanctions or address screening. Real provider integration: MISSING.
- Admin compliance routes (`routes/api.php:342-351`): `jurisdiction-rules` (list/create/update), `risk-cases` (list/show/update), `screening-results`, `screen-user/{user}` manual trigger (`Admin/ComplianceController.php`). Under the flat admin gate. Auto-triggering of screening on withdrawal or exchange: not found (NV).
- Jurisdiction: `app/Services/JurisdictionService.php` (`check`, `checkCountry`, `assertKycLevel:105`, `assertTransactionLimit:122`), `app/Http/Middleware/CheckJurisdiction.php`, model `JurisdictionRule`; test `tests/Unit/JurisdictionServiceTest.php`. Rules are data-driven; their content is business/legal-owned.
- Limits: `currencies.daily_buy_limit/daily_sell_limit` columns exist; `ExchangeService::validateLimits` (`:23`) enforcement scope NV; guest caps in `GuestLimitService` (Guest Exchange, protected).
- Travel Rule, transaction-monitoring rules (structuring, velocity), suspicious-activity report filing: no code found (case-insensitive search of `app/`, `config/`, `routes/`, `database/` PHP for `travel rule`, `structuring`, `suspicious activity`, `transaction monitor`, `SAR` matched only two unrelated comments in `Admin/QuoteController.php:16` and a migration docblock). Compliance evidence-retention policy: no code or config found.
- Tests: no test references `KycDocument`, `ScreeningService` or `RiskCase` except `BackendArchitectureJobsTest.php` and `OutboxEventTest.php` (V list; content NV).
- AGIO read side: `GET internal/investigation/v1/users/{id}/compliance` and `risk-cases/{uuid}` (`routes/api.php:502,513`). AGIO has no write path to cases.

2FA (`.agents/tasks/2fa-*` and code):
- `.agents/tasks/2fa-task/task.json` says `status: "pending"` (stale), while `features/FEAT-001..004.json` each say `completed` (V). Code exists: `app/Services/Security/TwoFactor/{TotpService,TwoFactorService,TwoFactorChallengeService,RecoveryCodeService}.php`, `app/Http/Controllers/Api/TwoFactorController.php`, `app/Models/UserTwoFactor.php`, routes `auth/2fa/*` (`routes/api.php:168-184`), tests `tests/Feature/TwoFactor/TwoFactorEnrollmentTest.php`, `TwoFactorLoginTest.php`, `TwoFactorSecurityTest.php`. Not run: pass status NV.
- Step-up building block: `TwoFactorController::challenge` (`POST auth/2fa/challenge`, `:275-310`) verifies a TOTP for the signed-in user with replay protection (`last_used_step`) and returns `verified_at`, but stores no server-side freshness marker, and no middleware or admin route consumes it (V: no `challenge`/`2fa` reference in `app/Http/Middleware`). So step-up is NOT enforced on any admin money route. Whether admin accounts are required to enrol in 2FA: NV.
- Legacy duplicates exist (`app/Services/TwoFactorService.php`, `ProfileController` 2fa routes `routes/api.php:193-195`). Unify before reuse (NV which is live).

---

## E9. Guest Exchange: code location and boundaries — V

Two features share the name "Guest Exchange". Both are PROTECTED.

A. Legacy manual guest exchange (`guest_exchanges` + `exchange_requests.guest_exchange_id`):
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, routes `routes/api.php:147-151` (`guest/exchange`, `.../{reference}`, `.../proof`, throttle `guest-exchange`), frontend `frontend/app/(marketing)/GuestExchangeWizard.tsx`, admin `kyc/guest-documents`. Shared with core flows: `FeeCalculator`, `ExchangeService` approve/reject/complete (see E1), `exchange_requests`.

B. Guest LIVE orders (provider-backed, no account):
- `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, routes `routes/api.php:153-161` (`guest/orders`), migration `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php` (`orders.user_id` nullable, `guest_token_hash`, `guest_email`, `refund_address`, `created_from_country`), `tests/Feature/GuestLiveOrderTest.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `tests/stress/scenarios/guest_exchange.js`. Notes: `.agents/tasks/guest-live-exchange/` (`decisions.md`, `report.md`, `backend-notes.md`, `plan.md`).
- Shared with core flows: `QuoteService`, `OrderService::createFromQuote/cancel`, `ProvisionDepositAddress`, provider adapters, `LiquidityRouter`, `Order` state machine, outbox, reconciliation of orders, `CheckJurisdiction` middleware.
- Behaviour to preserve (from `report.md`): guest limits come from provider `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD`; no ledger legs for `user_id NULL` (non-custodial); server-derived idempotency key `guest-{quote uuid}`; single-use quote UUID + per-order token; throttles `guest-order-create` and `guest-order-read`; kill switch `guest_exchange_enabled`.
- Protected-module rule for every milestone: no modification of the files above; shared files may only change in behaviour-preserving ways, with a guest regression test (`GuestLiveOrderTest`, 19 tests per its own report, not re-run here) listed in the milestone's acceptance tests; anything else is flagged REQUIRES EXPLICIT OWNER AUTHORIZATION.

---

## E10. AGIO read/write access — V

- Laravel side: `routes/api.php:493-516` prefix `internal/investigation/v1`, middleware `['throttle:api','auth.internal']`, GET routes only (20 routes: `users/{id}/...`, `orders/{uuid}/...`, `ledger/journal/{uuid}`, `deposits/{id}`, `withdrawals/{id}`, `blockchain/deposits/{id}`, `risk-cases/{uuid}`, `providers/...`). `auth.internal` = `VerifyInternalServiceToken` (`bootstrap/app.php:38`).
- `app/Http/Middleware/VerifyInternalServiceToken.php`: finds the Sanctum token, requires ability `service:internal`, then `auth()->setUser($token->tokenable)`. It never checks `expires_at` (I, see audit H-14).
- `app/Console/Commands/IssueInternalServiceToken.php:17-28` creates or reuses a normal `users` row `service-investigation@internal.agio` (not admin: no `is_admin`, no role) and issues a Sanctum token with ability `service:internal`. Sanctum does not enforce abilities on plain `auth:sanctum` routes unless an abilities middleware is added, so this token may authenticate as that user on ordinary user routes (NV by test). The `admin` middleware (`EnsureUserIsAdmin.php:15`) would still return 403 for this user, since it has no admin flag or role.
- `InternalInvestigationController`: no `create/update/delete/save` calls found (V, count 0). Responses are raw Eloquent shapes (I).
- Python side: `P:app/integrations/laravel/client.py` uses `httpx` with GET calls only (`P:app/integrations/laravel/blockchain.py:18-42`; no `post/put/patch/delete` call to Laravel found). Python's own POST routes (`P:app/api/v1/investigations.py:312` feedback, `:370` request-review) write only to its own DB. Docstring `investigations.py:16` states no endpoint modifies Laravel state.
- Credentials: Python has `investigation_database_url` for its own PostgreSQL (`P:app/core/config.py:27`, "Separate from Laravel's database"), `rabbitmq_url`, `laravel_service_token`, `admin_api_key` (static, compared with `!=`, `P:app/api/dependencies.py:56-60`). No Laravel database URL exists in its config. RabbitMQ: the consumer connects to `agio.events` (`P:app/core/config.py:31-34`); whether the broker user can also publish to `agio.events` or other exchanges: NV (I, default broker credentials are a known risk).
- No Laravel route accepts findings today. The architecture's proposed `POST /internal/investigation/v1/findings` is design only.
- Enforcement options verified as feasible but not present: read-only DB role (not applicable today because there is no DB path); API-level: GET-only route group (present), service identity with no approval permission (target in M09a), a route test asserting that every route reachable with the service token is GET (to be written).

---

## E11. Non-functional baseline — V where stated

- Rate limits (`app/Providers/AppServiceProvider.php:97-152`): `api` 600/min per user or 120/min per IP, `quotes` 30/min user or 10/min IP, `auth` 10/min per IP, `admin` 1000/min, guest limiters as above. These are abuse limits, not capacity targets.
- Metrics: `app/Metrics/AppMetricsCollector.php` registers gauges (orders by status, quotes, provider circuit and so on). No histogram or latency metric was found (V grep shows `addGauge` only): API latency percentiles are NOT measured. `config/prometheus.php`, Grafana JSON under `.docker/monitoring/grafana/dashboards/` (I). No alert rules file (I).
- Queue: Horizon supervisors per queue (`config/horizon.php:123-147`, queues `critical`, `high`, `default`, `low`), `waits` thresholds configured (`:50`), values NV. Redis `allkeys-lru` shared with queue (V, audit H-9).
- Load tooling: `tests/stress/scenarios/*.js` (k6-style scripts, `guest_exchange.js` confirmed present); results never recorded in repo: NV.
- Backup, restore, RPO, RTO, DR: no backup job, WAL archive or restore runbook found in the repo (grep of `pg_dump|wal_level|archive_mode|pgbackrest|barman|RPO|RTO` over non-vendor config/scripts/docs found no operational configuration; matches were only `.agents` notes). `backup.sql` exists as a gitignored file on disk (I). Deploy runs `migrate --force` without a backup step (I, `.github/workflows/deploy.yml`). Hosting provider and managed-DB features: NV (owner).
- Health pings: only 2 scheduled jobs ping healthchecks.io (I). Availability is not measured: NV.

---

## E12. Existing docs: contradictions and inconsistencies found (inputs to correction 11)

| # | Where | Contradiction / decided-but-open |
|---|---|---|
| X1 | Roadmap FE-M04 scope vs Q15 | Offers "cached projection or compute (Q15)". Q15 is decided: compute from active holds. Remove cached-projection option. |
| X2 | Architecture 4.3 | Repurposes `wallets.frozen_balance` as cached hold sum and `CHECK frozen_balance <= balance`. Contradicts Q15. |
| X3 | Architecture 4.2 | Lists optional `reserved_funds` ledger account: contradicts off-ledger encumbrance. Remove (or restrict to a memo/statistical view). |
| X4 | Roadmap FE-M01 scope vs Q7 | "`brick/money` ... or a thin BCMath wrapper (decision Q7)". `brick/money` is already declared (V `composer.json:14`); default says wrap it. Keep Q7 open ONLY for the frontend library choice. Reword. |
| X5 | Roadmap FE-M01 vs FE-M00.1 H1/H2 dependency | OK, but "Q14" (H1 remediation) still open: keep as open. |
| X6 | Audit/Architecture/Roadmap naming of the audit table | Architecture says `financial_audit_log` (`prev_hash`, `row_hash`); roadmap says `financial_audit_entries` (`prev_hash`, `entry_hash`). Pick `financial_audit_entries`, `prev_hash`, `entry_hash`. |
| X7 | Unmatched-deposit evidence table | Architecture 6.2/6.4 and 10.1 say `deposit_exceptions` (or reuse `reconciliation_cases`) and status `unmatched` on `blockchain_deposits`; roadmap FE-M06 says `unmatched_deposits`. Pick `unmatched_deposits`; drop `deposit_exceptions`. |
| X8 | Workflow progress table | Architecture 4.4 adds `workflow_steps`; roadmap FE-M05 says "Workflow progress table is not added unless a gap appears" and uses order events. Decide: provider side-effect intent uses a `provider_executions` intent state (see INV-PROV-1); no `workflow_steps` table. Remove `workflow_steps` from architecture 4.4/10.1. |
| X9 | M09 scheduling | Roadmap section 2 says M09a "may be pulled forward ... if the user wants". Owner correction 3: M09a is MANDATORY before any new financial operation. Rewrite order table and dependency diagram. |
| X10 | Architecture 10.2 stage 6 "Governance" after stage 5 "Reservation" | Contradicts the M09a hard gate. Reorder: governance minimum before reservation and ledger-authoritative. |
| X11 | Architecture 10.2 stage 6: "existing admins keep a Super Admin mapping so nothing is locked out" | Conflicts with owner-approved role mapping and least privilege (roadmap FE-M09 says "never automatically to Super Admin"). Align with roadmap. |
| X12 | Architecture 4.7 "No route is switched to permission checks until ..." and roadmap M09a "shadow mode" | Keep shadow deny-logging, but add enforcement date gate tied to M09a. |
| X13 | Architecture 13 item 1 and roadmap H2 | Rate staleness behaviour (error vs keep last rate with stale flag) is listed as an open user decision in architecture 13 but roadmap H2 already states "keep previous rate, mark stale, alert". Decide in Decisions register: DEFAULT adopted unless owner objects; list as open question D-OPEN with default. |
| X14 | Roadmap section 9 Q2 "Treat both as in scope" default vs Q17 "assumption-free" | Fine, but custody scope for the new Treasury milestone needs Q2 answered: keep open, blocks M12. |
| X15 | Roadmap section 9 Q5/Q9/Q12 etc. | Several have a "proposed default" and are still open. Distinguish decided vs open in a register. |
| X16 | Roadmap FE-M07 vs M03 on `financial_audit` tables | No contradiction beyond X6. |
| X17 | Architecture 4.3 "Withdrawal: place at request time then consume" vs roadmap FE-M04 "Withdrawal: reserve at submit. Approve consumes the hold into the debit entry" | Same, but ledger text in FE-M02 mentions "Opening-balance" and "hold entries must be ledger-backed" (FE-M04 Dependencies: "M02 (hold entries must be ledger-backed)"). Contradicts off-ledger holds. Fix: M02 ledger must back the settlement posting, not the hold. |
| X18 | Gap 0.1 #16 vs architecture 10.1 | Architecture 9 refers to "gap analysis 0.16"; the item is 0.1 #16. Fix the reference. |
| X19 | Architecture 12 says `app/Policies` absence "NEEDS_VERIFICATION" but audit/roadmap say VERIFIED | Verified absent in this revision step: `app/Policies` directory check (see E13). Update to VERIFIED. |
| X20 | Roadmap Appendix B "Activity log PII and password hashes" mapped to M03 only | Now hotfix H8 plus M03; update. Same for outbox relay (H9 plus M07) and request-row races (H7 plus M04). |
| X21 | Gap section 4 "no-regret fixes" list vs roadmap M00.1 list (H1-H6) | The gap list includes 4.3 locks, 3.3 allow-list, 7.3 relay claim; M00.1 had none of them. Reconcile via H7, H8, H9. |

## E13. Misc checks done in this step

- `app/Policies` does not exist: VERIFIED in this step (`Test-Path app\Policies` is false; `app/` contains Console, Contracts, Exceptions, Exchange, Http, Jobs, Mail, Metrics, Models, Notifications, Providers, Services). Re-confirm in the M09a start gate.
- `RequestId` middleware exists (I). Not re-read.
- Roadmap/gap/audit docs read in full in this step: roadmap (all 660 lines), audit sections 7-12 and headings (rest by structure), gap analysis sections 0-1 and 3-4 plus the first M01 entries and the entry index (M01 to O.5 entry bodies by heading), architecture sections 1 headings, 4.1-4.8, 7-13. The editors must re-read the full text of the sections they edit.
