# FE-M06 Implementation Design

**Document:** `m06-design.md`
**Milestone:** FE-M06 — Provider and Webhook Hardening (INV-PROV-1 part 2)
**Branch:** `fintechEngineeringIntegration`
**Based on:** m06-baseline.md, FINTECH_IMPLEMENTATION_ROADMAP.md §FE-M06, FINTECH_ARCHITECTURE.md §4.4/4.9/4.12/6.8, FINTECH_GAP_ANALYSIS.md §6.x, FINTECH_ENGINEERING_AUDIT.md §7.19/9, plus direct file reads.
**Status:** DESIGN ONLY. No code is changed by this document.

---

## 1. PROVIDER ADAPTER INTERFACE

### 1.1 PHP Interface Definition

The existing `LiquidityProviderInterface` at `app/Contracts/LiquidityProviderInterface.php` is extended, not replaced. M06 adds two new methods and one constant contract. The interface lives in the same namespace and file.

```php
namespace App\Contracts;

use App\Models\Order;
use App\DTOs\ProviderResponse;

interface LiquidityProviderInterface
{
    // ── All existing methods are UNCHANGED ──────────────────────────────────
    public function identifier(): string;
    public function getCurrencies(): array;
    public function getPairs(): array;
    public function getQuote(array $request): array;
    public function lockQuote(string $providerQuoteId): array;
    public function createExecution(Order $order): array;
    public function getExecutionStatus(string $providerExecutionId): array;
    public function getDepositInstructions(Order $order): array;
    public function getSettlementStatus(string $providerExecutionId): array;
    public function cancelExecution(string $providerExecutionId): array;
    public function isAvailable(): bool;

    // ── NEW: M06 additions ───────────────────────────────────────────────────

    /**
     * Query the provider for an execution by our client_reference (UUID).
     * Used by ReconcileProviderExecution when the execution state is `unknown`.
     *
     * Return behaviour:
     *   - If found:          return ProviderResponse with status = 'found', execution details set.
     *   - If authoritatively NOT found (after provider's visibility delay): return ProviderResponse
     *     with status = 'not_found'.
     *   - If cannot answer (provider does not support lookup by client ref): throw
     *     \App\Exceptions\ProviderLookupNotSupportedException.
     *
     * @throws \App\Exceptions\ProviderException on transient failures.
     * @throws \App\Exceptions\ProviderLookupNotSupportedException when the provider
     *         has no findByClientReference capability.
     */
    public function findExecutionByClientReference(string $clientReference): ProviderResponse;

    /**
     * Whether this provider supports findExecutionByClientReference().
     * Consulted by ReconcileProviderExecution before attempting a lookup.
     * Implementations that return false will trigger the human-resolution path (AT-PROV-06).
     */
    public function supportsClientReferenceLookup(): bool;
}
```

**Decision:** `findExecutionByClientReference` returns a typed `ProviderResponse` DTO rather than a raw array because the reconciliation job makes branching decisions on the result — a typed object enforces the branch contract and prevents silent null-falls.

### 1.2 ProviderResponse DTO

**New file:** `app/DTOs/ProviderResponse.php`

```php
namespace App\DTOs;

final readonly class ProviderResponse
{
    public function __construct(
        public string  $status,                // 'found' | 'not_found'
        public ?string $providerExecutionId,   // provider's own reference, if found
        public ?string $normalizedStatus,      // our internal status string when found
        public ?string $rawStatusString,       // raw status from provider
        public ?array  $rawPayload,            // full provider response body for evidence
        public ?string $clientReference,       // echoed back to confirm match
    ) {}

    public function wasFound(): bool
    {
        return $this->status === 'found';
    }

    public function isAuthoritativelyAbsent(): bool
    {
        return $this->status === 'not_found';
    }
}
```

**Decision:** `readonly` final class. No setters. The DTO is created once by the adapter and read by the reconcile job. All fields are nullable except `status` to allow partial information when a provider returns a partial match.

### 1.3 ProviderCapabilityRegistry Design

**New file:** `app/Exchange/ProviderCapabilityRegistry.php`

The registry reads from `config/providers.php` under a `capabilities` sub-key per provider. No new DB table. Config is code-deployed and version-controlled.

**Config structure added to `config/providers.php` under each provider key:**

```php
'changenow' => [
    // ... existing keys unchanged ...
    'capabilities' => [
        'lookup_by_client_reference' => env('CHANGENOW_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('CHANGENOW_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],
],
'changelly' => [
    'capabilities' => [
        'lookup_by_client_reference' => env('CHANGELLY_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('CHANGELLY_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],
],
'simpleswap' => [
    'capabilities' => [
        'lookup_by_client_reference' => env('SIMPLESWAP_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('SIMPLESWAP_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => false,
    ],
],
'fixedfloat' => [
    'capabilities' => [
        'lookup_by_client_reference' => env('FIXEDFLOAT_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('FIXEDFLOAT_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],
],
'sandbox' => [
    'capabilities' => [
        'lookup_by_client_reference' => true,
        'webhooks_enabled'           => false,
        'fixed_rate_supported'       => true,
    ],
],
```

**Decision:** Capability flags default to `false` (most restrictive). Env vars allow per-environment overrides once a provider's API documentation confirms support. This avoids hardcoding unverified capability claims while still allowing the owner to unlock them through deployment config (Q33 answer feeds directly into env vars).

**ProviderCapabilityRegistry class:**

```php
namespace App\Exchange;

class ProviderCapabilityRegistry
{
    public function supports(string $providerIdentifier, string $capability): bool
    {
        return (bool) config("providers.{$providerIdentifier}.capabilities.{$capability}", false);
    }

    public function supportsClientReferenceLookup(string $identifier): bool
    {
        return $this->supports($identifier, 'lookup_by_client_reference');
    }

    public function webhooksEnabled(string $identifier): bool
    {
        return $this->supports($identifier, 'webhooks_enabled');
    }
}
```

### 1.4 Existing Providers — Adapter Wrapper Plan

All five existing adapters implement the two new interface methods. No existing method signatures change.

| Adapter | `supportsClientReferenceLookup()` | `findExecutionByClientReference()` behaviour |
|---|---|---|
| `ChangeNowProvider` | reads `config('providers.changenow.capabilities.lookup_by_client_reference')` — defaults false | Calls `GET /v2/exchange/by-id` with the client_reference as the id parameter if supported; maps response status via `PROVIDER_STATUS_MAP`. Throws `ProviderLookupNotSupportedException` when unsupported. |
| `ChangellyProvider` | reads from config — defaults false | Calls `getTransactions` RPC with the client reference in the external id field if supported. Throws `ProviderLookupNotSupportedException` when unsupported. |
| `SimpleSwapProvider` | reads from config — defaults false | Calls `GET /v3/exchanges/{clientReference}` if supported. Throws `ProviderLookupNotSupportedException` when unsupported. |
| `FixedFloatProvider` | reads from config — defaults false | Calls `POST /v2/order` with the token = client_reference if supported. Throws `ProviderLookupNotSupportedException` when unsupported. |
| `SandboxProvider` | always returns `true` | Returns a deterministic `ProviderResponse` based on a seeded test mapping for use in tests. Never makes network calls. |

**Decision:** Defaults are all `false` because NEEDS_VERIFICATION per the baseline. The sandbox returns `true` so the reconciliation test suite (AT-PROV-03/04/05) can exercise the happy path without real credentials.

---

## 2. PROVIDER API LOGS

### 2.1 provider_responses Table Schema

The roadmap and baseline confirm this table does not exist (gap 6.12). It is append-only evidence of every HTTP request and response made to or from a provider, storing the full exchange without overwriting history. This replaces the current pattern of overwriting `provider_executions.raw_response` on each status update.

**Migration filename:** `2026_12_10_000001_create_provider_responses_table.php`

```php
Schema::create('provider_responses', function (Blueprint $table) {
    $table->id();
    $table->uuid('uuid')->unique();

    // Which provider this call was made to or received from
    $table->foreignId('provider_id')
        ->constrained('liquidity_providers')
        ->restrictOnDelete();     // M06 rule: no cascade on evidence

    // Optional links (nullable — a response may arrive before the execution row exists)
    $table->foreignId('provider_execution_id')
        ->nullable()
        ->constrained('provider_executions')
        ->nullOnDelete();         // execution deleted during cleanup: preserve evidence

    $table->foreignId('order_id')
        ->nullable()
        ->constrained('orders')
        ->nullOnDelete();

    // Direction: 'outbound' = we called the provider; 'inbound' = provider called us (webhook)
    $table->enum('direction', ['outbound', 'inbound'])->default('outbound');

    // HTTP layer
    $table->string('http_method', 10)->nullable();      // GET, POST, etc.
    $table->text('endpoint_url')->nullable();            // REDACTED: no API key in URL (see 2.2)
    $table->unsignedSmallInteger('http_status')->nullable(); // 200, 429, 503, etc.
    $table->unsignedInteger('latency_ms')->nullable();   // round-trip milliseconds

    // Payload evidence (redacted before storage — see 2.2)
    $table->json('request_headers_redacted')->nullable(); // headers with secrets removed
    $table->json('request_body_redacted')->nullable();    // body with secrets removed
    $table->json('response_headers_redacted')->nullable();
    $table->json('response_body_redacted')->nullable();   // full raw response body, redacted

    // Classification
    $table->string('operation', 64)->nullable();   // 'createExecution', 'getStatus', 'webhook_verify', etc.
    $table->boolean('is_error')->default(false);
    $table->string('error_class', 128)->nullable();  // PHP exception class
    $table->text('error_message_redacted')->nullable();

    // Append-only marker: once written, no UPDATE is allowed by application code.
    // Enforced by convention (service layer) and a Postgres trigger added in migration.
    $table->timestamp('recorded_at')->useCurrent();

    // Indexes
    $table->index(['provider_id', 'recorded_at']);
    $table->index(['order_id', 'recorded_at']);
    $table->index(['provider_execution_id']);
    $table->index(['direction', 'is_error', 'recorded_at']);
});
```

**`down()` method:**

```php
public function down(): void
{
    // FORWARD-ONLY after first production run. This down() exists for pre-production use only.
    // Before running down() in any shared environment, take a full backup.
    Schema::dropIfExists('provider_responses');
}
```

**Append-only trigger** (added in the same migration, PostgreSQL only):

```sql
CREATE OR REPLACE FUNCTION provider_responses_no_update()
RETURNS TRIGGER LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'provider_responses rows are append-only and cannot be updated';
END;
$$;

CREATE TRIGGER trg_provider_responses_no_update
    BEFORE UPDATE ON provider_responses
    FOR EACH ROW EXECUTE FUNCTION provider_responses_no_update();
```

### 2.2 Sensitive Field Redaction Strategy

**Pattern:** reuse the `FinancialAuditRedactionService` from M03 (`app/Domain/Audit/FinancialAuditRedactionService.php`) for key/value masking logic, but apply it at the HTTP-client wrapper level before writing to `provider_responses`, not at read time.

**What is redacted and how:**

| Field | Redaction rule |
|---|---|
| `endpoint_url` | Strip query-string parameters matching `api_key`, `apikey`, `key`, `token`, `secret` with `preg_replace('/([?&](?:api_key|apikey|key|token|secret)=)[^&]*/i', '$1[REDACTED]', $url)`. SimpleSwap passes the key as a query param — this strips it. |
| `request_headers_redacted` | Remove header keys matching `x-api-key`, `x-api-signature`, `x-api-sign`, `authorization`, `x-tatum-signature` case-insensitively; replace value with `[REDACTED]`. |
| `request_body_redacted` | JSON: replace values for keys `api_key`, `apiKey`, `secret`, `private_key`, `password`, `token` with `[REDACTED]` using recursive descent. Non-JSON: store `[NON-JSON BODY REDACTED]`. |
| `response_body_redacted` | Same recursive descent on JSON keys. For Tatum response bodies, additionally strip `address` values to `[ADDRESS]`. |
| `error_message_redacted` | Replace any string matching a 32+ hex character run (potential API key) with `[REDACTED]`. |

**Redaction service:** a new `ProviderResponseRedactor` class at `app/Services/Providers/ProviderResponseRedactor.php` applies these rules. It does not inherit from `FinancialAuditRedactionService` (different context) but imports its key-matching pattern constants as a reuse point.

**Rule 6 compliance:** no secret or sensitive financial data in logs. The existing logging in provider adapters (`Log::info`, `Log::error`) must also not emit URL query strings with API keys — that is handled in the HTTP client wrapper (section 3.1).

---

## 3. API RESILIENCE

### 3.1 Timeout Values and Injection Points

**Current state:** `->timeout()` exists in each adapter (gap 6.2) with no separate connect timeout and a single configured value `PROVIDER_TIMEOUT_MS` (default 10000 ms). The roadmap requires a central HTTP wrapper.

**New central wrapper:** `app/Services/Providers/ProviderHttpClient.php`

This class wraps `Illuminate\Support\Facades\Http` and is injected into all five provider adapters. The adapters currently call `Http::` directly — the wrapper replaces all those calls and provides a single interception point for timeouts, retries, circuit-breaker counting, response logging, and redaction.

**Timeout values:**

| Timeout type | Value | Config key | Rationale |
|---|---|---|---|
| Connect timeout | 5 s | `providers.http.connect_timeout_seconds` (default 5) | Low — a connection failure is detected quickly; a slow TLS handshake likely means a network fault |
| Response timeout | 30 s | `providers.http.response_timeout_seconds` (default 30) | High enough for Changelly RSA-signed requests; well above the current 10 s but covers observed slow provider responses. The distinction between "request never sent" and "sent, outcome unknown" depends on recording the execution row BEFORE the HTTP call (M05 intent row). |

Both values are added to `config/providers.php` under a new `http` key:

```php
'http' => [
    'connect_timeout_seconds' => (int) env('PROVIDER_CONNECT_TIMEOUT_SECONDS', 5),
    'response_timeout_seconds'=> (int) env('PROVIDER_RESPONSE_TIMEOUT_SECONDS', 30),
],
```

**Injection:** each provider adapter constructor (or its `private function buildHttpClient()` / `private function post()` / `private function get()` helper method) is updated to accept or instantiate `ProviderHttpClient`. No change to the `LiquidityProviderInterface` signatures.

### 3.2 Retry Policy

**Decision:** Only idempotent or explicitly safe calls are retried automatically. Non-idempotent calls (`createExecution`, `cancelExecution`, anything that sends money) are NEVER retried by the HTTP wrapper. The M05 intent-row pattern already handles the "unknown after a create call" case via `ReconcileProviderExecution`. Wrapper-level retries are for read operations only.

| Provider | Operation | Idempotent? | Automatic retry? | Max attempts | Notes |
|---|---|---|---|---|---|
| All | `getCurrencies()` | Yes | Yes | 3 | Safe GET |
| All | `getPairs()` | Yes | Yes | 3 | Safe GET |
| All | `getQuote()` | Yes | Yes | 3 | Reads only; same amount → same response |
| All | `lockQuote()` | No | No | 1 | Locking a quote twice creates duplicate locks |
| All | `createExecution()` | No | **Never** | 1 | Sending an order is non-idempotent; M05 intent row handles recovery |
| All | `getExecutionStatus()` | Yes | Yes | 3 | Pure read |
| All | `getDepositInstructions()` | Yes | Yes | 3 | Pure read; same execution → same address |
| All | `getSettlementStatus()` | Yes | Yes | 3 | Pure read |
| All | `cancelExecution()` | No | No | 1 | Cancel twice = error; first try is authoritative |
| All | `findExecutionByClientReference()` | Yes | Yes | 3 | Reconcile lookup; pure read |
| ChangeNOW | Quote (GET `/v2/exchange/estimated-amount`) | Yes | Yes | 3 | — |
| ChangeNOW | Create (`POST /v2/exchange`) | No | Never | 1 | — |
| Changelly | Any RPC `getExchangeAmount` | Yes | Yes | 3 | — |
| Changelly | Any RPC `createTransaction` | No | Never | 1 | — |
| SimpleSwap | `GET /v3/estimates` | Yes | Yes | 3 | — |
| SimpleSwap | `POST /v3/exchanges` | No | Never | 1 | — |
| FixedFloat | `POST /price` | Yes | Yes | 3 | FixedFloat uses POST for all endpoints but price is read-only |
| FixedFloat | `POST /create` | No | Never | 1 | — |
| FixedFloat | `POST /order` (status poll) | Yes | Yes | 3 | — |

### 3.3 Exponential Backoff + Jitter Algorithm

**Chosen algorithm:** Full-jitter exponential backoff (AWS whitepaper standard).

```
sleep = random(0, min(cap, base * 2^attempt))
```

Where:
- `base = 1000 ms` (config key `providers.http.retry_base_ms`, default 1000)
- `cap = 30000 ms` (config key `providers.http.retry_cap_ms`, default 30000)
- `attempt` = 0-indexed retry count (0 for first retry)
- `random` = `mt_rand(0, $cap_ms)` where the cap is `min($cap, $base * (2 ** $attempt))`

**Rationale:** Full jitter spreads retry storms across multiple provider calls that all hit a brief outage simultaneously. Pure exponential without jitter causes synchronized retry bursts. Decorrelated jitter adds further spread but requires state between calls that the stateless HTTP wrapper does not maintain. Full jitter is simpler and has the same average spread for our traffic volume.

**Implementation:** inside `ProviderHttpClient::executeWithRetry(callable $fn, int $maxAttempts, bool $idempotent)`. Non-idempotent calls pass `$idempotent = false` and `$maxAttempts = 1`; the method throws immediately after one failure.

### 3.4 429 Handling Strategy

A `429 Too Many Requests` response is handled as follows:

1. Read the `Retry-After` header. If present and an integer, sleep that many seconds (capped at `providers.http.retry_cap_ms / 1000`). If absent, use the full-jitter backoff.
2. 429 is treated as a **transient error** — it is included in the retry count for read operations.
3. 429 is **not** counted as a provider health failure (not incremented in `consecutive_failures`). Rate-limiting is not an indicator of provider degradation.
4. For `createExecution` calls: a 429 that arrives **before** the provider accepted the request is a clean failure (no execution was created). Set `intent_state = intent` (unchanged from before call), increment a separate `rate_limited_at` timestamp on the intent row, and re-queue after the backoff. A 429 that arrives **after** the HTTP bytes were sent is indeterminate and treated as `unknown` (see section 3.5).
5. `ProviderHttpClient` logs a warning at each 429 with provider identifier, endpoint, and the `Retry-After` value. No sensitive data in the log.

### 3.5 INV-PROV-1 ProviderExecutionGuard Design

**Requirement (from roadmap):** An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider.

**Guard implementation location:** `app/Jobs/ReconcileProviderExecution.php` (new job) plus enforcement assertions in `LiquidityRouter::executeOrder()` and `ProvisionDepositAddress`.

#### Guard flow

```
State check at LiquidityRouter::executeOrder() entry:
  IF execution exists for this order AND intent_state = 'unknown':
      THROW ProviderExecutionAmbiguousException (blocks create; not retried by caller)
      → ReconcileProviderExecution job is dispatched if not already queued

ReconcileProviderExecution job:
  1. Load provider_executions row with intent_state = 'unknown'
  2. Load original provider via provider_id FK
  3. IF provider.supportsClientReferenceLookup() = true:
       Call provider.findExecutionByClientReference(client_reference)
       CASE 'found':
         → Update provider_executions: intent_state = 'submitted', provider_execution_id = response.providerExecutionId
         → Dispatch SyncExecutionStatus
       CASE 'not_found' (authoritative, after provider's visibility window):
         → Update provider_executions: intent_state = 'failed_safe'
         → Re-queue ProvisionDepositAddress with the SAME client_reference and SAME provider
     ELSE (supportsClientReferenceLookup() = false):
       → Update provider_executions: intent_state = 'case_open'
       → Create reconciliation_cases row with type = 'provider_execution_unknown'
       → Open operator alert via OperatorAlert (requires permission 'provider.execution.resolve')
  4. After max_attempts (config: providers.reconcile.max_attempts default 5) with no resolution:
       → Update provider_executions: intent_state = 'case_open' (if not already)
       → Create reconciliation_cases row (or reuse open case)
       → Final alert
```

#### What constitutes "ambiguous"

A provider execution is ambiguous when `intent_state = 'unknown'`. This state is set by `LiquidityRouter::executeOrder()` in any of these conditions:
- HTTP response code 5xx
- TCP timeout or `ConnectionException` after the HTTP bytes were sent (or when it cannot be determined whether bytes were sent)
- 429 response after the connection was established (bytes may have been received by the provider)
- Response body is non-parseable JSON
- Response body is parseable but `provider_execution_id` field is missing or null
- PHP exception thrown after the HTTP call (the call may have been received by the provider)

NOT ambiguous (clean failure, `intent_state = 'failed_definite'`):
- 400 Bad Request or 422 Unprocessable Entity (provider rejected our request; execution was never created)
- `ProviderFatalException` with explicit "not supported" or "invalid pair" reason

NOT ambiguous (success, `intent_state = 'submitted'`):
- 200/201 response with valid `provider_execution_id` returned

#### How to query the original provider's status

Via `findExecutionByClientReference(string $clientReference)` on the original adapter. The `client_reference` is a UUID generated by M05 and stored in `provider_executions.client_reference` before the call. Each provider adapter's implementation translates the client reference to its own query mechanism (see section 1.4).

**Provider visibility delay** (the time after which a "not found" response is authoritative): defaults to `providers.reconcile.visibility_delay_seconds` (default 60). This delay must elapse from the `created_at` of the intent row before treating a "not found" as authoritative. During the delay window, `ReconcileProviderExecution` re-queues itself with backoff (uses full-jitter, same algorithm as section 3.3).

#### What "flag for manual review" means concretely

1. **DB column:** `provider_executions.intent_state` is set to `'case_open'`.
2. **Reconciliation case:** A row is inserted into `reconciliation_cases` with:
   - `type = 'provider_execution_unknown'`
   - `reference_type = 'provider_execution'`, `reference_id = provider_executions.id`
   - `status = 'open'`
   - `description = "Provider {identifier} execution {client_reference} could not be reconciled automatically"`
   - `assigned_permission = 'provider.execution.resolve'`
3. **Operator alert:** `OperatorAlert::fire('provider_execution_case_open', [...])` — this writes a log entry at ALERT level and (when M09a permissions are live) will trigger a notification to users with `provider.execution.resolve` permission.
4. The order's status is NOT changed by the guard. The order stays in its current state (`execution_pending` or similar) until a human with `provider.execution.resolve` decides:
   - `adopt`: manually supply the `provider_execution_id` and mark `intent_state = 'submitted'`
   - `cancel`: mark `intent_state = 'failed_safe'` and trigger a provider cancel attempt

No automatic retry or failover happens while `intent_state = 'case_open'`. The guard check in `LiquidityRouter::executeOrder()` and `ProvisionDepositAddress` blocks both.

---

## 4. PROVIDER HEALTH SERVICE

### 4.1 State Machine

```
                    ┌──────────────────────────────────┐
                    │                                  │
                    ▼                                  │
  ┌──────────┐  failure    ┌─────────┐  failure    ┌──┴────────┐
  │ HEALTHY  │ ──────────► │DEGRADED │ ──────────► │CIRCUIT-   │
  │          │             │         │             │OPEN       │
  └──────────┘             └─────────┘             └───────────┘
       ▲                       ▲                        │
       │ probe_success          │ probe_success (half-   │ after open_seconds:
       └───────────────────────┘ open probe succeeds)   ▼ probe attempted
                                                   ┌──────────┐
                                                   │HALF-OPEN │
                                                   │ (single  │
                                                   │  probe)  │
                                                   └──────────┘
                                                       │ probe_fail
                                                       ▼
                                                 back to CIRCUIT-OPEN
```

**States:**
- `HEALTHY`: consecutive failures = 0 and circuit is not open
- `DEGRADED`: consecutive failures >= `degraded_threshold` (default 2) and < `failure_threshold` (default 5)
- `CIRCUIT-OPEN`: consecutive failures >= `failure_threshold` OR circuit manually opened
- `HALF-OPEN`: circuit was open, `circuit_open_until` has passed, a single probe attempt is allowed

**Transitions:**
- Any success → reset `consecutive_failures` to 0 → `HEALTHY`
- Any health failure → increment `consecutive_failures` → `DEGRADED` if threshold crossed, `CIRCUIT-OPEN` if failure_threshold crossed
- Business errors (4xx rejections for valid requests) are NOT counted as health failures (gap 6.4 existing breaker bug — it currently counts them)
- Circuit opens → set `circuit_open_until = now() + open_seconds`; `circuit_open = true`
- `circuit_open_until` expires → state becomes `HALF-OPEN`; next call attempt is the probe
- Probe succeeds → `circuit_open = false`, `consecutive_failures = 0` → `HEALTHY`
- Probe fails → reset `circuit_open_until = now() + open_seconds` → back to `CIRCUIT-OPEN`

### 4.2 Storage Mechanism

**Decision:** The `liquidity_providers` table (already exists, with `circuit_open`, `circuit_open_until`, `consecutive_failures` columns). No new table. Redis is used for a fast atomic counter, with the DB as the durable state.

**Atomic counter fix (gap 6.4):** The existing `recordFailure()` / `recordSuccess()` methods on `LiquidityProvider` model perform non-atomic `consecutive_failures + 1`. Replace with a PostgreSQL atomic increment:

```sql
UPDATE liquidity_providers
SET consecutive_failures = consecutive_failures + 1,
    circuit_open = CASE WHEN consecutive_failures + 1 >= failure_threshold THEN TRUE ELSE circuit_open END,
    circuit_open_until = CASE WHEN consecutive_failures + 1 >= failure_threshold THEN NOW() + INTERVAL '60 seconds' ELSE circuit_open_until END,
    updated_at = NOW()
WHERE id = ?
```

Executed via `DB::statement` or a `whereKey()->update()` with raw expressions inside a `DB::transaction` to prevent race between read and write. Redis cache (`provider_health:{id}`) stores the last known state with a 10-second TTL so the router can check availability without a DB hit on every quote request. Cache is invalidated on each state change.

**New column added in M06 migration:** `liquidity_providers.degraded` (boolean, default false) to represent the `DEGRADED` intermediate state, and `half_open_probe_allowed_at` (timestamp, nullable) for the half-open probe window.

### 4.3 Thresholds and Reset Logic

All values in `config/providers.php` under `circuit_breaker`:

```php
'circuit_breaker' => [
    'failure_threshold'  => (int) env('PROVIDER_FAILURE_THRESHOLD', 5),   // existing
    'degraded_threshold' => (int) env('PROVIDER_DEGRADED_THRESHOLD', 2),  // new
    'open_seconds'       => (int) env('PROVIDER_CIRCUIT_OPEN_SECONDS', 60), // existing
    'half_open_probe_delay_seconds' => (int) env('PROVIDER_HALF_OPEN_PROBE_DELAY', 30), // new
    'health_check_interval_seconds' => (int) env('PROVIDER_HEALTH_CHECK_INTERVAL', 300), // new
],
```

**Reset logic:**
- Success resets `consecutive_failures = 0`, `circuit_open = false`, `circuit_open_until = null`, `degraded = false`.
- Manual reset via admin action (future M09b approval action) sets the same columns.
- A scheduled job `SyncProviderStatuses` already runs; it is extended to call `ProviderHealthService::sweep()` which moves expired open circuits to half-open by setting `half_open_probe_allowed_at = now()`.

---

## 5. WEBHOOK PIPELINE GAPS

The webhook pipeline steps (a through m as per task spec / roadmap AT-M06-xx) are assessed below.

### 5.1 Pipeline Step Assessment

| Step | Label | EXISTS or MISSING | Evidence |
|---|---|---|---|
| a | Receive raw body before parsing | EXISTS | `VerifyProviderWebhook.php:$rawBody = $request->getContent()` stores raw body before JSON decode; also `TatumWebhookController::receive()` calls `$request->getContent()` directly. |
| b | Validate HMAC signature | EXISTS (providers), PARTIAL (Tatum) | `VerifyProviderWebhook.php` has correct `str_starts_with` / `substr` prefix removal (H3 fixed). Tatum: `verifySignature()` exists but uses SHA-512 hex; scheme NEEDS_VERIFICATION against real delivery. |
| c | Timestamp replay window check | EXISTS (providers), MISSING (Tatum) | `VerifyProviderWebhook::verifyTimestamp()` checks `X-Timestamp` / `X-Webhook-Timestamp`. Tatum controller has no timestamp check. |
| d | Persist raw body to `webhook_events` | EXISTS (providers), MISSING (Tatum) | `WebhookController` for providers persists to `webhook_events` before dispatch. `TatumWebhookController` dispatches `RecordBlockchainDeposit` without persisting to `webhook_events`. |
| e | Deduplication by event ID | EXISTS (providers), PARTIAL (Tatum) | `webhook_events` unique `(provider_id, provider_event_id)` for providers. Tatum: `BlockchainDeposit` unique `(tx_hash, network_identifier)` deduplicates at job level, not at receipt. |
| f | Acknowledge 200 immediately | EXISTS | Both controllers return 200 immediately; processing is async. |
| g | Idempotent processing via `ProcessWebhookEvent` | EXISTS (providers), MISSING (Tatum) | `ProcessWebhookEvent` checks `isProcessed()` before acting. Tatum dispatches `RecordBlockchainDeposit` directly without the `webhook_events` pipeline. |
| h | Asset and network gate before state change | MISSING | `RecordBlockchainDeposit` compares amount only (gap 6.1). `ProcessWebhookEvent::handleDeposit` uses `$payload['amount'] ?? $order->sell_amount` (gap 6.2). No asset_key or contract check. |
| i | Independent chain verification before `deposit_confirmed` | MISSING | `RecordBlockchainDeposit` trusts the payload amount and confirmations. No second-source fetch. |
| j | Store raw on-chain integer units with decimals | MISSING | `blockchain_deposits.received_amount` stores a float-parsed decimal (gap 6.8, A11); no `raw_amount_units` column. `TatumBlockchainScanner.php:527` does `(float)`. |
| k | Missing confirmations treated as unverified (not 1) | MISSING | `RecordBlockchainDeposit::requiredConfirmations()` needs verification; baseline notes `confirmations ?? 1` default in `VerifyPayout.php` (gap 6.5). |
| l | Reorg / late deposit handling with `unmatched_deposits` | MISSING | No `unmatched_deposits` table (gap 6.13). Late deposits to closed orders are logged and ignored (`TatumWebhookController`: "no active order found — ignoring"). |
| m | Admin webhook explorer with permission gate | PARTIAL | `WebhookEventController` exists with index/show/retry. No permission gate (`can:` check absent — only the flat `admin` middleware applies). No filter by date range. No `source` column distinguishing Tatum vs provider webhooks. |

### 5.2 Implementation Plan for Each MISSING Step

**Step b — Tatum signature scheme (gap 6.4):**
- NEEDS_VERIFICATION: the current code uses `hash_hmac('sha512', $rawBody, $secret)` (hex). Tatum documentation reportedly specifies Base64. Resolution: before implementation, test against a real Tatum delivery or compare with Tatum's SDK. Design decision: support both formats with a config toggle `config('tatum.signature_format')` = `hex_sha512` (current) or `base64_sha512`. Constant-time comparison used in both paths. If owner confirms the scheme via Q-Tatum, one path is removed.

**Step c — Tatum timestamp replay (gap 6.3 related):**
- Add timestamp check to `TatumWebhookController::verifySignature()` or as a separate `verifyTimestamp()` method. Read `X-Tatum-Signature-Timestamp` header (or `X-Timestamp`; exact header name is NEEDS_VERIFICATION). Tolerance = `config('providers.webhook.timestamp_tolerance_seconds', 300)`. Missing timestamp: reject in production, accept in local/testing (consistent with H5 rule).

**Step d — Tatum persistence to `webhook_events` (gap 6.3):**
- In `TatumWebhookController::receive()`, after signature and network check, before dispatching `RecordBlockchainDeposit`:
  1. Create a `WebhookEvent` row: `provider_id` = the Tatum provider record (a `liquidity_providers` row with `identifier = 'tatum'`; this row must exist — create a seeder or migration check), `provider_event_id = $tx->txHash . ':' . $networkIdentifier`, `event_type = 'deposit.incoming'`, `payload = $payload`, `raw_body = $rawBody`, `source = 'tatum'` (new column — see section 6).
  2. Dispatch `ProcessWebhookEvent` with the new row's id. Remove the direct dispatch of `RecordBlockchainDeposit` from the controller; it becomes the responsibility of `ProcessWebhookEvent::handleDeposit`.
  - **Impact on guest orders:** `ProcessWebhookEvent` already handles `deposit.detected` / `deposit.confirmed` events and calls `RecordBlockchainDeposit::dispatch()`. Guest orders go through the same path. No change to guest behaviour. Guest regression test AT-M06-14 must verify this.

**Step e — Tatum deduplication at receipt:**
- After step d is implemented, the `webhook_events` unique constraint `(provider_id, provider_event_id)` provides the same deduplication as for other providers. The key `txHash:network` is unique per real event.

**Step h — Asset and network gate (gaps 6.1, 6.2):**
- In `RecordBlockchainDeposit::handle()`, after loading the order:
  1. If `config('fintech.webhooks.verify_onchain')` is off (shadow only): proceed as now but write a reconciliation_item when asset/network does not match.
  2. When flag is on: resolve the order's sell currency to its `asset_key` using the M01 `AssetRegistry`. Compare with the deposit's `networkIdentifier` (normalized via `AssetRegistry::resolveNetworkCode()`) and `currencyCode`. Mismatch → insert row into `unmatched_deposits` and transition order to `reconciliation_required`. Never default missing payload amount to `$order->sell_amount`.
- In `ProcessWebhookEvent::handleDeposit()`: remove the `$payload['amount'] ?? $order->sell_amount` fallback. Missing amount = unknown = write to `unmatched_deposits`.
- **Guest orders:** these changes are behaviour-preserving for guests on the normal path (correct asset, correct network, valid amount). Mismatch handling for guests follows the same `unmatched_deposits` path as for registered users. GX-2 applies if the behaviour change is visible to guest users; shadow mode (flag off) prevents any guest-visible change initially.

**Step i — Independent chain verification (gap 6.6, Q8):**
- Deferred to Q8 resolution (Tatum REST recommended as second source). Design: after `confirmations >= required_confirmations`, call `TatumBlockchainScanner::fetchTransaction(txHash, network)` (a new method on the existing scanner) to re-fetch on-chain data independently. Store `evidence_source = 'tatum_rest'`, `evidence_fetched_at`, `evidence_block_height`, `evidence_block_hash` in `blockchain_deposits`. Flag `fintech.webhooks.verify_onchain` gates this path. Shadow mode: fetch and compare but do not block the deposit confirm.

**Step j — Raw on-chain integer units (gap 6.8):**
- Add `raw_amount_units` (string, 78 chars max for uint256) and `asset_decimals` (tinyint) columns to `blockchain_deposits` (see section 6, migration). `TatumBlockchainScanner::normalizeWebhook()` currently calls `(float)` at line 527 — replace with string conversion. Store the raw integer unit string and the decimals value from `asset_networks` (via `AssetRegistry::decimalsForAssetKey()`). The `received_amount` decimal is then derived from these two columns without floating-point loss.

**Step k — Missing confirmations treated as unverified:**
- `RecordBlockchainDeposit::requiredConfirmations()` currently uses a config map. Add a guard: if `$this->confirmations === null` or `$this->confirmations < 0`, set the deposit status to `confirming` (not `confirmed`) regardless of the required threshold. The job signature already passes `int $confirmations` — verify that `TatumWebhookController` passes `$tx->confirmations` (not null-defaulted). Removal of `confirmations ?? 1` in `VerifyPayout.php:~260`: a separate change in that file, same migration window.

**Step l — Unmatched deposits (gap 6.13):**
- New table `unmatched_deposits` (see section 6, migration). `TatumWebhookController`: when no order is found for a deposit address, instead of logging and returning 200, insert into `unmatched_deposits` and open a reconciliation case. The existing "no active order found — ignoring" path is replaced with the `unmatched_deposits` insert.

**Step m — Admin webhook explorer permission gate:**
- Add `$this->middleware('can:view-webhooks')` (or the equivalent policy/gate from M09a) to `WebhookEventController`. For the M06 implementation this uses a stub gate that any admin can pass (since M09a permissions are not live), consistent with the pattern used by `FinancialAuditLogController` (`can:view-audit-log` stub). The explorer route gains a `source` filter and a `date_from` / `date_to` filter (see section 8).

---

## 6. WEBHOOK_EVENTS TABLE

### 6.1 Existing Schema Assessment

The table already exists (`database/migrations/2026_08_31_150000_create_webhook_events_table.php`). It has: `id`, `uuid`, `provider_id` FK, `provider_event_id`, unique `(provider_id, provider_event_id)`, `event_type`, `payload`, `raw_body`, `signature`, `order_id` FK, `status` enum, `attempt_count`, `last_error`, `processed_at`, timestamps. The FK on `provider_id` uses `cascadeOnDelete()`.

### 6.2 M06 Additions (alter migration)

**New migration filename:** `2026_12_10_000002_add_m06_columns_to_webhook_events_table.php`

Adds the following columns and changes:

```php
Schema::table('webhook_events', function (Blueprint $table) {
    // Source distinguishes Tatum webhooks from provider liquidity webhooks
    $table->string('source', 32)->default('provider')->after('uuid');
    // source values: 'provider' (existing), 'tatum'

    // Signature algorithm used for this delivery (per-provider, per-delivery evidence)
    $table->string('signature_algo', 32)->nullable()->after('signature');
    // e.g. 'hmac_sha256', 'hmac_sha512_hex', 'hmac_sha512_base64', 'rsa_sha256'

    // Receiving IP (for allowlist cross-reference — see section 7)
    $table->string('received_ip', 45)->nullable()->after('signature_algo');
    // 45 chars supports IPv6 addresses

    // Redacted headers stored for audit (HTTP headers with secrets removed)
    $table->json('headers_redacted')->nullable()->after('received_ip');

    // Change cascadeOnDelete to restrictOnDelete on provider_id FK
    // (cannot do in-place via Blueprint; handled via raw SQL or separate migration)
    // See migration body below for the FK constraint rename.
});
```

**FK change (`provider_id` from cascade to restrict):**

This requires dropping and recreating the FK constraint. The existing `webhook_events` table's `provider_id` FK uses `cascadeOnDelete()` — a provider delete would cascade into webhook event rows. The roadmap requires `restrict`. This is done in the same M06 migration with:

```sql
ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_provider_id_foreign;
ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_provider_id_foreign
    FOREIGN KEY (provider_id) REFERENCES liquidity_providers(id) ON DELETE RESTRICT;
```

**New indexes:**

```php
$table->index(['source', 'created_at']);
$table->index(['received_ip', 'created_at']);
```

**`down()` method:**

```php
public function down(): void
{
    Schema::table('webhook_events', function (Blueprint $table) {
        $table->dropColumn(['source', 'signature_algo', 'received_ip', 'headers_redacted']);
        $table->dropIndex(['source', 'created_at']);
        $table->dropIndex(['received_ip', 'created_at']);
    });
    // Note: FK constraint change is not reversed in down() — forward-only for FK safety.
}
```

### 6.3 Encryption Decision for raw_payload (Q10 reference)

**Decision:** No encryption of `raw_body` / `payload` at the application layer in M06. Rationale: Q10 (encryption key management and retention/erasure law) is an open decision that must be resolved by counsel before an encryption strategy is chosen. Encrypting now with an ad-hoc scheme creates a bigger migration problem than deferring. The `webhook_events` table stores webhook metadata, not direct user PII — the raw body may contain addresses and amounts but not identity credentials. Filesystem / disk encryption at the PostgreSQL level (outside the scope of these migrations) provides baseline protection. The roadmap's `FinancialAuditRedactionService` stub (gap 3.3, partially implemented) applies at read time for the admin explorer endpoint. M06 does not add a new encryption mechanism; it defers to Q10.

---

## 7. WEBHOOK HARDENING

### 7.1 Timestamp Replay Window Config Key and Default

**Config key:** `providers.webhook.timestamp_tolerance_seconds`
**Current value:** `(int) env('WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS', 300)` (5 minutes)
**Location:** `config/providers.php` under `webhook` key (already exists)
**Decision:** Retain the 300-second default. It is industry-standard (Stripe uses 300 s; Tatum and others use similar). The config key is already present; M06 adds Tatum to the consumers of this key (currently only `VerifyProviderWebhook` reads it). The Tatum controller will use the same key.

A separate replay-protection mechanism exists via the `webhook_events` unique `(provider_id, provider_event_id)` constraint. The timestamp window is a first-line check that triggers before the DB write, avoiding unnecessary inserts.

### 7.2 IP Allowlist Config Structure

No IP allowlist is enforced today. M06 designs the structure but does not enforce it in production without M09a gate (changing crediting behaviour requires the governance gate).

**Config structure added to `config/providers.php`:**

```php
'ip_allowlist' => [
    'enabled' => (bool) env('PROVIDER_WEBHOOK_IP_ALLOWLIST_ENABLED', false),
    'providers' => [
        // 'changenow' => ['203.0.113.0/24'],   // placeholder — owner must supply real CIDRs
        // 'tatum'     => ['1.2.3.4'],           // placeholder
    ],
],
```

**Enforcement location:** `VerifyProviderWebhook` middleware, after provider resolution and before signature check. When `enabled = true`: `if (!$this->ipIsAllowed($request->ip(), $providerIdentifier)) return 401`. The check uses `Symfony\Component\HttpFoundation\IpUtils::checkIp()`. When `enabled = false`: skip check, log the IP to `webhook_events.received_ip` for future allowlist population.

**Tatum IP allowlist:** same mechanism applied in `TatumWebhookController`, reading from `config('providers.ip_allowlist.providers.tatum', [])`. Actual Tatum CIDR ranges are NEEDS_VERIFICATION (must be confirmed from Tatum's documentation before enabling).

### 7.3 Per-Provider Signature Verification Gaps

| Provider | Current state | Gap | M06 action |
|---|---|---|---|
| ChangeNOW | Generic `VerifyProviderWebhook`: HMAC-SHA256 with `CHANGENOW_WEBHOOK_SECRET`. Header tried: `X-Signature`, `X-Webhook-Signature`, `X-Signature-256`. | ChangeNOW's exact header is NEEDS_VERIFICATION. | Verify against ChangeNOW documentation; add per-provider header config key `config('providers.changenow.webhook_header')`. Default `X-Signature`. |
| Changelly | Same generic middleware. No `webhook_secret` in `config/providers.php` for Changelly. | No Changelly webhook secret configured. Changelly uses RSA-SHA256 for requests (outbound). Its webhook signature scheme is NEEDS_VERIFICATION. | Add `CHANGELLY_WEBHOOK_SECRET` env var and config key. If Changelly uses a different algorithm (e.g. RSA), add an algorithm config key `config('providers.changelly.webhook_algo')` and a separate signature verification path in the middleware. Default to 'hmac_sha256'. |
| SimpleSwap | Same generic middleware. `SIMPLESWAP_API_KEY` is used for outbound requests (query param). | No `SIMPLESWAP_WEBHOOK_SECRET` in config. SimpleSwap webhook scheme is NEEDS_VERIFICATION. | Add `SIMPLESWAP_WEBHOOK_SECRET` env var and config key. SimpleSwap API key appears as a URL query param (gap 6.14) — this is an outbound concern, handled by `ProviderResponseRedactor` (section 2.2). |
| FixedFloat | Same generic middleware. | No `FIXEDFLOAT_WEBHOOK_SECRET` in config. FixedFloat uses HMAC-SHA256 for outbound signing; webhook signing scheme is NEEDS_VERIFICATION. | Add `FIXEDFLOAT_WEBHOOK_SECRET` env var and config key. |
| Tatum | Dedicated controller. Uses `hash_hmac('sha512', $rawBody, $secret)` hex comparison. | Tatum scheme may be Base64, not hex (gap 6.4). Header name also NEEDS_VERIFICATION. | Support both schemes via `config('tatum.signature_format')`. Add constant-time compare. |

**Per-provider algorithm config (new addition to `config/providers.php`):**

```php
'changenow' => [
    // ... existing ...
    'webhook_header' => env('CHANGENOW_WEBHOOK_HEADER', 'X-Signature'),
    'webhook_algo'   => env('CHANGENOW_WEBHOOK_ALGO', 'hmac_sha256'),
],
// (same pattern for changelly, simpleswap, fixedfloat)
```

The `VerifyProviderWebhook` middleware is updated to read these per-provider keys instead of hardcoding the header list. The `verifySignature()` method dispatches to `hmac_sha256` or `rsa_sha256` paths based on `webhook_algo`.

---

## 8. ADMIN WEBHOOK EXPLORER

### 8.1 Route, Controller, Policy/Gate

**Existing routes (read in `WebhookEventController`):**
- `GET /v1/admin/webhook-events` → `index()`
- `GET /v1/admin/webhook-events/{event}` → `show()`
- `POST /v1/admin/webhook-events/{event}/retry` → `retry()`

**M06 changes to routes:**
- No new routes. The existing three routes are retained.
- Add middleware `can:view-webhooks` to `index` and `show` (read-only viewing).
- Add middleware `can:replay-webhooks` to `retry` (write action).
- Both `can:` stubs are registered as Gates in `AuthServiceProvider` (or the boot method of the service provider used by the codebase) defaulting to `fn($user) => $user->hasRole('admin') || $user->hasRole('super-admin')`. This is a stub pending M09a. The gate names are recorded in a comment as requiring M09a fine-grained permissions.

**Route registration:**

```php
// In routes/api.php admin group, replacing current raw registration:
Route::prefix('webhook-events')->group(function () {
    Route::get('/', [WebhookEventController::class, 'index'])->middleware('can:view-webhooks');
    Route::get('/{webhookEvent}', [WebhookEventController::class, 'show'])->middleware('can:view-webhooks');
    Route::post('/{webhookEvent}/retry', [WebhookEventController::class, 'retry'])->middleware('can:replay-webhooks');
});
```

**Policy:** No dedicated `WebhookEventPolicy` class is created in M06. The gate stubs are sufficient for M06 (consistent with the M03 `can:view-audit-log` stub pattern). A full policy is part of M09b.

### 8.2 Pagination and Filter Contract

The `index()` method already paginates at 50 per page. M06 adds these filters:

| Filter parameter | Type | Description |
|---|---|---|
| `status` | string enum | Existing. `received|processing|processed|ignored|failed` |
| `provider_id` | integer | Existing. |
| `event_type` | string | Existing. |
| `order_id` | integer | Existing. |
| `source` | string | New. `provider|tatum` |
| `date_from` | date string (Y-m-d) | New. `created_at >= date_from 00:00:00` |
| `date_to` | date string (Y-m-d) | New. `created_at <= date_to 23:59:59` |
| `is_error` | boolean (0/1) | New. Cross-references `provider_responses.is_error` via a subquery or join (optional — may be deferred to M10 dashboards if performance is a concern). |

**Pagination contract (unchanged from existing):**

```json
{
  "data": [ { "id": 1, "uuid": "...", "provider": "changenow", ... } ],
  "meta": {
    "current_page": 1,
    "last_page": 10,
    "total": 500,
    "per_page": 50
  }
}
```

**`show()` detailed response additions:** include `source`, `signature_algo`, `received_ip` from the new columns. The `raw_body` field applies read-time masking via `FinancialAuditRedactionService` before being returned to the client (consistent with M03 masking pattern — reuse existing service).

**`retry()` additions:** record a reason (new optional `reason` field in POST body, stored in `last_error` as `"Manual retry: {reason}"` before resetting to null). Emit an `OperatorAlert` log entry with actor, event id, and reason (no PII).

---

## 9. TEST PLAN

All test classes live under `tests/Feature/Providers/` (new directory) and `tests/Feature/Blockchain/` (existing). They extend `Tests\TestCase` and use `DatabaseTransactions`. They run inside Docker against the PostgreSQL test database consistent with the project's existing test pattern.

Group annotation: `@group m06` for all new tests.

### Test class: `ProviderAdapterInterfaceTest`

**File:** `tests/Feature/Providers/ProviderAdapterInterfaceTest.php`

| Method | Asserts |
|---|---|
| `test_all_adapters_implement_new_methods` | Instantiate all 5 adapters via `ProviderAdapterFactory::make()`. Assert each implements `supportsClientReferenceLookup()` and `findExecutionByClientReference()` without error. |
| `test_sandbox_supports_client_reference_lookup` | `SandboxProvider::supportsClientReferenceLookup()` returns `true`. |
| `test_production_adapters_default_to_no_lookup_support` | With config defaults (no env vars set), all 4 real adapters return `false` from `supportsClientReferenceLookup()`. |

### Test class: `AT_M06_01_02_DepositAssetNetworkGateTest` (AT-M06-01, AT-M06-02)

**File:** `tests/Feature/Blockchain/DepositAssetNetworkGateTest.php`

| Method | Asserts |
|---|---|
| `test_wrong_token_same_amount_rejected` | Dispatch `RecordBlockchainDeposit` with an order expecting USDT-TRC20 but payload indicating USDT-ERC20 (same amount). Assert order transitions to `reconciliation_required`. Assert `unmatched_deposits` row created. (AT-M06-01) |
| `test_wrong_chain_same_evm_address_rejected` | Same EVM deposit address, different network (BSC vs ETH). Asset gate rejects. (AT-M06-02) |
| `test_correct_asset_and_network_accepted` | Matching asset_key and network passes gate; deposit proceeds to `deposit_detected`. |

### Test class: `AT_M06_03_MissingAmountTest` (AT-M06-03)

**File:** `tests/Feature/Blockchain/MissingAmountTest.php`

| Method | Asserts |
|---|---|
| `test_missing_amount_not_defaulted` | Dispatch `RecordBlockchainDeposit` with `receivedAmount = ''` (or 0). Assert no `deposit_detected` state transition. Assert `unmatched_deposits` row created with `reason = 'missing_amount'`. (AT-M06-03) |
| `test_late_deposit_to_cancelled_order_stored_in_unmatched_deposits` | Order in terminal state `cancelled`. Incoming deposit with correct asset/network/amount. Assert `unmatched_deposits` row created, not credited. (AT-M06-03) |

### Test class: `AT_M06_04_05_WebhookForgedAndReplayTest` (AT-M06-04, AT-M06-05)

**File:** `tests/Feature/Providers/WebhookForgedAndReplayTest.php`

| Method | Asserts |
|---|---|
| `test_forged_webhook_rejected_401` | POST to provider webhook endpoint with invalid HMAC. Assert 401 response. Assert no `webhook_events` row created. (AT-M06-04) |
| `test_mutated_body_rejected` | POST valid signature but different body. Assert 401. (AT-M06-04) |
| `test_replay_outside_window_rejected` | POST with `X-Timestamp` = now() - 400 seconds (beyond 300 s window). Assert 400. (AT-M06-05) |
| `test_duplicate_delivery_handled_idempotently` | POST same `provider_event_id` twice. Assert first returns 200 and creates one `webhook_events` row; second returns 200 (idempotent) and creates no second row. (AT-M06-05) |

### Test class: `AT_M06_06_TatumPersistenceTest` (AT-M06-06)

**File:** `tests/Feature/Blockchain/TatumPersistenceTest.php`

| Method | Asserts |
|---|---|
| `test_every_tatum_delivery_persisted_to_webhook_events` | POST valid signed Tatum webhook. Assert `webhook_events` row with `source = 'tatum'` created before dispatch. (AT-M06-06) |
| `test_tatum_stale_received_rows_swept` | Seed `webhook_events` rows in `received` status older than staleness threshold. Run the sweep scheduler / job. Assert rows transitioned to `failed` with an alert. (AT-M06-06) |

### Test class: `AT_M06_07_MissingConfirmationsTest` (AT-M06-07)

**File:** `tests/Feature/Blockchain/MissingConfirmationsTest.php`

| Method | Asserts |
|---|---|
| `test_missing_confirmations_means_unverified_not_one` | Dispatch `RecordBlockchainDeposit` with `confirmations = 0` (explicitly zero, not null). For a network requiring >= 1 confirmation, assert deposit status is `confirming`, not `confirmed`. Order does not advance to `deposit_confirmed`. (AT-M06-07) |
| `test_null_confirmations_treated_as_unverified` | Same but with null confirmation value. Same assertion. |

### Test class: `AT_M06_08_PayoutIndependentVerificationTest` (AT-M06-08)

**File:** `tests/Feature/Providers/PayoutIndependentVerificationTest.php`

| Method | Asserts |
|---|---|
| `test_payout_verified_from_independent_source` | Mock `TatumBlockchainScanner::fetchTransaction()` to return verified data. Run `VerifyPayout` job under `fintech.webhooks.verify_onchain = true`. Assert `blockchain_payouts.evidence_source = 'tatum_rest'` is set. Assert payout does not complete on provider-only status when independent source is pending. (AT-M06-08) |
| `test_payout_shadow_mode_fetches_but_does_not_block` | Same but `fintech.webhooks.verify_onchain = false` (shadow). Assert independent fetch is called, comparison is logged, payout completes normally. |

### Test class: `AT_M06_09_HttpFaultTest` (AT-M06-09)

**File:** `tests/Feature/Providers/HttpFaultTest.php`

| Method | Asserts |
|---|---|
| `test_timeout_sets_intent_state_unknown` | Mock HTTP client to throw `ConnectionException` after send. Call `LiquidityRouter::executeOrder()`. Assert `provider_executions.intent_state = 'unknown'`. Assert no second `createExecution` attempt. Assert `provider_responses` row created with `is_error = true`. (AT-M06-09) |
| `test_429_response_retried_with_retry_after` | Mock HTTP client to return 429 with `Retry-After: 2`. Read-only operation (`getExecutionStatus`). Assert retry after 2 seconds. Assert `consecutive_failures` not incremented. |
| `test_5xx_response_records_evidence_and_increments_failure` | Mock 503 response. Assert `provider_responses` row with `http_status = 503`, `is_error = true`. Assert `consecutive_failures` incremented. |
| `test_malformed_json_response_treated_as_unknown` | Mock response with `Content-Type: application/json` but body `{invalid json`. Assert `intent_state = unknown` for create call. Assert `provider_responses` row saved with raw body. |
| `test_circuit_breaker_half_open_probe` | Seed provider with `circuit_open = true`, expired `circuit_open_until`. Assert next call is treated as a probe. Assert success resets to HEALTHY. Assert failure returns to CIRCUIT-OPEN. |
| `test_circuit_breaker_counters_are_atomic` | Concurrently simulate two failures. Assert `consecutive_failures` = 2 (not 1). (Uses DB-level atomic increment.) |

### Test class: `AT_M06_10_RawUnitsTest` (AT-M06-10)

**File:** `tests/Feature/Blockchain/RawUnitsTest.php`

| Method | Asserts |
|---|---|
| `test_18_decimal_fixture_exact` | Seed an order with USDT-ERC20 (18 decimals). Simulate a Tatum webhook with raw amount `1000000000000000000` (1 USDT in wei). Assert `blockchain_deposits.raw_amount_units = '1000000000000000000'`. Assert `received_amount = '1.000000000000000000'` (or truncated to 8 dp per M06 scale). Assert no float loss. (AT-M06-10) |

### Test class: `AT_M06_11_12_ReconcileAdoptTest` (AT-M06-11, AT-M06-12)

**File:** `tests/Feature/Providers/ReconcileAdoptTest.php`

| Method | Asserts |
|---|---|
| `test_reconcile_adopts_execution_found_at_original_provider` | Seed `provider_executions` with `intent_state = 'unknown'`. Mock `findExecutionByClientReference()` to return a `ProviderResponse` with `status = 'found'`. Run `ReconcileProviderExecution`. Assert `intent_state = 'submitted'`. Assert `provider_execution_id` updated. (AT-M06-11, AT-PROV-03) |
| `test_router_refuses_retry_while_unknown` | Seed an `unknown` execution for an order. Call `LiquidityRouter::executeOrder()`. Assert `ProviderExecutionAmbiguousException` thrown. Assert no HTTP call to the provider. (AT-M06-12, AT-PROV-02) |
| `test_router_refuses_failover_while_unknown` | Same seed. Assert router does not attempt a different provider. Assert exception includes "reconcile first" message. |

### Test class: `AT_M06_13_UnknownStatusMappingTest` (AT-M06-13)

**File:** `tests/Feature/Providers/UnknownStatusMappingTest.php`

| Method | Asserts |
|---|---|
| `test_unknown_status_maps_to_reconciliation_required_in_every_adapter` | For each of changenow, changelly, simpleswap, fixedfloat: call `LiquidityRouter::normalizeProviderStatus($identifier, 'some_unknown_status_xyz')`. Assert returns `'reconciliation_required'`. Assert does NOT return `'failed'`, `'pending'`, or `'completed'`. (AT-M06-13, AT-PROV-08) |
| `test_sandbox_adapter_refuses_in_production` | Set `APP_ENV = production`. Attempt to instantiate `SandboxProvider` via `ProviderAdapterFactory`. Assert throws an exception (or assert `ProviderAdapterFactory::makeForProvider()` refuses a provider with identifier `sandbox`). (AT-M06-13) |

### Test class: `AT_M06_14_GuestRegressionTest` (AT-M06-14)

**File:** `tests/Feature/Providers/M06GuestRegressionTest.php`

| Method | Asserts |
|---|---|
| `test_guest_order_creation_deposit_address_and_limits_unchanged` | Full guest order flow: create quote as guest, accept quote, provision deposit address, receive Tatum webhook (now routed via `webhook_events`). Assert deposit address unchanged. Assert guest limits (from provider `no_kyc_limit_usd`) unchanged. Assert `orders.user_id = NULL`. Assert no ledger legs. (AT-M06-14) |
| `test_guest_regression_full_suite_still_passes` | Programmatic invocation of all 19 `GuestLiveOrderTest` methods (or confirm via test group). This test acts as a canary. |

---

## 10. FILE MAP

### 10.1 New Files to Create

| Path | Purpose |
|---|---|
| `app/DTOs/ProviderResponse.php` | Typed DTO for `findExecutionByClientReference()` return value |
| `app/Exchange/ProviderCapabilityRegistry.php` | Reads per-provider capability flags from config |
| `app/Services/Providers/ProviderHttpClient.php` | Central HTTP wrapper: timeouts, retries, backoff, logging, redaction |
| `app/Services/Providers/ProviderResponseRedactor.php` | Redacts secrets and addresses from provider HTTP payloads before storage |
| `app/Services/Providers/ProviderHealthService.php` | State machine logic for HEALTHY / DEGRADED / CIRCUIT-OPEN / HALF-OPEN |
| `app/Jobs/ReconcileProviderExecution.php` | INV-PROV-1 reconcile job: query original provider, adopt or open case |
| `app/Exceptions/ProviderExecutionAmbiguousException.php` | Thrown when `intent_state = unknown` blocks a create or failover attempt |
| `app/Exceptions/ProviderLookupNotSupportedException.php` | Thrown by adapters that do not implement client-reference lookup |
| `app/Models/ProviderResponse.php` | Eloquent model for `provider_responses` table |
| `app/Models/UnmatchedDeposit.php` | Eloquent model for `unmatched_deposits` table |
| `tests/Feature/Providers/ProviderAdapterInterfaceTest.php` | Test: all adapters implement new interface methods |
| `tests/Feature/Providers/WebhookForgedAndReplayTest.php` | AT-M06-04, AT-M06-05 |
| `tests/Feature/Providers/PayoutIndependentVerificationTest.php` | AT-M06-08 |
| `tests/Feature/Providers/HttpFaultTest.php` | AT-M06-09 |
| `tests/Feature/Providers/ReconcileAdoptTest.php` | AT-M06-11, AT-M06-12 |
| `tests/Feature/Providers/UnknownStatusMappingTest.php` | AT-M06-13 |
| `tests/Feature/Providers/M06GuestRegressionTest.php` | AT-M06-14, AT-PROV-07 |
| `tests/Feature/Blockchain/DepositAssetNetworkGateTest.php` | AT-M06-01, AT-M06-02 |
| `tests/Feature/Blockchain/MissingAmountTest.php` | AT-M06-03 |
| `tests/Feature/Blockchain/TatumPersistenceTest.php` | AT-M06-06 |
| `tests/Feature/Blockchain/MissingConfirmationsTest.php` | AT-M06-07 |
| `tests/Feature/Blockchain/RawUnitsTest.php` | AT-M06-10 |

### 10.2 New Migration Files (ordered by dependency)

| Migration filename | Purpose | Dependency |
|---|---|---|
| `2026_12_10_000001_create_provider_responses_table.php` | Append-only evidence table (section 2.1) | `liquidity_providers`, `provider_executions`, `orders` must exist (all do) |
| `2026_12_10_000002_add_m06_columns_to_webhook_events_table.php` | Add `source`, `signature_algo`, `received_ip`, `headers_redacted`; change FK to RESTRICT (section 6.2) | `webhook_events` must exist (it does) |
| `2026_12_10_000003_create_unmatched_deposits_table.php` | `unmatched_deposits` for reorg and mismatch handling (section 5.2 step l) | `orders` must exist |
| `2026_12_10_000004_add_m06_columns_to_blockchain_deposits_table.php` | Add `raw_amount_units`, `asset_decimals`, `evidence_source`, `verified_at`, `evidence_block_hash`, `evidence_block_height`, `asset_id` FK nullable (section 5.2 steps i, j); `order_id` FK change to RESTRICT | `blockchain_deposits`, `currencies` must exist |
| `2026_12_10_000005_add_m06_columns_to_blockchain_payouts_table.php` | Add `evidence_source`, `verified_at`, `evidence_block_hash`, `evidence_block_height`; `order_id` FK change to RESTRICT (section 5.2 step i) | `blockchain_payouts` must exist |
| `2026_12_10_000006_add_m06_columns_to_liquidity_providers_table.php` | Add `degraded` boolean, `half_open_probe_allowed_at` timestamp (section 4.2) | `liquidity_providers` must exist |
| `2026_12_10_000007_add_m06_columns_to_provider_executions_table.php` | Add `intent_state`, `client_reference`, `attempt` (if not already added by M05 migration; baseline confirms M05 added `intent_state` columns; verify which of these already exist and add only missing ones) | `provider_executions` must exist |
| `2026_12_10_000008_add_m06_capabilities_to_config.php` | No schema change. Artisan config publish or seeder for `liquidity_providers.capabilities` JSON column if needed. Otherwise config-only change. | Optional; config-driven approach preferred |

**Note on migration 7 and M05 overlap:** The M05 baseline added `intent_state`, `client_reference`, `attempt` columns to `provider_executions` per the roadmap description. Before writing migration 7, the implementer must read the M05 migration files (`2026_12_03_*`) to confirm which columns exist. If M05 added them, migration 7 is omitted. If M05 did not (the baseline shows the M05 migrations are `2026_12_03_000001` through `2026_12_03_000003` covering `financial_workflows`, `workflow_steps`, `workflow_events` — not `provider_executions`), then M06 must add them.

### 10.3 Existing Files to Modify

| File | Nature of change |
|---|---|
| `app/Contracts/LiquidityProviderInterface.php` | Add two new method signatures (section 1.1) |
| `app/Exchange/Providers/ChangeNowProvider.php` | Implement `findExecutionByClientReference()`, `supportsClientReferenceLookup()`; use `ProviderHttpClient` wrapper; redact API key from logs |
| `app/Exchange/Providers/ChangellyProvider.php` | Same as ChangeNow |
| `app/Exchange/Providers/SimpleSwapProvider.php` | Same as ChangeNow; fix query-param API key redaction |
| `app/Exchange/Providers/FixedFloatProvider.php` | Same as ChangeNow |
| `app/Exchange/Providers/SandboxProvider.php` | Implement both new methods; add production guard check |
| `app/Exchange/LiquidityRouter.php` | Add `ProviderExecutionAmbiguousException` guard in `executeOrder()`; inject `ProviderCapabilityRegistry` and `ProviderHealthService`; fix `scopeRoutable` write-on-read; fix non-atomic counter |
| `app/Exchange/ProviderAdapterFactory.php` | Add production guard: refuse `sandbox` identifier when `APP_ENV` is not `local` or `testing` |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Route delivery through `webhook_events` (step d); add timestamp check; support both SHA-512 schemes |
| `app/Http/Middleware/VerifyProviderWebhook.php` | Per-provider header config; per-provider algorithm dispatch; IP allowlist check; store `received_ip` and `signature_algo` on request attributes |
| `app/Jobs/ProcessWebhookEvent.php` | Add `handleDeposit()` asset/network gate; remove `$payload['amount'] ?? $order->sell_amount` fallback; dispatch `RecordBlockchainDeposit` via this job for Tatum path |
| `app/Jobs/RecordBlockchainDeposit.php` | Add asset/network gate (behind flag); add `raw_amount_units` / `asset_decimals` persistence; fix missing-confirmations handling |
| `app/Jobs/VerifyPayout.php` | Remove `confirmations ?? 1` default; add independent chain verification path behind `fintech.webhooks.verify_onchain` flag |
| `app/Services/Blockchain/TatumBlockchainScanner.php` | Replace float cast at line 527 with string conversion; add `fetchTransaction()` method for independent verification |
| `app/Http/Controllers/Api/Admin/WebhookEventController.php` | Add `can:view-webhooks` / `can:replay-webhooks` gate stubs; add `source`, `date_from`, `date_to` filters; add `reason` to retry; add read-time masking of `raw_body` |
| `config/providers.php` | Add `http` timeout block; add `capabilities` sub-block per provider; add `ip_allowlist` block; add per-provider `webhook_header` and `webhook_algo` keys; add `circuit_breaker.degraded_threshold` and `half_open_probe_delay_seconds`; add `reconcile` block with `max_attempts` and `visibility_delay_seconds` |
| `config/fintech.php` | Add `webhooks` block: `verify_onchain => false` (flag gated by INV-GATE-1 when crediting changes) |
| `app/Models/LiquidityProvider.php` | Fix `recordFailure()` / `recordSuccess()` to use atomic DB increment/reset; add `degraded` scope |
| `routes/api.php` | Add `can:view-webhooks` and `can:replay-webhooks` middleware to webhook event routes; register Tatum webhook route if not already under `VerifyProviderWebhook` (it is a separate controller, so it may need IP allowlist middleware added) |

---

## 11. GUEST EXCHANGE NON-TOUCH CONFIRMATION

### 11.1 Guest Exchange Files Identified

The following files are from the protected Guest Exchange module (confirmed from baseline, roadmap section 1.5, and architecture section 1.1):

**Part A — Legacy manual guest exchange:**
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php`
- `app/Models/GuestExchange.php`
- `app/Http/Resources/GuestExchangeResource.php`
- `app/Jobs/ExpireGuestAccount.php`
- `routes/api.php` lines 147–151 (legacy guest exchange routes)
- `frontend/app/(marketing)/GuestExchangeWizard.tsx`
- admin `kyc/guest-documents` path in `Admin/KycController::guestDocuments`

**Part B — Guest live orders:**
- `app/Http/Controllers/Api/Guest/GuestOrderController.php`
- `app/Services/GuestLimitService.php`
- `routes/api.php` lines 153–161 (guest live order routes)
- `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`
- `tests/Feature/GuestLiveOrderTest.php`
- `frontend/lib/guestOrderStore.ts`
- `frontend/lib/hooks/useGuestOrder.ts`
- `tests/stress/scenarios/guest_exchange.js`

**Shared files touched by M06 (behaviour-preserving changes only):**
- `app/Exchange/LiquidityRouter.php` — guard added, no change to quote resolution or provider selection for guest orders
- `app/Exchange/Providers/*` — interface methods added, no change to execution logic
- `app/Jobs/ProcessWebhookEvent.php` — asset gate added behind flag, Tatum routing through `webhook_events` added; guest orders with `user_id = NULL` follow the same path and are not filtered out
- `app/Jobs/RecordBlockchainDeposit.php` — raw units and confirmations fixes; guest orders go through the same code path
- `app/Services/Blockchain/TatumBlockchainScanner.php` — float-to-string fix is behaviour-preserving

### 11.2 Zero-Modification Confirmation

**Zero modifications are planned to any of the files listed in section 11.1.** The M06 changes to shared files preserve all guest Exchange behaviours:

| Guest behaviour | Preserved by |
|---|---|
| Guest limits from `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD` | `GuestLimitService` not touched |
| No ledger legs for `user_id = NULL` | `LedgerPostingService::GuestFlowNotPostableException` guard not modified |
| Server-derived idempotency key `guest-{quote uuid}` | `ProvisionDepositAddress` guard for guest key not modified |
| Single-use quote UUID and per-order token | `GuestOrderController` not touched |
| Throttles `guest-order-create`, `guest-order-read` | Middleware not touched |
| Kill switch `guest_exchange_enabled` | Config and middleware not touched |
| `fintech.provider.reconcile_first` excludes `user_id IS NULL` by default | The flag default is `false`; the reconcile-before-retry path (`ReconcileProviderExecution`) is only triggered when `intent_state = unknown` on a named execution, not by injecting new behaviour into the quote/order path |

**GX-2 boundary:** The only shared files touched by M06 that fall under GX-2 are `LiquidityRouter`, provider adapters, and `ProvisionDepositAddress`. The changes to these files are:
- `LiquidityRouter`: the `ProviderExecutionAmbiguousException` guard fires only when `intent_state = unknown`, which requires an M05 intent row. If M05 is not fully active (flag off), no intent rows exist in `unknown` state, and the guard never fires for guest orders.
- Provider adapters: new methods added to the interface; no existing method bodies changed.
- These are all behaviour-preserving on the normal (non-ambiguous) path. No `REQUIRES EXPLICIT OWNER AUTHORIZATION` condition is triggered.

---

## 12. OPEN DECISIONS

The following decisions must be resolved before or during FE-M07, as they affect scope or integration points that M06 exposes.

| ID | Decision | Why it matters for M07 or later | Owner | M06 assumption if unresolved |
|---|---|---|---|---|
| Q8 | Independent chain data source: Tatum REST recommended as the second fetch for deposit and payout verification | M06 adds `TatumBlockchainScanner::fetchTransaction()` placeholder. If a different source is chosen, the method must be replaced. M07 (messaging) will need to emit chain-verification events to AGIO. | Engineering lead, finance | Tatum REST is used as designed; flag defaults to off (shadow) so no crediting change occurs until Q8 is answered and owner approves |
| Q33 | Per-provider `findExecutionByClientReference` capability: which providers actually support lookup by our client reference, and what happens for providers that don't | The `supportsClientReferenceLookup()` capability defaults to `false` for all real providers. Until Q33 is answered, all unknown executions on real providers go to human resolution (`case_open`). This may create a reconciliation case backlog. | Engineering lead | All real providers default to `false`; the human resolution path (section 3.5) is fully implemented and functional |
| Q-Tatum | Tatum signature scheme: hex SHA-512 (current code) or Base64 SHA-512 (documentation claims). Must be verified against a real Tatum delivery before switching. | If Base64 is confirmed, the current implementation is accepting correctly-signed webhooks but computing the wrong expected hash. Any mismatch would be a security gap. | Engineering lead | M06 implements both schemes with a config toggle; the current hex default is preserved until a real delivery confirms which is correct |
| Q-ProviderWebhookHeaders | Exact HTTP header names and signing algorithms for Changelly, SimpleSwap, FixedFloat, ChangeNOW webhooks. All are NEEDS_VERIFICATION. | Per-provider `webhook_header` and `webhook_algo` config keys are designed; the correct values must be populated before enabling production webhooks for each provider. | Engineering lead | Config defaults to `X-Signature` and `hmac_sha256`; a misconfigured header will cause all webhooks to fail signature verification, which is safer than accepting unsigned calls |
| Q-TatumLiquidityProvider | A `liquidity_providers` row with `identifier = 'tatum'` must exist for the Tatum webhook pipeline to persist to `webhook_events` (section 5.2 step d). This row does not appear to exist today. | Without this row, the new Tatum pipeline cannot create `webhook_events` rows. Must be added in a seeder or migration before M06 goes live. | Engineering lead | M06 migration or seeder creates a `tatum` row in `liquidity_providers` with `status = 'approved'`, `active = true`, and appropriate fields. The row is not used for order routing — it is a webhook-source identifier only. |
| INV-GATE-1 | `fintech.webhooks.verify_onchain` must not change crediting behaviour until M09a is enforced and signed off | M06 adds the flag and the shadow-mode comparison. The flag must stay `false` in production until M09a governance is active. | M09a gate | Flag defaults `false`; implementation ships but is inactive |
| Q16 | Deposit crediting: should the platform credit from the verified amount only? | M06 always uses the verified amount from the asset/network gate (not the declared amount). This is a behaviour change for cases where the declared and verified amounts differ. Shadow mode compares without crediting. | Owner, finance | M06 implements the verified-amount path behind the flag; the existing path is preserved when the flag is off |

---

*End of FE-M06 design document.*
