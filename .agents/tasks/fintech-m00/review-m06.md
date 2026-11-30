# FE-M06: External API and Webhook Reliability

FE-M06 delivers two independently shippable sections on branch `fintechEngineeringIntegration`. Section A (provider adapter layer) adds a central HTTP client with timeout/retry, a circuit-breaker hardening overhaul, an append-only provider API log with field-level redaction, and the INV-PROV-1 reconciliation guard that blocks re-attempts on ambiguous executions. Section B (webhook pipeline hardening) adds replay-protection middleware, DB-level deduplication via a unique constraint, an IP allowlist, raw payload capture, and a read-only admin explorer. The diff adds 82 new tests on top of a 742-test baseline, closing all five pre-existing test failures related to test-setup column issues and leaving only the known pre-existing `SensitiveRedactionTest` failure — itself caused by the two-phase logger UPDATE that the M06 fix converts to a second INSERT row.

**Watch for:** (confirmed) `ProvisionDepositAddress` calls `$adapter->createExecution()` directly on the adapter, bypassing `LiquidityRouter::executeOrder()` entirely — the INV-PROV-1 guard is not enforced on this code path; (confirmed) the replay-protection middleware passes through requests that have no timestamp header, so a provider that never sends a timestamp header receives full replay-protection bypass; (confirmed) `ProviderApiLogger::logResponse()` creates a companion `direction='response'` row but the `provider_responses` table only declares `ENUM('outbound','inbound')` — the value `'response'` is not in the migration's enum list.

**Verdict**: NEEDS_CHANGES

---

## High-level view

The INV-PROV-1 guard is present and correctly implemented in `LiquidityRouter::executeOrder()`, which checks `intent_state` before dispatching any new execution and throws `ProviderExecutionAmbiguousException` for `unknown` or `case_open` states. However, `ProvisionDepositAddress` calls `$adapter->createExecution()` directly — it imports `LiquidityRouter` but never uses its `executeOrder()` method — so an order whose first attempt lands in `unknown` state can be re-attempted by the job retry mechanism without hitting the guard. The design doc explicitly lists `ProvisionDepositAddress` as a second enforcement point.

Replay protection is active but admits a gap: the `WebhookTimestampValidator` middleware passes through when no timestamp header is present, and the in-controller `verifyTimestamp()` also allows missing timestamps in `local`/`testing` environments. This is a documented intentional deviation (m06-impl-webhooks §5.1) justified by compatibility with `HotfixGroupBTest`. The consequence is that any provider that omits a timestamp header gets no replay window enforcement at the middleware layer — deduplication via the `webhook_events` unique constraint remains the last-resort gate.

The `provider_responses` table enum lists `'outbound'` and `'inbound'`. The `ProviderApiLogger::logResponse()` method writes companion rows with `direction='response'`. On PostgreSQL, inserting a value outside the enum raises an exception; on SQLite (test driver), enums are stored as strings and the constraint is not enforced. The mismatch means response-side logging silently fails in production but passes all tests.

The append-only audit log, deduplication constraint, and redaction pipeline are all confirmed correct. All 16 required sections are present in `FE-M06-REPORT.md`. Guest Exchange paths show zero diff. All migrations are additive — no `DROP COLUMN`, no `DROP TABLE` in the M06 migration files. No floats found in monetary amount handling in the new service layer. Test counts: 824 total, 822 pass, 1 known pre-existing failure (`SensitiveRedactionTest`), 1 skip — above the 742 required baseline.

---

<details>
<summary>Issues (3)</summary>

1. **INV-PROV-1 guard bypass in ProvisionDepositAddress** — `ProvisionDepositAddress::handle()` calls `$adapter->createExecution($order)` directly on line 90, bypassing `LiquidityRouter::executeOrder()` and its `intent_state` check. An execution in `unknown` state can be re-attempted by the queue retry mechanism on this path. Add the same `intent_state` guard (check for `unknown`/`case_open`, throw or return early, dispatch `ReconcileProviderExecution`) before the `createExecution` call in `ProvisionDepositAddress`.

2. **`direction='response'` not in provider_responses enum** — `2026_12_10_000001_create_provider_responses_table.php` declares `$table->enum('direction', ['outbound', 'inbound'])`, but `ProviderApiLogger::logResponse()` and `logError()` insert rows with `direction='response'`. PostgreSQL will raise an exception on these inserts; SQLite silently accepts it. Either add `'response'` to the enum in a follow-up migration, or change the logger to use `'inbound'` for response rows and pair them via the `request_log_id` FK (the second-INSERT design that was already implemented for the trigger fix). The enum must match what the logger writes.

3. **Missing-timestamp replay-protection bypass** — `WebhookTimestampValidator` passes through on absent/non-numeric headers. Any provider that never sends a timestamp header receives no replay-window enforcement at the middleware layer. Document this explicitly in `WEBHOOK_SECURITY.md` and in the production activation checklist, and confirm that the downstream `webhook_events` unique constraint alone is sufficient as the dedup gate for providers that omit timestamps.

</details>

<details>
<summary>Details</summary>

## INV-PROV-1 guard gap in ProvisionDepositAddress

`LiquidityRouter::executeOrder()` correctly guards the `ProviderExecution` path: it loads any existing execution row, checks `intent_state`, throws `ProviderExecutionAmbiguousException` for `unknown`/`case_open`, and dispatches `ReconcileProviderExecution`. The design doc (m06-design.md §3.5) names both `LiquidityRouter::executeOrder()` and `ProvisionDepositAddress` as enforcement points.

`ProvisionDepositAddress::handle()` resolves a provider, then calls `$adapter->createExecution($order)` at line 90. It does not check for an existing `ProviderExecution` row with `intent_state = 'unknown'` before this call. The job has `$tries = 3`, so a failed first attempt that sets `intent_state = 'unknown'` and re-queues the job will trigger a second `createExecution` call on the third-try without reconciliation — exactly what INV-PROV-1 is designed to prevent. This is confirmed by reading both files; `ProvisionDepositAddress` was not changed in M06 (the diff for this file is empty).

The fix is straightforward: before the `$adapter->createExecution()` call, load any existing `ProviderExecution` for the order and apply the same `intent_state` guard already present in `LiquidityRouter`.

## direction='response' enum mismatch

The migration creates the `direction` column as `ENUM('outbound', 'inbound')`. After the logger was changed to use a second-INSERT pattern to avoid the append-only trigger, the new rows are written with `direction='response'` (confirmed in `ProviderApiLogger::logResponse()` and `logError()` both set `'direction' => 'response'`). PostgreSQL rejects values outside the declared enum; SQLite does not enforce enum constraints. All response-logging tests pass in SQLite-backed test runs but would fail in production PostgreSQL. The migration that adds the `'response'` direction variant (`2026_12_10_000005_add_response_direction_to_provider_responses_table.php`) referenced in the diff stat does not exist on disk — it is listed in the `git diff --stat` output but the file is not present in the repository.

## Replay-protection middleware pass-through on missing timestamp

The confirmed behaviour: `WebhookTimestampValidator` passes through unconditionally when no timestamp header is present. The design doc originally specified reject-with-422 on missing timestamp, but the implementation changed this to pass-through to avoid breaking `HotfixGroupBTest` (documented in m06-impl-webhooks §5.1). The in-controller `verifyTimestamp()` also passes missing timestamps in `local`/`testing` — the two layers are consistent.

The practical risk is narrow: an attacker who intercepts a valid webhook and replays it will be blocked by the `webhook_events` unique constraint on `(provider_id, provider_event_id)`, so there is no double-crediting path. The replay-protection gap only matters if the attacker can forge a new `provider_event_id` that wasn't previously received. The dedup constraint handles that case too. The concern is worth documenting rather than blocking, but it should be explicitly noted in the activation checklist so operators don't believe the middleware provides timestamp enforcement for all delivery paths.

## Admin explorer confirmed read-only

`WebhookExplorerController` exposes only a `GET /api/v1/admin/webhook-explorer` endpoint. No POST, PUT, PATCH, or DELETE routes are registered for this controller. The `AdminWebhookExplorerTest` includes a test asserting no replay endpoint exists. Confirmed read-only.

## Deduplication correctness

`TatumWebhookController` uses `WebhookEvent::firstOrCreate()` keyed on `(provider_id, provider_event_id)`. The table has a unique constraint on this pair. A race condition between two simultaneous deliveries is handled by catching `QueryException` on duplicate key and returning `{status: 'duplicate'}`. After `firstOrCreate`, the second path checks `wasRecentlyCreated` and updates `processing_status = 'DUPLICATE'`. The constraint is the last-resort gate; the `wasRecentlyCreated` check is the application layer. Both are confirmed in the controller source. The `WebhookDedupTest` tests confirm: same `event_id` twice returns 200 both times, only one row created, second marks DUPLICATE.

## Migration safety

All five M06 migrations are additive. The `down()` methods for new tables drop the table (acceptable for pre-production rollback) with an explicit note that they are forward-only after the first production run. No `DROP COLUMN` or `DROP TABLE` appears in the `up()` paths. The FK change in `2026_12_10_000002` (CASCADE → RESTRICT on `webhook_events.provider_id`) is a constraint tightening, not data destruction. Confirmed safe.

## Secrets in logs

`ProviderResponseRedactor` strips API keys, secrets, auth headers, and 32+ hex character runs from all log columns before INSERT. The `ProviderHttpClient` logs 429 responses with provider identifier and retry metadata only — no URL, no body. The `TatumWebhookController` logs IP addresses and network identifiers — no secrets. Confirmed clean.

## Test evidence

Post-M06: 824 tests, 822 pass, 1 failure (pre-existing `SensitiveRedactionTest` — caused by the two-phase UPDATE blocker; the M06 fix converts this to second-INSERT but the enum mismatch described above means response rows still fail in production PostgreSQL). The baseline was 742. Delta: +82 tests. The required threshold of ≥742 is met. The required pre-existing failure ceiling of ≤47 is met (now 1). The `SensitiveRedactionTest` failure is the known pre-existing issue — do not flag.

</details>

---

<details>
<summary>File map</summary>

| File | Change |
|---|---|
| `app/Contracts/LiquidityProviderInterface.php` | Added `findExecutionByClientReference()` and `supportsClientReferenceLookup()` |
| `app/DTOs/ProviderResponse.php` | New typed DTO for client-reference lookup results |
| `app/Exchange/ProviderCapabilityRegistry.php` | New — reads capability flags from `config/provider_capabilities.php` |
| `app/Exchange/LiquidityRouter.php` | Added INV-PROV-1 guard in `executeOrder()`; fixed `scopeRoutable` write-on-read |
| `app/Exchange/ProviderAdapterFactory.php` | Added production guard: refuses `sandbox` when `APP_ENV=production` |
| `app/Exchange/Providers/{ChangeNow,Changelly,SimpleSwap,FixedFloat,Sandbox}Provider.php` | Implemented `findExecutionByClientReference()` and `supportsClientReferenceLookup()` |
| `app/Services/Providers/ProviderHttpClient.php` | New central HTTP wrapper: timeouts, retry, 429 handling, logging |
| `app/Services/Providers/ProviderApiLogger.php` | New append-only logger for provider HTTP calls |
| `app/Services/Providers/ProviderResponseRedactor.php` | New field-level redaction before writing to `provider_responses` |
| `app/Services/Providers/ProviderHealthService.php` | New health state machine: HEALTHY→DEGRADED→CIRCUIT-OPEN→HALF-OPEN |
| `app/Services/Providers/ProviderExecutionGuard.php` | New INV-PROV-1 guard service |
| `app/Services/Providers/RetryPolicy.php` | New per-operation idempotency and retry configuration |
| `app/Jobs/ReconcileProviderExecution.php` | New INV-PROV-1 reconciliation job |
| `app/Http/Middleware/WebhookTimestampValidator.php` | New replay-protection middleware |
| `app/Http/Middleware/WebhookIpAllowlistMiddleware.php` | New IP allowlist middleware with CIDR support |
| `app/Http/Controllers/Admin/WebhookExplorerController.php` | New read-only admin webhook event explorer |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Added `webhook_events` persistence, dedup, `ProcessWebhookEvent` dispatch |
| `app/Models/{LiquidityProvider,ProviderExecution,WebhookEvent}.php` | Extended `$fillable`/`casts()`; fixed atomic failure increment |
| `config/provider_capabilities.php` | New — capability flags for all five providers |
| `config/providers.php` | Added HTTP timeout, retry, circuit-breaker, reconciliation config keys |
| `config/fintech.php` | Added `fintech.webhooks` block |
| `database/migrations/2026_12_10_000001_create_provider_responses_table.php` | New append-only log table with PG trigger |
| `database/migrations/2026_12_10_000006_add_m06_columns_to_liquidity_providers_table.php` | Adds `half_open_probe_allowed_at` |
| `database/migrations/2026_12_10_000007_add_m06_columns_to_provider_executions_table.php` | Adds `intent_state`, `client_reference`, `attempt` |
| `database/migrations/2026_11_30_064633_add_processing_columns_to_webhook_events_table.php` | Adds `processing_status`, `processing_attempts`, `ip_address` |
| `database/migrations/2026_12_10_000002_add_m06_columns_to_webhook_events_table.php` | Adds `source`, `signature_algo`, `received_ip`, `headers_redacted`; CASCADE→RESTRICT |
| `routes/api.php` | Tatum webhook route: added timestamp and IP allowlist middleware; admin explorer route |
| `bootstrap/app.php` | Registered `webhook.timestamp` and `webhook.ip_allowlist` middleware aliases |
| `docs/fintech/milestone-reports/FE-M06-REPORT.md` | 16-section milestone report |
| `docs/fintech/PROVIDER_INTEGRATION.md` | New provider integration guide |
| `docs/fintech/WEBHOOK_SECURITY.md` | New webhook security reference |
| `tests/Feature/Webhooks/{Timestamp,Dedup,IpAllowlist,RawPayload,AdminExplorer,Regression}Test.php` | New webhook test suite (28 tests) |
| `tests/Feature/Providers/{HttpFault,ReconcileAdopt,UnknownStatusMapping,...}Test.php` | New provider test suite (54 tests) |

Full diff: `git diff fb00b88..fintechEngineeringIntegration`

</details>
