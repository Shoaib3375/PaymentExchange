# Provider Integration Guide

**Document:** `PROVIDER_INTEGRATION.md`
**Milestone:** FE-M06 — External API and Webhook Reliability
**Branch:** `fintechEngineeringIntegration`
**Last updated:** 2026-11-30

---

## 1. Purpose

This document describes how PaymentExchange integrates with external liquidity providers. It covers the adapter pattern, the provider list, circuit-breaker configuration, retry policy, and the INV-PROV-1 guard that prevents double-execution when a provider response is ambiguous.

Companion documents: `WEBHOOK_SECURITY.md`, `FINTECH_ARCHITECTURE.md §4.4/4.9/4.12`, `FINTECH_GAP_ANALYSIS.md §6.x`.

---

## 2. Provider List

| Identifier | Class | Fixed rate | Client-ref lookup | Webhooks |
|---|---|---|---|---|
| `changenow` | `App\Exchange\Providers\ChangeNowProvider` | Yes | Env-gated (default off) | Env-gated (default off) |
| `changelly` | `App\Exchange\Providers\ChangellyProvider` | Yes | Env-gated (default off) | Env-gated (default off) |
| `simpleswap` | `App\Exchange\Providers\SimpleSwapProvider` | No (floating only) | Env-gated (default off) | Env-gated (default off) |
| `fixedfloat` | `App\Exchange\Providers\FixedFloatProvider` | Yes | Env-gated (default off) | Env-gated (default off) |
| `sandbox` | `App\Exchange\Providers\SandboxProvider` | Yes | Always supported | None (testing only) |

The `sandbox` provider is blocked in production by `ProviderAdapterFactory::make()` when `APP_ENV=production`.

---

## 3. Adapter Pattern

### 3.1 Interface

All providers implement `App\Contracts\LiquidityProviderInterface`. The interface defines:

**Core operations (pre-M06):**
- `identifier(): string` — returns the provider's DB identifier string
- `getCurrencies(): array` — full currency list
- `getPairs(): array` — supported trading pairs
- `getQuote(array $request): array` — live executable quote
- `lockQuote(string $providerQuoteId): array` — reserve/lock a quote
- `createExecution(Order $order): array` — submit order to provider (non-idempotent)
- `getExecutionStatus(string $providerExecutionId): array` — poll execution state
- `getDepositInstructions(Order $order): array` — customer deposit address
- `getSettlementStatus(string $providerExecutionId): array` — poll settlement
- `cancelExecution(string $providerExecutionId): array` — attempt cancellation
- `isAvailable(): bool` — circuit-breaker availability check

**M06 additions:**
- `findExecutionByClientReference(string $clientReference): ProviderResponse` — query provider by our UUID for reconciliation
- `supportsClientReferenceLookup(): bool` — whether the adapter implements client-reference lookup

### 3.2 ProviderResponse DTO

`App\DTOs\ProviderResponse` is returned by `findExecutionByClientReference()`:

```php
readonly class ProviderResponse {
    public string  $status;               // 'found' | 'not_found'
    public ?string $providerExecutionId;  // provider's reference when found
    public ?string $normalizedStatus;     // internal status string when found
    public ?string $rawStatusString;      // raw provider status value
    public ?array  $rawPayload;           // full provider response body
    public ?string $clientReference;      // our UUID echoed back

    public function wasFound(): bool { ... }
    public function isAuthoritativelyAbsent(): bool { ... }
}
```

### 3.3 ProviderAdapterFactory

`App\Exchange\ProviderAdapterFactory` maps identifier strings to adapter instances. The router calls `makeForProvider(LiquidityProvider $model)` to get a concrete adapter. This is the only place where the identifier-to-class mapping lives.

### 3.4 ProviderCapabilityRegistry

`App\Exchange\ProviderCapabilityRegistry` reads capability flags from `config/provider_capabilities.php`:

```php
$registry->supports('changenow', 'lookup_by_client_reference'); // bool
$registry->webhooksEnabled('simpleswap');                        // bool
$registry->supportsClientReferenceLookup('sandbox');             // true (always)
```

Capabilities default to `false` (most restrictive). Env vars allow per-environment overrides.

---

## 4. How to Add a New Provider

1. **Create the adapter class** in `app/Exchange/Providers/YourProvider.php`. Implement every method of `LiquidityProviderInterface` including `findExecutionByClientReference` and `supportsClientReferenceLookup`.

2. **Register in the factory.** Add a `case 'yourprovider':` branch in `ProviderAdapterFactory::make()` (or the equivalent switch/match).

3. **Add a DB row.** Insert a row in `liquidity_providers` with the matching `identifier`. Set `active = false` and `status = 'sandbox'` until testing is complete.

4. **Add capability flags** in `config/provider_capabilities.php`:

```php
'yourprovider' => [
    'lookup_by_client_reference' => env('YOURPROVIDER_LOOKUP_BY_CLIENT_REF', false),
    'webhooks_enabled'           => env('YOURPROVIDER_WEBHOOKS_ENABLED', false),
    'fixed_rate_supported'       => false,  // set from provider docs
],
```

5. **Add capability flags in `config/providers.php`** under the same `capabilities` sub-key (mirrors `provider_capabilities.php`).

6. **Add API credentials** to `.env` and reference them in the adapter constructor. Never hardcode credentials.

7. **Write tests** in `tests/Feature/Providers/`. At minimum, cover: quote request, execution creation, status mapping, and the two M06 methods. Use `Http::fake()` to stub provider responses.

8. **Set `active = true` and `status = 'production'`** in the DB row only after the adapter passes all tests in a staging environment.

---

## 5. HTTP Client and Retry Policy

### 5.1 Central HTTP Wrapper

`App\Services\Providers\ProviderHttpClient` wraps `Illuminate\Support\Facades\Http` and is injected into all provider adapters. It provides:
- Connect timeout and response timeout
- Automatic retry with full-jitter exponential backoff for idempotent operations
- 429 handling with `Retry-After` header support
- Response logging via `ProviderApiLogger` (append-only `provider_responses` table)
- Sensitive field redaction before storage (via `ProviderResponseRedactor`)

### 5.2 Timeout Configuration

| Config key | Env var | Default | Description |
|---|---|---|---|
| `providers.http.connect_timeout_seconds` | `PROVIDER_CONNECT_TIMEOUT_SECONDS` | `5` | TCP + TLS handshake timeout |
| `providers.http.response_timeout_seconds` | `PROVIDER_RESPONSE_TIMEOUT_SECONDS` | `30` | Full response body timeout |

### 5.3 Retry Policy

Only idempotent (read) operations are retried automatically. Non-idempotent operations (`createExecution`, `cancelExecution`, `lockQuote`) are never retried by the HTTP wrapper — they execute once and either succeed or enter the INV-PROV-1 guard flow.

| Config key | Env var | Default | Description |
|---|---|---|---|
| `providers.http.retry_max_attempts` | `PROVIDER_RETRY_MAX_ATTEMPTS` | `3` | Max attempts for idempotent calls |
| `providers.http.retry_base_ms` | `PROVIDER_RETRY_BASE_MS` | `1000` | Base delay for jitter calculation |
| `providers.http.retry_cap_ms` | `PROVIDER_RETRY_CAP_MS` | `30000` | Max delay cap for jitter calculation |

**Algorithm:** full-jitter exponential backoff (`sleep = random(0, min(cap, base × 2^attempt))`). This prevents synchronized retry storms when multiple adapters hit a brief outage simultaneously.

**429 handling:** reads the `Retry-After` header when present (capped at `retry_cap_ms / 1000`). Falls back to full-jitter if the header is absent. A 429 is not counted as a provider health failure.

---

## 6. Circuit Breaker Configuration

Circuit-breaker state is stored in `liquidity_providers` columns (`circuit_open`, `circuit_open_until`, `consecutive_failures`, `degraded`). Redis caches the last-known state with a 10-second TTL to avoid a DB hit on every quote request.

### 6.1 State Machine

```
HEALTHY → (failures ≥ degraded_threshold) → DEGRADED
DEGRADED → (failures ≥ failure_threshold) → CIRCUIT-OPEN
CIRCUIT-OPEN → (circuit_open_until expires) → HALF-OPEN
HALF-OPEN → (probe succeeds) → HEALTHY
HALF-OPEN → (probe fails) → CIRCUIT-OPEN
Any state → (success) → HEALTHY
```

### 6.2 Configuration

All values in `config/providers.php` under the `circuit_breaker` key:

| Config key | Env var | Default | Description |
|---|---|---|---|
| `providers.circuit_breaker.failure_threshold` | `PROVIDER_FAILURE_THRESHOLD` | `5` | Consecutive failures to open circuit |
| `providers.circuit_breaker.degraded_threshold` | `PROVIDER_DEGRADED_THRESHOLD` | `2` | Failures to enter degraded state |
| `providers.circuit_breaker.open_seconds` | `PROVIDER_CIRCUIT_OPEN_SECONDS` | `60` | Seconds circuit stays open before half-open |
| `providers.circuit_breaker.half_open_probe_delay_seconds` | `PROVIDER_HALF_OPEN_PROBE_DELAY` | `30` | Delay before allowing half-open probe |
| `providers.circuit_breaker.health_check_interval_seconds` | `PROVIDER_HEALTH_CHECK_INTERVAL` | `300` | Scheduled sweep interval |

**Important:** 4xx responses (business errors — invalid pair, unsupported currency) are NOT counted as health failures. Only network errors, timeouts, and 5xx responses increment `consecutive_failures`.

---

## 7. INV-PROV-1 Guard

INV-PROV-1 states: an unknown or ambiguous provider execution must be reconciled with the original provider before any retry or failover to another provider.

### 7.1 When an Execution Becomes Ambiguous

`provider_executions.intent_state = 'unknown'` is set when:
- HTTP response is 5xx
- TCP timeout or `ConnectionException` after bytes were sent
- 429 after the connection was established
- Response body is non-parseable JSON
- Response body is parseable but `provider_execution_id` is missing

### 7.2 ReconcileProviderExecution Job

`App\Jobs\ReconcileProviderExecution` handles ambiguous executions:

1. Checks `provider.supportsClientReferenceLookup()`
2. If supported: calls `findExecutionByClientReference($clientReference)`
   - `'found'` → updates `intent_state = 'submitted'`, dispatches `SyncExecutionStatus`
   - `'not_found'` (after visibility delay) → sets `intent_state = 'failed_safe'`, re-queues deposit provisioning
3. If not supported: sets `intent_state = 'case_open'`, creates a `reconciliation_cases` row, fires an operator alert

The guard in `LiquidityRouter::executeOrder()` blocks any new execution attempt while `intent_state = 'unknown'` or `'case_open'`.

### 7.3 Visibility Delay

| Config key | Env var | Default | Description |
|---|---|---|---|
| `providers.reconcile.visibility_delay_seconds` | `PROVIDER_RECONCILE_VISIBILITY_DELAY` | `60` | Seconds before treating "not found" as authoritative |
| `providers.reconcile.max_attempts` | `PROVIDER_RECONCILE_MAX_ATTEMPTS` | `5` | Max reconcile attempts before case_open |

---

## 8. Provider API Log

Every HTTP request and response is persisted as an append-only row in `provider_responses`. The table is write-once: a PostgreSQL trigger blocks any UPDATE. All sensitive fields (API keys, secrets, addresses) are redacted by `ProviderResponseRedactor` before storage.

Redaction rules:
- URL query params matching `api_key`, `apikey`, `key`, `token`, `secret` → `[REDACTED]`
- Headers matching `x-api-key`, `x-api-signature`, `authorization`, `x-tatum-signature` → `[REDACTED]`
- JSON body keys `api_key`, `apiKey`, `secret`, `private_key`, `password`, `token` → `[REDACTED]`
- Error messages containing 32+ hex character runs → `[REDACTED]`

---

## 9. Relevant Environment Variables

| Variable | Config path | Default | Purpose |
|---|---|---|---|
| `PROVIDER_CONNECT_TIMEOUT_SECONDS` | `providers.http.connect_timeout_seconds` | `5` | TCP+TLS timeout |
| `PROVIDER_RESPONSE_TIMEOUT_SECONDS` | `providers.http.response_timeout_seconds` | `30` | Full response timeout |
| `PROVIDER_RETRY_MAX_ATTEMPTS` | `providers.http.retry_max_attempts` | `3` | Idempotent call retry limit |
| `PROVIDER_RETRY_BASE_MS` | `providers.http.retry_base_ms` | `1000` | Jitter backoff base |
| `PROVIDER_RETRY_CAP_MS` | `providers.http.retry_cap_ms` | `30000` | Jitter backoff cap |
| `PROVIDER_FAILURE_THRESHOLD` | `providers.circuit_breaker.failure_threshold` | `5` | Circuit-open threshold |
| `PROVIDER_DEGRADED_THRESHOLD` | `providers.circuit_breaker.degraded_threshold` | `2` | Degraded state threshold |
| `PROVIDER_CIRCUIT_OPEN_SECONDS` | `providers.circuit_breaker.open_seconds` | `60` | Circuit open duration |
| `PROVIDER_RECONCILE_VISIBILITY_DELAY` | `providers.reconcile.visibility_delay_seconds` | `60` | "Not found" authority delay |
| `CHANGENOW_LOOKUP_BY_CLIENT_REF` | `provider_capabilities.changenow.lookup_by_client_reference` | `false` | Enable client-ref lookup for ChangeNOW |
| `CHANGELLY_LOOKUP_BY_CLIENT_REF` | `provider_capabilities.changelly.lookup_by_client_reference` | `false` | Enable client-ref lookup for Changelly |
| `SIMPLESWAP_LOOKUP_BY_CLIENT_REF` | `provider_capabilities.simpleswap.lookup_by_client_reference` | `false` | Enable client-ref lookup for SimpleSwap |
| `FIXEDFLOAT_LOOKUP_BY_CLIENT_REF` | `provider_capabilities.fixedfloat.lookup_by_client_reference` | `false` | Enable client-ref lookup for FixedFloat |
| `CHANGENOW_WEBHOOKS_ENABLED` | `provider_capabilities.changenow.webhooks_enabled` | `false` | Enable webhook delivery for ChangeNOW |
| `CHANGELLY_WEBHOOKS_ENABLED` | `provider_capabilities.changelly.webhooks_enabled` | `false` | Enable webhook delivery for Changelly |
| `SIMPLESWAP_WEBHOOKS_ENABLED` | `provider_capabilities.simpleswap.webhooks_enabled` | `false` | Enable webhook delivery for SimpleSwap |
| `FIXEDFLOAT_WEBHOOKS_ENABLED` | `provider_capabilities.fixedfloat.webhooks_enabled` | `false` | Enable webhook delivery for FixedFloat |
