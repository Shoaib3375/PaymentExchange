# WALLET_RESERVATION.md — FE-M04 Hold System Reference

**Status:** SHADOW-ONLY. No live flow reads this code while `fintech.wallet.holds_enabled` is `false`.
**Date:** 2026-11-21
**Milestone:** FE-M04 — Wallet Reservation and Fund Management
**Production activation requires:** FE-M09a governance gate, project owner written approval, compliance/legal review, independent security review, QA sign-off.

---

## 1. Overview

FE-M04 implements an off-ledger encumbrance system (the "hold" system) that enables the platform to reserve funds in a customer wallet before an operation is committed (e.g., a withdrawal submission). This prevents double-spending during the window between submission and settlement without posting any ledger entries at reservation time.

**Scope:** Shadow-only. The entire feature is behind `config('fintech.wallet.holds_enabled', false)`. When the flag is `false`, `HoldService::reserve()` throws `HoldsDisabledException` and no hold is created or modified.

**Feature flag:** `FINTECH_WALLET_HOLDS_ENABLED=false` in `.env` (default). Enable only after FE-M09a governance gate passes.

---

## 2. Balance Model

### 2.1 Formula

```
Available = Total − Reserved

Where:
  Total    = wallets.balance (legacy source of truth when fintech.ledger.enabled = false)
           = SUM(credit − debit) over ledger_postings (when fintech.ledger.enabled = true)
  Reserved = SUM(amount − settled_amount) for all wallet_holds WHERE
             state IN ('PENDING', 'RESERVED', 'PARTIALLY_SETTLED')
             AND wallet_id = ? AND asset_id = ?
```

**All amounts are BCMath strings at scale 18. No float arithmetic is used anywhere in this system.**

### 2.2 Invariants

| ID | Statement | Enforcement |
|---|---|---|
| INV-HOLD-1 | `available >= 0` at all times | `WalletBalanceReader` flags `negative=true`; `WalletIntegrityCheckCommand` alerts |
| INV-HOLD-2 | `reserved == SUM(amount − settled_amount)` for all active holds | `WalletIntegrityCheckCommand` INV-HOLD-2 check |
| INV-HOLD-3 | Every mutated hold has an audit trail entry | `WalletIntegrityCheckCommand` INV-HOLD-3 check (requires `fintech.audit.enabled = true`) |

---

## 3. Q15 Decision

**Decision D-01, D-07 (decided, see FINTECH_IMPLEMENTATION_ROADMAP.md section 9):**

Reservations are off-ledger encumbrances.

- `reserve()` inserts a `wallet_holds` row. **No journal entry is posted.**
- `settle(s)` posts one journal entry AND increments `settled_amount` by `s` in the same DB transaction. `Available` does not change because `Total` decreases by `s` and `Reserved` decreases by `s` simultaneously.
- `release(r)` decrements remaining by `r`. No journal entry. `Available` increases by `r`.
- `wallets.frozen_balance` is **never read or written** by FE-M04 (D-01). It remains in schema for backward compatibility only.
- Double-reduction is prevented by the atomic settle transaction (journal post + consumed amount increment in one DB transaction).

---

## 4. Hold Lifecycle

### 4.1 State Machine (ASCII)

```
     ┌─────────────────────────────────────────────────────┐
     │                   HoldService.reserve()             │
     │                                                     │
     ▼                                                     │
  [INSERT]                                                 │
     │                                                     │
     ▼                                                     │
 ┌──────────┐    partialSettle(s)    ┌─────────────────┐   │
 │ RESERVED │──────────────────────▶│ PARTIALLY_SETTLED│   │
 │          │◀─── (additional       │                 │   │
 └──────────┘     partialSettle)    └────────┬────────┘   │
     │                                       │             │
     │ fullSettle()      fullSettle()        │             │
     ▼                   ▼                   ▼             │
 ┌──────────┐       ┌──────────┐       ┌──────────┐        │
 │ SETTLED  │       │ SETTLED  │       │ SETTLED  │        │
 │[terminal]│       │[terminal]│       │[terminal]│        │
 └──────────┘       └──────────┘       └──────────┘        │
                                                           │
     │ release()                 │ release()               │
     ▼                           ▼                         │
 ┌──────────┐               ┌──────────┐                   │
 │ RELEASED │               │ RELEASED │                   │
 │[terminal]│               │[terminal]│                   │
 └──────────┘               └──────────┘                   │
                                                           │
     │ expire()                                            │
     ▼                                                     │
 ┌──────────┐                                              │
 │ EXPIRED  │                                              │
 │[terminal]│                                              │
 └──────────┘                                              │
```

**PENDING** (pre-M04 state, reserved in legacy flows): also transitions to RELEASED or EXPIRED.

### 4.2 Valid Transitions

| From | To | Via | Journal posted? |
|---|---|---|---|
| PENDING | RESERVED | reserve() | No |
| PENDING | RELEASED | release() | No |
| PENDING | EXPIRED | expire() | No |
| RESERVED | PARTIALLY_SETTLED | partialSettle(s < remaining) | No (amount tracking only) |
| RESERVED | SETTLED | fullSettle() or partialSettle(s = remaining) | No (amount tracking only) |
| RESERVED | RELEASED | release() | No |
| RESERVED | EXPIRED | expire() | No |
| PARTIALLY_SETTLED | PARTIALLY_SETTLED | partialSettle(s < remaining) | No |
| PARTIALLY_SETTLED | SETTLED | fullSettle() or partialSettle(s = remaining) | No |
| PARTIALLY_SETTLED | RELEASED | release() | No |

**All terminal states (SETTLED, RELEASED, EXPIRED) are immutable.** Any attempt to transition from a terminal state throws `InvalidHoldTransitionException`.

---

## 5. HoldService API

**File:** `app/Services/Fintech/HoldService.php`

This is the **only writer** of wallet hold state, stored in `balance_holds` with `hold_kind = 'wallet'` since Phase 2B-1 (section 14; `wallet_holds` is deprecated). Direct `WalletHold::create()` or raw `DB::table('balance_holds')` writes outside `HoldService` are architecturally forbidden (enforced by `tests/Unit/Architecture/HoldSingleWriterTest`).

### 5.1 `reserve()`

```php
public function reserve(
    int     $walletId,
    int     $userId,
    int     $assetId,
    string  $amount,         // BCMath string, > 0, scale 18
    string  $purpose,        // WalletHold::PURPOSE_* constant
    string  $referenceType,  // 'withdraw_request' | 'order' | 'exchange_request' | ...
    string  $referenceId,    // Source entity id
    ?Carbon $expiresAt,      // Null = no expiry (MANUAL purpose only)
    int     $actorId,        // Acting user id; 0 = system
    array   $metadata = [],
): WalletHold
```

**Throws:**
- `HoldsDisabledException` — `fintech.wallet.holds_enabled` is `false`
- `GuestExchangeHoldException` — `referenceType === 'guest_exchange'` (INV-GUEST-1)
- `\InvalidArgumentException` — `amount <= 0`
- `InsufficientFundsException` — `available < amount`

**Idempotent:** A second call with the same `(walletId, assetId, referenceType, referenceId, purpose)` returns the existing non-terminal hold without inserting a new row.

**No journal entry is posted (INV-HOLD-1).**

### 5.2 `partialSettle()`

```php
public function partialSettle(int $holdId, string $amount, int $actorId, string $correlationId): WalletHold
```

Increments `settled_amount` by `$amount`. Transitions to `PARTIALLY_SETTLED` or `SETTLED` depending on whether `settled_amount` reaches `amount`. Does not post a journal entry directly — journal posting is the caller's responsibility (withdrawal approve flow does this).

**Lock order:** wallet row → hold row (consistent lock order prevents deadlocks, R13).

### 5.3 `fullSettle()`

```php
public function fullSettle(int $holdId, int $actorId, string $correlationId): WalletHold
```

Sets `settled_amount = amount`, state = `SETTLED`. Convenience wrapper over `partialSettle`.

### 5.4 `release()`

```php
public function release(int $holdId, string $reason, int $actorId, string $correlationId): WalletHold
```

Transitions hold to `RELEASED`. Available increases by remaining amount. No journal entry.

**Allowed source states:** PENDING, RESERVED, PARTIALLY_SETTLED.

### 5.5 `expire()`

```php
public function expire(WalletHold $hold, string $correlationId): WalletHold
```

Called by `fintech:expire-holds` command. Transitions PENDING or RESERVED holds to `EXPIRED`. No journal entry.

---

## 6. WalletBalanceReader API

**File:** `app/Services/Fintech/WalletBalanceReader.php`

```php
public function getBalance(int $walletId, int|string $assetId, bool $lockForUpdate = false): array
```

Returns:

```php
[
    'total'     => string,  // BCMath scale 18
    'reserved'  => string,  // BCMath scale 18
    'available' => string,  // BCMath scale 18; may be negative on data integrity violation
    'negative'  => bool,    // true when available < 0; logs Log::warning
]
```

**When `fintech.ledger.enabled = false`:** reads `total` from `wallets.balance`.
**When `fintech.ledger.enabled = true`:** reads `total` from `SUM(credit − debit)` over `ledger_postings`.

**`lockForUpdate = true`:** acquires `SELECT FOR UPDATE` on the wallets row. Must be called inside a `DB::transaction`.

**Side effects on `negative = true`:** logs `Log::warning` with wallet_id, asset_id, amounts. No data is modified.

---

## 7. Concurrency Strategy

**Lock order** (enforced in every HoldService method, consistent with R13):

1. Request row (`withdraw_requests` / `orders` / `exchange_requests` — the **caller** locks this first)
2. Wallet row (`wallets` — `SELECT FOR UPDATE` inside `HoldService`)
3. Hold row (`wallet_holds` — `SELECT FOR UPDATE` on settle/release/expire only; on reserve, a new row is inserted)

This order is consistent with the existing `WalletLedgerService::record()` lock order (H7 fix) and prevents deadlocks when two concurrent sessions each try to modify the same wallet.

**SELECT FOR UPDATE** on the wallet row ensures that two concurrent `reserve()` calls for the same wallet see each other's holds when computing `available`, making the available-balance check race-free.

---

## 8. Commands

### 8.1 `fintech:expire-holds`

Expires wallet holds whose `expires_at < now()` and `state IN ('PENDING', 'RESERVED')`.

```bash
php artisan fintech:expire-holds
php artisan fintech:expire-holds --dry-run
```

- Scheduled every 15 minutes in `routes/console.php` as `fintech:expire-holds --allow-skip`.
- Exit codes (Phase 2B-2, `COMMAND_OUTCOMES.md`): `0` when it ran (also "Expired 0 holds"), `3` SKIPPED (first line `SKIPPED: ...`) while `fintech.wallet.holds_enabled` is false. `--allow-skip` turns `3` into `0`; the scheduler uses it so a holds-off deployment keeps a green schedule.
- Idempotent: re-running after all candidates are expired finds 0 holds.
- Writes `hold.expired` outbox event and audit entry for each expired hold.
- Logs `Log::error` for any hold that fails to expire (continues to next hold).

### 8.2 `fintech:detect-orphan-holds`

Scans all active holds and checks whether their source reference still exists.

```bash
php artisan fintech:detect-orphan-holds
```

- **Read-only command.** Never modifies any data.
- Logs `Log::warning` for each suspect hold (reference row missing or in terminal state).
- Required operational check. Exit codes (Phase 2B-2): `0` PASSED (0 suspects), `1` FAILED (at least one suspect; remediation is still manual, nothing is changed), `3` SKIPPED while `fintech.wallet.holds_enabled` is false (first line `SKIPPED: ...`). Before Phase 2B-2 it returned `0` always, including when it was skipped or found suspects. `--allow-skip` turns `3` into `0`.

### 8.3 `fintech:wallet-integrity-check`

Verifies wallet hold invariants INV-HOLD-1, INV-HOLD-2, and INV-HOLD-3.

```bash
php artisan fintech:wallet-integrity-check
```

- **Read-only command.** Never modifies any data.
- Required operational check. Returns exit code 0 (PASSED) if no violations; exit code 1 (FAILED) if any violation found; exit code 3 (SKIPPED, first line `SKIPPED: ...`) while `fintech.wallet.holds_enabled` is false. Before Phase 2B-2 a skip returned `0`. `--allow-skip` turns `3` into `0`.
- Checks every distinct `(wallet_id, asset_id)` pair that has holds.
- INV-HOLD-3 check is only active when `fintech.audit.enabled = true`.

---

## 9. Guest Exchange Protection

`HoldService::reserve()` checks `$referenceType === 'guest_exchange'` before any other logic. If the reference type is `guest_exchange`, it throws `GuestExchangeHoldException` immediately.

This guard implements **INV-GUEST-1** (the Guest Exchange protected-module invariant). No hold can be created on behalf of a Guest Exchange operation via `HoldService`. Guest Exchange is an existing, implemented, production feature with intentional limitations. Its architecture must not be changed without explicit owner authorization.

```php
// app/Exceptions/Fintech/GuestExchangeHoldException.php
class GuestExchangeHoldException extends \LogicException {}
```

---

## 10. Audit and Outbox Wiring

Both are **optional dependencies** (nullable in the constructor). When not injected, writes are skipped and a `Log::debug` message is emitted.

**Outbox events** (written inside the same DB transaction as the hold mutation):

| Operation | Event type |
|---|---|
| reserve() | `hold.reserved` |
| partialSettle() | `hold.partially_settled` |
| fullSettle() | `hold.settled` |
| release() | `hold.released` |
| expire() | `hold.expired` |

**Audit entries** (gated on `fintech.audit.enabled = true`; written via `FinancialAuditWriter`):

| Operation | Action field | entity_type |
|---|---|---|
| reserve() | `hold.reserved` | `wallet_hold` |
| partialSettle() | `hold.partially_settled` | `wallet_hold` |
| fullSettle() | `hold.settled` | `wallet_hold` |
| release() | `hold.released` | `wallet_hold` |
| expire() | `hold.expired` | `wallet_hold` |

---

## 11. Production Activation Gate

**Before this feature can be enabled in production, ALL of the following are required:**

1. **FE-M09a governance gate PASSED** — `fintech.governance.enforce = true` and `fintech.governance.signed_off = true`. `HoldsDisabledException` is thrown when `fintech.wallet.holds_enabled = true` while governance is off (AT-GATE-01).
2. **Project owner written approval** — The owner must review the balance model, state machine, and lock order and provide written sign-off.
3. **Compliance / legal review** — The hold TTL values, purpose enum, and release-without-settlement path must be reviewed by compliance for applicable regulations.
4. **Independent security review** — Concurrency strategy and lock order reviewed by an independent security engineer.
5. **QA sign-off** — Full test suite passing, including the `@group concurrency` tests, inside Docker with the production-equivalent PostgreSQL schema.

Set `FINTECH_WALLET_HOLDS_ENABLED=true` only after all five gates are cleared.

---

## 12. Decisions Needed Before FE-M05

The following decisions remain open (from `m04-baseline.md` section 8 and design notes):

| ID | Decision | Owner | Blocked milestone |
|---|---|---|---|
| Q16 | Deposit credit uses user-declared amount or verified on-chain amount | Project owner | FE-M05 |
| Q9 | Opening balance entry kind and approval workflow | Accountant + owner | FE-M02 authoritative |
| Q32 | Chart of accounts accountant review | Accountant (G1) | FE-M02 authoritative |
| Q4 | Per-operation rounding policy overrides | Project owner | FE-M01 production |
| Q21 | Rate staleness threshold (default proposal: 5 minutes) | Project owner | FE-M05 |
| Q34 | Reject-after-processing hold release (alternative path) | Project owner | FE-M06 |
| OPEN | Withdrawal TTL days per purpose (default: WITHDRAWAL=7d) | Project owner | FE-M04 production |
| OPEN | Whether partial settlement in expired holds requires human review | Project owner | FE-M05 |

---

## 13. Withdrawal integration (Phase 2, development only, flags OFF)

Registered-user withdrawals can reserve funds through `HoldService` on the existing `wallet_holds` table. No new reservation table exists and `balance_holds` is untouched. Nothing is enabled: `fintech.wallet.withdrawal_holds.enabled` (`FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED`) defaults to false and also requires `fintech.wallet.holds_enabled`. Production activation needs a separate written owner approval. Guest Exchange never creates holds.

Hold reference: `reference_type = withdraw_request`, `reference_id = withdraw_requests.id`, `purpose = WITHDRAWAL`, amount = gross `withdraw_requests.amount` (the same value debited at approval; the fee is inside it and is not added). `withdraw_requests.funds_reserved_at` marks hold-backed withdrawals (NULL = legacy workflow, never backfilled).

| Event | Effect (one DB transaction) |
|---|---|
| Submit | wallet lock, check `amount <= available`, insert withdrawal, `reserve`, set `funds_reserved_at` |
| Approve | withdrawal lock, wallet lock, hold lock, verify amount, debit, `fullSettle`, assert SETTLED |
| Reject (pending) | withdrawal lock, wallet lock, hold lock, `release`; no refund because nothing was debited |
| Reject (approved/processing) | existing refund of the earlier debit; the SETTLED hold is left alone |
| Repeat approve | 200 `already_approved`, no write of any kind |

Worked example (balance 100):

| Step | total | reserved | available |
|---|---|---|---|
| Submit W1 = 60 | 100 | 60 | 40 |
| Submit W2 = 60 | 100 | 60 | 40 (W2 rejected with 422 Insufficient balance) |
| Approve W1 (debit 60 and settle) | 40 | 0 | 40 |
| Alternative: reject W1 (release) | 100 | 0 | 100 |

Hold-related error codes (HTTP 409, per-item in bulk): `HOLD_SERVICE_DISABLED`, `HOLD_EXPIRED`, `HOLD_AMOUNT_MISMATCH`, `HOLD_MISSING`, `HOLD_STATE_INVALID`, `HOLD_NOT_ACTIVE`. Stranded holds are released only through the maker-checker `MANUAL_HOLD_RELEASE` operation (permission `release-wallet-hold`). Operations: `fintech:withdrawal-holds-status`, `fintech:withdrawal-holds-rollback-check`, `fintech:withdrawal-holds-expiry-monitor` (not scheduled), plus extended `fintech:detect-orphan-holds` and `fintech:wallet-integrity-check`. All are report-only. See `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` and `milestone-reports/PHASE2-WITHDRAWAL-HOLDS-REPORT.md`.

---

## 14. Phase 2B-1: storage on `balance_holds`, terminal expiry, repair (flags OFF)

This section supersedes every earlier mention of `wallet_holds` as the live storage (sections 2.1, 3, 5, 7 and 13). Details: `HOLD_STORAGE_MIGRATION.md` and `milestone-reports/PHASE2B1-HOLD-STORAGE-REPORT.md`.

**Storage (owner decision O1).** Wallet holds are rows of the existing `balance_holds` table with `hold_kind = 'wallet'`. Legacy ledger-account holds keep `hold_kind = 'ledger_account'` (the column default). The model `App\Models\WalletHold` keeps its name, points at `balance_holds` and has a global scope `hold_kind = 'wallet'`, so it never returns legacy rows. The legacy model `App\Models\BalanceHold` has the opposite scope. `App\Services\Fintech\HoldStore` is the read-only query builder used by commands and readers. `wallet_holds` is deprecated and frozen: nothing writes it, it is never deleted from, and `fintech:holds-migrate-storage --execute --seal` can make it read-only with a trigger.

Reserved balance now reads:

```
Reserved = SUM(amount − settled_amount) FROM balance_holds
           WHERE hold_kind = 'wallet' AND wallet_id = ? AND asset_id = ?
             AND state IN ('PENDING', 'RESERVED', 'PARTIALLY_SETTLED')
```

The hold reference id is stored in `reference_key` (varchar). The legacy `reference_id` (bigint) stays NULL for wallet rows; the model maps `reference_id` to `reference_key`, so callers are unchanged. API responses keep their shape.

**Single writer.** `HoldService` is the only application-level writer of hold lifecycle state. `tests/Unit/Architecture/HoldSingleWriterTest` scans `app/` and fails on any other writer. The allow-list is: `HoldService`, `HoldsMigrateStorageCommand` (explicit one-off copy), and the legacy `LedgerService` hold methods with `BalanceHold` (legacy kind only, no caller in `app/`, owner decision OD-1).

**DB guard.** Trigger `balance_holds_wallet_guard` on wallet rows: SETTLED, RELEASED and EXPIRED rows are immutable; identity columns (wallet, user, asset, amount, purpose, reference, attempt, kind) never change; wallet rows are never deleted; TRUNCATE is refused. The trigger also syncs the legacy `status` column from `state`. CHECK constraints enforce required columns, the 7 states, 5 purposes, `amount > 0`, `0 <= settled_amount <= amount`, `SETTLED ⇒ settled_amount = amount` and `attempt >= 1`.

**Expired holds are terminal (O3).** An EXPIRED (or RELEASED) hold is never reactivated. `HoldService::reserve()` for the same reference reads the latest attempt `FOR UPDATE` after the wallet lock. If that attempt is active, it is returned (idempotent). If it is EXPIRED or RELEASED, a NEW row is inserted with `attempt = previous + 1`, after available funds are recomputed under the wallet lock. If it is SETTLED or DISPUTED, `InvalidHoldTransitionException` is thrown. Unique index `bh_wallet_unique_attempt` includes `attempt`; partial unique index `bh_wallet_one_active_per_ref` allows at most one active attempt per reference. Each attempt writes its own `hold.reserved` audit entry and outbox event, with `attempt` and `previous_hold_id`. There is no operator retry path in this phase (OD-4): in practice a new reservation comes from a fresh withdrawal submission.

**Repair of an approved withdrawal with an active hold (O4).** `App\Services\Fintech\RepairWithdrawalHold`, command `fintech:withdrawal-holds-repair`, and admin endpoints `admin/wallet-holds/repair-requests` (permission `repair-wallet-hold`, operation type `HOLD_REPAIR`, maker ≠ checker). Decision by evidence:

| Branch | Evidence | Action |
|---|---|---|
| A | no withdrawal debit, hold amount = withdrawal amount, balance sufficient | debit through `WalletLedgerService` and `fullSettle` in one transaction (example: 500.00 and 100.00 give 400.00, hold SETTLED) |
| B | exactly one matching debit (and one matching journal when the ledger is on) | `HoldService::settleReconciled()`: hold SETTLED with `reconciled_debit_ref`; wallet balance and wallet transactions unchanged |
| C | anything else | one `reconciliation_cases` row of type `hold_repair_ambiguous`, no financial change |

A re-run after A or B is NOTHING_TO_DO; a re-run of C returns the open case. The switch `fintech.wallet.withdrawal_holds.repair_enabled` defaults to false. Procedure: `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 8.

**Rollback guard.** Every Phase 2 and 2B-1 migration `down()` first calls `App\Support\Fintech\PhaseTwoRollbackGuard::assertSafe()`, which checks the common Phase 2 refusal conditions (plus that migration's own specific ones). Run `fintech:migration-rollback-preflight --steps=N` before any rollback; see the runbook section 4 for the remaining partial-rollback case.

---

*This document covers FE-M04 scope only (section 13 adds the Phase 2 withdrawal integration, section 14 the Phase 2B-1 storage change). For the broader fintech architecture see `FINTECH_ARCHITECTURE.md`. For the roadmap see `FINTECH_IMPLEMENTATION_ROADMAP.md`.*
