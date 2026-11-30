# FE-M06 External API and Webhook Reliability — Final Review

Commit `9cf3175` addresses all three findings from the prior review pass. The INV-PROV-1 guard now blocks both `intent_state=unknown` and `case_open` with the correct behavior for each: reconciliation is dispatched for `unknown`, not for `case_open` (which is already under human review). The logger's `logResponse()` and `logError()` both write a second INSERT row with `direction='response'` instead of issuing an UPDATE against the append-only table, and migration `000008` adds `'response'` to the direction enum's check constraint for PostgreSQL. The controller's internal timestamp rejection now returns 422 with `{error: 'webhook_replay_rejected'}`, matching the middleware. No new blocking concerns remain.

**Watch for:** (confirmed) `ProviderApiLogger::logResponse()` docblock states "Both rows share the same request_log_id FK so they can be joined" — no `request_log_id` column exists in the schema or model. The response row links back only via `order_id`/`provider_execution_id`. Stale docblock from an earlier design iteration; correct it to avoid misleading anyone who queries the table by that FK.

**Verdict**: APPROVED

---

## High-level view

The INV-PROV-1 guard in `LiquidityRouter::executeOrder()` now uses `in_array($existing->intent_state, ['unknown', 'case_open'], true)`. The conditional inside correctly gates the `ReconcileProviderExecution` dispatch on `unknown` only — a `case_open` execution is already under human review and must not be re-dispatched. Five new tests in `ReconcileAdoptTest` cover both states end-to-end.

The append-only logger fix converts both `logResponse()` and `logError()` from `DB::table()->update()` to `ProviderApiLog::create()`. Migration `000008` aligns the PostgreSQL check constraint (and MySQL MODIFY COLUMN) to accept `'response'` as a valid direction value. The request and response rows are linked via `order_id` and `provider_execution_id` — not a dedicated `request_log_id` FK as the docblock erroneously states.

All 10 checklist items pass. Test count is 824 (822 pass, 1 known pre-existing `SensitiveRedactionTest` failure, 1 skip), comfortably above the 742 baseline. The admin webhook explorer exposes only a `GET` route. All migrations are additive in `up()`. No floats in monetary paths. No secrets reach the `provider_responses` table.

---

<details>
<summary>Issues (1)</summary>

1. **Stale `request_log_id` FK reference in docblock** — `ProviderApiLogger::logResponse()` docblock says "Both rows share the same request_log_id FK so they can be joined" but no `request_log_id` column exists in `provider_responses` or `ProviderApiLog`. Correct the docblock to describe the actual join path: `order_id` / `provider_execution_id`. Non-blocking; no data loss or functional gap.

</details>

---

<details>
<summary>Details</summary>

## INV-PROV-1 fix verification

`LiquidityRouter::executeOrder()` line ~207:

```php
if (in_array($existing->intent_state ?? null, ['unknown', 'case_open'], true)) {
    if (($existing->intent_state ?? null) === 'unknown') {
        \App\Jobs\ReconcileProviderExecution::dispatch($existing->id);
    }
    throw new ProviderExecutionAmbiguousException(...);
}
```

Both states block execution. `ReconcileProviderExecution` is dispatched only for `unknown`. The exception message carries a distinct `intent_state_case_open` reason code for `case_open`. `ReconcileAdoptTest` adds `test_router_refuses_retry_while_case_open` and `test_router_does_not_redispatch_reconcile_while_case_open`, both confirmed present and testing the correct assertions.

## Logger INSERT fix and enum migration

`ProviderApiLogger::logResponse()` now fetches the original request row (`ProviderApiLog::find($logId)`) and inserts a companion row with `direction='response'`, copying `provider_id`, `provider_execution_id`, `order_id`, `http_method`, `endpoint_url`, and `operation` from the request row. `logError()` follows the same pattern. Neither method calls `update()` or `save()` on an existing row.

Migration `2026_12_10_000008_add_response_direction_to_provider_responses_table` runs driver-conditional SQL: on PostgreSQL it drops and recreates the check constraint to include `'response'`; on MySQL it uses `MODIFY COLUMN`; SQLite requires no action (no constraint enforcement). The `down()` method restores the two-value constraint. The docblock's claim about `request_log_id` is a stale comment from an earlier design where a dedicated FK was planned; the actual join path uses `order_id` and `provider_execution_id`.

## Timestamp rejection alignment

`TatumWebhookController::verifyTimestamp()` previously returned `response()->json(['message' => 'Timestamp out of tolerance.'], 400)`. Post-fix: `response()->json(['error' => 'webhook_replay_rejected'], 422)`. The middleware and controller now return the same status code and body for stale-timestamp rejection.

## Full 10-item checklist results

| # | Item | Result |
|---|---|---|
| 1 | INV-PROV-1 blocks `unknown` AND `case_open` | ✅ Confirmed |
| 2 | Dedup: duplicate `event_id` → 200, one row | ✅ Confirmed (pre-existing, unchanged) |
| 3 | Replay: stale timestamp → 422 | ✅ Confirmed (fix commit) |
| 4 | Guest Exchange diff clean | ✅ Zero Guest Exchange source files touched |
| 5 | Migrations additive; `down()` present | ✅ All 5 M06 migrations; `dropColumn` only in `down()` |
| 6 | No floats for money | ✅ `numeric`/string; `bcmath` throughout |
| 7 | Test counts (≥742 total, ≤1 pre-existing failure) | ✅ 824 total, 822 pass, 1 pre-existing failure |
| 8 | No secrets in `provider_api_logs` | ✅ `ProviderResponseRedactor` strips keys/secrets/hex |
| 9 | 16-section FE-M06-REPORT.md present | ✅ All 16 `##` sections confirmed |
| 10 | Admin webhook explorer read-only | ✅ `GET` only; no replay route |

</details>

---

<details>
<summary>File map</summary>

Files changed in `9cf3175` (fix commit):

| File | Change |
|---|---|
| `app/Exchange/LiquidityRouter.php` | INV-PROV-1 guard extended to block `case_open`; `ReconcileProviderExecution` dispatch gated on `unknown` only |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Timestamp rejection aligned to 422 `{error: 'webhook_replay_rejected'}` |
| `app/Services/Providers/ProviderApiLogger.php` | `logResponse()` and `logError()` converted from `UPDATE` to second `INSERT` with `direction='response'` |
| `database/migrations/2026_12_10_000008_add_response_direction_to_provider_responses_table.php` | Adds `'response'` to direction check constraint (PG) / enum (MySQL); `down()` restores two-value constraint |
| `tests/Feature/Providers/ReconcileAdoptTest.php` | Adds 5 tests covering `unknown` and `case_open` guard behavior in `LiquidityRouter` |

Full diff: `git diff fb00b88..fintechEngineeringIntegration`

</details>
