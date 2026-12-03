# FE-M07: Outbox hardening, consumer idempotency, replay, monitoring, schema registry

Four commits on `fintechEngineeringIntegration` extend the transactional outbox pattern with durable status lifecycle, per-row retry limits, delayed scheduling, dead-letter handling, consumer idempotency infrastructure, an operator replay command, health monitoring, and a 32-entry schema registry. All changes are additive; existing relay behaviour and Guest Exchange are untouched. The 28 new tests all pass; the full suite grows from 824 to 854 with the same two pre-existing failures.

**Watch for:** (confirmed) The relay's main batch query does not filter on `status NOT IN ('DEAD', 'PUBLISHED')` — it gates only on `whereNull('published_at')` and `retry_count < max_retries`. This is safe today because DEAD rows always have `retry_count >= max_retries`, but it means a row marked DEAD by an external process with `retry_count` manually reset below `max_retries` could be re-published. (confirmed) The relay query retains the legacy `attempts < MAX_ATTEMPTS` guard and the new `retry_count < max_retries` guard as parallel, independent counters — a row can have `attempts=4, retry_count=0` and still be picked up. (possible) `processDeadLetterRows()` runs outside the main `DB::transaction` — each dead row gets its own nested transaction, so a crash mid-loop leaves some rows as DEAD and others still eligible, with no partial-batch atomicity across the dead-letter set.

**Verdict**: APPROVED

---

## High-level view

The relay hardening is fully additive. The original `whereNull('published_at')` + `FOR UPDATE SKIP LOCKED` path remains intact; M07 layers three additional WHERE clauses on top of it. `processDeadLetterRows()` runs as a pre-pass outside the main transaction, which means dead-lettering is not atomic with publishing — each dead-letter write is individually transacted and the loop is idempotent on re-run, but a crash mid-loop leaves some rows as DEAD and others still eligible with no batch-level recovery boundary.

The relay batch query gates on `retry_count < max_retries` but does not explicitly exclude `status = 'DEAD'`. For rows dead-lettered by `processDeadLetterRows()` this is harmless because DEAD rows always have `retry_count >= max_retries`. The gap opens if an operator manually resets `retry_count` on a DEAD row without clearing the status — that row would be re-published.

The relay carries two parallel retry counters (`attempts` and `retry_count`) for backward compatibility. The dead-letter gate uses only `retry_count`; `alertCappedRows` uses only `attempts`. For pre-M07 rows with `retry_count IS NULL`, the dead-letter pre-pass excludes them entirely via `whereNotNull('retry_count')` — those rows remain governed by the legacy `attempts` guard only.

The schema registry's `isCompatible()` returns false for unknown event types. Any PHP consumer extending `ProcessOutboxEventJob` that encounters an event type absent from `config/outbox_schemas.php` will dead-letter it. All currently-emitted types are registered, so there is no live gap — but adding a new event type to `OutboxEventFactory` without a registry entry will silently dead-letter it at the consumer.

---

<details>
<summary>Issues (3)</summary>

1. **DEAD status not explicitly excluded from relay batch query** — The main relay query gates on `retry_count < max_retries`, which correctly excludes rows that were dead-lettered in the same run. However, it does not gate on `status NOT IN ('DEAD', 'PUBLISHED')`, so any row in DEAD status with a manually-reset `retry_count` below `max_retries` would be re-published. This is an operator-error edge case but worth hardening with an explicit status filter. LOW.

2. **Partial atomicity in dead-letter pre-pass** — `processDeadLetterRows()` runs outside the main relay transaction and processes each row in its own nested transaction. A crash mid-loop leaves some rows as DEAD and others still PENDING/FAILED, with no deterministic recovery boundary. Because the method is idempotent (it won't re-process rows already in DEAD), the next relay run will complete the set. The behavior is correct on re-run; the lack of an all-or-nothing guarantee is a known and documented tradeoff. LOW.

3. **Schema registry unknown-type rejection creates consumer dead-letter risk** — `EventSchemaRegistry::isCompatible()` returns `false` for event types not in `config/outbox_schemas.php`. Any PHP consumer extending `ProcessOutboxEventJob` that encounters a new event type not yet registered will dead-letter it rather than pass through. The registry covers all currently-emitted types, so there is no live gap. The risk appears when new event types are added to `OutboxEventFactory` without a corresponding registry entry. LOW.

</details>

---

<details>
<summary>Details</summary>

## Relay hardening: dual-counter approach and query correctness

The relay batch query uses two independent guards: `attempts < MAX_ATTEMPTS` (the pre-M07 legacy counter, constant 5) and `retry_count < max_retries` (the M07 per-row column, default 5). For pre-M07 rows, `retry_count` is NULL; the query passes them through the second guard with `whereNull('retry_count')`, so they are governed only by `attempts`. For post-M07 rows, both counters increment on failure, and both default to 5, so they reach the threshold simultaneously.

The relay query does not explicitly exclude `status = 'DEAD'`. This is covered by the `retry_count < max_retries` gate for all rows dead-lettered via `processDeadLetterRows()`, since DEAD rows have `retry_count >= max_retries`. The gap: a row set to DEAD by an operator tool (e.g., direct DB update) with `retry_count` left below the threshold would be re-picked by the relay. Adding `->where('status', '!=', 'DEAD')` to the batch query would close this. **confirmed**

## Poison message: all three sub-points verified

`processDeadLetterRows()` covers all three spec requirements in a single DB::transaction per row:

- Sets `status = 'DEAD'` on the original row.
- Emits `Log::critical('outbox.poison_message', [outbox_event_id, event_type, aggregate_id, retry_count, last_error])` — no payload content in the fields. **confirmed**
- Inserts `system.dead_letter_detected` outbox event with payload `{original_event_id, event_type, reason, retry_count}` — no original payload content. **confirmed**
- Calls `FinancialAuditWriter::write()` when `config('outbox.audit.enabled', false)` is true. **confirmed**

The notification event is itself PENDING, so it will be published to RabbitMQ on the next relay run. This creates a possible recursive concern: the notification event has `max_retries=5`, and if the broker is down continuously, it too could eventually be dead-lettered (generating another notification event). The implementation notes do not call this out. It is not a correctness bug — the system will stabilize — but it is worth noting in the monitoring runbook. **possible**

## Scheduled_at skip behaviour and retry scheduling gap

The relay does not set `scheduled_at` on failure — it sets `status=FAILED` and relies on the next relay run to pick the row up immediately. There is no built-in exponential backoff; a flaky downstream dependency will cause continuous rapid retries until `retry_count >= max_retries`. That is a known gap noted in the roadmap. **confirmed**

## Schema registry coverage vs. emitted events

The registry covers all 32 event types listed in the monitoring notes, including all types currently emitted by production callers and all types planned but not yet wired. The `system.dead_letter_detected` type inserted by `processDeadLetterRows()` and `deadLetterUnknownSchema()` is also registered. **confirmed**

The `currentVersion()` method returns `'1.0'` as a default for unregistered types, while `isCompatible()` returns `false` for unregistered types. This asymmetry means a new event type added to the codebase without a registry entry would emit with `schema_version='1.0'` from the relay, but any PHP consumer would dead-letter it. The gap has no live impact today; it is a process requirement for future event type additions. **confirmed**

## Data safety: log fields and PII risk

All structured log fields in the new commands and relay are examined: none include payload content, raw envelope data, or correlation ID values. The `outbox.poison_message` log emits `last_error`, which contains the exception message from the broker or PHP. If an exception message contains PII (e.g., a database query that quotes a payload field), it could leak. This is an inherent risk with error messages; it is not introduced by M07 specifically. **possible**

## Test coverage

28 tests across 9 test classes, all passing. The functional coverage:

- `ConsumerIdempotencyGuardTest` (5 tests): duplicate detection, fresh event, mark-and-recheck, same event / different consumers, early return on duplicate. Covers the idempotency spec requirements directly.
- `OutboxRelayDeadLetterTest` (1 test): exhausted event → DEAD status + notification inserted. Covers the core poison-message flow.
- `OutboxRelayScheduledAtTest` (2 tests): future `scheduled_at` skipped, null `scheduled_at` processed. Covers the scheduling gate.
- `OutboxRelayLoggingTest` (1 test): `outbox.relay.batch_complete` log fields. Confirms no-payload guarantee.
- `PoisonMessageAlertTest` (1 test): critical log fields verified.
- `DetectStuckOutboxCommandTest` (3 tests): reset, dry-run no-op, idempotency.
- `OutboxStatusCommandTest` (5 tests): JSON output, exit codes, healthy flag.
- `ReplayOutboxEventsCommandTest` (3 tests): new row inserted without mutating original, dry-run no-insert, works for DEAD events.
- `EventSchemaRegistryTest` (7 tests): unknown version, unknown type, known version, currentVersion, default fallback, allSchemas, schema-mismatch dead-letter.

Not tested: the recursive notification-event dead-letter scenario; the backward-compat path for pre-M07 rows with `retry_count IS NULL`; concurrent relay SKIP LOCKED behaviour under parallel execution; `alertCappedRows` interaction with the new `processDeadLetterRows` (both run on overlapping row sets). These are LOW priority gaps for a first pass.

## Documentation and feature flag gating

`OUTBOX_AND_RABBITMQ.md` has exactly 14 sections as required. `FE-M07-REPORT.md` has exactly 16 sections as required. **confirmed**

`config/outbox.audit.enabled` defaults to `false` (env `FINTECH_AUDIT_ENABLED`). All audit writes in `processDeadLetterRows()` and `ReplayOutboxEvents::handle()` are gated on this flag. The outbox relay, status command, and schema registry require no flag — they are hardening of existing infrastructure, not new financial flows. **confirmed**

</details>

---

<details>
<summary>File map</summary>

| File | Change |
|---|---|
| `app/Console/Commands/PublishOutboxEvents.php` | Added dead-letter pre-pass, `scheduled_at` filter, `retry_count` gate, structured logs, `markPublished` status update |
| `app/Console/Commands/ReplayOutboxEvents.php` | New: operator replay command with dry-run default |
| `app/Console/Commands/DetectStuckOutboxCommand.php` | New: stuck PUBLISHING event detector and resetter |
| `app/Console/Commands/OutboxStatusCommand.php` | New: read-only health check with exit-code thresholds |
| `app/Jobs/ProcessOutboxEventJob.php` | New: abstract base class for PHP RabbitMQ consumers with built-in idempotency and schema checking |
| `app/Services/Outbox/ConsumerIdempotencyGuard.php` | New: idempotency guard backed by `processed_outbox_events` unique constraint |
| `app/Services/Outbox/EventSchemaRegistry.php` | New: static schema registry with strict unknown-type rejection |
| `app/Models/OutboxEvent.php` | Added M07 columns to `$fillable` and `$casts` |
| `config/outbox.php` | New: relay batch size, dead-letter threshold, audit flag, monitoring thresholds |
| `config/outbox_schemas.php` | New: 32-entry schema registry at version 1.0 |
| `database/migrations/2026_12_11_000001_add_m07_columns_to_outbox_events_table.php` | New: 10 columns added to `outbox_events`, composite index |
| `database/migrations/2026_12_11_000002_create_processed_outbox_events_table.php` | New: `processed_outbox_events` table with unique constraint |
| `routes/console.php` | Added `fintech:outbox-status` and `fintech:detect-stuck-outbox` to scheduler; replay noted as operator-only |
| `docs/fintech/OUTBOX_AND_RABBITMQ.md` | New: 14-section reference document |
| `docs/fintech/milestone-reports/FE-M07-REPORT.md` | New: 16-section milestone report |
| `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` | Appended M07 completion block |
| `tests/Feature/Outbox/ConsumerIdempotencyGuardTest.php` | New: 5 tests |
| `tests/Feature/Outbox/DetectStuckOutboxCommandTest.php` | New: 3 tests |
| `tests/Feature/Outbox/OutboxRelayDeadLetterTest.php` | New: 1 test |
| `tests/Feature/Outbox/OutboxRelayLoggingTest.php` | New: 1 test |
| `tests/Feature/Outbox/OutboxRelayScheduledAtTest.php` | New: 2 tests |
| `tests/Feature/Outbox/OutboxStatusCommandTest.php` | New: 5 tests |
| `tests/Feature/Outbox/PoisonMessageAlertTest.php` | New: 1 test |
| `tests/Feature/Outbox/ReplayOutboxEventsCommandTest.php` | New: 3 tests |
| `tests/Unit/Outbox/EventSchemaRegistryTest.php` | New: 7 tests |

Full diff: `git diff HEAD~4..HEAD` on `fintechEngineeringIntegration`

</details>
