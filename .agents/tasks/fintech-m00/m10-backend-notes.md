# FE-M10 Backend Implementation Notes

**Branch:** `fintechEngineeringIntegration`
**Committed:** `28e64a5`
**Step:** Backend endpoint implementation

---

## What Was Added

### Controllers (new files)

| File | Route(s) |
|---|---|
| `app/Http/Controllers/Admin/FinanceDashboardController.php` | `GET /api/v1/admin/finance/summary` |
| `app/Http/Controllers/Admin/LedgerBrowseController.php` | `GET /api/v1/admin/ledger/accounts`, `/accounts/{id}`, `/journals`, `/journals/{id}`, `/trial-balance` |
| `app/Http/Controllers/Admin/WalletHoldsController.php` | `GET /api/v1/admin/wallets/{wallet}/holds`, `/wallets/{wallet}/transactions` |
| `app/Http/Controllers/Admin/GovernanceSummaryController.php` | `GET /api/v1/admin/governance/summary` |

### Routes (added to `routes/api.php`)

8 new routes registered inside the existing `admin` middleware group (`auth:sanctum` + `admin` + `throttle:admin`):

```
GET api/v1/admin/finance/summary
GET api/v1/admin/ledger/accounts
GET api/v1/admin/ledger/accounts/{id}
GET api/v1/admin/ledger/journals
GET api/v1/admin/ledger/journals/{id}
GET api/v1/admin/ledger/trial-balance
GET api/v1/admin/wallets/{wallet}/holds
GET api/v1/admin/wallets/{wallet}/transactions
GET api/v1/admin/governance/summary
```

### Feature Tests (new directory `tests/Feature/Admin/`)

| File | Tests |
|---|---|
| `FinanceSummaryTest.php` | 5 tests — auth check, all required keys, per-asset array structure, amounts are strings, no cross-asset summation |
| `LedgerTrialBalanceTest.php` | 7 tests — auth checks, paginated accounts list, paginated journals list, trial balance structure, string amounts, as_of_date filter |
| `WalletHoldsTest.php` | 6 tests — auth checks, paginated holds, active holds returned, state filter, paginated transactions |
| `GovernanceSummaryTest.php` | 6 tests — auth check, all keys present, integer counts, pending approvals count, permission changes count, emergency override count |

---

## Implementation Decisions

### Finance Summary (`/finance/summary`)
- Customer liabilities derived from `wallets.balance` per currency (Eloquent join, not `DB::table('wallets')` to satisfy the architecture guard `NoDirectBalanceUpdateTest`).
- Custody assets come from `ledger_accounts` where `account_type = 'platform_treasury'`.
- Reserved funds from `wallet_holds` in PENDING/RESERVED/PARTIALLY_SETTLED states.
- Fee revenue from ledger postings on `fee_revenue` accounts.
- Outstanding settlement from `exchange_requests` in pending/processing/confirmed states using `from_currency_id` (actual column name; `sell_currency_id` does not exist in the schema).
- All totals are decimal strings via `bcmath` or `number_format(..., 8, '.', '')`. No PHP float arithmetic on money.

### Ledger Browser (`/ledger/*`)
- Paginated lists return Laravel's native flat paginator JSON (not `{data, meta, links}` envelope) since no Eloquent Resource exists for these models. Tests assert `data`, `current_page`, `total`, `per_page`.
- Account detail includes `balance`, `held_amount`, `available_balance` computed from postings via existing `LedgerAccount::computeBalance()` / `computeAvailableBalance()`.
- Trial balance groups `ledger_postings` by `currencies.code`; accepts optional `as_of_date` query param.
- Journals filter by `date_from`, `date_to`, `asset_code`, `account_id`, `correlation_id`.

### Wallet Holds / Transactions (`/wallets/{wallet}/holds|transactions`)
- Both endpoints sit alongside the existing `WalletController` routes without conflict (more specific paths take priority).
- Holds endpoint shows all holds for a wallet by default; optional `state` query param for filtering.
- Amount fields cast as strings to avoid float precision loss.

### Governance Summary (`/governance/summary`)
- Counts from `approval_requests` and `permission_changes` tables.
- Pending = status in `PENDING` or `ESCALATED`.
- Emergency overrides: `emergency_override = true` within last 30 days.

---

## Skipped / Not Changed

- No migrations required — all endpoints are read-only and use existing tables.
- No existing endpoints modified.
- No Guest Exchange files touched.
- `.env.docker` not modified.
- No `M08` reconciliation path modified; it already exists at `/admin/reconciliation-engine/dashboard`.

---

## Test Results

```
Tests:    941 passed (6393 assertions), 1 skipped, 0 failed
Duration: ~562s
```

Baseline (from M09): 917 passed, 1 skipped, 0 failed.
Added: 24 new tests (all passing).
Regressions: none.

The 1 skipped test is `ProviderExecutionGuardTest` — pre-existing, awaiting governance activation.
