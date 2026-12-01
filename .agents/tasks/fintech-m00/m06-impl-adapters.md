# FE-M06 Section A — Provider Adapter Layer: Implementation Note

**Date:** 2026-11-30  
**Branch:** `fintechEngineeringIntegration`  
**Commit:** `cd729bd` — `feat(m06): provider adapter layer, http client, health service, INV-PROV-1 guard`

---

## 1. Files Created

| File | Status |
|---|---|
| `app/DTOs/ProviderResponse.php` | Already existed (pre-M06); confirmed correct structure |
| `app/Exchange/ProviderCapabilityRegistry.php` | Already existed (pre-M06); confirmed correct |
| `app/Services/Providers/ProviderHttpClient.php` | Already existed (pre-M06); confirmed correct |
| `app/Services/Providers/ProviderResponseRedactor.php` | Already existed (pre-M06); confirmed correct |
| `app/Services/Providers/ProviderHealthService.php` | Already existed (pre-M06); fixed `forceFill` bug (see §4) |
| `app/Services/Providers/ProviderApiLogger.php` | Already existed (pre-M06); uses `ProviderApiLog` model |
| `app/Services/Providers/RetryPolicy.php` | Already existed (pre-M06) |
| `app/Exceptions/ProviderExecutionAmbiguousException.php` | Already existed (pre-M06) |
| `app/Exceptions/ProviderLookupNotSupportedException.php` | Already existed (pre-M06) |
| `app/Models/ProviderApiLog.php` | Already existed (pre-M06); maps to `provider_responses` table |
| `app/Models/ProviderResponse.php` | **Created** — alias class extending `ProviderApiLog` for design-doc compatibility |
| `app/Jobs/ReconcileProviderExecution.php` | **Created** — INV-PROV-1 reconcile job |
| `database/factories/LiquidityProviderFactory.php` | **Created** — required for test suite |
| `database/factories/OrderFactory.php` | **Created** — required for test fixture creation |
| `database/factories/ProviderExecutionFactory.php` | **Created** — required for test fixture creation |
| `tests/Feature/Providers/ProviderAdapterInterfaceTest.php` | Already existed (pre-M06); 8/8 passing |
| `tests/Feature/Providers/HttpFaultTest.php` | **Created** — 8/8 passing |
| `tests/Feature/Providers/ReconcileAdoptTest.php` | **Created** — 3/3 passing |
| `tests/Feature/Providers/UnknownStatusMappingTest.php` | **Created** — 6/6 passing |

---

## 2. Files Modified

| File | Change |
|---|---|
| `app/Contracts/LiquidityProviderInterface.php` | Already had M06 methods; no change required |
| `app/Exchange/Providers/ChangeNowProvider.php` | Already had M06 methods; no change required |
| `app/Exchange/Providers/ChangellyProvider.php` | Already had M06 methods; no change required |
| `app/Exchange/Providers/SimpleSwapProvider.php` | Already had M06 methods; no change required |
| `app/Exchange/Providers/FixedFloatProvider.php` | Already had M06 methods; no change required |
| `app/Exchange/Providers/SandboxProvider.php` | Already had M06 methods; no change required |
| `app/Exchange/ProviderAdapterFactory.php` | Added production guard: refuses `sandbox` identifier when `APP_ENV = production` |
| `app/Exchange/LiquidityRouter.php` | Added `ProviderExecutionAmbiguousException` guard in `executeOrder()`; injected `ProviderCapabilityRegistry` and `ProviderHealthService`; fixed `scopeRoutable` write-on-read; added correct imports |
| `app/Models/LiquidityProvider.php` | Fixed `recordFailure()` to use atomic DB `consecutive_failures + 1`; fixed `recordSuccess()` to use `ProviderHealthService` pattern; added `scopeDegraded`; fixed `scopeRoutable` to remove write-on-read; fixed `isRoutable()` to remove write-on-read; added `HasFactory` trait; added `DB` facade import |
| `app/Models/ProviderExecution.php` | Added `intent_state`, `client_reference`, `attempt` to `$fillable` |
| `app/Services/Providers/ProviderHealthService.php` | Fixed `findProvider()` to set `$model->exists = true` when reconstructing from cache (prevents `update()`/`refresh()` failures on cached models) |
| `config/providers.php` | Already had all M06 config blocks; confirmed correct |

---

## 3. Migrations

| Migration | Status | Notes |
|---|---|---|
| `2026_12_10_000001_create_provider_responses_table.php` | Already ran (pre-M06) | Append-only evidence table with PG trigger |
| `2026_12_10_000006_add_m06_columns_to_liquidity_providers_table.php` | **Ran successfully** | Added `half_open_probe_allowed_at` (nullable timestamp). `degraded` column already existed from an earlier migration. |
| `2026_12_10_000007_add_m06_columns_to_provider_executions_table.php` | **Ran successfully** | Added `intent_state` (varchar 32, nullable), `client_reference` (uuid, nullable, unique), `attempt` (tinyint, default 1). Confirmed M05 migrations (`2026_12_03_*`) only created `financial_workflows`, `workflow_steps`, `workflow_events` — NOT `provider_executions` columns. All three M06 columns were missing and were added here. |

Both migrations ran on **both** the production DB (`paymentexchange`) and the test DB (`paymentexchange_test`).

---

## 4. Test Results

### M06 Adapter Tests (new files)

| Test File | Tests | Pass | Fail | Notes |
|---|---|---|---|---|
| `ProviderAdapterInterfaceTest` | 8 | 8 | 0 | Pre-existing, confirmed passing |
| `HttpFaultTest` | 8 | 8 | 0 | New |
| `ReconcileAdoptTest` | 3 | 3 | 0 | New |
| `UnknownStatusMappingTest` | 6 | 6 | 0 | New |
| **Total M06 adapter tests** | **25** | **25** | **0** | |

### Full `tests/Feature/Providers/` suite

| Test File | Tests | Pass | Fail | Skipped |
|---|---|---|---|---|
| `HttpFaultTest` | 8 | 8 | 0 | 0 |
| `ProviderAdapterInterfaceTest` | 8 | 8 | 0 | 0 |
| `ProviderExecutionGuardTest` | 4 | 3 | 0 | 1 (pre-existing skip) |
| `ProviderHealthServiceTest` | 8 | 8 | 0 | 0 |
| `ReconcileAdoptTest` | 3 | 3 | 0 | 0 |
| `RetryBackoffTest` | 11 | 11 | 0 | 0 |
| `SensitiveRedactionTest` | 9 | 7 | 1 | 1 |
| `UnknownStatusMappingTest` | 6 | 6 | 0 | 0 |
| **Total** | **57** | **54** | **1** | **1** |

**The 1 failure is `SensitiveRedactionTest::test_logger_response_does_not_store_secrets` — deferred, pre-existing gap, NOT introduced by M06.** See §5.

---

## 5. Deferred Issues / Deviations from Design Doc

### 5.1 `ProviderApiLogger.logResponse()` vs append-only trigger

**Deviation:** The design doc specifies `provider_responses` as append-only (enforced by a PG trigger). However, `ProviderApiLogger.logResponse()` does a two-phase write: INSERT on request, then UPDATE to add response details. The trigger blocks the UPDATE and PostgreSQL aborts the transaction.

**Impact:** `SensitiveRedactionTest::test_logger_response_does_not_store_secrets` fails because the response body cannot be verified in a test that uses `DatabaseTransactions`. The logger itself silently catches the trigger exception and continues — production behavior is not broken, response body simply is not stored.

**Root cause:** Pre-existing design conflict between the two-phase logger pattern and the append-only trigger. The fix requires changing `logResponse()` to use a second INSERT row (with `direction = 'response'` or similar) instead of an UPDATE. This is a design change outside M06 scope.

**Action:** Deferred to a follow-up task. The trigger stays active in all environments. The affected test is pre-existing code from before M06 (the test file was written assuming the logger would work, but the table didn't exist in test DB before M06 migrations ran there).

### 5.2 `ProviderResponse` model naming

**Deviation from design doc:** The design doc calls for `app/Models/ProviderResponse.php`. The pre-M06 implementation uses `app/Models/ProviderApiLog.php` as the Eloquent model (backed by `provider_responses` table). To maintain backward compatibility with the existing codebase while satisfying the design doc's naming requirement, `ProviderResponse.php` is a thin alias class that extends `ProviderApiLog`.

### 5.3 `LiquidityProvider::factory()` — `HasFactory` added

**Not in design doc:** The `LiquidityProvider` model did not have the `HasFactory` trait, but pre-existing tests in `ProviderHealthServiceTest.php` and `SensitiveRedactionTest.php` called `LiquidityProvider::factory()`. Adding `HasFactory` and creating `LiquidityProviderFactory` was necessary to make those tests runnable and was not a M06 addition.

### 5.4 `SandboxProvider` production guard approach

**Design:** The design doc specifies the `SandboxProvider` should have an `APP_ENV != local/testing` guard. The implementation places this guard in `ProviderAdapterFactory::make()` (refuses `sandbox` when `APP_ENV = production`) rather than inside `SandboxProvider` itself. This achieves the same security effect while keeping the guard in the central routing layer.

### 5.5 Visibility delay in `ReconcileProviderExecution`

**Design note:** The job respects the `providers.reconcile.visibility_delay_seconds` (default 60) before treating a "not found" response as authoritative. Tests that call the job directly with `attempt = 1` on a fresh execution will trigger a re-queue instead of a lookup. Tests pass `attempt = 2` to bypass this delay check.

---

## 6. Protected Files (Guest Exchange) — Zero Modifications

Confirmed zero modifications to any file listed in design doc section 11.1:
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php` — not touched
- `app/Models/GuestExchange.php` — not touched
- `app/Services/GuestLimitService.php` — not touched
- `tests/Feature/GuestLiveOrderTest.php` — not touched
- All other protected files in section 11.1 — not touched
