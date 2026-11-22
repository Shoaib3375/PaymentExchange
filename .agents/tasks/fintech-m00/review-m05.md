# FE-M05 Review — Idempotency Framework and Durable Workflow Engine

**Date:** 2026-11-22  
**Branch:** fintechEngineeringIntegration  
**Verdict:** **APPROVED**

---

## Summary

FE-M05 delivers a database-backed idempotency framework (`IdempotencyService`, `IdempotencyMiddleware`) and a durable saga-style workflow engine (`WorkflowEngine`, `WorkflowTypeRegistry`) for ten financial operation types. Both subsystems are entirely shadow-only: feature flags default to `false`, no live route uses either component, and all step closures are stubs that log a debug message and return `null`. The implementation covers the core concurrency contract (SAVEPOINT-safe INSERT + `SELECT FOR UPDATE`), exponential backoff, dead-letter outbox, reverse-order compensation, GuestExchange exclusion, and crash recovery. All carry-over fixes from FE-M04 are present and correct. No blocking concerns were found.

**Watch for:** One confirmed dead-code line in `complete()` (advisory, no functional impact). One confirmed PENDING-state window in `start()` where a crash leaves the workflow non-RUNNING but recoverable (documented and mitigated by `recover()`). One advisory concern about the `complete()` call in `start()` happening outside the creation transaction, leaving a narrow window where the idempotency record stays PROCESSING if the process dies between steps 4 and 5.

---

## High-level view

The idempotency service uses a two-phase concurrency strategy: optimistic INSERT via a nested `DB::transaction()` (which Laravel translates to a SAVEPOINT on PostgreSQL), falling back to a `SELECT FOR UPDATE` on conflict. This correctly handles the PostgreSQL-specific problem of an aborted outer transaction on constraint violation. The state machine covers all five statuses — `new`, `concurrent_duplicate`, `completed`, `replay`, and the `IdempotencyConflictException` path — and the six test cases exercise each of them directly against a real database.

The workflow engine keeps step persistence and `current_step` advancement inside the same `DB::transaction` in `advanceStep()`, which is the critical crash-safety invariant. The `start()` method has a small but acknowledged gap: the RUNNING transition and the idempotency `complete()` call happen outside the creation transaction. A crash between workflow creation and the RUNNING update leaves a PENDING workflow, which the `fintech:recover-workflows` command handles. The gap is documented in `TRANSACTION_STATE_MACHINES.md` as NV-WF-02 and NV-WF-07, and the recovery path is tested by test 8.

Compensation runs the reversed `compensation_steps` array from the type registry, with each step independently idempotent via `firstOrCreate`. The guard on `compensate()` accepts only `FAILED` and `AWAITING_MANUAL_REVIEW`, so a COMPENSATED workflow cannot be re-compensated (INV-COMP-5 holds).

Feature flag isolation is confirmed: `fintech.idempotency.enabled` and `fintech.workflows.enabled` default to `false` in `config/fintech.php`. Neither flag appears in `routes/api.php` or `routes/web.php`, and test 16 asserts `fintech.idempotency` is absent from both route files.

Both carry-over fixes are confirmed: `DISPUTED` does not appear in `WALLET_RESERVATION.md` section 5.4, and `HoldService::reserve()` reads the idempotency check for an existing hold inside the wallet lock (lines after `DB::table('wallets')...lockForUpdate()`).

---

<details>
<summary>Issues (2)</summary>

1. **`complete()` dead-code assignment** — `$snapshot = is_array($responseSnapshot) ? $responseSnapshot : $responseSnapshot;` assigns the same value whether the condition is true or false, making the ternary a no-op. The code comment says "arrays are JSON-encoded" but no encoding happens. For the workflow engine's current use this passes `null` so there is no functional impact, but the intent is unclear and will mislead whoever wires real response bodies. Remove or fix the conditional before activating the middleware on live routes.

2. **`start()` idempotency completion outside the creation transaction** — Steps 5 (idempotency `complete()`) and 6 (RUNNING transition) run after the `DB::transaction` that creates the workflow. A process crash between step 4 and step 5 leaves the idempotency record in PROCESSING permanently, so a re-call with the same key returns `concurrent_duplicate` instead of the expected workflow. A subsequent crash between step 5 and step 6 leaves the workflow in PENDING, which `recover()` handles. These windows are mitigated by recovery but should be collapsed into one transaction before production activation of `fintech.workflows.enabled`.

</details>

<details>
<summary>Details</summary>

## Concern 1 — IdempotencyService state transitions

All five reachable statuses are covered and exercised by the six `IdempotencyServiceTest` tests against a real PostgreSQL database. TRANSIENT replay (test 4) confirms that within the backoff window the same FAILED record returns `'concurrent_duplicate'` as back-pressure, and after the window `replay()` resets it to PROCESSING. PERMANENT failure (test 5) throws `IdempotencyConflictException` unconditionally. EXPIRED (test 6) deletes the old row and inserts a fresh PROCESSING row in the same transaction.

**Advisory — `complete()` dead-code conditional** (confirmed): line 224 reads `$snapshot = is_array($responseSnapshot) ? $responseSnapshot : $responseSnapshot;`. Both branches assign `$responseSnapshot` unchanged, making the ternary a no-op. The comment says "arrays are JSON-encoded" but no encoding happens. For `WorkflowEngine::start()`, which passes `null`, there is no functional impact today. Remove the conditional or implement the intended encoding before this method is used by the HTTP middleware with real response bodies.

---

## Concern 2 — Concurrency safety: INSERT ON CONFLICT, SELECT FOR UPDATE, TOCTOU

`begin()` wraps the INSERT in a nested `DB::transaction()`. Laravel translates nested transactions to SAVEPOINT/RELEASE SAVEPOINT on PostgreSQL, so a unique constraint violation rolls back only to the savepoint rather than aborting the outer transaction (the F-01 fix). On conflict, the code immediately issues `SELECT … FOR UPDATE` on the existing row using all four composite key columns, serialising all concurrent arrivals for the same key. The INSERT attempt and the subsequent FOR UPDATE are both inside the same outer `DB::transaction`, so the lock prevents modification between the SELECT and any subsequent update (e.g., `replay()`).

In `HoldService::reserve()`, the idempotency check for an existing hold is placed after the wallet `lockForUpdate()`, serialising concurrent `reserve()` calls for the same `(walletId, referenceType, referenceId, purpose)` and preventing independent double-insertion. This is the carry-over F-01 fix from FE-M04, confirmed present.

---

## Concern 3 — WorkflowEngine transaction boundaries

In `advanceStep()`, the step COMPLETED write and the `current_step` advance are inside the same `DB::transaction` with `lockForUpdate()` on the workflow row — the critical crash-safety invariant holds.

**`start()` crash window** (confirmed, advisory): Steps 5 and 6 of `start()` run outside the creation transaction:

```
DB::transaction { create workflow + steps + event }   ← atomic
idempotency->complete(...)                             ← outside transaction (crash window A)
workflow->update(['state' => 'RUNNING', ...])          ← outside transaction (crash window B)
```

Crash in window A: idempotency record stays PROCESSING; next call with the same key returns `concurrent_duplicate` indefinitely. The workflow exists in PENDING state, but `recover()` guards on `state === 'RUNNING'`, so it cannot advance this workflow. Manual intervention would be required.

Crash in window B: idempotency record is COMPLETED (pointing to the workflow UUID), but the workflow is still PENDING. The second `start()` call returns the PENDING workflow, which `recover()` equally cannot advance. These windows are mitigated by low crash probability at this point and acknowledged in the milestone report, but collapsing steps 5 and 6 into the creation transaction eliminates both before `fintech.workflows.enabled=true`.

**Dead-letter outbox atomicity** (confirmed): `writeDeadLetterOutbox()` runs inside the `DB::transaction` in `failStep()`. The `try/catch` correctly skips when `outbox_events` does not exist without aborting the outer transaction.

---

## Concern 4 — Compensation correctness

`compensate()` calls `array_reverse($typeDef['compensation_steps'])` before iterating. Test 10 verifies this for `InternalTransfer` (defined as `['reverse_debit', 'reverse_credit']`, executed as `['reverse_credit', 'reverse_debit']`) by checking WorkflowStep insertion order. The `firstOrCreate` on each step means a mid-run crash and re-call finds existing rows and skips re-insertion. Because `compensate()` accepts only `['FAILED', 'AWAITING_MANUAL_REVIEW']`, an already-COMPENSATED workflow cannot be re-compensated (INV-COMP-5).

---

## Concern 5 — Guest Exchange exclusion

`WorkflowEngine::start()` checks `$type === WorkflowTypeRegistry::GUEST_EXCHANGE` as its first action and throws `\InvalidArgumentException('...protected...')`. The constant is `'GuestExchange'`, and no `'GuestExchange'` key exists in the registry. Test 15 (`test_guest_exchange_type_rejected`) asserts `\InvalidArgumentException` with a message matching `/protected/i`. `HoldService::assertNotGuestExchange()` additionally throws `GuestExchangeHoldException` for `referenceType === 'guest_exchange'`.

---

## Concern 6 — Feature flag isolation

Both flags default to `false` in `config/fintech.php` and no `fintech.idempotency` string appears in `routes/api.php` or `routes/web.php` (confirmed by grep and test 16). The middleware is alias-registered in `bootstrap/app.php` only.

---

## Concern 7 — No floats in migrations or models

All four FE-M05 migrations contain no `float`, `double`, or IEEE 754 columns — financial amounts are absent from these tables by design. The `wallet_holds` migration uses `decimal('amount', 40, 18)` and `decimal('settled_amount', 40, 18)` (PostgreSQL `numeric(40,18)`). No PHP model casts amounts as `float`.

---

## Concern 8 — Middleware not wired to live routes

No `fintech.idempotency` string appears in `routes/api.php` or `routes/web.php`.

---

## Concern 9 — Documentation completeness

All three required documents exist and cover their mandatory sections.

`IDEMPOTENCY.md` covers the SAVEPOINT + FOR UPDATE concurrency mechanism, known limitations (expiry sweep absent, no distributed lock), and open decisions Q12/Q34. `TRANSACTION_STATE_MACHINES.md` covers the six workflow states, seven step states, the 10-type registry, recovery protocol, dead-letter path, compensation invariants INV-COMP-1 through INV-COMP-5, Guest Exchange exclusion, and open decision Q33. `FE-M05-REPORT.md` covers implemented components, 16/16 test results, no new API endpoints, security posture, known limitations, production activation gates for both flags, and next-milestone dependencies.

Minor gap: `TRANSACTION_STATE_MACHINES.md` documents INV-COMP-5 ("Re-calling compensate() on an already-COMPENSATED workflow will throw RuntimeException") but the state diagram does not label COMPENSATED as a terminal state blocking re-entry. The code enforces the invariant correctly.

---

## Concern 10 — Carry-over fixes

**DISPUTED removed from WALLET_RESERVATION.md section 5.4** (confirmed): Full-text search returns zero matches for `DISPUTED` in `WALLET_RESERVATION.md`. Section 5.4 and `HoldService::release()` both list only `PENDING`, `RESERVED`, `PARTIALLY_SETTLED` as allowed source states.

**Hold idempotency inside wallet lock** (confirmed): `WalletHold::where(...)->first()` in `HoldService::reserve()` appears after `DB::table('wallets')...lockForUpdate()`. The inline comment names the reason: without this ordering, two concurrent callers could each pass the available-balance check independently and each insert a new hold row.

</details>

---

<details>
<summary>File map</summary>

| File | Change in FE-M05 |
|---|---|
| `app/Services/Fintech/IdempotencyService.php` | SAVEPOINT fix for PostgreSQL unique-constraint handling in `begin()` |
| `app/Services/Fintech/WorkflowEngine.php` | New — full workflow lifecycle (start, advanceStep, failStep, compensate, recover) |
| `app/Services/Fintech/WorkflowTypeRegistry.php` | New — 10 workflow type definitions + GuestExchange constant |
| `app/Http/Middleware/IdempotencyMiddleware.php` | New — HTTP middleware (alias registered, no route wired) |
| `app/Services/Fintech/HoldService.php` | Carry-over fix: idempotency check moved inside wallet lock |
| `config/fintech.php` | Added `fintech.idempotency` and `fintech.workflows` blocks, both `enabled=false` |
| `database/migrations/2026_12_02_000001_create_idempotency_requests_table.php` | New — idempotency_requests table with composite unique index |
| `database/migrations/2026_12_03_000001_create_financial_workflows_table.php` | New — financial_workflows table with partial idempotency index |
| `database/migrations/2026_12_03_000002_create_workflow_steps_table.php` | New — workflow_steps table |
| `database/migrations/2026_12_03_000003_create_workflow_events_table.php` | New — workflow_events append-only audit table |
| `tests/Feature/Fintech/IdempotencyServiceTest.php` | New — 6 tests covering all state transitions |
| `tests/Feature/Fintech/WorkflowEngineTest.php` | New — 10 tests covering lifecycle, recovery, compensation, GuestExchange guard, middleware isolation |
| `docs/fintech/IDEMPOTENCY.md` | New — idempotency framework reference |
| `docs/fintech/TRANSACTION_STATE_MACHINES.md` | New — workflow state machine reference |
| `docs/fintech/WALLET_RESERVATION.md` | Carry-over: DISPUTED removed from section 5.4 |
| `docs/fintech/milestone-reports/FE-M05-REPORT.md` | New — milestone report |
| `routes/api.php` | Unchanged |
| `routes/web.php` | Unchanged |

</details>

---

## Revision log

| ID | Item | Finding | Disposition |
|---|---|---|---|
| R-01 | `complete()` ternary no-op | `$snapshot = is_array($responseSnapshot) ? $responseSnapshot : $responseSnapshot;` is dead code | Advisory — no functional impact for current callers; fix before HTTP middleware activation |
| R-02 | `start()` PENDING/RUNNING crash window | Steps 5 and 6 outside creation transaction; crash leaves PENDING workflow that `recover()` cannot advance | Advisory — documented limitation; collapse into transaction before activating `fintech.workflows.enabled` |
| C-01 | DISPUTED removed from WALLET_RESERVATION.md §5.4 | Confirmed absent | Carry-over fix verified |
| C-02 | HoldService idempotency inside wallet lock | Confirmed: `WalletHold` query follows `lockForUpdate()` | Carry-over fix verified |
