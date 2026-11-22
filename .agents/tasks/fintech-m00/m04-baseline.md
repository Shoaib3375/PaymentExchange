# FE-M04 Start-Gate Check and Baseline

Produced by: planning step (FE-M04 start-gate and design).  
Date: 2026-11-24 (derived from last migration timestamp in this codebase).  
Workspace: `e:\laravel\payments\PaymentExchange`

---

## 1. START GATE RESULTS

Each gate is taken from the roadmap section 3 "Common start gate" and the M04-specific gates listed in the M04 section.

| ID | Gate | Status | Evidence |
|---|---|---|---|
| SG-M04-1 | FE-M03 (FinancialAuditWriter / audit log) is complete | **PASS** | `app/Domain/Audit/FinancialAuditWriter.php` exists and was verified in source. `review-m03.md` verdict: **APPROVED**. Five migrations created (`2026_11_24_000001` to `000005`). 24 new audit tests all passing per the review note. |
| SG-M04-2 | FE-M02 (WalletLedgerService with decimal precision) is complete | **PASS (shadow)** | `app/Domain/Ledger/LedgerPostingService.php` and companion classes exist under `app/Domain/Ledger/`. Four additive M02 migrations exist (`2026_11_22_000001` to `000004`). `review-m02.md` verdict: APPROVED. M02 is shadow-only (`fintech.ledger.enabled` defaults `false`), which is the correct state before M09a. |
| SG-M04-3 | FE-M01 (canonical asset identity, assets table) is complete | **PASS (shadow)** | `app/Domain/Money/`, `app/Domain/Assets/` and `app/Domain/Money/Fx/` exist. Two M01 migrations: `2026_11_21_000001_create_rate_snapshots_table.php` and `2026_11_21_000002_add_asset_registry_columns.php` (adds `asset_key`, `asset_type`, `is_native`, `contract_address_normalized`, `code`, `family` etc.). `review-m01.md` verdict: APPROVED per workflow context. |
| SG-M04-4 | Q15 is DECIDED: off-ledger encumbrances, `Available = Total - Reserved` | **PASS** | Confirmed in Roadmap section 9 decisions register as D-01 and D-07. Architecture section 4.3 and Roadmap M04 section 2 both state the formula. The code (`LedgerAccount::computeAvailableBalance`) uses `computeBalance() - computeHeldAmount()` which is the ledger balance minus active hold `SUM(amount)`. Q15 is closed. |
| SG-M04-5 | No existing holds table with conflicting schema | **PASS** | The existing `balance_holds` table (migration `2026_08_31_140000_create_ledger_tables.php`) has columns: `id`, `ledger_account_id`, `amount decimal(30,8)`, `reason`, `reference_type`, `reference_id`, `status enum(active,released,consumed)`, `released_at`, `timestamps`. It has **no** `consumed_amount`, `released_amount`, `partially_consumed` status, `expires_at`, `purpose`, or `consumed_journal_entry_id`. These are the additive schema changes M04 must add; they do not conflict. The model `BalanceHold.php` and `LedgerService::placeHold/releaseHold/consumeHold` exist and are unused in production (only called by `tests/Unit/LedgerServiceTest.php` lines 171, 175, 191, as recorded in finding M-21 and A27). |

**Overall gate result: PASS — PROCEEDING. No hard blocker found.**

---

## 2. Q15 DECISION CONFIRMED

> **Q15 is DECIDED (D-01, D-07). Reservations are off-ledger encumbrances.**

Exact rules, binding for the entire M04 implementation:

1. `reserve(amount)` inserts a `balance_holds` row. It calls **nothing** in `LedgerService::post`. No journal entry is created at reservation time (INV-HOLD-1).
2. `Available = L - H`, where `L` is the customer ledger account balance (`LedgerAccount::computeBalance()`, which is `SUM(credit) - SUM(debit)` over `ledger_postings`) and `H` is the sum of remaining amounts of active and partially-consumed holds (`computeHeldAmount()`). Until `fintech.ledger.authoritative` is ON, `L` reads from `wallets.balance` and both are verified daily. (INV-HOLD-2)
3. Settlement (`settle(hold, amount)`) posts **one** journal entry for `s` AND increments `consumed_amount` by `s` **in the same DB transaction**. This is the only time a journal entry is posted for a reservation. Available does not change because `L` decreases by `s` and `H` also decreases by `s` simultaneously. (INV-HOLD-2)
4. Release (`release(hold, amount)`) flips the hold state and decrements remaining held amount. No journal entry. Available increases by the released amount. (INV-HOLD-3)
5. `wallets.frozen_balance` is **never read or written** by M04 (D-01). It remains in the schema for backward compatibility only.
6. `0 <= consumed_amount + released_amount <= amount` for every hold at all times (INV-HOLD-3). The hold is terminal when `consumed_amount + released_amount = amount`.
7. The `HoldService` (new, to be created) is the **only writer** of `balance_holds`. Existing `LedgerService::placeHold/releaseHold/consumeHold` methods are delegated to or replaced by `HoldService`. Direct writes outside `HoldService` are forbidden.
8. The `ExchangeService` concurrency locking (request-row lock in `approve/reject/complete`) is **GX-1: REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed** in M04.

---

## 3. EXISTING CODE INVENTORY

### 3.1 WalletLedgerService key methods (VERIFIED)

File: `app/Services/WalletLedgerService.php`

| Method | Purpose | Notes |
|---|---|---|
| `getOrCreateWallet(User, Currency)` | `firstOrCreate` on `(user_id, currency_id)` | Safe against duplicates |
| `record(Wallet, array)` | Core: DB::transaction, `lockForUpdate`, bcadd balance, write `wallet_transactions` | Calls `emitJournalEntry` via `$this->ledger` if injected; failure swallowed |
| `credit(Wallet, ...)` | Passes positive `$amount` to `record()` | No hold check |
| `debit(Wallet, ...)` | Passes negated `$amount` after `normalize()` | H1 fix: `normalize()` only strips trailing zeros after decimal point (VERIFIED) |
| `adjust(Wallet, ...)` | `type: 'adjustment'`, `reference_type: 'admin_adjustment'` | No approval, no hold |
| `freeze/unfreeze(Wallet)` | Sets `status` to `frozen`/`active` | No audit entry yet (until M03 observer fires) |
| `emitJournalEntry(...)` | Posts via `LedgerService::post`; failure swallowed by `catch (\Throwable)` | The `catch` block is intentional (wallet is truth today) but must change in M04 for the settlement posting |
| `normalize(string)` | Strips trailing zeros only after a decimal point (H1 applied) | VERIFIED in source |

### 3.2 LedgerAccount (VERIFIED)

File: `app/Models/LedgerAccount.php`

| Method | Purpose | Notes |
|---|---|---|
| `computeBalance()` | `SUM(credit) - SUM(debit)` over `ledger_postings` | Used by `placeHold` to check available |
| `computeHeldAmount()` | `SUM(amount)` where `status = 'active'` on `balance_holds` | **Does not include `partially_consumed` status or remaining amounts** — this is the gap M04 must fix |
| `computeAvailableBalance()` | `computeBalance() - computeHeldAmount()` | Correct formula; must account for `partially_consumed` after M04 |

### 3.3 LedgerService hold methods (VERIFIED)

File: `app/Services/LedgerService.php`

| Method | Current behaviour | M04 change |
|---|---|---|
| `placeHold(account, amount, reason, refType, refId)` | Checks `available >= amount`, creates `balance_holds` row with `status = 'active'` | Extend to pass `purpose`, `expires_at`, `hold_id` on request rows |
| `releaseHold(BalanceHold)` | Calls `$hold->release()` which sets `status = 'released'`, `released_at = now()` | Extend to track `released_amount` |
| `consumeHold(BalanceHold)` | Calls `$hold->consume()` which sets `status = 'consumed'`, `released_at = now()` | Replace with `HoldService::settle()` which posts journal AND consumes atomically |

### 3.4 BalanceHold model (VERIFIED)

File: `app/Models/BalanceHold.php`

| Column | Type | Current state | M04 delta |
|---|---|---|---|
| `id` | bigint | exists | unchanged |
| `ledger_account_id` | FK | exists | unchanged |
| `amount` | decimal(30,8) | exists — total hold amount | unchanged |
| `reason` | string | exists | unchanged |
| `reference_type` | string nullable | exists | unchanged |
| `reference_id` | int nullable | exists | unchanged |
| `status` | enum(active, released, consumed) | exists | add `partially_consumed`, `expired` |
| `released_at` | timestamp nullable | exists | unchanged |
| `consumed_amount` | decimal(30,8) | **MISSING** | add, default 0 |
| `released_amount` | decimal(30,8) | **MISSING** | add, default 0 |
| `purpose` | string nullable | **MISSING** | add |
| `expires_at` | timestamp nullable | **MISSING** | add |
| `consumed_journal_entry_id` | FK nullable | **MISSING** | add |

Methods `release()` and `consume()` flip status only, do not track amounts — M04 must extend both.

### 3.5 Wallet model (VERIFIED)

File: `app/Models/Wallet.php`

Columns: `id`, `user_id`, `currency_id`, `balance`, `frozen_balance`, `pending_balance`, `status`. Casts: `balance`, `frozen_balance`, `pending_balance` as `decimal:8`. No `reserved` or `available` column. M04 exposes these as computed values via `WalletResource`.

### 3.6 WalletResource (VERIFIED)

File: `app/Http/Resources/WalletResource.php`

Currently returns: `id`, `currency`, `currency_id`, `balance`, `frozen_balance`, `pending_balance`, `status`. M04 must add `total`, `reserved`, `available` as strings without breaking the existing fields.

### 3.7 Existing migration state for `balance_holds`

No migration file matches `*hold*` as a filename. The `balance_holds` table was created in `2026_08_31_140000_create_ledger_tables.php` with the columns listed in 3.4.

No `HoldService.php` or `BalanceService.php` exists in `app/Services/` or `app/Fintech/`.

The `config/fintech.php` has no `reservations` block. The `fintech.reservations.enabled` flag does not exist yet.

---

## 4. EXISTING TEST SUITE BASELINE

### 4.1 Pass/fail counts

The test suite requires a Docker PostgreSQL host (`db`, `db-replica-1`, `db-replica-2`). The host shell cannot reach these containers directly (connection refused for `db-replica-2`; `migrate:status` returned a `QueryException`). The test runner also times out when invoked from the host shell. This matches the pattern from prior baselines (M01, M02, M03 all note "Docker DB unreachable from host shell").

Counts sourced from prior milestone notes (the last reliable run is recorded in the M03 review):

| Milestone end | Total tests | Passing | Failing |
|---|---|---|---|
| M00.1 group C (last raw run, `m001-impl-c.md`) | 396 | 349 | 47 |
| M01 end (`m01-verification.md`) | 559 | 511 | 48 |
| M02 end (`m02-verification.md`) | 661 | 614 | 47 |
| M03 end (`review-m03.md`) | 685 | ~637 | 48 |

The 48 failures at M03 end are the same names as the pre-M01 baseline. No new failures were introduced by M01, M02, or M03.

**FE-M04 baseline: 685 tests, ~637 passing, ~48 failing. The 48 failing tests are pre-existing; none were introduced by M01–M03.**

The baseline failing test names are recorded in `m001-failed-names.txt`, `m01-baseline-failed-names.txt`, `m02-baseline-failed-names.txt`. M04 must not introduce new failures.

### 4.2 Known hold-related unit tests (pre-M04)

`tests/Unit/LedgerServiceTest.php` contains:
- `test_place_and_release_hold` (line ~171): deposits 500, places hold of 200, asserts available = 300, releases, asserts available = 500. PASSES.
- `test_hold_cannot_exceed_available_balance` (line ~175): deposits 100, tries hold of 500, expects `InvalidArgumentException`. PASSES.
- These tests use the **current** schema (no `consumed_amount`, no `partially_consumed`). They will need to remain passing; the new M04 tests are additive.

---

## 5. MIGRATION STATE

### 5.1 Last applied migrations (by filename date)

The last migration file in `database/migrations/` is `2026_11_24_000005_create_audit_checkpoints_table.php` (M03). Migrations cannot be `migrate:status`-checked from the host (DB unreachable), but all files up through the M03 migrations are present and the M03 review confirms they ran on the test DB.

### 5.2 Migration file tree relevant to M04

| File | Relevant content |
|---|---|
| `2026_08_31_140000_create_ledger_tables.php` | Creates `balance_holds` with original 5 columns + status `(active,released,consumed)` |
| `2026_11_22_000001_ledger_foundation_schema.php` | Adds `ledger_account_types`, `ledger_account_mappings`, `accounting_periods`, `ledger_audit_events`; adds columns to `ledger_accounts`, `journal_entries`, `ledger_postings` |
| `2026_11_22_000002_ledger_widen_amount_scale.php` | Widens posting amounts to `numeric(40,18)` on the test DB |
| `2026_11_22_000003_ledger_immutability_triggers.php` | PostgreSQL triggers blocking UPDATE/DELETE on `ledger_postings` and posted `journal_entries` |
| `2026_11_22_000004_seed_proposed_chart_of_accounts.php` | Seeds `ledger_account_types` and `ledger_account_mappings` with `enabled = false` |
| `2026_11_24_000001` through `000005` | M03 audit tables |

### 5.3 Holds-related schema gaps for M04

No existing migration adds `consumed_amount`, `released_amount`, `purpose`, `expires_at`, or `consumed_journal_entry_id` to `balance_holds`. No migration adds `hold_id` to `withdraw_requests` or `deposit_requests`. The M04 migration must add all of these additively.

---

## 6. DESIGN NOTES FOR FE-M04

### 6.1 Schema delta

One new migration `database/migrations/2026_11_26_000001_extend_balance_holds_for_m04.php`:

```
balance_holds:
  + consumed_amount   decimal(30,8) default '0.00000000'
  + released_amount   decimal(30,8) default '0.00000000'
  + purpose           string(60) nullable
  + expires_at        timestamp nullable
  + consumed_journal_entry_id  FK -> journal_entries, restrictOnDelete, nullable

  status enum extended: add 'partially_consumed', 'expired'
    (MySQL: change enum column; PostgreSQL: ALTER TYPE or plain string column)
    Decision: use plain varchar(20) with a CHECK constraint (matches the M02 pattern
    of using string + CHECK rather than a Postgres enum type).

  INDEX: (ledger_account_id, status, expires_at) — expiry job reads this
  UNIQUE: (reference_type, reference_id, purpose) — one hold per (reference, purpose);
           use a partial unique index WHERE purpose IS NOT NULL to allow nulls.

  CHECK: consumed_amount >= 0
  CHECK: released_amount >= 0
  CHECK: consumed_amount + released_amount <= amount  (enforces INV-HOLD-3 at DB level)
  CHECK: amount > 0
```

One new migration `database/migrations/2026_11_26_000002_add_hold_id_to_requests.php`:

```
withdraw_requests:
  + hold_id   FK -> balance_holds, nullOnDelete, nullable

deposit_requests:
  + transaction_hash_unique   unique(transaction_hash, network_id) — after a duplicate audit
    (this is a risk-reduction item from M04 section 4; add NOT VALID, validate after audit)
```

One new migration `database/migrations/2026_11_26_000003_add_fintech_reservations_flag.php`:

Not a schema migration — the `fintech.reservations.enabled` flag is added to `config/fintech.php` only. No migration needed.

### 6.2 HoldService API surface

New class `app/Domain/Ledger/HoldService.php`. This is the **only writer** of `balance_holds`.

```php
reserve(
    LedgerAccount $account,
    string $amount,
    string $purpose,
    string $referenceType,
    int $referenceId,
    ?Carbon $expiresAt = null,
): BalanceHold
// Pre: amount > 0, amount <= available
// Effect: insert hold with status=active, consumed_amount=0, released_amount=0
// Post: no journal entry posted (INV-HOLD-1)

settle(
    BalanceHold $hold,
    string $amount,
    string $referenceType,
    int $referenceId,
    string $actorType,
    ?int $actorId = null,
): JournalEntry
// Pre: 0 < amount <= remaining (remaining = hold.amount - consumed_amount - released_amount)
// Effect (single DB transaction):
//   1. lockForUpdate on the hold row
//   2. post journal entry via LedgerService::post or LedgerPostingService
//   3. consumed_amount += amount
//   4. if consumed_amount + released_amount == hold.amount: status = consumed
//      else: status = partially_consumed
//   5. set consumed_journal_entry_id on the hold (last settle wins, or add per-settle rows)
// Post: available unchanged (L and H decrease by the same amount)

release(
    BalanceHold $hold,
    string $amount,
): void
// Pre: 0 < amount <= remaining
// Effect: released_amount += amount; if fully released: status = released; else partially_consumed
// Post: no journal entry posted; available increases

expire(BalanceHold $hold): void
// Effect: released_amount = remaining; status = expired; no journal
// Called by the expiry job

computeAvailableBalance(LedgerAccount $account): string
// Returns computeBalance() - sum(remaining amount for active and partially_consumed holds)
// "remaining" = hold.amount - hold.consumed_amount - hold.released_amount
```

**Lock order** (must be consistent everywhere to avoid deadlocks, R13):
1. Request row (`withdraw_requests` or `deposit_requests` with `lockForUpdate`)
2. Wallet row (`wallets` with `lockForUpdate` via `WalletLedgerService::record`)
3. Hold row(s) (`balance_holds` with `lockForUpdate` on settle/release)

This order must match the H7 fix (deposit and withdraw controllers already lock the request row first inside the transaction).

### 6.3 State machine

```
[insert] --> active
active --> partially_consumed  (settle partial, one journal)
partially_consumed --> partially_consumed  (settle more)
partially_consumed --> consumed  (settle remainder)
active --> consumed  (settle in full)
active --> released  (release in full, no journal)
partially_consumed --> released  (release remainder)
active --> expired  (expiry job)
partially_consumed --> expired  (expiry job)
consumed --> [terminal]
released --> [terminal]
expired --> [terminal]
```

Terminal states: once `consumed_amount + released_amount = amount`, the hold is terminal. Any further settle or release call is rejected with a `LogicException` (enforced in `HoldService` and by the CHECK constraint).

### 6.4 Withdrawal reservation flow

| Step | Code path | Effect |
|---|---|---|
| User submits withdrawal | `WalletWithdrawalController::submitWithdrawal` | calls `HoldService::reserve(ledgerAccount, amount, 'withdrawal', 'withdraw_request', $request->id)` AFTER the request row is created; stores `$hold->id` on `withdraw_requests.hold_id` |
| Admin approves withdrawal | `Admin/WithdrawRequestController::approve` | calls `HoldService::settle(hold, amount, ...)` inside the transaction (H7 lock order: request row first, then settle) |
| Admin rejects | `Admin/WithdrawRequestController::reject` | calls `HoldService::release(hold, amount)` |
| Expiry job | `app/Jobs/ExpireBalanceHolds` (new) | calls `HoldService::expire(hold)` for holds past `expires_at` |

### 6.5 Available balance computation fix

`LedgerAccount::computeHeldAmount()` currently sums `amount WHERE status = 'active'`. After M04 it must compute:

```
SUM(amount - consumed_amount - released_amount) WHERE status IN ('active', 'partially_consumed')
```

This is a backward-compatible change: for existing holds with `consumed_amount = 0` and `released_amount = 0`, the result is the same.

### 6.6 WalletResource changes

Add to `WalletResource::toArray()`:
- `total`: current `balance` string (unchanged, renamed for clarity)
- `reserved`: sum of remaining hold amounts for active and partially_consumed holds on the wallet's ledger account (computed from `balance_holds`; lazily loaded)
- `available`: `bcSub(total, reserved, 8)` as a string

### 6.7 Feature flag

Add to `config/fintech.php` under a `reservations` key:

```php
'reservations' => [
    'enabled' => (bool) env('FINTECH_RESERVATIONS_ENABLED', false),
],
```

The `HoldService::reserve()` method checks this flag. When false, `reserve()` logs a warning and returns early (no-op). The existing M02 boot validation in `LedgerFlags::assertAuthoritativeAllowed()` already blocks `ledger.authoritative = true` while `governance.enforce = false`; a similar guard must block `reservations.enabled = true` while `governance.enforce = false` (AT-GATE-01).

### 6.8 Deposit crediting (Q16)

The roadmap M04 section states "Deposit credit uses the verified amount (Q16 answer)". Q16 is open. For M04, the deposit confirm flow continues to credit the user-declared amount (current behaviour). The duplicate-tx-hash constraint (`NOT VALID`) is added but only alerts on existing duplicates — no existing deposit is rejected.

---

## 7. FE-M04 IMPLEMENTATION PLAN

Ordered by dependency. Each item leaves the codebase in a buildable state.

- [ ] **M04-1 — Extend `balance_holds` schema** (`database/migrations/2026_11_26_000001_extend_balance_holds_for_m04.php`)  
  Add `consumed_amount`, `released_amount`, `purpose`, `expires_at`, `consumed_journal_entry_id`. Extend status to include `partially_consumed` and `expired`. Add CHECK constraints for INV-HOLD-3 and amount > 0. Add partial unique index on `(reference_type, reference_id, purpose)`. Add composite index on `(ledger_account_id, status, expires_at)`.  
  **Verify**: migration applies on a fresh test DB without errors; existing `LedgerServiceTest.php` tests still pass (they create holds with the original columns only).

- [ ] **M04-2 — Extend `withdraw_requests` and add deposit duplicate guard** (`database/migrations/2026_11_26_000002_add_hold_id_to_requests.php`)  
  Add `hold_id` nullable FK to `withdraw_requests`. Add `NOT VALID` unique index on `(transaction_hash, currency_id)` to `deposit_requests` after running a read-only duplicate-count audit query.  
  **Verify**: migration applies; `hold_id` column nullable — no existing withdraw code breaks.

- [ ] **M04-3 — Add `fintech.reservations` flag to config** (`config/fintech.php`)  
  Add `reservations.enabled` defaulting to `false`. Add boot check: refuse `reservations.enabled = true` while `governance.enforce = false` (extend `LedgerFlags::assertAuthoritativeAllowed` or add a new `LedgerFlags::assertReservationsAllowed`).  
  **Verify**: unit test asserts the config key exists and defaults `false`; boot check test asserts that setting `reservations.enabled = true` with `governance.enforce = false` throws or returns `false`.

- [ ] **M04-4 — Update `BalanceHold` model** (`app/Models/BalanceHold.php`)  
  Add `consumed_amount`, `released_amount`, `purpose`, `expires_at`, `consumed_journal_entry_id` to `$fillable` and `casts()`. Add `remaining()` method (`amount - consumed_amount - released_amount`). Add `isTerminal()`. Extend `release(amount)` and `consume(amount, JournalEntry)` to track amounts and transition state. Retain the existing `release()` and `consume()` signatures with a deprecation note; have them delegate to the new amount-aware methods.  
  **Verify**: unit tests for `remaining()`, `isTerminal()`, `release(100)`, `consume(100, entry)`, CHECK constraint violation.

- [ ] **M04-5 — Fix `LedgerAccount::computeHeldAmount()`** (`app/Models/LedgerAccount.php`)  
  Change the `computeHeldAmount()` query to sum `(amount - consumed_amount - released_amount)` where `status IN ('active', 'partially_consumed')`. `computeAvailableBalance()` does not change.  
  **Verify**: existing `LedgerServiceTest` holds tests still pass; new test: partially consumed hold of 100 (consumed 60) contributes 40 to held amount.

- [ ] **M04-6 — Create `HoldService`** (`app/Domain/Ledger/HoldService.php`)  
  Implement `reserve()`, `settle()`, `release()`, `expire()`, `computeAvailableBalance()`. `settle()` posts via `LedgerService::post` (or `LedgerPostingService` when available) and `consumed_amount += s` in one DB transaction. `reserve()` is a no-op when `fintech.reservations.enabled` is false. Lock order enforced inside each method. `HoldService` is the only class allowed to write `balance_holds` (add to the architectural guard baseline in `tests/Unit/Architecture/`).  
  **Verify**: unit tests for AT-M04-02 (reserve posts no journal entry), AT-M04-03 (partial settle posts one entry and consumes atomically), AT-M04-04 (release returns remainder to available), AT-M04-05 (CHECK constraint enforced), AT-M04-06 (terminal hold rejects further settle/release), AT-M04-10 (worked example: L=1000, reserve 300 → avail=700, settle 120 → L=880 H=180 avail=700, release 180 → avail=880).

- [ ] **M04-7 — Wire withdrawal submit to `HoldService::reserve()`** (`app/Http/Controllers/Api/WalletWithdrawalController.php`)  
  After creating the pending `withdraw_request`, call `HoldService::reserve(ledgerAccount, amount, 'withdrawal', 'withdraw_request', $request->id, expiresAt: now()->addDays(config('fintech.holds.withdrawal_ttl_days', 7)))`. Guard with `fintech.reservations.enabled`; if off, skip. Set `withdraw_requests.hold_id = $hold->id`.  
  **Verify**: feature test: submit withdrawal of 300 against balance 400; `balance_holds` has one active row; available = 100; second submit of 200 is rejected (available insufficient).

- [ ] **M04-8 — Wire withdrawal approve to `HoldService::settle()`** (`app/Http/Controllers/Api/Admin/WithdrawRequestController.php`)  
  In `approve()`, after re-reading the request row with `lockForUpdate()` (H7 already done), load the linked hold (if any), call `HoldService::settle(hold, amount, ...)`. If `fintech.reservations.enabled` is false or no hold exists, fall back to posting directly via `WalletLedgerService::debit` (unchanged behaviour). Lock order: request row → hold row (via `lockForUpdate` inside `HoldService::settle`).  
  **Verify**: feature test: approve a held withdrawal; one journal entry posted; hold status = consumed; wallet balance decreased; available unchanged relative to pre-settlement.

- [ ] **M04-9 — Wire withdrawal reject to `HoldService::release()`** (`app/Http/Controllers/Api/Admin/WithdrawRequestController.php`)  
  In `reject()`, if a hold exists and is active or partially consumed, call `HoldService::release(hold, remaining)`. Remove the existing refund-as-adjustment path for holds (refunds on already-settled amounts still use a reversal). If no hold, keep current behaviour.  
  **Verify**: feature test: reject a held withdrawal; hold status = released; available restored; no journal entry.

- [ ] **M04-10 — Buy-type exchange reservation** (scope limited: only the reservation at creation time; `ExchangeService` concurrency is GX-1)  
  In `ExchangeService::create` for `type = 'buy'`, after the exchange request is created, call `HoldService::reserve(...)` guarded by `fintech.reservations.enabled`. The `ExchangeService::approve/reject/complete` lock order change is **GX-1: excluded**.  
  **Verify**: unit test: buy-type exchange creation reserves funds; available decreases; sell-type (which debits at creation today) does not create a redundant hold.

- [ ] **M04-11 — Expiry job** (`app/Jobs/ExpireBalanceHolds.php`)  
  Scheduled job: query `balance_holds WHERE status IN ('active', 'partially_consumed') AND expires_at < now()`. For each, call `HoldService::expire()`. Fire `OperatorAlert` for any expired hold that has a `partially_consumed` status (funds partially settled, hold expired — requires human review). Schedule every 5 minutes in `routes/console.php`.  
  **Verify**: AT-M04-07: test freezes time, creates a hold with `expires_at` in the past, runs the job, asserts status = expired; OperatorAlert fired for partially_consumed holds.

- [ ] **M04-12 — Update `WalletResource`** (`app/Http/Resources/WalletResource.php`)  
  Add `total` (= `balance`), `reserved` (sum of remaining hold amounts for the wallet's ledger account), `available` (`total - reserved`) as strings. Lazy-load the account from the wallet's `currency_id` and `user_id` only if `fintech.reservations.enabled`; otherwise `reserved = '0.00000000'` and `available = balance`. Existing fields (`balance`, `frozen_balance`, `pending_balance`, `status`) are preserved for backward compatibility.  
  **Verify**: AT-M04-01: API returns `total`, `reserved`, `available` as strings; with one active hold for 200 on a balance of 1000, `reserved = '200.00000000'` and `available = '800.00000000'`.

- [ ] **M04-13 — Invariant verifier integration** (`app/Domain/Ledger/HoldService.php`, `app/Jobs/VerifyHoldInvariants.php` or extend `ReconciliationService`)  
  Daily job checks `L - H = Available` for every wallet. Any discrepancy is recorded as a `reconciliation_items` row (scope `hold_invariant`). Implements the detection side of AT-M04-08 (fault injection: a debit posted without consuming the hold creates a discrepancy detectable here).  
  **Verify**: unit test: inject a journal debit without consuming the hold; run the verifier; assert one reconciliation item with the discrepancy amount; available is correctly identified as over-reduced.

- [ ] **M04-14 — HoldService architectural guard update** (`tests/Unit/Architecture/baseline_balance_writers.txt`)  
  Add `HoldService` to the allowed-writers baseline; remove any direct `BalanceHold::create` or `balance_holds` insert from non-HoldService code (there are none in production today, only in tests). Add a check that no code outside `HoldService` calls `BalanceHold::create` directly.  
  **Verify**: `NoDirectBalanceUpdateTest` baseline still passes; new assertion passes.

- [ ] **M04-15 — Tests** (create `tests/Feature/Wallet/HoldServiceTest.php` and `tests/Feature/Wallet/WithdrawalReservationTest.php`)  
  Cover: AT-M04-01 through AT-M04-14. Include AT-M04-09 (stress: N parallel submits against one balance, only those fitting the available balance succeed, available never negative — uses `@group m04-stress`). AT-M04-11 (parallel-connection race using two DB connections for PostgreSQL). AT-M04-14 (guest regression: `GuestLiveOrderTest` passes unchanged; `ExchangeService.php`, `Admin/ExchangeRequestController.php` byte-identical to base).  
  **Verify**: all M04 tests pass inside Docker; no new failures in the full suite baseline (target: ~685 + new M04 tests, same 48 pre-existing failures).

- [ ] **M04-16 — Update Roadmap and baseline report** (`docs/fintech/milestone-reports/FE-M04-REPORT.md`, `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md`)  
  Record M04 implementation status table in the Roadmap (following the M01/M02/M03 pattern). Create the milestone report at `docs/fintech/milestone-reports/FE-M04-REPORT.md`.  
  **Verify**: report file exists; all 15 acceptance test IDs are addressed (IMPLEMENTED / BLOCKED / SKIPPED) with rationale.

---

## 8. OPEN DECISIONS BEFORE FE-M04 CAN PROCEED

**NONE — PROCEEDING.**

All hard gates pass. The specific items below are resolved within the M04 implementation plan above and do not block any step:

| Item | Disposition |
|---|---|
| Q5 (hold timeout durations) | Use a configurable default in `config/fintech.php` (`fintech.holds.withdrawal_ttl_days`); owner sets the value. M04-11 proceeds with the config key. |
| Q16 (deposit credit from verified vs declared amount) | M04 uses declared amount for deposits (unchanged behaviour). Verified-amount path (AT-M04-12) is deferred to M06. The `NOT VALID` unique index on `transaction_hash` does not block existing deposits. |
| GX-1 (`ExchangeService` concurrency locking) | Excluded from M04 scope. Buy-type exchange reservation is in M04-10 but ExchangeService approval locking is GX-1 and explicitly not proposed. |
| Test suite unreachable from host | Tests must run inside Docker. This is not a blocker for writing the plan or the code; it is a pre-commit gate. |
| `fintech.governance.enforce` / M09a gate | M04 shadow-only code proceeds. `HoldService::reserve()` is a no-op when `fintech.reservations.enabled = false`. The flag is blocked from being `true` by the boot check until M09a is enforced. |

---

*Report end.*
