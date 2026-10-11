# Reconciliation System Review

> Reviewed: PaymentExchange — all reconciliation files read end-to-end.
> Status: **Needs work** — solid architecture, but four concrete bugs and several gaps.

---

## 1. Summary Answer

The reconciliation system is architecturally sound and well-designed. It has two layers:

- **ReconciliationService** (5 ledger/wallet scopes, daily)
- **SwapReconciliationService** (4 swap-specific scopes, every 5 minutes)

Both layers write to the same `reconciliation_runs` / `reconciliation_items` tables for audit trail. Swap-specific problems additionally create `reconciliation_cases` rows with richer lifecycle (open → investigating → action_required → resolved). A separate `RecoveryActionsController` handles remediation.

The design principles are correctly applied: no automatic financial action, idempotent case creation, mandatory resolution reasons. **However**, four bugs and several gaps make it not yet production-safe at scale.

---

## 2. Scopes — Are All 9 Implemented?

The migration `2026_09_29_000007` defines 9 scopes in total:

| # | Scope | Service | Implemented |
|---|-------|---------|-------------|
| 1 | `wallet_balance` | ReconciliationService | ✅ Full implementation |
| 2 | `ledger_invariant` | ReconciliationService | ✅ Full implementation |
| 3 | `order_ledger` | ReconciliationService | ✅ Full implementation |
| 4 | `provider_exposure` | ReconciliationService | ✅ Full implementation |
| 5 | `webhook_events` | ReconciliationService | ✅ Full implementation |
| 6 | `payout_missing` | SwapReconciliationService | ✅ Full implementation |
| 7 | `provider_status_mismatch` | SwapReconciliationService | ✅ Full implementation |
| 8 | `deposit_mismatch` | SwapReconciliationService | ✅ Full implementation |
| 9 | `settlement_pending_too_long` | SwapReconciliationService | ✅ Full implementation |

**All 9 are implemented.** The claim in `SwapReconciliationService`'s doc comment that it has "4 scopes" is accurate; it just doesn't count the original 5.

---

## 3. Scheduler — Correctly Set Up?

File: `routes/console.php`

```php
Schedule::job(new RunSwapReconciliation)->everyFiveMinutes()->withoutOverlapping(4);
Schedule::job(new DetectStuckSwaps)->everyFiveMinutes()->withoutOverlapping(2);
```

**Assessment:** Correct. `withoutOverlapping(4)` means it skips if a prior run is still in progress (max 4 minutes lock). Since `RunSwapReconciliation::$timeout = 300` (5 minutes), there is a 1-minute window where the job can still be running when the lock expires. This is a minor timing risk but not a correctness bug — the lock expiry just allows a second run to start, not cause data corruption (idempotency handles that).

The daily `ReconcileWalletBalances` scope also runs at `00:00` via `ReconcileWalletBalances` job, separate from the `ReconciliationService::runAll()`. This is consistent.

---

## 4. Bug 1 — `openOrCreate()` Race Condition (Medium severity)

File: `app/Models/ReconciliationCase.php`, method `openOrCreate()` (line ~213)

```php
$existing = static::where('order_id', $orderId)
    ->where('case_type', $caseType)
    ->whereIn('status', self::OPEN_STATUSES)
    ->first();

if ($existing) {
    return ['case' => $existing, 'created' => false];
}

$case = static::create([...]); // ← gap between check and create
```

There is no database-level lock between the `SELECT` and the `INSERT`. Under concurrent runs (two `RunSwapReconciliation` jobs overlapping, or `VerifyPayout` and `RunSwapReconciliation` running simultaneously), both threads can pass the `$existing === null` check and both insert a new case for the same `(order_id, case_type)`.

The migration index `rec_cases_order_type_status` is a non-unique index — it allows duplicates at the DB level. Without a unique constraint on `(order_id, case_type)` filtered to open status, or a `lockForUpdate()` / `DB::transaction()` wrapper, duplicates can occur.

**Fix:** Wrap `openOrCreate()` in a `DB::transaction(function() { ... })` and add a `->lockForUpdate()` on the select, or add a partial unique index on `(order_id, case_type)` where `status IN ('open','investigating','action_required')`. The partial index approach is cleaner and database-enforced.

---

## 5. Bug 2 — `triggerRun` Async Dispatches Wrong Job (High severity)

File: `app/Http/Controllers/Api/Admin/ReconciliationController.php`, `triggerRun()` (line ~89)

```php
if ($async) {
    ReconcileWalletBalances::dispatch($date);   // ← always dispatches wallet balance job
    return response()->json(['message' => 'Reconciliation queued.'], 202);
}
```

When an admin calls `POST /v1/admin/reconciliation/runs` with `async: true` and a specific `scope` (e.g. `payout_missing`), the code ignores the `scope` and dispatches `ReconcileWalletBalances` instead. The requested scope is silently dropped. This means:

- Admin thinks they triggered a `payout_missing` reconciliation.
- A wallet balance reconciliation runs instead.
- The payout issue goes undetected.

**Fix:** Branch on `$scope` inside the `if ($async)` block. For swap scopes, dispatch `RunSwapReconciliation`; for wallet/ledger scopes, dispatch `ReconcileWalletBalances`. If no scope, dispatch both.

---

## 6. Bug 3 — `webhook_events` Scope Swaps `total_matched` and `total_warnings`

File: `app/Services/ReconciliationService.php`, `reconcileWebhookEvents()` (end of method)

```php
$run->markCompleted($checked, $checked, 0, $breaks);
```

The `markCompleted` signature is `(checked, matched, breaks, warnings = 0)`. This call passes `$breaks` as `$warnings` and hardcodes `0` for `$breaks`. The result: runs for `webhook_events` always show `total_breaks = 0` even when broken webhook events exist. Admins using the dashboard will see no alerts for failed webhooks.

The other scopes all call `markCompleted($checked, $matched, $breaks)` correctly.

**Fix:** Change to `$run->markCompleted($checked, $checked - $breaks, $breaks)` (or use the actual `$matched` variable, which is never set in this scope — that itself is a secondary issue).

---

## 7. Bug 4 — `ACTION_RETRY_PROVIDER_REQUEST` and `ACTION_VERIFY_REFUND` Unhandled

File: `app/Http/Controllers/Api/Admin/RecoveryActionsController.php`, `execute()` / `actionDescriptions()`

The `actionDescriptions()` method lists `ACTION_RETRY_PROVIDER_REQUEST` and `ACTION_VERIFY_REFUND` as valid action types that appear in route validation (`Rule::in(array_keys(...))`). The `execute()` match statement hits the `default` branch for both:

```php
default => ['ok' => false, 'message' => "Unhandled action type: {$action->action_type}"],
```

This means:
- Admins can successfully create a `RecoveryAction` record (it saves to DB with `status = in_progress`).
- The action immediately fails with "Unhandled action type."
- The action record is left as `failed`, but the admin has no indication from the API response that these types are unimplemented stubs.

**Fix:** Either implement both actions, or remove them from `actionDescriptions()` so the validation rejects them at the gate.

---

## 8. Gap 1 — `autoResolve()` is Defined but Never Called

File: `app/Models/ReconciliationCase.php`, method `autoResolve()`

The method exists but a codebase-wide search for `autoResolve` shows zero callers outside the definition. The comment says "e.g. payout found after delay" — the expected use case is that `VerifyPayout` should auto-resolve a `TYPE_PAYOUT_MISSING` case when the payout is subsequently verified. But `VerifyPayout::handleVerified()` does not call `autoResolve()`.

This means cases opened by `SwapReconciliationService` due to a missing payout at T+10 minutes, then successfully verified at T+15 minutes, remain in `open` status forever. The admin dashboard will show stale open cases.

**Fix:** In `VerifyPayout::handleVerified()`, after transitioning the order to `completed`, query for open `TYPE_PAYOUT_MISSING` / `TYPE_PAYOUT_AMOUNT_MISMATCH` cases on that order and call `autoResolve('Payout subsequently verified.')`.

---

## 9. Gap 2 — `payout_verified` Orders Included in `payout_missing` Scope Unnecessarily

File: `app/Services/SwapReconciliationService.php`, `reconcilePayoutMissing()` (line ~84)

```php
$orders = Order::whereIn('status', ['settlement_pending', 'payout_pending', 'payout_verified'])
```

Orders in `payout_verified` status have already had their payout confirmed by `VerifyPayout`. Including them in the payout-missing scan will create spurious "no blockchain_payout record" cases if a `BlockchainPayout` row happens not to exist (e.g., manually verified orders created via `ACTION_VERIFY_PAYOUT`). These orders are not missing a payout — they are waiting for final `complete()`.

**Fix:** Remove `payout_verified` from the status list, or add an explicit skip for orders whose `canTransitionTo('completed')` is true.

---

## 10. Gap 3 — `detectStatusConflict()` Does Not Cover `provider_hold` State

File: `app/Services/SwapReconciliationService.php`, `detectStatusConflict()` (line ~238)

The conflict matrix only handles three cases (execution completed/failed/settlement_pending). An execution that enters some provider-specific suspended state while the order is in `provider_hold` is not flagged. More importantly, an order in `provider_hold` with an execution status of `completed` is also not caught — the execution check skips terminal statuses:

```php
if ($order->isTerminal()) {
    $matched++;
    continue;
}
```

`provider_hold` is not a terminal status, so these orders are checked. But `detectStatusConflict('provider_hold', 'completed')` returns `null`, silently passing. A provider reporting `completed` for a held order is a meaningful conflict.

**Fix:** Add a case to `detectStatusConflict()` for `execution = completed AND order = provider_hold`.

---

## 11. Gap 4 — Duplicate Route Registrations

File: `routes/api.php`

Multiple routes are registered twice:

```
Route::get('runs/{reconciliationRun}', ...)     // line 263 × 2
Route::get('items/{reconciliationItem}', ...)   // line 265 × 2
Route::post('items/.../resolve', ...)           // line 266 × 2
Route::get('cases/{reconciliationCase}', ...)   // line 272 × 2
Route::post('cases/.../resolve', ...)           // line 273 × 2
Route::post('cases/.../escalate', ...)          // line 274 × 2
Route::post('cases/.../investigate', ...)       // line 275 × 2
```

Laravel processes both registrations; the last one wins. In practice this has no visible runtime impact today — both registrations point to the same handler. But it adds noise to `route:list` output, wastes route cache space, and indicates copy-paste during development. Should be cleaned up.

**Fix:** Remove the duplicate lines in `routes/api.php`.

---

## 12. Data Integrity — Indexes and Constraints

### `reconciliation_cases` (migration `2026_09_29_000005`)

- ✅ Composite index `rec_cases_order_type_status` on `(order_id, case_type, status)` — good for `openOrCreate()` lookups.
- ❌ **No unique constraint** on open cases per `(order_id, case_type)`. The race condition in Bug 1 is enabled by this gap. A partial unique index (where status is open/investigating/action_required) would enforce idempotency at the database level.
- ✅ Indexes on `status`, `severity`, `case_type`, `created_at` — good for dashboard queries.

### `reconciliation_runs`

- ✅ Index on `(period_date, scope)` — appropriate.
- ❌ **No unique constraint** on `(period_date, scope)`. Multiple `running` rows for the same date+scope can exist. `withoutOverlapping` prevents this for the scheduler but not for the admin `triggerRun` endpoint. Calling `triggerRun` twice quickly can create two `running` runs for the same scope.

### `reconciliation_items`

- ✅ Indexes on `(reconciliation_run_id, status)`, `(reference_type, reference_id)`, `break_type` — adequate.

---

## 13. Admin Controller — Endpoint Coverage

### `ReconciliationController` (items/runs):
| Endpoint | Present |
|----------|---------|
| `GET runs` | ✅ |
| `GET runs/{run}` | ✅ |
| `POST runs` (trigger) | ✅ |
| `GET items` | ✅ |
| `GET items/{item}` | ✅ |
| `POST items/{item}/resolve` | ✅ |
| `GET treasury` | ✅ |
| `DELETE` / bulk operations | ❌ Not present (acceptable for audit trail) |

Missing useful endpoint: **`GET runs/latest`** (get most recent run per scope) — useful for dashboard health checks.

### `ReconciliationCasesController` (cases):
| Endpoint | Present |
|----------|---------|
| `GET cases` | ✅ |
| `GET cases/summary` | ✅ |
| `GET cases/{case}` | ✅ |
| `POST cases/{case}/resolve` | ✅ with audit log |
| `POST cases/{case}/escalate` | ✅ with audit log |
| `POST cases/{case}/investigate` | ✅ with audit log |
| `POST cases/{case}/assign` | ❌ Missing — `assigned_to` field exists on the model but no endpoint writes it |
| `POST cases/{case}/auto-resolve` or bulk resolve | ❌ Missing |

**`assigned_to` field is orphaned**: the migration defines it, the model has `assignee()` relationship, the `format()` response includes `assigned_to`, but no controller method sets it. Admins cannot assign cases from the API.

### `RecoveryActionsController`:
| Endpoint | Present |
|----------|---------|
| `GET recovery-actions` | ✅ |
| `GET recovery-actions/{action}` | ✅ |
| `POST recovery-actions` | ✅ |
| `POST recovery-actions/{action}/cancel` | ✅ |
| Unimplemented action types registered | ❌ Bug 4 (see §7) |

---

## 14. `ReconciliationController` Service Mismatch

File: `app/Http/Controllers/Api/Admin/ReconciliationController.php`, constructor injection

```php
public function __construct(
    private readonly ReconciliationService $reconciliation,
) {}
```

`triggerRun()` calls `$this->reconciliation->runScope($scope, $date)` — this calls `ReconciliationService::runScope()`, which correctly delegates swap scopes to `SwapReconciliationService`. The delegation chain is correct.

However, when `$scope` is null (run all), `triggerRun()` calls `$this->reconciliation->runAll($date)`, which runs all 9 scopes synchronously in the HTTP request. For a production system this is up to a full scan of all wallets, all ledger postings, all orders, and all provider executions in a single HTTP call. This will time out under any meaningful data volume.

**Recommendation:** The `async: true` path should be the default for a full-run; synchronous should only be used for single-scope targeted runs.

---

## 15. Overall Assessment

| Area | Rating |
|------|--------|
| Architecture & design | ✅ Strong |
| Scope completeness | ✅ All 9 implemented |
| Idempotency (design intent) | ✅ Correct intent, but Bug 1 breaks it under concurrency |
| Scheduler setup | ✅ Correct |
| Admin API completeness | ⚠️ Missing case assignment endpoint |
| Data integrity | ⚠️ Missing unique constraints |
| Recovery actions | ⚠️ Two unimplemented stubs registered |
| Open case auto-resolution | ❌ `autoResolve()` never called |
| `triggerRun` async bug | ❌ Wrong job dispatched |
| `webhook_events` break count | ❌ Always reports 0 breaks |

**Verdict: Needs work before production.** The design is correct and the happy path works. Three bugs directly affect correctness in production: the `webhook_events` scope silently hides all breaks, the `triggerRun` async path dispatches the wrong job, and open cases are never auto-resolved when the underlying issue clears. The race condition is a lower-probability issue on a single worker but real on multi-worker deployments.

---

## 16. Recommended Fixes (Priority Order)

1. **Bug 3 (webhook_events breaks = 0)**: Fix `markCompleted` call in `reconcileWebhookEvents()`. One-line fix.
2. **Bug 2 (triggerRun async)**: Fix `if ($async)` branch in `triggerRun()` to respect the `$scope` parameter.
3. **Gap 1 (autoResolve never called)**: Call `autoResolve()` in `VerifyPayout::handleVerified()` for relevant case types.
4. **Bug 1 (openOrCreate race)**: Add `DB::transaction` + `lockForUpdate()` in `openOrCreate()`, or add a DB-level partial unique index.
5. **Bug 4 (unhandled action types)**: Implement or remove `retry_provider_request` and `verify_refund`.
6. **Missing unique constraint on `reconciliation_runs(period_date, scope)`**: Add to prevent duplicate runs from the admin UI.
7. **`assigned_to` endpoint missing**: Add `POST cases/{case}/assign` to `ReconciliationCasesController`.
8. **Gap 2 (payout_verified in payout_missing scan)**: Remove `payout_verified` from the status list.
9. **Gap 3 (detectStatusConflict missing provider_hold case)**: Add case for `execution=completed AND order=provider_hold`.
10. **Duplicate routes**: Clean up duplicate route registrations in `routes/api.php`.
