# FE-M07 Baseline Snapshot

Recorded before any FE-M07 implementation work begins.

**Branch:** `fintechEngineeringIntegration`  
**Date:** baseline capture run  
**Docker status:** Docker Desktop was not running when this baseline was captured. Test counts are carried forward from the FE-M06 post-implementation record.

---

## 1. Git Branch and Last 10 Commits

**Current branch:** `fintechEngineeringIntegration`

| Hash | Message |
|---|---|
| `ddcac7e` | feat(fintech): FE-M06 external API and webhook reliability (remaining files) |
| `9cf3175` | fix: address M06 review findings - case_open guard, logger INSERT, 422 alignment |
| `aa17f39` | docs(fe-m06): PROVIDER_INTEGRATION.md, WEBHOOK_SECURITY.md, roadmap update, FE-M06-REPORT.md |
| `b962aef` | docs(m06): implementation note for webhook pipeline hardening Section B |
| `66dd8e8` | feat(fe-m06): webhook pipeline hardening — dedup, replay protection, IP allowlist, admin explorer |
| `cddc8c3` | docs(m06): implementation note for adapter layer Section A |
| `cd729bd` | feat(m06): provider adapter layer, http client, health service, INV-PROV-1 guard |
| `1719a89` | docs(m06): add FE-M06 baseline capture |
| `fb00b88` | test: fix all failing tests (739 passing, 0 failures) ← remote origin HEAD |
| `bcd5c23` | feat: FE-M05 tests + documentation — IDEMPOTENCY.md, TRANSACTION_STATE_MACHINES.md, roadmap update, FE-M05-REPORT.md, 16 tests |

FE-M06 is committed on `fintechEngineeringIntegration` as of `ddcac7e`. Final review (`review-m06-final.md`) verdict: **APPROVED**.

---

## 2. Baseline Test Count

Docker was not running at capture time. The last verified run is from FE-M06 post-implementation (`docs/fintech/milestone-reports/FE-M06-REPORT.md`).

| Metric | Value | Source |
|---|---|---|
| Total tests | **824** | FE-M06-REPORT.md section 8 |
| Passed | **822** | FE-M06-REPORT.md section 8 |
| Failed | **1** | Pre-existing: `SensitiveRedactionTest::test_logger_response_does_not_store_secrets` |
| Skipped | **1** | Pre-existing: `ProviderExecutionGuardTest` — awaiting M09a |
| Assertions | 5,912 | FE-M06-REPORT.md section 8 |

**Note:** The pre-existing failure (`SensitiveRedactionTest`) is caused by the now-fixed two-phase UPDATE→INSERT pattern in `ProviderApiLogger`. The M06 fix commit `9cf3175` changed `logResponse()` to issue a second INSERT row with `direction='response'`. This fixed the production logging path; the test may require a minor assertion update to reflect the new row-per-response design. The review verdict notes this was **confirmed fixed** in `9cf3175` — the `SensitiveRedactionTest` failure may be a stale test assertion that was not updated after the fix. Treat as 1 known pre-existing failure.

**Action before first M07 test run:** Start Docker Desktop and re-run `docker exec payment-exchange-app php artisan test` to get a live count. Record the result before writing any M07 code.

---

## 3. `outbox_events` Table — Full Column List

Migration: `database/migrations/2026_10_18_181524_create_outbox_events_table.php`

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | bigint (auto-increment PK) | no | — | Standard Laravel ID |
| `event_id` | string | no | — | UNIQUE; row-level identifier |
| `event_type` | string | no | — | e.g. `order.created`, `withdrawal.submitted` |
| `payload` | json | no | — | Full envelope including internal `event_id`, `event_type`, `event_version`, `occurred_at`, `producer`, `correlation_id`, `causation_id`, `entity`, `data` |
| `published_at` | timestamp | yes | NULL | Set when the relay marks the row as delivered |
| `attempts` | integer | no | 0 | Counts **failures only** (H9 fix applied) |
| `last_error` | text | yes | NULL | Error message from the last failed publish attempt |
| `created_at` | timestamp | yes | NULL | Laravel timestamp |
| `updated_at` | timestamp | yes | NULL | Laravel timestamp |

**Indexes:** `UNIQUE(event_id)`, composite `(published_at, created_at)`.

**Columns NOT present (required by FE-M07):**
- `aggregate_type` — missing
- `aggregate_id` — missing
- `schema_version` — missing
- `status` (`pending/claimed/published/failed`) — missing; `published_at` IS NULL / IS NOT NULL is the only state today
- `next_attempt_at` — missing
- `failed_at` — missing
- `sequence` (per-aggregate ordering) — missing
- Real `correlation_id` column — missing; correlation_id lives **inside** `payload` JSON only

**Mismatch noted:** The row-level `event_id` column holds a UUID assigned at insert time. The `payload.event_id` is generated inside `OutboxEventFactory::envelope()` as a **separate** UUID. These two values are different UUIDs for the same row — a known defect listed as D10 / A25. FE-M07 must make them identical.

---

## 4. `PublishOutboxEvents` — Current Capabilities Summary

File: `app/Console/Commands/PublishOutboxEvents.php`

| Feature | Status | Detail |
|---|---|---|
| `SKIP LOCKED` | **PRESENT** (H9 applied) | `->lock('FOR UPDATE SKIP LOCKED')` on the select |
| Lock held across publish | **PRESENT** (H9 applied) | The entire DB transaction wraps select, publish, and mark |
| Attempts counting | **PRESENT — failures only** (H9 applied) | `markPublished()` calls `update(['published_at' => now()])` without touching `attempts`. Failed rows increment `attempts` individually |
| Per-row fallback on batch failure | **PRESENT** (H9 applied) | Batch failure catches exception and retries each row individually |
| Alert at attempt cap | **PRESENT** (H9 applied) | `alertCappedRows()` runs before the main transaction; fires `OperatorAlert::critical('outbox.event_dead', …)` once per row (cache-deduped with 30-day TTL) |
| Silent dead rows | **FIXED by H9** | Capped rows stay queryable with `last_error`; alert is raised |
| Batch size | 100 rows per run | `->limit(100)` |
| Max attempts | 5 | `const MAX_ATTEMPTS = 5` |
| Run schedule | Every 1 minute | `routes/console.php` (scheduler) with `withoutOverlapping(1)` |
| Status column | **ABSENT** | Only `published_at` NULL/NOT-NULL exists; no `status` enum |
| `aggregate_type` / `aggregate_id` / `sequence` | **ABSENT** | Per-aggregate ordered delivery not possible yet |
| `next_attempt_at` / `failed_at` | **ABSENT** | No time-based retry scheduling |
| `claimed` state | **ABSENT** | Lock is DB-level only during the transaction; no durable claim marker |
| Row `event_id` equals payload `event_id` | **NO** | Two independent UUIDs; defect D10 |
| Long-running relay process | **ABSENT** | Minute-cron only; supervisor config not found for the relay |

**Remaining gaps for FE-M07** (after H9 hotfix):
1. Schema columns for `aggregate_type`, `aggregate_id`, `schema_version`, `status`, `next_attempt_at`, `failed_at`, `sequence`.
2. Per-aggregate ordered delivery (order by aggregate + sequence, not just `created_at`).
3. Row `event_id` made equal to `payload.event_id`.
4. Durable `claimed`/`failed` status so a crash between ACK and commit produces a detectable state.
5. Replay command for failed rows.
6. Metrics/alerts: unpublished count, oldest age, failed count, publish latency.
7. Missing financial events wired (see section 7 below).

---

## 5. RabbitMQ Topology Summary

Config: `config/rabbitmq.php`

### Connection parameters
| Parameter | Value |
|---|---|
| Host | `env('RABBITMQ_HOST', '127.0.0.1')` |
| Port | `env('RABBITMQ_PORT', 5672)` |
| User | `env('RABBITMQ_USER', 'agio')` |
| vhost | `env('RABBITMQ_VHOST', 'agio')` |
| Connection timeout | 5.0 s |
| Read/write timeout | 10.0 s |
| Heartbeat | 30 s |

### Exchanges (declared by `OutboxPublisherService::declareTopology()`)

| Exchange name | Type | Durable | Purpose |
|---|---|---|---|
| `agio.events` | topic | yes | Main event exchange; all outbox events published here |
| `agio.dlx` | direct | yes | Dead-letter exchange; NACKed messages routed here |
| `agio.retry` | topic | yes | Delayed retry exchange |

### Queues (declared by `OutboxPublisherService::declareTopology()`)

| Queue name | Bound to exchange | Routing key | Arguments | Purpose |
|---|---|---|---|---|
| `agio.investigation` | `agio.events` | `#` | `x-dead-letter-exchange=agio.dlx` | AGIO Python consumer input |
| `agio.dead_letters` | `agio.dlx` | `#` | — | Dead-letter holding queue |
| `agio.retry.60s` | `agio.retry` | `#` | `x-message-ttl=60000, x-dead-letter-exchange=agio.events` | 60-second TTL retry queue; messages expire back to `agio.events` |

### Publisher confirms
Publisher confirms mode is enabled (`$this->channel->confirm_select()`). Every `publish()` call waits for broker ACK (`wait_for_pending_acks(10.0 s)`). The `publishBatch()` waits 30 s.

### Routing key
Routing key = `envelope['event_type']` (e.g. `order.created`, `withdrawal.submitted`). The `agio.investigation` queue binds with `#` so all event types are delivered.

### Gaps for FE-M07
- No `mandatory` flag set in `buildMessage()` — silent loss if no queue is bound to the routing key.
- No quorum queues (single node, classic queues).
- No DLX routing key on the retry queue binding.
- No queue-depth limits or alert rules defined in config.
- `agio.retry` has no publisher — nothing in `app/` publishes to `agio.retry` today (noted in audit A25).

---

## 6. Consumers Found

The PHP side has **no RabbitMQ consumers**. The outbox relay is a publisher only. Consumers are entirely in the Python `agio-investigation` service.

### Python consumer (agio-investigation)

| Component | File (relative to agio-investigation repo root) | Bindings |
|---|---|---|
| `aio-pika` async consumer | `app/messaging/consumer.py` | Subscribes to `agio.investigation` queue |
| Event handlers | `app/messaging/handlers.py` | Routes by `event_type` to investigation orchestration |
| Inbox table | `event_inbox` (PostgreSQL) | Idempotent insert on `event_id`; ACK after commit |
| Orchestrator | `app/investigation/InvestigationOrchestrator` | Triggered after inbox persist; calls `GET /api/internal/investigation/v1/…` |

### Laravel (PHP) — no consumers
No `app/Jobs` or `app/Console/Commands` files consume from RabbitMQ. The relay direction is unidirectional: Laravel → RabbitMQ → Python.

---

## 7. Existing Event Schema Classes

### `app/Services/OutboxEventFactory.php` — the primary factory

All methods return plain PHP arrays (broker-independent envelopes). The `envelope()` helper always produces:

| Payload key | Value | Note |
|---|---|---|
| `event_id` | fresh UUID (`Str::uuid()`) | **Independent of row `event_id`** — defect D10 |
| `event_type` | string | Matches the calling method |
| `event_version` | `'1.0'` | Hardcoded; no schema version evolution |
| `occurred_at` | ISO-8601 Zulu | `now()->toIso8601ZuluString()` |
| `producer` | `'agio-paymentexchange'` | Hardcoded |
| `correlation_id` | fresh UUID | **Independent random UUID per event** — no request/trace correlation |
| `causation_id` | `null` | Always null |
| `entity.type` | string | e.g. `'order'`, `'withdraw_request'`, `'user'` |
| `entity.id` | string | e.g. order UUID, withdrawal reference, user ID |
| `data` | array | Event-specific payload |

**Methods present in `OutboxEventFactory`:**

| Method | Event type | Has callers? |
|---|---|---|
| `orderCreated()` | `order.created` | YES — `OrderService.php:129` |
| `orderStatusChanged()` | `order.status_changed` | YES — `OrderService.php:187` |
| `depositDetected()` | `deposit.detected` | **NO callers** in production code |
| `depositConfirmed()` | `deposit.confirmed` | **NO callers** in production code |
| `depositMismatch()` | `deposit.mismatch` | **NO callers** in production code |
| `payoutVerified()` | `payout.verified` | **NO callers** in production code |
| `withdrawalSubmitted()` | `withdrawal.submitted` | YES — `WalletWithdrawalController.php:205` |
| `withdrawalApproved()` | `withdrawal.approved` | YES — `Admin/WithdrawRequestController` |
| `withdrawalRejected()` | `withdrawal.rejected` | YES — `Admin/WithdrawRequestController` |
| `kycApproved()` | `kyc.approved` | YES — `Admin/KycController.php:99` |
| `kycRejected()` | `kyc.rejected` | YES — `Admin/KycController.php:134` |
| `riskCaseOpened()` | `risk_case.opened` | YES — `ScreeningService.php:149` |
| `userLoginSucceeded()` | `user.login.succeeded` | YES — `AuthController.php:167` |
| `userLoginFailed()` | `user.login.failed` | YES — `AuthController.php:94, 120` |

### `app/Domain/Ledger/OutboxTableWriter.php` — ledger domain outbox writer

Implements `LedgerOutboxWriter` interface. Writes to `outbox_events` using the same envelope format as `OutboxEventFactory`. Used by `LedgerPostingService` and `AccountingPeriodService` for ledger events (`ledger.journal.posted`, `ledger.journal.reversed`, `ledger.journal.adjusted`, `ledger.period.closed`).

### `app/Domain/Ledger/LedgerOutboxWriter.php` — interface

Defines `write(string $eventType, string $entityType, string $entityId, array $data, ?string $correlationId)`.

### `app/Services/Fintech/WorkflowEngine.php`
Writes `workflow.dead_lettered` events to `outbox_events` directly.

### Events **currently emitted** (write sites confirmed):
`order.created`, `order.status_changed`, `risk_case.opened`, `user.login.succeeded`, `user.login.failed`, `withdrawal.submitted`, `withdrawal.approved`, `withdrawal.rejected`, `kyc.approved`, `kyc.rejected`, `ledger.journal.posted` (shadow, flag off), `ledger.journal.reversed` (shadow), `ledger.journal.adjusted` (shadow), `ledger.period.closed` (shadow), `workflow.dead_lettered`.

### Events **never emitted** (factory methods exist but no callers):
`deposit.detected`, `deposit.confirmed`, `deposit.mismatch`, `payout.verified`.

### Events not yet defined (required by FE-M07):
`wallet.hold_placed`, `wallet.hold_released`, `wallet.hold_consumed`, `wallet.balance_changed`, `provider.execution.status_changed`, `webhook.received`, `webhook.rejected`, `reconciliation.case_opened`, `adjustment.requested`, `adjustment.approved`, `config.changed`, `permission.changed`.

---

## 8. Start-Gate Check

FE-M07 start gates per roadmap section 3:

| Gate | Requirement | Status | Detail |
|---|---|---|---|
| G-M07-1 | Owner approved FE-M00 and FE-M07 in writing | ⚠ NEEDS WRITTEN OWNER APPROVAL | Per roadmap section 12; no written approval block found |
| G-M07-2 | Branch is `fintechEngineeringIntegration` | ✅ PASS | Confirmed: `git branch --show-current` → `fintechEngineeringIntegration` |
| G-M07-3 | FE-M06 committed and reviewed | ✅ PASS | Commits `ddcac7e` through `cd729bd` on branch; `review-m06-final.md` verdict: **APPROVED** |
| G-M07-4 | Predecessor milestones done (H9, M03) | ✅ PASS (H9) / ⚠ PARTIAL (M03) | H9 hotfix is committed. M03 is implemented but audit observer wiring is blocked (flag must be `true`; M09a gate). M07 depends on M03 for correlation IDs, which the audit framework provides. M07 schema work can begin; wiring of correlation IDs requires M09a sign-off. |
| G-M07-5 | NEEDS_VERIFICATION items for M07 resolved in staging | ⚠ NOT DONE | Python consumer dedupe key, DLQ behaviour, supervisor config outside scheduler, persistence flags in `buildMessage()` — all NEEDS_VERIFICATION |
| G-M07-6 | Fresh DB backup before migrations | ⚠ NOT DONE | M07 adds columns to `outbox_events`; backup required before running migrations |
| G-M07-7 | Baseline test suite recorded (AT-QA-05) | ⚠ PARTIAL | Docker down at capture time; last known: 824 total, 822 pass, 1 fail (from FE-M06-REPORT.md). Live count required before writing M07 code. |
| G-M07-8 | Guest Exchange regression green (AT-QA-08) | ⚠ CANNOT VERIFY | Docker down; last known result was green per FE-M06 report (zero Guest Exchange files touched). |
| G-M07-9 | M09a enforced (INV-GATE-1) for any "yes" flag | ✅ NOT REQUIRED FOR M07 | `fintech.outbox.v2` flag is NOT marked "yes" in roadmap section 1.4 (messaging only, no money movement). M07 does not require M09a sign-off. |
| G-M07-10 | Docker stack running | ⚠ FAIL | Docker Desktop not running; `docker ps` returns connection error. |

---

## 9. Hard Blockers

| Blocker | Severity | Detail |
|---|---|---|
| Docker Desktop not running | **HARD BLOCKER for test execution** | Cannot run `php artisan test` to establish a live baseline or validate M07 changes. Must start Docker Desktop and re-run the suite before writing any M07 code. This blocks test verification but does NOT block reading, planning, and schema design. |
| Written owner approval | **PROCESS GATE** | No written owner approval for FE-M07 is recorded. This is required by the roadmap start gate before any code ships. |

**No code-level hard blockers** prevent starting M07 schema design or test writing. The Docker issue blocks live test runs only. The branch is correct, FE-M06 is committed and reviewed, and H9 is applied.

---

## 10. FE-M07 Scope Reminder (from FINTECH_IMPLEMENTATION_ROADMAP.md)

**Goal:** Every financial fact is published at least once, in order per aggregate, with visible failures and replay.

**Key required changes:**
1. New columns on `outbox_events`: `aggregate_type`, `aggregate_id`, `schema_version`, real `correlation_id` column, `causation_id`, `status` (`pending/claimed/published/failed`), `next_attempt_at`, `failed_at`, per-aggregate `sequence`. Keep `payload`.
2. Relay update: claim with a lease, publish, mark; `failed` after N attempts with alert and replay command; order per aggregate by lowest unpublished sequence.
3. Emit missing financial events in the same DB transaction: `ledger.journal_posted/reversed`, `wallet.hold_placed/released/consumed`, `wallet.balance_changed`, `deposit.detected/confirmed/mismatch`, `payout.verified`, `provider.execution.status_changed`, `webhook.received/rejected`, `reconciliation.case_opened`, `adjustment.requested/approved`, `config.changed`, `permission.changed`.
4. PII minimisation on `userLoginFailed` (Q10).
5. Row `event_id` equals payload `event_id`.
6. Versioned JSON schemas with contract tests in both repos.
7. Metrics and alerts.

**Feature flag:** `fintech.outbox.v2` (not marked "yes" — M09a not required).

**Acceptance tests:** AT-M07-01 through AT-M07-06.

**Dependencies:** H9 (applied ✅), M03 (implemented, partially blocked on M09a for wiring), M02 and M04 for new event sources.

**Protected module:** Guest Exchange is a shared file user of the outbox. Guest orders emit the same events. No Guest Exchange behaviour change. Regression: AT-QA-08.
