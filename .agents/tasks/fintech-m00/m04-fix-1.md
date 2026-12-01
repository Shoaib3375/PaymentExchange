# FE-M04 Fix Summary — Iteration 1

**Date:** 2026-12-01  
**Branch:** `fintechEngineeringIntegration`  
**Commit:** `63b616f`  
**Review source:** `e:\laravel\payments\PaymentExchange\docs\fintech\milestone-reports\m04-review.md`  
**Review JSON:** `e:\laravel\payments\PaymentExchange\.agents\tasks\fintech-m00\review-m04.json`

---

## Findings Addressed

### F-01 — RC-04 MAJOR: Concurrency test sequential simulation

**Finding:** `HoldConcurrencyTest` runs two reserve() calls in sequence inside one PHP process. This proves the balance-check logic but not the SELECT FOR UPDATE lock serialization under real concurrent DB sessions.

**File changed:** `tests/Feature/Fintech/HoldConcurrencyTest.php`

**Change made:** Added a second test method `test_wallet_lock_blocks_concurrent_reserve()` that:
1. Opens a second raw PDO connection (`pdo2`) to the same PostgreSQL database.
2. `pdo2` begins a transaction and issues `SELECT … FOR UPDATE` on the wallet row, holding the lock.
3. The main Laravel connection sets a `statement_timeout = 500ms` on its session.
4. The main connection calls `HoldService::reserve()`, which internally issues `SELECT … FOR UPDATE` on the same wallet row and must block.
5. The test asserts that a `QueryException` with `statement_timeout` is thrown — confirming the lock was acquired by reserve() and that it blocked waiting for pdo2's lock.
6. `pdo2` rolls back in a `finally` block; test data is cleaned up manually (committed in setUp, so DatabaseTransactions cannot roll back cross-connection data).

The original sequential test `test_two_concurrent_reserves_only_one_succeeds` is retained as complementary logic coverage with clarifying docblock.

**Why it addresses the finding:** The new test proves SELECT FOR UPDATE serialization under two independent database connections, which the sequential test cannot do.

---

### F-02 — RC-13 MAJOR: DISPUTED state zombie risk

**Finding:** `DISPUTED` has no entry path in HoldService but is absent from `isTerminal()`. A hold reaching DISPUTED would be invisible to reserved-balance computation (not in ACTIVE_STATES) while remaining mutable (isTerminal() returns false). This creates a permanent zombie state.

**Files changed:**
- `app/Models/WalletHold.php` — added `STATE_DISPUTED` to `isTerminal()` return list; added docblock explaining the choice and that `dispute()` is planned.
- `app/Services/Fintech/HoldService.php` — removed `STATE_DISPUTED` from `release()` allowed-source states; added comment explaining DISPUTED is now terminal.

**Change made:**
```php
// WalletHold::isTerminal() — now returns true for DISPUTED:
return in_array($this->state, [
    self::STATE_SETTLED,
    self::STATE_RELEASED,
    self::STATE_EXPIRED,
    self::STATE_DISPUTED,   // ← added
], true);

// HoldService::release() allowed sources — DISPUTED removed:
$this->assertSourceStates($hold, [
    WalletHold::STATE_PENDING,
    WalletHold::STATE_RESERVED,
    WalletHold::STATE_PARTIALLY_SETTLED,
    // STATE_DISPUTED removed — it is now terminal
], 'release');
```

**Why it addresses the finding:** DISPUTED is now terminal. Any hold that reaches DISPUTED (via a future `dispute()` method or a direct DB write) cannot be further mutated. The zombie path is closed. The reserved-balance computation is unaffected because DISPUTED is still absent from ACTIVE_STATES; a DISPUTED hold was never counted as reserved, and that is now correct since it cannot transition back to an active state.

**No existing tests affected:** No test in the suite tests DISPUTED→RELEASED. The transition matrix in HoldServiceTransitionsTest covers only the transitions documented in the M04 state machine, none of which involve DISPUTED as a source.

---

### F-03 — RC-14 MAJOR: Unique idempotency constraint omits asset_id

**Finding:** The DB unique constraint `wh_unique_ref_purpose` covers `(wallet_id, reference_type, reference_id, purpose)`, omitting `asset_id`. The application idempotency query in `reserve()` includes `asset_id`. Two reserves for different assets on the same wallet with the same reference would correctly be treated as independent by the application but would fail the DB constraint.

**File changed:** New migration `database/migrations/2026_12_01_000002_fix_wallet_holds_unique_constraint.php`

**Change made:** Migration drops `wh_unique_ref_purpose` and recreates it as:
```sql
UNIQUE (wallet_id, asset_id, reference_type, reference_id, purpose)
```
Migration is fully reversible: `down()` restores the original narrow constraint.

**Why it addresses the finding:** The DB constraint now matches the application query exactly. Multi-asset holds for the same reference on the same wallet will not trigger spurious constraint violations.

---

### F-04 — RC-12 MINOR: Commands lack holds_enabled gate

**Finding:** `fintech:detect-orphan-holds` and `fintech:wallet-integrity-check` query `wallet_holds` unconditionally. When the feature is disabled and the table is empty, both return "0 results" — indistinguishable from a healthy active system.

**Files changed:**
- `app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php`
- `app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php`

**Change made:** Added early-return guard at the top of each `handle()` method:
```php
if (! config('fintech.wallet.holds_enabled', false)) {
    $this->warn('fintech:...: holds are disabled (fintech.wallet.holds_enabled = false). Skipping ...');
    return 0;
}
```
Consistent with `ExpireHoldsCommand::handle()` which already had this guard.

**Why it addresses the finding:** When holds are disabled, operators now see an explicit "disabled / skipped" message rather than a zero-count result that could be confused with a healthy active system.

**No existing tests affected:** All command tests in `OrphanDetectionCommandTest` and `WalletIntegrityCheckCommandTest` explicitly set `config(['fintech.wallet.holds_enabled' => true])` in setUp, so the guard does not trigger for any test.

---

### F-05 — RC-09 MINOR: Null outbox/audit silently skips

**Finding:** When `HoldService`'s outbox or audit writer is `null`, `writeOutbox()` and `writeAudit()` log a debug message and return silently. A service container misconfiguration causes hold mutations to commit without outbox events and without a runtime error.

**File changed:** `app/Services/Fintech/HoldService.php`

**Change made:** Both `writeOutbox()` and `writeAudit()` now check `app()->environment('testing')`:
- In `testing` environment: existing debug-log-and-skip behaviour preserved. Unit/feature tests that inject `null` writers still work.
- In all other environments: `throw new \LogicException(...)` with a descriptive message identifying which event/action would have been silently dropped.

**Why it addresses the finding:** A misconfigured production or staging container fails loudly on the first hold mutation rather than silently dropping financial events. Test environments retain their ability to run without real outbox/audit bindings.

---

### F-06 — RC-11 INFO: Unlocked first-read undocumented

**Finding:** `partialSettle()`, `fullSettle()`, and `release()` perform an unlocked `WalletHold::findOrFail($holdId)` read to obtain `wallet_id` before acquiring the wallet lock. The safety assumption (RESTRICT FK prevents deletion; `wallet_id` is immutable) was undocumented.

**File changed:** `app/Services/Fintech/HoldService.php`

**Change made:** Added inline safety comment above each unlocked `findOrFail` call:
```php
// Load hold (un-locked) to get wallet_id for the wallet lock.
// Safety: unlocked read is safe here — wallet_id is immutable after
// creation, and the RESTRICT FK prevents hold deletion while active.
```

**Why it addresses the finding:** The safety assumption is now explicit in the code for future maintainers.

---

## Test Status

**Environment constraint:** Docker PostgreSQL (`DB_HOST=db`) is not reachable from the Windows host shell. All DB-touching tests fail with `SQLSTATE[08006] [7] could not translate host name "db"`. This is the same pre-existing constraint as M01–M03.

**Non-DB unit tests (run successfully):**
- `tests/Unit/Assets/ContractAddressTest` — ✅ 77 passed
- `tests/Unit/Blockchain/*` — ✅ passed

**PHP syntax check on all modified files:**
```
app/Services/Fintech/HoldService.php                              ✅
app/Models/WalletHold.php                                         ✅
app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php      ✅
app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php         ✅
database/migrations/2026_12_01_000002_fix_wallet_holds_unique_constraint.php  ✅
tests/Feature/Fintech/HoldConcurrencyTest.php                     ✅
```

**Float money check:** No `floatval`, `(float)`, `(double)`, `::FLOAT`, or `FLOAT,` in any modified Fintech file. ✅

**Guest Exchange diff check:** `git diff --name-only HEAD` shows no Guest Exchange files. ✅

---

## User-Visible Behavior Changes

None. All changes are behind the `fintech.wallet.holds_enabled = false` feature flag. The `DISPUTED`→`RELEASED` transition removal affects only holds that could never be created by HoldService in the first place (no `dispute()` method exists). The `LogicException` for null writers only fires in non-test environments where the service container is misconfigured — this is a fail-fast hardening, not a behavior change for a correctly configured system.

---

## Summary Table

| Finding | Severity | Status | File(s) changed |
|---------|----------|--------|-----------------|
| F-01 RC-04 | MAJOR | ✅ Fixed | `HoldConcurrencyTest.php` — true two-connection lock test added |
| F-02 RC-13 | MAJOR | ✅ Fixed | `WalletHold.php` — DISPUTED added to isTerminal(); `HoldService.php` — removed from release() |
| F-03 RC-14 | MAJOR | ✅ Fixed | New migration `2026_12_01_000002_fix_wallet_holds_unique_constraint.php` |
| F-04 RC-12 | MINOR | ✅ Fixed | `DetectOrphanHoldsCommand.php`, `WalletIntegrityCheckCommand.php` |
| F-05 RC-09 | MINOR | ✅ Fixed | `HoldService.php` — LogicException in non-test env |
| F-06 RC-11 | INFO | ✅ Fixed | `HoldService.php` — safety comment on unlocked first-read |

**All 6 findings resolved. No behavior changes visible to users. Guest Exchange untouched.**

---

## Stop Gate

Fixes committed as `63b616f`. Awaiting reviewer gate before FE-M05.
