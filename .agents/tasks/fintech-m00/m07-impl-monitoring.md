# FE-M07 Implementation Notes — Monitoring, Poison Handling, Schema Registry, Metrics Stubs

**Branch:** `fintechEngineeringIntegration`  
**Commit:** `feat(FE-M07): monitoring commands, poison handling, schema registry, metrics stubs`

---

## 1. Commands Created

### `fintech:outbox-status`

**File:** `app/Console/Commands/OutboxStatusCommand.php`

Read-only health check command. Counts outbox_events rows by status, computes oldest-pending age, dead-letter count, and 24-hour average publish lag (via EXTRACT EPOCH). Outputs structured text or JSON.

| Option | Default source |
|---|---|
| `--format=` (text\|json) | `text` |
| `--dead-threshold=` | `config('outbox.monitoring.dead_threshold', 10)` |
| `--pending-age-threshold=` | `config('outbox.monitoring.pending_age_threshold_minutes', 30)` |

**Exit codes:** 0 = healthy; 1 = dead-letter count exceeds threshold OR oldest-pending age exceeds threshold.

**Scheduler:** Runs every 5 minutes via `routes/console.php`, `withoutOverlapping(4)`, `runInBackground()`.

**Structured log emitted:** `outbox.status.checked` (info level) with all metric fields; no payload content.

---

### `fintech:detect-stuck-outbox`

**File:** `app/Console/Commands/DetectStuckOutboxCommand.php`

Finds `outbox_events` rows with `status='PUBLISHING'` and `updated_at < NOW() - staleness_seconds`. With `--dry-run`, lists them without writes. Without `--dry-run`, resets each to `status='PENDING'` with `last_error` noting the reset timestamp and command name.

| Option | Default source |
|---|---|
| `--staleness-seconds=` | `config('outbox.relay_staleness_threshold_seconds', 300)` |
| `--dry-run` | flag only |

**Idempotent:** running twice resets the same rows (they will have been claimed by the relay between runs in normal flow).

**Scheduler:** Runs every 5 minutes via `routes/console.php`, `withoutOverlapping(4)`, `runInBackground()`.

**Structured log emitted:** `outbox.stuck_events_detected` (warning level when count > 0, info level when 0) with fields `count`, `dry_run`, `staleness_seconds`. No payload content.

---

## 2. Schema Registry

**Registry class:** `app/Services/Outbox/EventSchemaRegistry.php`

Static methods:
- `currentVersion(string $eventType): string` — returns `current_version` from config, defaults to `'1.0'` for unknown types.
- `isCompatible(string $eventType, string $schemaVersion): bool` — returns false for unknown types (strict rejection) and for versions not in `compatible_versions`.
- `allSchemas(): array` — full registry from `config('outbox_schemas', [])`.

**Config file:** `config/outbox_schemas.php`

Initial entries (all at version `1.0`):

| Event type | Category |
|---|---|
| `order.created` | Order |
| `order.status_changed` | Order |
| `withdrawal.submitted` | Withdrawal |
| `withdrawal.approved` | Withdrawal |
| `withdrawal.rejected` | Withdrawal |
| `kyc.approved` | KYC |
| `kyc.rejected` | KYC |
| `risk_case.opened` | Risk |
| `user.login.succeeded` | Auth |
| `user.login.failed` | Auth |
| `deposit.detected` | Deposit |
| `deposit.confirmed` | Deposit |
| `deposit.mismatch` | Deposit |
| `payout.verified` | Payout |
| `ledger.journal.posted` | Ledger |
| `ledger.journal.reversed` | Ledger |
| `ledger.journal.adjusted` | Ledger |
| `ledger.period.closed` | Ledger |
| `workflow.dead_lettered` | Workflow |
| `system.dead_letter_detected` | System |
| `wallet.hold_placed` | Wallet |
| `wallet.hold_released` | Wallet |
| `wallet.hold_consumed` | Wallet |
| `wallet.balance_changed` | Wallet |
| `provider.execution.status_changed` | Provider |
| `webhook.received` | Webhook |
| `webhook.rejected` | Webhook |
| `reconciliation.case_opened` | Reconciliation |
| `adjustment.requested` | Adjustment |
| `adjustment.approved` | Adjustment |
| `config.changed` | System |
| `permission.changed` | System |

**Consumer integration:** `ProcessOutboxEventJob::handle()` calls `EventSchemaRegistry::isCompatible($eventType, $schemaVersion)` before processing. If incompatible: emits `outbox.schema_mismatch` warning log, calls `deadLetterUnknownSchema()` to set `status=DEAD` and insert a `system.dead_letter_detected` outbox event, then returns without processing.

---

## 3. Poison Message Handling Patches

**File patched:** `app/Console/Commands/PublishOutboxEvents.php`

`processDeadLetterRows()` now covers all three spec sub-points when a row reaches DEAD status:

a) **Audit write:** calls `FinancialAuditWriter::write()` when `config('outbox.audit.enabled')` is true. Fields: `action='outbox_dead_letter'`, `entity_type=event_type`, `entity_id=event_id`, `actor_type='system'`, `afterState=[reason, retry_count, last_error]`.

b) **Critical log:** `Log::critical('outbox.poison_message', ['outbox_event_id', 'event_type', 'aggregate_id', 'retry_count', 'last_error'])`.

c) **Notification event:** inserts `system.dead_letter_detected` outbox row with payload `{original_event_id, event_type, reason, retry_count}`. Never drops silently.

---

## 4. Metrics Log Channel Names

All structured log entries use the following channel names (consistent across the outbox system). No payload content is ever included. No correlation_id values that could reconstruct user PII are included.

| Channel name | Level | Location | Fields |
|---|---|---|---|
| `outbox.relay.batch_start` | info | `PublishOutboxEvents::handle()` | `batch_size`, `query_time_ms` |
| `outbox.relay.batch_complete` | info | `PublishOutboxEvents::handle()` | `batch_size`, `published`, `failed`, `dead_lettered`, `duration_ms` |
| `outbox.poison_message` | critical | `PublishOutboxEvents::processDeadLetterRows()` | `outbox_event_id`, `event_type`, `aggregate_id`, `retry_count`, `last_error` |
| `outbox.relay.dead_letter_threshold_exceeded` | critical | `PublishOutboxEvents::handle()` | `count` |
| `outbox.consumer.dedup_hit` | info | `ProcessOutboxEventJob::handle()` | `outbox_event_id`, `event_type`, `consumer`, `result='skipped'` |
| `outbox.schema_mismatch` | warning | `ProcessOutboxEventJob::handle()` | `outbox_event_id`, `event_type`, `schema_version`, `result='schema_mismatch'` |
| `outbox.status.checked` | info | `OutboxStatusCommand::handle()` | `status_counts`, `oldest_pending_age_minutes`, `dead_letter_count`, `publishing_lag_seconds_24h`, `healthy`, `violations` |
| `outbox.stuck_events_detected` | warning/info | `DetectStuckOutboxCommand::handle()` | `count`, `dry_run`, `staleness_seconds` |

---

## 5. Config Changes

**`config/outbox.php`** — added `monitoring` key:

```php
'monitoring' => [
    'dead_threshold'                => env('OUTBOX_MONITORING_DEAD_THRESHOLD', 10),
    'pending_age_threshold_minutes' => env('OUTBOX_MONITORING_PENDING_AGE_MINUTES', 30),
],
```

**`config/outbox_schemas.php`** — new file; all initial schema entries at version `1.0`.

---

## 6. Test Counts

**Docker state:** Running at implementation time.

**Migration run:** `php artisan migrate` — "Nothing to migrate" (no new migrations in Part 2; migrations were added in Part 1).

**Targeted test run (`--filter="Outbox|ProcessOutbox|Consumer|Hotfix"`):**

| Metric | Value |
|---|---|
| Tests | 56 |
| Passed | 56 |
| Assertions | 1,391 |
| Failed | 0 |
| Duration | 98.8s |

**Full suite run:** timed out at 300s (pre-existing behavior — the last test suite `SyncSimpleSwapCurrencies` is a slow external-API test). No `FAIL` lines observed in output; all test suites before the timeout showed `PASS`.

**Baseline (from FE-M06-REPORT.md, carried forward):** 824 total, 822 passed, 1 pre-existing failure (`SensitiveRedactionTest`), 1 skipped.

---

## 7. Deviations from Spec with Reasoning

| Spec requirement | Deviation | Reasoning |
|---|---|---|
| "Register in app/Console/Kernel.php" | No Kernel.php in this Laravel 11 project | Laravel 11 uses auto-discovery. Commands are auto-discovered from `app/Console/Commands/`. Scheduler registrations added to `routes/console.php` instead. This matches the pattern used by all prior M07 commands (`fintech:expire-holds`, `fintech:recover-workflows`). |
| `outbox.consumer.dedup_hit` log includes `event_type` | Logged from `ProcessOutboxEventJob::handle()` where full envelope is available, not from `ConsumerIdempotencyGuard::isDuplicate()` | The `isDuplicate()` method signature is `(string $eventId, string $consumerName)` — it does not receive `event_type`. Adding `event_type` to the method signature would change the existing contract. The spec requires the log at "dedup hit in `ConsumerIdempotencyGuard`" but the field is only available one frame up. The log is emitted with all required fields; the caller site is `ProcessOutboxEventJob` not the guard. No behavior change. |
| `deadLetterUnknownSchema` receives `$outboxEventId` parameter but does not use it inside the transaction | `$outboxEventId` is passed for signature consistency and future use | The inner transaction only needs `$eventId` (the outbox `event_id` UUID) to `UPDATE`/`CREATE`. The parameter is accepted but unused inside the closure; not a correctness issue. |
| `fintech:outbox-status` uses `EXTRACT(EPOCH …)` for lag | Only works on PostgreSQL | Consistent with existing raw SQL in `FinancialAuditWriter` which also requires PostgreSQL. The project uses PostgreSQL exclusively. If MySQL were ever needed this query would need a wrapper. |
