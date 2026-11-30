# Wallet Backend Investigation Report

**Task:** Is the wallet backend complete?  
**Date:** Investigation run against current HEAD  
**Scope:** `e:\laravel\payments\PaymentExchange`

---

## Summary Answer

**Partially complete — the basic CRUD/manual wallet system is live, but several production-critical pieces are still missing or wired incorrectly.**

The wallet table, `WalletLedgerService`, and admin/user API routes are all present and functional. Fiat deposits (via admin approval) and manual withdrawals (admin-approved, manually executed) work end-to-end. The double-entry ledger (`LedgerService`/`FE-M02`) exists in the schema but is **off by default** (`FINTECH_LEDGER_ENABLED=false`), so balance reads still come from the raw `wallets.balance` column. The `HoldService` (FE-M04) is fully coded but **completely shadow-only** — no live flow calls it and its feature flag is false. Automatic provider payout for withdrawals does **not** exist; every withdrawal must be executed manually by an admin. The `WalletWithdrawalController` does **not debit the wallet at submission time** — the debit only happens when an admin clicks "Approve". An internal wallet-to-wallet transfer method is absent from `WalletLedgerService` entirely.

---

## 1. Wallet Table Schema and Model

**File:** `app/Models/Wallet.php`  
**Migration:** `database/migrations/2026_07_29_101300_create_agio_core_tables.php` (lines `wallets` block)

### Schema columns (from migration)

| Column | Type | Notes |
|---|---|---|
| `id` | bigint | PK |
| `user_id` | FK → users | CASCADE delete |
| `currency_id` | FK → currencies | CASCADE delete |
| `balance` | decimal(24,8) | Running total; source of truth (ledger disabled) |
| `frozen_balance` | decimal(24,8) | Present but **never written to** in any live flow |
| `pending_balance` | decimal(24,8) | Present but **never written to** in any live flow |
| `status` | enum(active, frozen) | Freeze/unfreeze via admin API |
| `timestamps` | — | created_at / updated_at |

**Unique constraint:** `(user_id, currency_id)` — one wallet per user per currency.

### What is missing / unused

- `frozen_balance` and `pending_balance` columns exist in the schema and are cast in the model (`app/Models/Wallet.php` line 15–17), but **no code path ever writes a non-zero value to them**. All holds (frozen funds) go through the separate `wallet_holds` table (FE-M04), which is itself feature-flagged off.
- There is no `available` computed column or property on the model. The API (`WalletResource`, line 10–17) exposes only `balance`, `frozen_balance`, and `pending_balance` — none of which reflect actual holds.
- No `reserved` or `available` field is surfaced to the user. The user sees `balance` only.

---

## 2. WalletLedgerService — Operations Implemented

**File:** `app/Services/WalletLedgerService.php`

| Method | Description | Line |
|---|---|---|
| `getOrCreateWallet()` | First-or-create a wallet row | 31 |
| `record()` | Core: lock wallet, mutate `balance`, write `WalletTransaction`, optionally emit journal entry | 42 |
| `credit()` | Positive amount → `record()` | 86 |
| `debit()` | Negative amount → `record()` | 98 |
| `adjust()` | Admin adjustment (positive or negative) | 112 |
| `freeze()` | Set `status = frozen` | 123 |
| `unfreeze()` | Set `status = active` | 129 |
| `snapshotRate()` | Write `ExchangeRateHistory` row | 135 |

### What is missing

- **No `transfer()` method.** Wallet-to-wallet internal transfers (e.g. user moving funds between wallets) have no implementation anywhere in `WalletLedgerService` or any other service.
- **No `feeDeduct()` method.** Fee deduction is not an explicit operation. It is approximated by calling `debit()` with `type = 'fee'` from callers, but there is no dedicated fee-deduction helper that cross-checks the `fee_revenue` ledger account.
- The double-entry bridge inside `record()` (lines 65–83) is additive and **non-blocking** — ledger failures are caught and logged without rolling back the wallet mutation. While the comment says the ledger is "additive" on purpose, this means the ledger can silently diverge from wallet balances without the user knowing.
- The `LedgerService` injection is **optional** (`?LedgerService`). The service container **must** be checked to confirm it is actually injected in production. NEEDS_VERIFICATION: check `app/Providers/AppServiceProvider.php` for `WalletLedgerService` binding.

---

## 3. Wallet Controllers and API Routes

**File:** `routes/api.php`

### User-facing routes

| Verb | URI | Controller | Method |
|---|---|---|---|
| GET | `/api/v1/wallets` | `Api\WalletController` | `index` — list all user wallets |
| GET | `/api/v1/wallets/{currency}` | `Api\WalletController` | `show` — balance + last 50 transactions |
| GET | `/api/v1/funding/currencies` | `Api\WalletFundingController` | `getCurrencies` |
| GET | `/api/v1/funding/currencies/{currency}/addresses` | `Api\WalletFundingController` | `getWalletAddresses` |
| POST | `/api/v1/funding/deposit` | `Api\WalletFundingController` | `submitDeposit` |
| GET | `/api/v1/funding/deposits` | `Api\WalletFundingController` | `getDepositHistory` |
| GET | `/api/v1/funding/deposits/{depositRequest}` | `Api\WalletFundingController` | `getDepositDetails` |
| GET | `/api/v1/withdrawal/currencies` | `Api\WalletWithdrawalController` | `getCurrencies` |
| POST | `/api/v1/withdrawal/calculate-fee` | `Api\WalletWithdrawalController` | `calculateFee` |
| POST | `/api/v1/withdrawal/withdraw` | `Api\WalletWithdrawalController` | `submitWithdrawal` |
| GET | `/api/v1/withdrawal/withdrawals` | `Api\WalletWithdrawalController` | `getWithdrawalHistory` |
| GET | `/api/v1/withdrawal/withdrawals/{withdrawRequest}` | `Api\WalletWithdrawalController` | `getWithdrawalDetails` |

### Admin routes

| Verb | URI | Action |
|---|---|---|
| GET | `/api/v1/admin/wallets` | List all wallets |
| GET | `/api/v1/admin/wallets/{wallet}` | Wallet detail + 100 transactions |
| POST | `/api/v1/admin/wallets/{wallet}/freeze` | Freeze wallet |
| POST | `/api/v1/admin/wallets/{wallet}/unfreeze` | Unfreeze wallet |
| POST | `/api/v1/admin/wallets/{wallet}/adjust` | Admin balance adjustment |
| GET | `/api/v1/admin/users/{user}/wallets` | All wallets for a user |
| GET | `/api/v1/admin/wallet-addresses` | List deposit addresses |
| POST | `/api/v1/admin/wallet-addresses` | Create deposit address |
| PATCH | `/api/v1/admin/wallet-addresses/{walletAddress}` | Update deposit address |
| POST | `/api/v1/admin/wallet-addresses/{walletAddress}/toggle-active` | Toggle active |
| DELETE | `/api/v1/admin/wallet-addresses/{walletAddress}` | Delete (or deactivate if used) |
| GET/POST | `/api/v1/admin/deposit-requests/...` | List/confirm/reject deposits |
| GET/POST | `/api/v1/admin/withdraw-requests/...` | List/approve/process/complete/reject withdrawals |

### What is missing

- No user-facing **transfer endpoint** (wallet-to-wallet within platform).
- No user-facing **hold/reserved balance endpoint** — `WalletResource` does not include `available` balance.
- No real-time balance that accounts for holds — user sees `wallets.balance` raw.

---

## 4. Deposit Flow

### Crypto blockchain deposit

**Files:** `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Jobs/RecordBlockchainDeposit.php`

This flow is for **exchange orders** only (buy/sell crypto swaps), **not** for wallet top-up deposits. The Tatum webhook (`POST /api/v1/webhooks/tatum/{network}`) looks up an `Order` by `deposit_address` and drives the order state machine (`markDepositDetected`, `markDepositConfirmed`). **It does not credit any user wallet.** Wallet crediting from blockchain deposits is not implemented.

### Fiat/manual deposit (wallet top-up)

**Files:** `app/Http/Controllers/Api/WalletFundingController.php`, `app/Http/Controllers/Api/Admin/DepositRequestController.php`

1. User calls `POST /api/v1/funding/deposit` → creates a `DepositRequest` row with `status = pending`. **No wallet mutation at this point.**
2. User optionally uploads a proof document.
3. Admin calls `POST /api/v1/admin/deposit-requests/{id}/confirm` → `DepositRequestController::confirm()`:
   - Locks `deposit_requests` row (line 56), re-checks `status === 'pending'`.
   - Calls `Wallet::firstOrCreate()` for the user.
   - Calls `WalletLedgerService::credit()` with `type = 'deposit'`, `refType = 'deposit_request'`.
   - Updates `deposit_requests.status = 'confirmed'`.

**Credit timing:** wallet is credited only when an admin manually confirms. There is no automatic credit from blockchain detection for wallet balances.

### What is missing

- No automatic wallet credit from blockchain (crypto) deposits directly into a user wallet balance.
- No fiat payment gateway integration (e.g. Stripe, PayPal) that auto-credits on webhook.
- No "pending" staging of balance — `pending_balance` column always stays 0; a pending deposit is not reflected in the user's balance at all until admin confirms.

---

## 5. Withdrawal Flow

### User submission

**File:** `app/Http/Controllers/Api/WalletWithdrawalController.php::submitWithdrawal()` (line 100–202)

1. Validates amount + currency limits, calculates fees.
2. Checks `wallet.balance >= amount` (line 185) — optimistic balance check without locking.
3. Creates `WithdrawRequest` row with `status = pending`.
4. Writes an outbox event `withdrawal.submitted`.
5. **Does not debit the wallet.** The user's balance is NOT touched at submission time.

### Admin approval

**File:** `app/Http/Controllers/Api/Admin/WithdrawRequestController.php::approve()` (line 100–162)

1. Locks the `withdraw_requests` row; re-checks `status === 'pending'`.
2. Locks the user's `wallets` row.
3. Re-checks `wallet.balance >= amount`.
4. Calls `WalletLedgerService::debit()` — balance is debited here (at approval, not at submission).
5. Sets `status = approved`, writes `withdrawal.approved` outbox event.

### Manual payout execution

**File:** `app/Http/Controllers/Api/Admin/WithdrawRequestController.php::complete()` (line 183–215)

Admin manually enters a `transaction_hash` and sets `status = completed`. **There is no automatic payout** — the platform does not call any crypto/fiat provider API to send funds. The admin is expected to send funds off-system and then enter the tx hash.

### Critical gap: balance not frozen at submission

Between `submitWithdrawal()` and `approve()`, the user's `wallets.balance` is not locked or reduced. A user can submit multiple withdrawal requests, each of which will pass the `balance >= amount` check at submission time, as long as they overlap before any admin approves them. The debit only happens at approval, where a re-check occurs — but **concurrent approvals of overlapping requests are not fully protected** because the balance check at approval (line 126) uses `bccomp` on the fetched locked wallet row, which does work correctly per-approval but there is a window for over-approval if two approvals run simultaneously on requests that individually fit within the balance.

---

## 6. Wallet Holds — FE-M04 HoldService

**Files:** `app/Services/Fintech/HoldService.php`, `app/Models/WalletHold.php`, `app/Services/Fintech/WalletBalanceReader.php`

### Status: **SHADOW-ONLY — NOT WIRED TO ANY LIVE FLOW**

The `HoldService` is complete and production-quality code:
- `reserve()` — place a hold (line 93 in HoldService.php)
- `partialSettle()` — partially consume a hold (line 161)
- `fullSettle()` — fully consume a hold (line 212)
- `release()` — return reserved funds to available (line 253)
- `expire()` — expire a timed hold (line 299)

All methods are gated by `config('fintech.wallet.holds_enabled', false)` (`config/fintech.php` line 68). That config value defaults to `false` and is not set in any `.env` shown.

The `WalletBalanceReader` correctly computes `available = total - reserved` (reading from `ledger_postings` when `FINTECH_LEDGER_ENABLED=true`, else from `wallets.balance`), but no live controller or job calls it.

**No live flow calls `HoldService::reserve()`** at withdrawal submission, exchange placement, or any other point. This is explicitly stated in comments:

> `app/Services/Fintech/HoldService.php` class docblock: "SHADOW-ONLY: all code paths that create or mutate holds are guarded by `config('fintech.wallet.holds_enabled', false)`."

The `WalletWithdrawalController::submitWithdrawal()` does not import or call `HoldService` (confirmed by grep — zero matches for `HoldService` in that file).

### What would need to happen to activate

1. Set `FINTECH_WALLET_HOLDS_ENABLED=true`.
2. Wire `HoldService::reserve()` into `WalletWithdrawalController::submitWithdrawal()` (and any other consumer of balance — exchange, transfer, etc.).
3. Update `WalletResource` to expose `available` from `WalletBalanceReader`.

---

## 7. Wallet Balance Calculation

**Source of truth is `wallets.balance` column.**

`WalletController::show()` (`app/Http/Controllers/Api/WalletController.php` lines 15–34) loads the `Wallet` model and passes it to `WalletResource`, which returns `$this->balance` directly — a column read.

`WalletBalanceReader` can compute from `ledger_postings` when `FINTECH_LEDGER_ENABLED=true` (`config/fintech.php` line 93), but that flag defaults to `false`. When false, `WalletBalanceReader::computeTotal()` falls back to `wallets.balance` as well (`app/Services/Fintech/WalletBalanceReader.php` lines 102–109).

The `ReconciliationService` (`app/Services/ReconciliationService.php` lines 120–145) cross-checks `wallets.balance` vs `SUM(wallet_transactions.amount)` — so reconciliation relies on `WalletLedgerService::record()` having correctly maintained the running total. This is the right design for the current state.

**Summary:** balance = `wallets.balance` column, maintained by `WalletLedgerService::record()`. The FE-M02 ledger-authoritative path exists in code but is off. No computed-from-ledger balance is exposed to users.

---

## 8. Missing Pieces for a Production Wallet System

| # | Missing Piece | Severity | Notes |
|---|---|---|---|
| 1 | **Automatic wallet debit at withdrawal submission (not at admin approval)** | Critical | Currently users can submit overlapping withdrawals. Balance must be reserved at submission time. HoldService is built for this but not wired. |
| 2 | **Internal wallet-to-wallet transfer** | High | No `WalletLedgerService::transfer()` method. No transfer endpoint. Users cannot move funds between wallets. |
| 3 | **Automatic provider payout for withdrawals** | High | Admin must manually send funds and enter tx hash. No programmatic payout integration. |
| 4 | **Automatic wallet credit from blockchain deposits** | High | Tatum webhook only drives exchange orders. Direct wallet top-ups require admin confirmation. |
| 5 | **HoldService wired to live flows** | High | FE-M04 is shadow-only. `fintech.wallet.holds_enabled` must be enabled and consumers (withdrawal, exchange) must call `reserve()`. |
| 6 | **`available_balance` exposed to user** | Medium | `WalletResource` returns `balance`, not `available`. Once holds are live, users need to see the difference. |
| 7 | **`pending_balance` and `frozen_balance` columns never written** | Medium | These columns exist and are cast in the model but are always 0. They should either be removed or used (for pending deposits and frozen funds respectively). |
| 8 | **Fee deduction ledger account** | Medium | No explicit `feeDeduct()` on `WalletLedgerService`. Fees are approximated by `debit(type='fee')`. The `fee_revenue` ledger account is defined but not auto-posted for wallet operations. |
| 9 | **Double-entry ledger enabled** | Medium | `FINTECH_LEDGER_ENABLED` defaults false. `WalletLedgerService` posts journal entries optionally; failures are silent (`app/Services/WalletLedgerService.php` lines 65–83). |
| 10 | **Fiat payment gateway auto-deposit** | Low-Med | No PayPal/Stripe/etc. webhook that auto-credits wallet. Only manual deposit requests exist. |
| 11 | **`WalletLedgerService` LedgerService injection** | Low | The constructor accepts `?LedgerService` (nullable). NEEDS_VERIFICATION: confirm the DI container injects it in production or the double-entry bridge silently does nothing. |
| 12 | **Withdrawal submission-to-approval race window** | Medium | Two simultaneous approvals of requests that individually pass the balance check could over-debit. The lock is per-approval, but there is no "total pending" check against all outstanding `pending` withdraw requests. |

---

## Conclusions and Recommendations

### Conclusion

The wallet backend is **functional for the basic manual use case**: an admin-moderated deposit/withdrawal system with a correctly implemented ledger service. It is **not production-ready** for a self-service or automated exchange wallet because holds are absent from live flows, withdrawals are not locked at submission, there is no automated payout, and the double-entry ledger is off.

### Top Recommendations (in priority order)

1. **Enable HoldService for withdrawals now** (before any volume growth).  
   Change `WalletWithdrawalController::submitWithdrawal()` to call `HoldService::reserve()` with `PURPOSE_WITHDRAWAL` after the balance check. Set `FINTECH_WALLET_HOLDS_ENABLED=true`. This eliminates the race window and the balance-not-reserved gap in one step.

2. **Expose `available_balance` from `WalletBalanceReader` in `WalletResource`**.  
   Once holds are live, `balance` and `available` will diverge. The API must return both.

3. **Decide on `frozen_balance` and `pending_balance`**.  
   Either repurpose them (write `pending_balance` when a deposit request is submitted; write `frozen_balance` when a hold is placed) or remove them from the schema. Currently they create false impressions in the API response.

4. **Implement automatic provider payout**.  
   The order system already has `VerifyPayout` and `BlockchainPayout` for exchange orders. A similar pattern should be applied to `WithdrawRequest` so the platform can programmatically dispatch withdrawals to a custody provider rather than requiring manual admin action.

5. **Add `WalletLedgerService::transfer()` method** for internal transfers.  
   Pattern: debit source wallet, credit destination wallet, in a single DB transaction, with matching journal entries (two legs: DR source customer_asset, CR destination customer_asset).

6. **Verify `LedgerService` DI injection**.  
   Confirm `WalletLedgerService` is bound in the service container with a real `LedgerService` instance so the double-entry bridge is not silently inactive. NEEDS_VERIFICATION: check `app/Providers/AppServiceProvider.php`.

7. **Enable `FINTECH_LEDGER_ENABLED`** after verification. The schema, service, and reconciliation job are all ready. The only barrier is the feature flag and the owner/accountant sign-off documented in `config/fintech.php`.
