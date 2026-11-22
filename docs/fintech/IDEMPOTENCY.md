# Idempotency Framework — FE-M05

**Status:** IMPLEMENTED (shadow-only, `fintech.idempotency.enabled=false`)  
**Branch:** fintechEngineeringIntegration  
**Feature flag:** `FINTECH_IDEMPOTENCY_ENABLED` (default `false`)

---

## 1. Overview

The idempotency framework ensures that a financial operation submitted more than once — due to network retries, client timeouts, or duplicate form submissions — produces exactly one outcome. The client assigns an opaque idempotency key (typically a UUID) to the request. The server uses that key to detect duplicates, replay the stored result to the second caller, and prevent the underlying operation from executing twice.

**When to use idempotency keys:**

- Any write operation that modifies a financial balance, initiates a transfer, or creates a binding record (withdrawal, deposit, exchange, refund, order).
- Operations whose network response may be lost in transit, forcing the client to retry without knowing whether the first attempt succeeded.
- Webhook-driven operations where the same webhook may be delivered more than once.

**When idempotency keys are NOT needed:**

- Pure read operations (GET endpoints).
- Operations that are inherently idempotent by nature (e.g. setting a field to a specific value).

---

## 2. Architecture

Three components collaborate to enforce idempotency:

```
Client ──► IdempotencyMiddleware ──► Controller ──► IdempotencyService ──► idempotency_requests table
                │                                         │
                │◄────────── stored response ─────────────│
```

### `idempotency_requests` table

One row per in-flight or completed operation, keyed on `(actor_id, actor_type, operation_type, idempotency_key)`. Columns:

| Column | Type | Purpose |
|---|---|---|
| `id` | bigint PK | Auto-increment surrogate key |
| `actor_id` | bigint | User or system actor id |
| `actor_type` | varchar(100) | Actor type (e.g. `'user'`, `'workflow'`) |
| `operation_type` | varchar(100) | Operation category (e.g. `'withdrawal'`) |
| `idempotency_key` | varchar(255) | Client-supplied opaque key |
| `request_fingerprint` | char(64) | SHA-256 hex of canonical request payload |
| `status` | enum | `PROCESSING`, `COMPLETED`, `FAILED`, `EXPIRED` |
| `result_reference` | varchar(500) | Reference to created resource (e.g. `'withdrawal:42'`) |
| `response_snapshot` | jsonb | Serialised response body for replay |
| `error_type` | enum | `TRANSIENT` or `PERMANENT` (nullable) |
| `created_at` | timestamp | Record creation time (used for backoff calculation) |
| `completed_at` | timestamp | When status last changed from PROCESSING |
| `expires_at` | timestamp | Hard expiry |

### `IdempotencyService`

The sole writer of `idempotency_requests`. Callers use three methods:

- `begin(actorId, actorType, operationType, key, fingerprint, expiresAt)` — Start or resume an idempotent operation. Returns a status string and the record.
- `complete(id, resultReference, responseSnapshot)` — Mark the operation successful.
- `fail(id, errorType, reason)` — Mark the operation failed with TRANSIENT or PERMANENT classification.

### `IdempotencyMiddleware` (alias: `fintech.idempotency`)

HTTP middleware that extracts the `Idempotency-Key` header, computes the request fingerprint, calls `begin()`, short-circuits with the stored response on `'completed'`, and calls `complete()` or `fail()` after the controller runs.

**Shadow status:** The alias is registered in `bootstrap/app.php` but is not applied to any route while `fintech.idempotency.enabled=false`.

---

## 3. Status State Machine

```
                            ┌─────────────────────────────────────┐
                            │                                     │
              begin()       │   ┌─ PROCESSING ─────────────────┐  │
  Request ───────────────►  │   │                              │  │
  (new key)                 │   │  complete() ──► COMPLETED    │  │
                            │   │  fail(TRANSIENT) ──► FAILED  │  │
                            │   │  fail(PERMANENT) ──► FAILED  │  │
                            │   └──────────────────────────────┘  │
                            │                                     │
                            │   COMPLETED ──────────────────────► │  (returned as 'completed' on replay)
                            │                                     │
                            │   FAILED                            │
                            │     TRANSIENT + past backoff ──► replay (reset to PROCESSING)
                            │     TRANSIENT + within backoff ──► 'concurrent_duplicate'
                            │     PERMANENT ──► IdempotencyConflictException
                            │                                     │
                            │   EXPIRED ──► delete + re-insert   │  (returned as 'new')
                            └─────────────────────────────────────┘

Sweep job: PROCESSING/COMPLETED/FAILED rows past expires_at ──► EXPIRED
```

**Return values from `begin()`:**

| Return value | Meaning |
|---|---|
| `'new'` | Fresh insert; caller must run the operation |
| `'concurrent_duplicate'` | Another in-flight request holds this key; return 409 |
| `'completed'` | Operation already succeeded; return stored response |
| `'replay'` | TRANSIENT failure past backoff; caller must re-run the operation |

**Exceptions thrown by `begin()`:**

| Exception | Trigger |
|---|---|
| `IdempotencyConflictException` | Fingerprint mismatch, or PERMANENT failure |

---

## 4. Fingerprint Computation

The fingerprint is a SHA-256 hex digest of the canonical request payload. The canonical form is the JSON encoding of the array `[operationType, referenceType, referenceId]` using `json_encode()` with default flags. The hex string is exactly 64 characters.

**Example (PHP):**
```php
$fingerprint = hash('sha256', (string) json_encode([$type, $referenceType, $referenceId]));
```

For HTTP middleware use-cases, the canonical form is the JSON encoding of the HTTP request body (sorted by key to ensure determinism). The exact canonical format is an **open decision (Q12)** pending owner review.

**Rules:**
- Input to SHA-256 must be deterministic: sort JSON keys, strip whitespace, normalise Unicode.
- Never include session tokens, timestamps, or user agents in the fingerprint — those vary across retries.
- Never include amount floats — amounts are strings in canonical form.

---

## 5. TTL and Expiry Policy

**Open decision: Q12 — idempotency TTL.**

**PROPOSED default:** 7 days (`FINTECH_IDEMPOTENCY_TTL_DAYS=7`).

This means an idempotency key is valid for replays for 7 days from the first `begin()` call. After `expires_at`, a sweep job marks the row `EXPIRED`. A subsequent `begin()` with the same key after expiry is treated as a new operation.

**How to override:**
```
FINTECH_IDEMPOTENCY_TTL_DAYS=30   # extend to 30 days
```

**Key considerations before changing the default:**
- Shorter TTL (e.g. 24 hours) reduces table size but raises the risk of a client retrying a legitimately still-valid operation and receiving a false 'new' result.
- Longer TTL (e.g. 30 days) increases replay coverage at the cost of storage.
- The TTL should be longer than the maximum settlement latency for the slowest operation type (BDT/MFS: up to 2–3 business days per FE-M13 scope).

The expiry sweep job is **not yet implemented**. NEEDS_VERIFICATION: a scheduled job or command to mark expired rows is deferred to a post-FE-M05 task.

---

## 6. Transient vs Permanent Errors

The `error_type` field on a FAILED record determines whether the client may retry under the same key.

### TRANSIENT

Use when the operation failed due to a temporary condition that may resolve on retry:
- Upstream provider timeout or 503
- Database deadlock
- Downstream queue unavailable
- Network partition

After the `transient_backoff_seconds` window (PROPOSED default: 60 seconds), `begin()` resets the record to PROCESSING and returns `'replay'`, allowing the caller to re-execute the operation.

### PERMANENT

Use when the operation failed due to a condition that will not change:
- Validation error (invalid amount, unsupported currency)
- Duplicate settlement (operation already completed via a different path)
- Business rule rejection (insufficient funds confirmed at provider)
- Compliance rejection

`begin()` on a PERMANENT-failed record throws `IdempotencyConflictException`. The client must NOT retry under the same key. It must either fix the underlying problem and use a new key, or surface the error to the user.

---

## 7. Concurrency Safety

The service prevents duplicate execution using a two-phase approach:

**Phase 1 — Optimistic INSERT via SAVEPOINT:**

```sql
SAVEPOINT idempotency_insert;
INSERT INTO idempotency_requests (...) VALUES (...);
-- If unique constraint fires:
ROLLBACK TO SAVEPOINT idempotency_insert;
RELEASE SAVEPOINT idempotency_insert;
-- then fall through to Phase 2
```

In Laravel, nesting `DB::transaction()` within an outer `DB::transaction()` automatically issues `SAVEPOINT`/`RELEASE SAVEPOINT` on PostgreSQL. The outer transaction is not aborted when the inner constraint violation is caught.

**Phase 2 — Pessimistic SELECT FOR UPDATE:**

```sql
SELECT * FROM idempotency_requests
WHERE actor_id=? AND actor_type=? AND operation_type=? AND idempotency_key=?
FOR UPDATE;
```

The `FOR UPDATE` lock serialises all concurrent requests for the same key. Only one request proceeds; others see the `PROCESSING` status and return `'concurrent_duplicate'`.

**Guarantee:** At most one `begin()` call per unique key returns `'new'` or `'replay'` at any point in time.

---

## 8. Middleware Usage

The FE-M05 idempotency middleware is registered as an alias in `bootstrap/app.php`:

```php
'fintech.idempotency' => \App\Http\Middleware\IdempotencyMiddleware::class,
```

**To protect a route (alias registration only — do not add to routes yet):**

```php
// Example only — requires owner approval and FE-M09a gate before wiring.
Route::post('withdrawals', [WithdrawalController::class, 'store'])
    ->middleware(['auth:sanctum', 'fintech.idempotency']);
```

The client must send the `Idempotency-Key` header:
```
POST /api/v1/withdrawals
Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000
Content-Type: application/json
```

**Current status:** The `fintech.idempotency` alias is registered but applied to NO route. The pre-existing `idempotency` alias (`IdempotencyKey` middleware) is a separate, unrelated middleware for the existing exchange flow and is not part of FE-M05.

---

## 9. Known Limitations and Open Decisions

### Q12 — Idempotency TTL (OPEN)

The 7-day default is PROPOSED. The owner must decide:
1. What is the maximum time window a client needs to retry a failed operation?
2. Should the TTL vary by operation type (e.g. shorter for quotes, longer for settlements)?
3. What is the retention policy for completed records (table size implications)?

### Other known limitations

- **Expiry sweep job not implemented.** Rows past `expires_at` are never automatically marked EXPIRED unless a sweep job is built. Without the sweep, expired rows accumulate (no functional impact; `begin()` checks `expires_at` only via manual status update today). NEEDS_VERIFICATION.
- **No HTTP middleware integration in FE-M05.** `IdempotencyMiddleware` exists as a class but is not wired to any route. Full HTTP integration is deferred.
- **Fingerprint canonical format not finalised.** See Q12.
- **No distributed lock.** The `SELECT FOR UPDATE` only works within a single PostgreSQL primary. Cross-region or multi-primary setups need a distributed lock (Redis, etc.). Out of scope for FE-M05.
- **Response snapshot size.** Large response bodies increase the `idempotency_requests` table size. No size cap is enforced today.

---

## 10. NEEDS_VERIFICATION Items

| Item | Detail |
|---|---|
| NV-IDEM-01 | Expiry sweep job — not implemented; row cleanup behaviour unverified |
| NV-IDEM-02 | Fingerprint canonical format for HTTP requests — not finalised |
| NV-IDEM-03 | Table size growth rate under production load — not profiled |
| NV-IDEM-04 | Idempotency behaviour under read-replica lag — not tested |
| NV-IDEM-05 | `IdempotencyMiddleware` HTTP integration — class exists but not wired or tested end-to-end |
