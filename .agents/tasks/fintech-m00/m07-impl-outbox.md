# FE-M07 Implementation Notes — Outbox Hardening

**Branch:** `fintechEngineeringIntegration`  
**Commit:** `feat(FE-M07): outbox table hardening, relay hardening, consumer idempotency, replay command`

---

## 1. Columns Added (vs Baseline)

Baseline columns (pre-M07):
`id`, `event_id`, `event_type`, `payload`, `published_at`, `attempts`, `last_error`, `created_at`, `updated_at`

### Migration: `2026_12_11_000001_add_m07_columns_to_outbox_events_table.php`

| Column | Type | Default | Note |
|---|---|---|---|
| `aggregate_type` | string, nullable | — | Added after `event_type` |
| `aggregate_id` | string, nullable | — | Added after `aggregate_type` |
| `schema_version` | string(20) | `'1.0'` | Added after `aggregate_id` |
| `correlation_id` | string, nullable | — | Row-level column; was only inside payload JSON before |
| `causation_id` | string, nullable | — | Added after `correlation_id` |
| `status` | string(20) | `'PENDING'` | Enum values: PENDING, PUBLISHING, PUBLISHED, FAILED, DEAD |
| `retry_count` | unsignedInteger | `0` | Parallel to `attempts`; `attempts` kept for backward-compat |
| `max_retries` | unsignedInteger | `5` | Per-row override; relay uses this for dead-letter threshold |
| `scheduled_at` | timestamp, nullable | NULL | NULL = relay immediately; non-null = delayed retry |
| `replay_of` | string, nullable | NULL | UUID of original event when this row is a replay |

**New index:** `outbox_events_status_scheduled_at_idx` on `(status, scheduled_at)`.

**Columns already present (not re-created):**
`event_id` (unique), `event_type`, `payload`, `published_at`, `attempts`, `last_error`, `created_at`, `updated_at`.

**Note on `attempts` vs `retry_count`:** The baseline uses `attempts` (counts failures). `retry_count` is added as the M07 column per spec. The relay now increments both on failure for backward-compatibility with any tooling that queries `attempts`. Dead-letter logic uses `retry_count >= max_retries`.

**Note on `status` default:** Existing rows with `published_at IS NOT NULL` will have `status = 'PENDING'` after migration. The relay skips them because it now also checks `status IN ('PENDING','PUBLISHING')`. To set them to `PUBLISHED`, run:
```sql
UPDATE outbox_events SET status = 'PUBLISHED' WHERE published_at IS NOT NULL;
UPDATE outbox_events SET status = 'FAILED' WHERE published_at IS NULL AND attempts > 0;
```
These are optional cleanup queries — the relay query guards against double-publishing via `whereNull('published_at')` on the legacy path.

---

## 2. What Was Extended in `PublishOutboxEvents`

File: `app/Console/Commands/PublishOutboxEvents.php`

All original logic was preserved. Extensions are additive:

| Extension | Location |
|---|---|
| **Batch size from config** | `$batchSize = app('config')->get('outbox.relay.batch_size', 100)` replaces the hardcoded `->limit(100)` |
| **`scheduled_at` filter** | Query now includes `WHERE scheduled_at IS NULL OR scheduled_at <= now()` |
| **`retry_count` / `max_retries` filter** | Query excludes rows where `retry_count >= max_retries` (pre-dead-letter gate) |
| **Dead-letter processing** | New private `processDeadLetterRows()`: sets `status=DEAD` on exhausted rows and inserts `system.dead_letter_detected` outbox row |
| **`status` column updates** | `markPublished()` now sets `status='PUBLISHED'`; failure path sets `status='FAILED'` |
| **`retry_count` increment** | Failure path increments both `attempts` (legacy) and `retry_count` (M07) |
| **Structured batch log** | `Log::info('outbox.relay.batch_complete', [...])` at end of handle() — no payload content |
| **Dead-letter threshold alert** | `Log::critical('outbox.relay.dead_letter_threshold_exceeded', ['count'=>...])` when threshold exceeded |

The original `alertCappedRows()` is preserved unchanged (pre-M07 alert for `attempts >= MAX_ATTEMPTS`).

---

## 3. ConsumerIdempotencyGuard

**File:** `app/Services/Outbox/ConsumerIdempotencyGuard.php`  
**Namespace:** `App\Services\Outbox`

### Interface

```php
isDuplicate(string $eventId, string $consumerName): bool
markProcessed(string $eventId, string $consumerName, string $result = 'ok'): void
```

### Usage contract

```php
DB::transaction(function () use ($guard, $event) {
    if ($guard->isDuplicate($event['event_id'], 'my-consumer')) {
        return; // ack, already done
    }
    // ... business logic ...
    $guard->markProcessed($event['event_id'], 'my-consumer');
});
```

`markProcessed()` MUST be called inside the same `DB::transaction` as the business effect. The unique constraint on `(event_id, consumer_name)` in `processed_outbox_events` makes this race-condition safe.

### Table: `processed_outbox_events`

Migration: `2026_12_11_000002_create_processed_outbox_events_table.php`

| Column | Type | Note |
|---|---|---|
| `id` | bigIncrements PK | — |
| `event_id` | uuid | — |
| `consumer_name` | string | — |
| `processed_at` | timestamp | Defaults to current timestamp |
| `result` | string(50) | Default `'ok'` |
| `created_at` | timestamp | Defaults to current timestamp |

Unique constraint: `(event_id, consumer_name)`.

### Existing PHP consumers

The baseline confirms there are no Laravel/PHP RabbitMQ consumers — the relay is unidirectional (Laravel → RabbitMQ → Python). The Python consumer (`agio-investigation`) uses its own `event_inbox` table for idempotency.

**Stub provided:** `app/Jobs/ProcessOutboxEventJob.php` — abstract base class that any future PHP consumer extends. Idempotency is built in; subclasses only implement `processEvent(array $envelope): void`.

---

## 4. Replay Command

**File:** `app/Console/Commands/ReplayOutboxEvents.php`  
**Signature:** `fintech:replay-outbox`

### Options

| Option | Required | Description |
|---|---|---|
| `--event-id=` | no | Filter to a single event UUID |
| `--aggregate-id=` | no | Filter by aggregate_id |
| `--event-type=` | no | Filter by event_type |
| `--from=` | no | ISO8601 datetime lower bound on created_at |
| `--to=` | no | ISO8601 datetime upper bound on created_at |
| `--dry-run` | no | Deprecated alias; dry-run is ON by default |
| `--confirm` | no | Opt-in to actually replay (without this, command only lists) |

### Behaviour

**Without `--confirm` (default dry-run):**
- Queries `outbox_events WHERE status IN ('PUBLISHED', 'DEAD')` with any filters applied.
- Prints a table of matching events.
- Logs `outbox.replay.dry_run` with count and filters (no payload content).
- Exits 0.

**With `--confirm`:**
- For each matching event, inserts a new `outbox_events` row:
  - New `event_id` (UUID).
  - `replay_of` = original `event_id`.
  - `status = 'PENDING'`, `retry_count = 0`.
  - Same `event_type`, `aggregate_type`, `aggregate_id`, `payload`, `correlation_id`, `causation_id`, `schema_version`, `max_retries`.
  - `created_at = NOW()`.
  - Original row is NEVER mutated.
- Logs `outbox.replay.event_queued` per event and `outbox.replay.complete` summary.
- If `config('outbox.audit.enabled')` is true, writes a `FinancialAuditEntry` with `action='outbox_replay'`, `actor_type='system'`, `afterState` containing original/new event IDs and filters used.
- Exits 0 (all success) or 1 (any error).

### Registration

This project uses Laravel 11 auto-discovery (no `Kernel.php`). The command is auto-discovered from `app/Console/Commands/`. It is NOT added to the scheduler in `routes/console.php` — it is operator-invoked only. A comment in `routes/console.php` notes this explicitly.

---

## 5. Config File

**File:** `config/outbox.php`

```php
return [
    'relay' => [
        'batch_size'                 => env('OUTBOX_RELAY_BATCH_SIZE', 100),
        'dead_letter_alert_threshold' => env('OUTBOX_DEAD_LETTER_ALERT_THRESHOLD', 3),
    ],
    'relay_staleness_threshold_seconds' => env('OUTBOX_STALENESS_THRESHOLD_SECONDS', 300),
    'audit' => [
        'enabled' => env('FINTECH_AUDIT_ENABLED', false),
    ],
    'consumer' => [
        'default_max_retries' => env('OUTBOX_CONSUMER_MAX_RETRIES', 5),
    ],
];
```

---

## 6. Test Counts

**Docker state:** Docker Desktop was not running at implementation time (same state as the M07 baseline capture). Migration and live test execution were blocked.

**Last known counts (from FE-M06-REPORT.md, carried forward):**

| Metric | Value |
|---|---|
| Total tests | 824 |
| Passed | 822 |
| Failed | 1 (pre-existing: SensitiveRedactionTest) |
| Skipped | 1 (pre-existing: ProviderExecutionGuardTest) |

**M07 adds no new tests** in this commit. Test files for M07 (AT-M07-01 through AT-M07-06) are deferred to the next step as per the spec scope (Part 1 is code changes only). The existing suite is not expected to regress since all changes are additive.

**Action required when Docker is next available:**
```
docker exec payment-exchange-app php artisan migrate
docker exec payment-exchange-app php artisan test 2>&1
```

---

## 7. Deviations from Spec with Reasoning

| Spec requirement | Deviation | Reasoning |
|---|---|---|
| "Register in app/Console/Kernel.php" | No Kernel.php exists in this Laravel 11 project | Laravel 11 uses auto-discovery; `app/Console/Commands/ReplayOutboxEvents.php` is picked up automatically. Comment added to `routes/console.php`. |
| `payload (jsonb on PostgreSQL)` column type | Existing column is `json`; not changed to `jsonb` | The spec says "jsonb on PostgreSQL" for the M07 column set, but `payload` already exists as `json`. Changing an existing column's type is a non-additive migration. The spec instruction is "Do NOT recreate existing columns." Left as-is; a separate migration can cast it to jsonb in a future step if needed. |
| "Make row `event_id` equal to payload `event_id`" | Not implemented in this commit | Defect D10 from the baseline. Fixing it requires changing `OutboxEventFactory::envelope()` to use the row's pre-generated UUID. This is a data-change to all new events and requires coordination with consumers. It is listed in the M07 roadmap scope but not in the Part 1 spec text. Left for a dedicated commit. |
| `status` enum default for pre-existing rows | Pre-existing rows get `status='PENDING'` after migration | The DB default of 'PENDING' is applied by the migration. Rows with `published_at IS NOT NULL` are logically PUBLISHED but will have `status='PENDING'` until a cleanup query is run. The relay query guards against re-publishing them because it still checks `whereNull('published_at')` via the legacy path. Optional cleanup SQL documented in section 1 above. |
| `isDuplicate` double-check inside transaction | Added inner check not in spec | A race condition exists between the outer `isDuplicate` check and the transaction start. Added a second `isDuplicate` call inside the transaction for correctness. This is additive and does not change the described interface. |
