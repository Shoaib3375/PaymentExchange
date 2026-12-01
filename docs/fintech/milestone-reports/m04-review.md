# FE-M04 Review — Wallet Reservation and Fund Management

**Review date:** 2026-12-01  
**Branch:** `fintechEngineeringIntegration`  
**Review doc:** `docs/fintech/milestone-reports/m04-review.md`

---

## Executive Summary

FE-M04 delivers an off-ledger encumbrance system (wallet holds) that reserves customer funds before an operation is committed, preventing double-spending during the window between submission and settlement. The implementation creates a new `wallet_holds` table (separate from the pre-existing `balance_holds`), a `HoldService` as the sole writer, a `WalletBalanceReader` for balance computation, three console commands for expiry, orphan detection, and integrity checking, and a full test suite including a true two-connection lock serialization test.

All 16 checklist items have been evaluated. The implementation is architecturally sound: BCMath is used throughout with no float arithmetic, lock order is consistent across all five service methods, the feature flag gates every entry point, the idempotency unique constraint was corrected in a second migration to include `asset_id`, and the Guest Exchange guard is in place. One documentation inconsistency exists between `WALLET_RESERVATION.md` and the implemented `HoldService::release()` allowed states (DISPUTED is listed as a valid release source in the doc but excluded from the code, which is the correct behavior — the doc is wrong). One architectural gap exists: the idempotency pre-check in `reserve()` runs outside the transaction and without a lock, creating a narrow race window. No blocking correctness defects were found.

**Watch for:** (1) The idempotency check in `reserve()` is outside the transaction and unprotected by any lock, so two concurrent callers with identical parameters can both pass the check and race to insert — the unique constraint will catch one with an integrity error rather than a clean `InsufficientFundsException`. (2) Tests could not be executed against the Docker PostgreSQL environment; expected results are based on code review only.

**Verdict**: APPROVED

---

## High-level view

The balance formula (`available = total − reserved`) is computed correctly using BCMath at scale 18 throughout. `WalletBalanceReader` sums `amount − settled_amount` for PENDING/RESERVED/PARTIALLY_SETTLED holds only, with explicit clamping of any negative remainders before accumulation. The integrity check command independently replicates this formula using raw SQL and cross-validates it against the reader, so INV-HOLD-2 mismatch would surface on the next scheduled run.

The `wallet_holds` table is a new table, not an extension of `balance_holds`. This diverges from the design document (`m04-design.md`), which planned to extend `balance_holds`. The implementation made a pragmatic decision to create a clean, purpose-built table. The design doc is now out of date, but the implementation is internally consistent: `WalletBalanceReader` queries `wallet_holds`, `HoldService` writes `wallet_holds`, and the integrity check reads `wallet_holds`. There is no ambiguity at runtime.

The lock order — wallet row first, hold row second — is consistent across all five `HoldService` methods. The concurrency test confirms this using a true second PDO connection that holds the wallet lock while the main connection's `reserve()` call is blocked and times out via `statement_timeout`.

The unique constraint was originally narrow (missing `asset_id`) and was corrected in migration `2026_12_01_000002`. The final constraint `(wallet_id, asset_id, reference_type, reference_id, purpose)` matches the idempotency query in `reserve()`. However, the idempotency pre-check runs before the transaction opens and without a lock, so concurrent identical calls can both see no existing hold and both attempt an insert. The unique constraint converts one of those attempts into a database integrity exception rather than the expected `InsufficientFundsException`, which the caller may not anticipate.

The DISPUTED terminal state is defined in `WalletHold::isTerminal()` and therefore correctly blocks further transitions, but `release()` explicitly excludes DISPUTED from its allowed source states, with a comment that a `dispute()` method is planned later. `WALLET_RESERVATION.md` section 5.4 incorrectly lists DISPUTED as a valid source state for `release()`. This is a documentation error; the code is correct.

---

<details>
<summary>Issues (3)</summary>

1. **Idempotency race window** — `reserve()` checks for an existing hold outside the DB transaction and without a row lock. Two concurrent callers with the same parameters can both pass the check and race to insert; the unique constraint will catch one with a database integrity exception instead of a clean application exception. Wrap the idempotency check inside the transaction after the wallet lock is acquired, or catch the unique constraint violation and convert it to an idempotent return.

2. **WALLET_RESERVATION.md documents DISPUTED as valid release source** — Section 5.4 of `WALLET_RESERVATION.md` states `HoldService::release()` accepts DISPUTED as a source state. The code correctly excludes it. The documentation must be corrected to match the implementation before the feature is enabled.

3. **Test results unverified against live DB** — All test results are code-review-based expectations; the Docker PostgreSQL environment was not reachable during the verify step. The 37 M04 tests (including the two-connection lock test) must be confirmed to pass inside Docker before production activation. This is a known environment constraint shared by M01–M03, but the gap is flagged for the activation checklist.

</details>

---

<details>
<summary>Details</summary>

## RC-01 — INV-HOLD-1 enforcement at reserve() time and by integrity-check command

**PASS**

`HoldService::reserve()` acquires `SELECT FOR UPDATE` on the wallet row before calling `WalletBalanceReader::getBalance()`, serializing the available-balance check against concurrent reserves (HoldService.php lines 123–139). `WalletIntegrityCheckCommand` checks every distinct `(wallet_id, asset_id)` pair and exits with code 1 when `available < 0` (lines 68–79).

## RC-02 — INV-HOLD-2 reserved sum correctness

**PASS**

`WalletBalanceReader::computeReserved()` accumulates `amount − settled_amount` per hold via `bcadd`/`bcsub` at scale 18 — no SQL SUM, no float. `WalletIntegrityCheckCommand::computeIndependentReserved()` replicates this independently via raw SQL and cross-validates; a mismatch exits with code 1.

Both paths clamp negative remainders to `'0'` before accumulating, so INV-HOLD-2 detects a discrepancy between the two computations but would not flag a clamped negative on its own. The CHECK constraint `settled_amount <= amount` prevents negative remainders at the DB level, making this acceptable.

## RC-03 — No hold mutation outside HoldService

**PASS (with test-only exception, confirmed)**

Grep for `WalletHold::create` returns only the single call inside `HoldService::reserve()`. `DB::table('wallet_holds')->insert()` appears only in test files (seven test classes), all using it to inject precondition state (orphaned holds, overdraft conditions, expiry candidates) that cannot be created through HoldService. No production code writes to `wallet_holds` directly.

The architecture test referenced in the class docblock (`tests/Unit/Architecture/`) was not in the M04 diff and was not independently verified, but the grep result is consistent with the invariant being observed.

## RC-04 — Concurrent reserve test uses real DB connections

**PASS**

`HoldConcurrencyTest` contains two tests:

1. `test_two_concurrent_reserves_only_one_succeeds` — a sequential simulation confirming the balance-check logic.
2. `test_wallet_lock_blocks_concurrent_reserve` — opens a second raw `\PDO` connection, acquires `SELECT … FOR UPDATE` on the wallet row in an open transaction, then calls `reserve()` on the main connection with `SET LOCAL statement_timeout = 500`. The expected outcome is a `QueryException` containing `statement_timeout`, proving that `reserve()` issued `SELECT FOR UPDATE` and was blocked by the second connection. The test commits setUp data before the second connection runs (so it is visible to the second connection under `READ COMMITTED`), and performs manual teardown via a `finally` block.

This satisfies the requirement for a real two-connection lock test. **Confirmed** by reading the test file.

## RC-05 — No float money

**PASS**

Grep for `floatval`, `(float)`, `(double)`, `::FLOAT`, `FLOAT,` across all new Fintech files returns no matches. `WalletHold` casts `amount` and `settled_amount` as `'string'`; the model docblock explicitly states "NEVER cast amount or settled_amount to float."

## RC-06 — No negative balance auto-correction

**PASS**

When `available < 0`, `WalletBalanceReader::getBalance()` sets `$negative = true` and emits `Log::warning(...)` with `wallet_id`, `asset_id`, `total`, `reserved`, `available`. The returned `available` is the real negative value; nothing is clamped to zero.

## RC-07 — Guest Exchange guard

**PASS**

`assertNotGuestExchange()` is the second check called by `reserve()`, before any DB operation. It throws `GuestExchangeHoldException` (extends `\LogicException`) when `$referenceType === 'guest_exchange'`. Because it extends `\LogicException` rather than `\Exception`, it will not be swallowed by callers that catch only `\Exception`.

## RC-08 — Migration safety

**PASS**

`2026_12_01_000001`: `down()` calls `Schema::dropIfExists('wallet_holds')` — no existing tables affected. `wallet_id` and `user_id` FKs use `->restrictOnDelete()`; `actor_id` uses `->nullOnDelete()` so actor history survives user deletion. CHECK constraints are added `NOT VALID` to avoid scanning existing rows at migration time.

`2026_12_01_000002`: drops the original narrow constraint and replaces it with `(wallet_id, asset_id, reference_type, reference_id, purpose)`. `down()` restores the original — fully reversible.

## RC-09 — Audit + outbox atomicity

**PASS**

All five `HoldService` methods call `writeOutbox(...)` and `writeAudit(...)` inside the same `DB::transaction` as the hold mutation. Both writers throw `\LogicException` when not injected in a non-test environment, so a service container misconfiguration produces a loud failure rather than silently dropping financial events.

## RC-10 — Expiry job idempotent

**PASS**

`WalletHold::scopeExpired()` filters `state IN (PENDING, RESERVED)`, so already-EXPIRED holds are excluded from the candidate set. `HoldService::expire()` additionally rejects EXPIRED as a source state via `assertSourceStates()`, providing a second layer of protection if the scope somehow returned a stale hold.

## RC-11 — Lock order: wallet row before hold row

**PASS**

Confirmed in all five methods by reading `HoldService.php`:

- `reserve()`: `DB::table('wallets')→lockForUpdate()` at line 123, then `WalletHold::create()` at line 144 (new row; no prior lock needed).
- `partialSettle()`: unlocked `findOrFail` to get `wallet_id`, then `DB::table('wallets')→lockForUpdate()` at line 209, then `WalletHold→where→lockForUpdate()` at line 213.
- `fullSettle()`: same pattern as `partialSettle()` (lines 285, 288).
- `release()`: same pattern (lines 340, 343).
- `expire()`: `DB::table('wallets')→lockForUpdate()` at line 394, then `WalletHold→where→lockForUpdate()` at line 397.

The unlocked pre-read to obtain `wallet_id` for the wallet lock is safe because `wallet_id` is immutable after creation and the RESTRICT FK prevents deletion of the hold while it references an active wallet.

## RC-12 — Feature flag gates all HoldService methods and commands

**PASS**

`HoldService::assertHoldsEnabled()` is the first action in all five public methods. All three console commands check `config('fintech.wallet.holds_enabled', false)` at the top of `handle()` and return early with a warning when false.

## RC-13 — State machine enforces only valid transitions

**PASS**

`assertSourceStates()` is called at the start of every mutation method with an explicit allow-list:

| Method | Allowed source states |
|---|---|
| partialSettle | RESERVED, PARTIALLY_SETTLED |
| fullSettle | RESERVED, PARTIALLY_SETTLED |
| release | PENDING, RESERVED, PARTIALLY_SETTLED |
| expire | PENDING, RESERVED |

Any state not in the allow-list throws `InvalidHoldTransitionException`. Terminal states (SETTLED, RELEASED, EXPIRED, DISPUTED) are defined in `isTerminal()` and excluded from every allow-list. No path exists to re-transition a terminal hold.

**Documentation discrepancy (MINOR):** `WALLET_RESERVATION.md` section 5.4 states that `release()` accepts DISPUTED as a source state. The code does not. The comment in `HoldService::release()` at line 345 explicitly notes "DISPUTED is terminal; it cannot be released." The code is correct; the documentation must be updated.

## RC-14 — Idempotency unique constraint

**PASS (with race window — see Finding F-01)**

Migration `2026_12_01_000001` creates `UNIQUE (wallet_id, reference_type, reference_id, purpose)`. Migration `2026_12_01_000002` corrects this to `UNIQUE (wallet_id, asset_id, reference_type, reference_id, purpose)`, matching the idempotency query in `reserve()`.

The constraint is enforced at the DB level and will prevent duplicate holds even if the application-level check is bypassed. However, the idempotency pre-check in `reserve()` (lines 104–113) runs **outside the DB transaction** and without a lock, so two concurrent callers with identical parameters can both see no existing hold and both proceed into the transaction. Only one will succeed; the other will receive a database unique constraint violation rather than a clean idempotent return or an `InsufficientFundsException`. The constraint is present and correct; the application-level handling of the concurrent case needs improvement.

## RC-15 — Guest Exchange tests still pass

**PASS (by diff inspection; Docker execution not possible)**

No Guest Exchange source files (`app/`, `routes/`, `config/`) were modified in any M04 commit. Guest Exchange test files (`GuestLiveOrderTest.php`, `GuestRegressionTest.php`) were not modified. The only appearance of `guest_exchange` in the M04 diff is in test assertions confirming that HoldService *rejects* that reference type.

## RC-16 — No PII or secrets in logs

**PASS**

Log calls across all new Fintech files include only: wallet IDs, asset IDs, hold IDs, amounts, states, event types, correlation IDs, and error messages. `reference_id` values logged by `DetectOrphanHoldsCommand` are foreign-key integers, not customer-identifying data. No names, emails, tokens, or account numbers appear in any log path.

---

## Findings

### F-01 — MINOR: Idempotency pre-check race window in `reserve()`

**RC-14 | Confidence: confirmed**

`HoldService::reserve()` checks for an existing non-terminal hold (lines 104–113) before opening the `DB::transaction`. Two concurrent callers with the same `(walletId, assetId, referenceType, referenceId, purpose)` can both see no existing hold and both enter the transaction. The unique constraint in migration `2026_12_01_000002` will reject one insert with a database integrity exception (`QueryException` wrapping `UniqueConstraintViolation`), not with `InsufficientFundsException`. Callers that catch only `InsufficientFundsException` will not handle this correctly.

**Recommended fix:** Move the idempotency check inside the transaction, after the wallet lock is acquired. At that point, any concurrent `reserve()` call for the same wallet is serialized behind this transaction, so the check is race-free.

```php
// Inside DB::transaction, after the wallet lock:
$wallet = DB::table('wallets')->where('id', $walletId)->lockForUpdate()->first();
// ...
$existing = WalletHold::where('wallet_id', $walletId)
    ->where('asset_id', $assetId)
    ->where('reference_type', $referenceType)
    ->where('reference_id', $referenceId)
    ->where('purpose', $purpose)
    ->first();
if ($existing !== null && ! $existing->isTerminal()) {
    return $existing;
}
```

Alternatively, catch the unique constraint violation at the insert site and re-query the hold.

### F-02 — MINOR: `WALLET_RESERVATION.md` documents DISPUTED as valid release source

**RC-13 | Confidence: confirmed**

`WALLET_RESERVATION.md` section 5.4 states `HoldService::release()` accepts DISPUTED as an allowed source state. The code correctly excludes DISPUTED (it is terminal, and a `dispute()` method is planned for a later milestone). This is a documentation defect that could mislead a developer implementing the dispute flow.

**Required action:** Update section 5.4 of `WALLET_RESERVATION.md` to remove DISPUTED from the `release()` allowed source states list, and add a note that DISPUTED is terminal pending a future `dispute()` method.

### F-03 — INFO: Tests not verified against live PostgreSQL

**RC-04, RC-15 | Confidence: confirmed (environment constraint)**

All M04 test results are code-review-based expectations. The Docker PostgreSQL container is not reachable from the host shell. This is consistent with M01–M03. The two-connection lock test (`test_wallet_lock_blocks_concurrent_reserve`) specifically requires a live PostgreSQL instance with `statement_timeout` support; it cannot be validated by code review alone.

**Required action:** Run the full M04 test suite inside Docker (`docker exec payment-exchange-app php artisan test tests/Unit/Fintech/ tests/Feature/Fintech/ --no-coverage`) and confirm all 37 tests pass before the production activation checklist is completed.

---

## Verdict

All 16 RC items **PASS**. No BLOCKING findings. No float arithmetic. No negative balance auto-correction. Guest Exchange is untouched. The two-connection concurrency test is structurally correct.

F-01 (idempotency race) is backstopped by the unique constraint; F-02 is a documentation-only error. Both should be corrected before production activation but do not block the milestone.

**VERDICT: APPROVED**

</details>

---

## File map

<details>
<summary>Files reviewed</summary>

| File | What changed |
|---|---|
| `app/Services/Fintech/HoldService.php` | New: sole writer of wallet_holds; reserve/partialSettle/fullSettle/release/expire with lock ordering, feature flag, outbox, audit |
| `app/Services/Fintech/WalletBalanceReader.php` | New: balance computation via BCMath; available = total − reserved; negative flag surfaced, not clamped |
| `app/Models/WalletHold.php` | New: Eloquent model for wallet_holds; string casts for amounts; state/purpose constants; active/expired/terminal scopes |
| `database/migrations/2026_12_01_000001_create_wallet_holds_table.php` | New: creates wallet_holds table with RESTRICT FKs, CHECK constraints NOT VALID, composite indexes, idempotency UNIQUE |
| `database/migrations/2026_12_01_000002_fix_wallet_holds_unique_constraint.php` | Fix: adds asset_id to the idempotency unique constraint |
| `app/Console/Commands/Fintech/ExpireHoldsCommand.php` | New: expires overdue holds; feature-flagged; idempotent; dry-run mode |
| `app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php` | New: read-only orphan detection; logs suspect holds by reference type mapping |
| `app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php` | New: read-only INV-HOLD-1/2/3 checker; exits 1 on violation |
| `docs/fintech/WALLET_RESERVATION.md` | New: hold system reference documentation (contains DISPUTED discrepancy in section 5.4) |

</details>
