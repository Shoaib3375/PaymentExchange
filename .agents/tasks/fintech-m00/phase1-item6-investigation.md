# Phase 1 item 6: duplicate `ReconciliationCase` model (investigation)

Written before any code change. Branch `fintechEngineeringIntegration`, baseline `6eac609`.

## The two classes

| | `App\Models\ReconciliationCase` (base) | `App\Models\Fintech\ReconciliationCase` |
|---|---|---|
| Table | `reconciliation_cases` (implicit) | `reconciliation_cases` (explicit) |
| Origin | M12 swap reconciliation, extended in M08 (fillable, `HasFactory`) | FE-M08 commit `18ed4bf` |
| Severity constants | `low` `medium` `high` `critical` | `LOW` `MEDIUM` `HIGH` `CRITICAL` |
| Status constants | `open` `investigating` `action_required` `resolved` `auto_resolved` | `OPEN` `INVESTIGATING` `AWAITING_PROVIDER` `AWAITING_APPROVAL` `RESOLVED` `REJECTED` `ESCALATED` |
| Case type constants | 12 lowercase M12 types | 9 UPPERCASE M08 types + 3 lowercase legacy |
| Extra behaviour | `openOrCreate()`, `resolve()`, `autoResolve()`, `escalate()`, `investigate()`, scopes, relations (`order`, `assignee`, `resolver`) | `run()` relation, `isPastSla()`, `isHighOrAbove()`, `scopeBySeverity/ForRun/PastSla`, `opened_at` default on create |

## Who uses each

**Base class** (all production and test usage): `ReconciliationService` (create at lines ~160 and ~428, constants), `SwapReconciliationService`, `ProviderExecutionGuard`, `VerifyPayout`, `ReconcileProviderExecution`, `RecoveryAction`, `AppMetricsCollector`, `Admin\ReconciliationController` (`/api/v1/admin/reconciliation-engine/*`), `Api\Admin\ReconciliationCasesController`, `Api\Admin\OrderController`, `Api\Admin\RecoveryActionsController`, `ReconciliationStatusCommand`, Investigation `ReconciliationCaseController` / `ReconciliationCaseResource`, `ReconciliationCaseFactory`, tests `ReconciliationEngineTest`, `SwapFailureTest`, `SwapLifecycleTest`, `ProviderExecutionGuardTest`, Investigation tests.

**Fintech class**: exactly one reference in the whole repository: `App\Models\Fintech\ReconciliationRun::cases()` (`hasMany(ReconciliationCase::class)` resolving to the Fintech class). `Fintech\ReconciliationRun` itself is not referenced anywhere else (no controller, service, test or command). So the Fintech model is dead code today.

## What the database can actually store

Checked live on both `paymentexchange` and `paymentexchange_test` (`pg_constraint`):

- `reconciliation_cases_severity_check`: `low, medium, high, critical` (lowercase only).
- `reconciliation_cases_status_check`: `open, investigating, action_required, resolved, auto_resolved` (lowercase only).
- `reconciliation_cases_case_type_check`: 12 lowercase M12 types, 12 lowercase M08 types, and 9 UPPERCASE M08 types (`MISSING_INTERNAL`, `AMOUNT_MISMATCH`, ...).
- Both databases currently hold 0 rows in `reconciliation_cases`.

Consequences:

1. Severity and status are lowercase by constraint. The Fintech class's UPPERCASE `SEVERITY_*` / `STATUS_*` values can never be stored; any write using them fails with a CHECK violation. No stored UPPERCASE data exists or can exist, so normalising accessors/mutators are NOT required.
2. Case type casing is mixed by design and is stored exactly as the constants define it. The Fintech `TYPE_*` constants match the CHECK list; they are correct and are kept.
3. The Fintech-only statuses `AWAITING_PROVIDER`, `AWAITING_APPROVAL`, `REJECTED`, `ESCALATED` are not in the status CHECK either.

## Side finding (not fixed, out of scope)

`Admin\ReconciliationController::updateCaseStatus()` accepts `AWAITING_PROVIDER`, `AWAITING_APPROVAL`, `REJECTED`, `ESCALATED`, then stores `strtolower()` of the value (`awaiting_provider`, ...). Those lowercase values are not in `reconciliation_cases_status_check`, so those four transitions would fail with a QueryException (HTTP 500). Only `INVESTIGATING` and `RESOLVED` can succeed. Fixing it needs either a CHECK migration or a mapping change, which changes visible behaviour. It is reported, not implemented. It also relates to review-m08 issue 4 (transition whitelist).

## Resolution (no data or schema change)

Canonical model: `App\Models\ReconciliationCase` (all real usage, matches the DB constraints).

`App\Models\Fintech\ReconciliationCase` becomes a thin `@deprecated` subclass of the canonical model:

- Same table, inherits constants, fillable, casts, `openOrCreate()` and scopes.
- Drops the UPPERCASE `SEVERITY_*` and `STATUS_*` overrides (they could never be stored). It inherits the lowercase values, so `Fintech\ReconciliationCase::SEVERITY_CRITICAL === 'critical'`.
- Keeps the M08 `TYPE_*` constants unchanged (they are correct), plus its M08-only helpers (`run()`, `isPastSla()`, `isHighOrAbove()`, `scopeBySeverity/ForRun/PastSla`) and the `opened_at` default.
- Removes only the overridden `scopeOpen`/`scopeCritical`/`isOpen`/`isResolved`/`isCritical` duplicates (inherited, same semantics with lowercase values). `scopeOpen(Builder)` could not stay as an override anyway: narrowing the parameter type is a fatal LSP error in PHP.
- The Fintech-only status constants (`AWAITING_PROVIDER`, ...) are retained as deprecated, documented as non-storable, so no symbol is removed.

Normalising accessors/mutators: not added (no stored UPPERCASE data; DB forbids it).
Data migration: not needed. Nothing is rewritten.
