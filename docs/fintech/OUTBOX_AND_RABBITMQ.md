# Outbox and RabbitMQ — PaymentExchange

**Milestone:** FE-M07  
**Branch:** `fintechEngineeringIntegration`  
**Production activation:** Requires FE-M09a governance gate before enabling any new outbox features in production.

---

## 1. Overview

PaymentExchange uses the **transactional outbox pattern** to publish financial domain events to RabbitMQ without risking message loss on application crash.

Every financial state change (order created, withdrawal submitted, KYC approved, ledger journal posted, etc.) writes a row to `outbox_events` inside the same database transaction as the state change. A separate scheduler-driven relay job (`app:publish-outbox-events`) reads pending rows, publishes them to RabbitMQ, and marks them PUBLISHED — all inside a single database transaction with `FOR UPDATE SKIP LOCKED` row locking.

This guarantees **at-least-once delivery**: if the relay crashes between the broker ACK and the database commit, the row remains PENDING and is re-published on the next relay run. Consumers must handle duplicate delivery using the `ConsumerIdempotencyGuard`.

```
┌──────────────────────────┐       DB transaction        ┌───────────────────┐
│  Business Logic          │ ──── writes outbox row ───► │  outbox_events    │
│  (e.g. OrderService)     │                             │  status=PENDING   │
└──────────────────────────┘                             └────────┬──────────┘
                                                                  │  FOR UPDATE SKIP LOCKED
                                                         ┌────────▼──────────┐
                                                         │  Relay Job        │
                                                         │  (every 1 min)    │
                                                         └────────┬──────────┘
                                                                  │  publish + mark PUBLISHED
                                                         ┌────────▼──────────┐
                                                         │  RabbitMQ         │
                                                         │  agio.events      │
                                                         └───────────────────┘
```

---

## 2. `outbox_events` Table Schema

Migration files:
- `2026_10_18_181524_create_outbox_events_table.php` — baseline table
- `2026_12_11_000001_add_m07_columns_to_outbox_events_table.php` — M07 columns

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | bigint PK | no | — | Auto-increment |
| `event_id` | string | no | — | UNIQUE. UUID assigned at insert |
| `event_type` | string | no | — | e.g. `order.created`, `withdrawal.submitted` |
| `aggregate_type` | string | yes | NULL | The aggregate root type (e.g. `order`, `user`) |
| `aggregate_id` | string | yes | NULL | The aggregate root ID |
| `schema_version` | string(20) | no | `'1.0'` | Version of the event envelope schema |
| `correlation_id` | string | yes | NULL | Row-level correlation ID; also present inside payload |
| `causation_id` | string | yes | NULL | The event_id that caused this event |
| `payload` | json | no | — | Full event envelope (see `OutboxEventFactory`) |
| `status` | string(20) | no | `'PENDING'` | Enum: `PENDING`, `PUBLISHING`, `PUBLISHED`, `FAILED`, `DEAD` |
| `retry_count` | unsignedInteger | no | `0` | Number of failed publish attempts (M07 column) |
| `max_retries` | unsignedInteger | no | `5` | Per-row dead-letter threshold |
| `attempts` | integer | no | `0` | Legacy failure counter (pre-M07; kept for backward-compat) |
| `last_error` | text | yes | NULL | Error message from the most recent failed attempt |
| `scheduled_at` | timestamp | yes | NULL | NULL = relay immediately; non-null = delayed retry |
| `published_at` | timestamp | yes | NULL | Timestamp when relay successfully published the event |
| `replay_of` | string | yes | NULL | UUID of the original event when this row is a replay |
| `created_at` | timestamp | yes | NULL | Laravel managed |
| `updated_at` | timestamp | yes | NULL | Laravel managed |

**Indexes:**
- `UNIQUE(event_id)`
- Composite `(published_at, created_at)` — baseline relay index
- `outbox_events_status_scheduled_at_idx` on `(status, scheduled_at)` — M07 relay filter

---

## 3. `processed_outbox_events` Table Schema

Migration: `2026_12_11_000002_create_processed_outbox_events_table.php`

Tracks which consumers have already processed a given event, enabling the idempotency guard.

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | bigint PK | no | — | Auto-increment |
| `event_id` | uuid | no | — | The `event_id` from the outbox event envelope |
| `consumer_name` | string | no | — | Unique name identifying the consuming service/job |
| `processed_at` | timestamp | no | now() | When the consumer finished processing |
| `result` | string(50) | no | `'ok'` | Short outcome label |
| `created_at` | timestamp | no | now() | Laravel managed |

**Constraint:** `UNIQUE(event_id, consumer_name)` — prevents duplicate entries even under concurrent delivery.

---

## 4. Relay — `PublishOutboxEvents` (`app:publish-outbox-events`)

**File:** `app/Console/Commands/PublishOutboxEvents.php`  
**Schedule:** Every 1 minute, `withoutOverlapping(1)`.

### How the relay works

1. **Dead-letter pre-pass** (`processDeadLetterRows()`): finds rows where `retry_count >= max_retries` and `status NOT IN ('PUBLISHED','DEAD')`. Moves each to `status=DEAD`, emits `Log::critical('outbox.poison_message', …)`, and inserts a `system.dead_letter_detected` outbox notification event.

2. **Batch select**: queries up to `batch_size` rows where:
   - `published_at IS NULL`
   - `attempts < MAX_ATTEMPTS` (legacy guard)
   - `scheduled_at IS NULL OR scheduled_at <= now()` — respects delayed retries
   - `retry_count IS NULL OR retry_count < max_retries` — excludes exhausted rows
   - Ordered by `created_at ASC`
   - Locked with `FOR UPDATE SKIP LOCKED` — concurrent relays skip rows already locked

3. **Publish**: calls `OutboxPublisherService::publishBatch()` for all rows at once. On batch failure, falls back to individual `publish()` calls so one bad event does not block the rest.

4. **Mark published**: each successfully published row is updated: `published_at = now()`, `status = 'PUBLISHED'`.

5. **On failure**: increments both `attempts` (legacy) and `retry_count` (M07), sets `status = 'FAILED'`, records `last_error`.

6. **Structured log**: emits `outbox.relay.batch_complete` at end of run with `batch_size`, `published`, `failed`, `dead_lettered`, `duration_ms`. Never includes payload content.

### Configuration

| Config key | Env var | Default |
|---|---|---|
| `outbox.relay.batch_size` | `OUTBOX_RELAY_BATCH_SIZE` | `100` |
| `outbox.relay.dead_letter_alert_threshold` | `OUTBOX_DEAD_LETTER_ALERT_THRESHOLD` | `3` |

### SKIP LOCKED behaviour

The relay holds its database transaction open across the entire select-publish-mark cycle. A second relay instance running concurrently will skip all rows that are locked, preventing double-publishing.

### max_retries and dead-letter flow

Each row has its own `max_retries` value (default 5). When `retry_count >= max_retries`:

1. `status` → `DEAD`
2. `Log::critical('outbox.poison_message', [outbox_event_id, event_type, aggregate_id, retry_count, last_error])`
3. A new `system.dead_letter_detected` outbox event is inserted with `status=PENDING` so downstream consumers can be notified.
4. If `outbox.audit.enabled` is true, a `FinancialAuditEntry` is written with `action='outbox_dead_letter'`.

Dead events are never re-published by the relay. Use `fintech:replay-outbox` to re-queue them.

---

## 5. Consumer Idempotency — `ConsumerIdempotencyGuard`

**File:** `app/Services/Outbox/ConsumerIdempotencyGuard.php`

Since the relay guarantees at-least-once delivery, every consumer must check for duplicates before executing business logic.

### Interface

```php
isDuplicate(string $eventId, string $consumerName): bool
markProcessed(string $eventId, string $consumerName, string $result = 'ok'): void
```

### Usage pattern

```php
DB::transaction(function () use ($guard, $event) {
    if ($guard->isDuplicate($event['event_id'], 'my-consumer-name')) {
        return; // already processed — ack and return early
    }

    // Execute business logic here ...
    doBusinessLogic($event['data']);

    // Mark MUST be called inside the same transaction as business logic.
    $guard->markProcessed($event['event_id'], 'my-consumer-name');
});
```

**Key invariants:**
- `markProcessed()` **must** be called inside the same `DB::transaction` as the business effect. If the transaction rolls back, the processed record is also rolled back, so the event will be retried correctly.
- The `UNIQUE(event_id, consumer_name)` constraint provides race-condition safety: a concurrent duplicate delivery attempting to `INSERT` will get a unique-violation exception, rolling back the transaction.
- The abstract base class `ProcessOutboxEventJob` handles all of this automatically for PHP queue consumers. Subclasses only implement `processEvent(array $envelope): void`.

### Extending with a new consumer

```php
class HandleKycApprovedJob extends ProcessOutboxEventJob
{
    protected string $consumerName = 'kyc-approved-handler';

    protected function processEvent(array $envelope): void
    {
        // $envelope is the full decoded event envelope.
        // idempotency is handled by the base class — do not call isDuplicate() here.
        $userId = $envelope['entity']['id'];
        // ... business logic ...
    }
}
```

---

## 6. Replay — `fintech:replay-outbox`

**File:** `app/Console/Commands/ReplayOutboxEvents.php`  
**Invocation:** Operator-only. Not scheduled.

The replay command re-queues PUBLISHED or DEAD events by inserting **new PENDING rows**. The original row is never mutated.

### Options

| Option | Required | Description |
|---|---|---|
| `--event-id=UUID` | no | Filter to a single event by UUID |
| `--aggregate-id=ID` | no | Filter by aggregate_id |
| `--event-type=TYPE` | no | Filter by event_type |
| `--from=ISO8601` | no | Lower bound on created_at |
| `--to=ISO8601` | no | Upper bound on created_at |
| `--confirm` | no | Actually replay; without this, command only lists (dry-run) |

### Dry-run (default)

Without `--confirm`, the command prints a table of matching events and exits 0. Nothing is written.

```bash
php artisan fintech:replay-outbox --event-type=withdrawal.submitted
```

### Live replay

```bash
php artisan fintech:replay-outbox --event-id=<uuid> --confirm
```

For each matching event, inserts a new `outbox_events` row with:
- New `event_id` (fresh UUID)
- `replay_of` = original `event_id`
- `status = 'PENDING'`, `retry_count = 0`
- Same `event_type`, `aggregate_type`, `aggregate_id`, `payload`, `schema_version`, `max_retries`

### Audit trail

When `outbox.audit.enabled` is true, a `FinancialAuditEntry` is written with `action='outbox_replay'` containing the original and new event IDs and the filters used.

---

## 7. Monitoring — `fintech:outbox-status`

**File:** `app/Console/Commands/OutboxStatusCommand.php`  
**Schedule:** Every 5 minutes, `withoutOverlapping(4)`, `runInBackground()`.

Read-only health check. Counts rows by status, computes oldest-pending age, dead-letter count, and 24-hour average publish lag.

### Options

| Option | Default |
|---|---|
| `--format=text\|json` | `text` |
| `--dead-threshold=N` | `config('outbox.monitoring.dead_threshold', 10)` |
| `--pending-age-threshold=N` | `config('outbox.monitoring.pending_age_threshold_minutes', 30)` |

### Exit codes

| Code | Meaning |
|---|---|
| `0` | Healthy — all thresholds within limits |
| `1` | Unhealthy — dead count > threshold, or oldest pending age > threshold |

### JSON output structure

```json
{
  "status_counts": { "PENDING": 3, "PUBLISHING": 0, "PUBLISHED": 1200, "FAILED": 0, "DEAD": 2 },
  "oldest_pending_age_minutes": 2,
  "dead_letter_count": 2,
  "publishing_lag_seconds_24h": 1.234,
  "thresholds": { "dead_threshold": 10, "pending_age_threshold_minutes": 30 },
  "healthy": true,
  "violations": []
}
```

---

## 8. Stuck Event Detection — `fintech:detect-stuck-outbox`

**File:** `app/Console/Commands/DetectStuckOutboxCommand.php`  
**Schedule:** Every 5 minutes, `withoutOverlapping(4)`, `runInBackground()`.

Finds rows with `status=PUBLISHING` and `updated_at < NOW() - staleness_seconds`. These are rows where the relay crashed between acquiring the lock and committing — a crash leaves the row in `PUBLISHING` indefinitely.

### Options

| Option | Default |
|---|---|
| `--staleness-seconds=N` | `config('outbox.relay_staleness_threshold_seconds', 300)` |
| `--dry-run` | List only; no writes |

### Behaviour

**Without `--dry-run`:** resets each stuck row to `status=PENDING` with `last_error` noting the reset timestamp and command name. Emits `outbox.stuck_events_detected` warning log.

**With `--dry-run`:** lists stuck events and exits 0 without writes.

**Idempotent:** running twice on a row already reset to PENDING is safe (the row will not appear as PUBLISHING on the second run).

---

## 9. Poison Message Handling

A "poison message" is an event that has exhausted all publish retries (`retry_count >= max_retries`).

### Full flow

1. `processDeadLetterRows()` runs before the main relay loop on each invocation.
2. Exhausted rows are found with `retry_count >= max_retries AND status NOT IN ('PUBLISHED','DEAD')`.
3. For each row:
   a. Original row: `status = 'DEAD'`
   b. `Log::critical('outbox.poison_message', {outbox_event_id, event_type, aggregate_id, retry_count, last_error})`
   c. Insert `system.dead_letter_detected` outbox event (PENDING) so consumers are notified
   d. If `outbox.audit.enabled`: write `FinancialAuditEntry(action='outbox_dead_letter')`
4. After the main loop: if dead-lettered count > `dead_letter_alert_threshold`, `Log::critical('outbox.relay.dead_letter_threshold_exceeded', {count})`

### Schema-mismatch dead-letter

`ProcessOutboxEventJob` checks `EventSchemaRegistry::isCompatible(event_type, schema_version)` before processing. An incompatible version causes:
1. `status = 'DEAD'`, `last_error = 'unknown_schema_version:<version>'`
2. Insert `system.dead_letter_detected` outbox event

### Recovery

Dead events are visible via `fintech:outbox-status --format=json`. They can be re-queued after fixing the underlying issue:

```bash
php artisan fintech:replay-outbox --event-type=withdrawal.submitted --confirm
```

---

## 10. Event Schema Registry

**Registry class:** `app/Services/Outbox/EventSchemaRegistry.php`  
**Config file:** `config/outbox_schemas.php`

The registry maps `event_type` to schema metadata. Unknown event types return `false` from `isCompatible()` — strict rejection prevents silent schema drift.

### Config format

```php
// config/outbox_schemas.php
return [
    'order.created' => [
        'current_version'     => '1.0',
        'compatible_versions' => ['1.0'],
        'description'         => 'A new exchange order was created.',
    ],
    // ...
];
```

### Adding a new event type

1. Add an entry to `config/outbox_schemas.php`.
2. Set `current_version` to the initial version (e.g. `'1.0'`).
3. Add the same version to `compatible_versions`.
4. Bump `current_version` for breaking schema changes; add the old version to `compatible_versions` to maintain a backward-compat window.

### Removing a compatible version

Removing a version from `compatible_versions` is a **breaking change**. All consumers must be updated before the version is removed.

### Static methods

| Method | Return | Description |
|---|---|---|
| `currentVersion(string $eventType)` | `string` | Authoritative version for new events; defaults to `'1.0'` for unknown types |
| `isCompatible(string $eventType, string $schemaVersion)` | `bool` | Returns false for unknown types or versions not in compatible_versions |
| `allSchemas()` | `array` | Full registry array |

---

## 11. Observability — Structured Log Field Catalog

All relay log entries are emitted via `Log::info/warning/critical` with a channel name as the first argument. **No log entry ever contains payload content or correlation_id values that could reconstruct user PII.**

| Channel name | Level | Emitted by | Fields |
|---|---|---|---|
| `outbox.relay.batch_start` | info | `PublishOutboxEvents::handle()` | `batch_size`, `query_time_ms` |
| `outbox.relay.batch_complete` | info | `PublishOutboxEvents::handle()` | `batch_size`, `published`, `failed`, `dead_lettered`, `duration_ms` |
| `outbox.poison_message` | critical | `PublishOutboxEvents::processDeadLetterRows()` | `outbox_event_id`, `event_type`, `aggregate_id`, `retry_count`, `last_error` |
| `outbox.relay.dead_letter_threshold_exceeded` | critical | `PublishOutboxEvents::handle()` | `count` |
| `outbox.consumer.dedup_hit` | info | `ProcessOutboxEventJob::handle()` | `outbox_event_id`, `event_type`, `consumer`, `result='skipped'` |
| `outbox.schema_mismatch` | warning | `ProcessOutboxEventJob::handle()` | `outbox_event_id`, `event_type`, `schema_version`, `result='schema_mismatch'` |
| `outbox.status.checked` | info | `OutboxStatusCommand::handle()` | `status_counts`, `oldest_pending_age_minutes`, `dead_letter_count`, `publishing_lag_seconds_24h`, `healthy`, `violations` |
| `outbox.stuck_events_detected` | warning/info | `DetectStuckOutboxCommand::handle()` | `count`, `dry_run`, `staleness_seconds` |
| `outbox.replay.dry_run` | info | `ReplayOutboxEvents::handle()` | `matching_count`, `filters` |
| `outbox.replay.event_queued` | info | `ReplayOutboxEvents::handle()` | `original_event_id`, `new_event_id`, `event_type` |
| `outbox.replay.complete` | info | `ReplayOutboxEvents::handle()` | `replayed`, `errors`, `filters` |

---

## 12. Feature Flags

| Flag | Config key | Default | Meaning |
|---|---|---|---|
| Audit trail | `outbox.audit.enabled` | `false` | Gates `FinancialAuditEntry` writes in relay and replay commands |
| Relay batch size | `outbox.relay.batch_size` | `100` | Env `OUTBOX_RELAY_BATCH_SIZE` |
| Dead-letter alert threshold | `outbox.relay.dead_letter_alert_threshold` | `3` | Env `OUTBOX_DEAD_LETTER_ALERT_THRESHOLD` |
| Staleness threshold | `outbox.relay_staleness_threshold_seconds` | `300` | Env `OUTBOX_STALENESS_THRESHOLD_SECONDS` |
| Monitoring dead threshold | `outbox.monitoring.dead_threshold` | `10` | Env `OUTBOX_MONITORING_DEAD_THRESHOLD` |
| Monitoring pending age threshold | `outbox.monitoring.pending_age_threshold_minutes` | `30` | Env `OUTBOX_MONITORING_PENDING_AGE_MINUTES` |

The `fintech.outbox.v2` feature flag (referenced in the roadmap) is not marked "yes" for M07. All M07 outbox changes run unconditionally once migrated.

---

## 13. Production Activation Gate

FE-M07 outbox hardening is implemented and tested. The following actions are required before any M07 feature is enabled in production:

1. **FE-M09a governance review** must approve the full outbox change set.
2. **Database migration** must be run on the production database:
   - `2026_12_11_000001_add_m07_columns_to_outbox_events_table.php`
   - `2026_12_11_000002_create_processed_outbox_events_table.php`
3. **Optional cleanup SQL** (run after migration to fix pre-M07 rows):
   ```sql
   UPDATE outbox_events SET status = 'PUBLISHED' WHERE published_at IS NOT NULL;
   UPDATE outbox_events SET status = 'FAILED'    WHERE published_at IS NULL AND attempts > 0;
   ```
4. **Scheduler registration** for `fintech:outbox-status` and `fintech:detect-stuck-outbox` must be verified running in production.
5. **`outbox.audit.enabled`** can be set to `true` after the production `financial_audit_entries` table is confirmed healthy.

---

## 14. Known Limitations and Future Work (FE-M08+)

| Item | Detail |
|---|---|
| Row `event_id` ≠ payload `event_id` | Defect D10. The row `event_id` and `payload.event_id` are still different UUIDs. Fixing this requires changing `OutboxEventFactory::envelope()` and coordinating with all consumers. Deferred to a dedicated commit. |
| Per-aggregate sequence ordering | The relay orders by `created_at` globally, not per aggregate by sequence. Per-aggregate ordered delivery requires a `sequence` column and a more complex query. Deferred to FE-M08. |
| Quorum queues | Current RabbitMQ topology uses classic queues. Quorum queues are needed for production durability guarantees. |
| Mandatory flag | The `mandatory` flag is not set on published messages, so a message is silently discarded if no queue is bound to the routing key. |
| PHP consumers | No Laravel PHP RabbitMQ consumers exist. `ProcessOutboxEventJob` is a stub base class. The relay is unidirectional (Laravel → RabbitMQ → Python `agio-investigation`). |
| Schema version evolution | No automated contract tests between schema versions. Strategy for major-version bumps (new field, removed field) is documented in `FINTECH_IMPLEMENTATION_ROADMAP.md` but not yet enforced by tooling. |
