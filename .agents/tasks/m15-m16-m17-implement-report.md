# M15 / M16 / M17 — Review Fix Report

**Date:** 2026-11-12  
**Branch:** exProfileReview  
**Commit prior to fixes:** 11490e4

---

## Summary

Two findings were identified by reviewing the M15/M16/M17 implementation against the plan, the data contract document, and live execution. Both were fixed and all M15/M16/M17 tests continue to pass.

---

## Finding F-001 — Envelope shape mismatch in OutboxEventFactory

**File:** `app/Services/OutboxEventFactory.php`  
**Severity:** High — data contract violation  

The private `envelope()` helper built the wrong JSON shape. It used flat `entity_type` and `entity_id` top-level keys and was missing `event_version` and `producer`, which are required by the broker-independent contract in `agio-investigation-data-contract.md` Part 4.

**Before:**
```php
return [
    'event_id'       => ...,
    'event_type'     => ...,
    'entity_type'    => $entityType,  // WRONG — flat key
    'entity_id'      => $entityId,    // WRONG — flat key
    'correlation_id' => ...,
    'causation_id'   => null,
    'occurred_at'    => ...,
    'data'           => $data,
    // MISSING: event_version, producer
];
```

**After (matches contract):**
```php
return [
    'event_id'       => ...,
    'event_type'     => ...,
    'event_version'  => '1.0',
    'occurred_at'    => ...,
    'producer'       => 'agio-paymentexchange',
    'correlation_id' => ...,
    'causation_id'   => null,
    'entity'         => [
        'type' => $entityType,
        'id'   => $entityId,
    ],
    'data'           => $data,
];
```

All 6 OutboxEventTest tests continue to pass after this fix.

---

## Finding F-002 — IssueInternalServiceToken command crashed on first run

**File:** `app/Console/Commands/IssueInternalServiceToken.php`  
**Severity:** High — command non-functional  

Running `php artisan investigation:issue-token` failed with:
```
SQLSTATE[23502]: Not null violation — null value in column "country" violates not-null constraint
```

The `users.country` column is `NOT NULL` in the database, but the `firstOrCreate` defaults array in the command did not include `country`.

**Fix:** Added `'country' => 'XX'` to the defaults. `XX` is an ISO 3166-1 placeholder used for internal service accounts that have no real country.

**After fix:**
```
Token: 1|WHcLg9...
Store this token securely — it will not be shown again.
```

---

## Verification

| Check | Result |
|-------|--------|
| `php artisan test --filter=OutboxEventTest` | 6/6 passed |
| `php artisan test --testsuite=Feature` | 92 passed, 9 failed (all 9 pre-existing) |
| `php artisan route:list --path=internal` | 20 routes listed |
| `php artisan investigation:issue-token` | Exits 0, prints token |
| `GET /api/internal/investigation/v1/users/1/profile` with no token | 401 `UNAUTHORIZED` |
| `GET /api/internal/investigation/v1/users/1/profile` with valid token | Reaches controller (404 user not found is correct) |
| `php artisan app:publish-outbox-events` | Exits 1 gracefully (RabbitMQ not running — `BrokerUnavailableException` caught, logs warning) |

---

## Pre-existing test failures (not caused by M15/M16/M17)

The following 9 failures existed before the M15/M16/M17 commit (confirmed by checking out `bc19066`):

- `BackendArchitectureJobsTest` — `reconcile wallet balances` (arg count mismatch in test, pre-existing)
- `SwapFailureTest` — `provider api down`, `payout amount mismatch`, `refund flow` (FK violation on `liquidity_providers` table, pre-existing)
- `SwapLifecycleTest` — `full swap lifecycle`, `verify payout` (same FK issue)
- `SwapMinimalTest` — `b order service direct` (`Quote::factory()` not defined, pre-existing)
- `WebhookTest` — `webhook accepted with valid signature`, `duplicate webhook` (pre-existing auth/transaction issues)

No regressions were introduced by M15/M16/M17 or the review fixes.
