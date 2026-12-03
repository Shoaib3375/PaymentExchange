# FE-M11.3 Investigation event contracts

Status: contract only (shadow, additive). No publisher, relay, exchange or existing queue was changed. Machine-readable form: `config/investigation_events.php`. Schema versions: `config/outbox_schemas.php` through `EventSchemaRegistry`.

This is risk-monitoring input for investigation. It makes no AML or compliance-certification claim. Human approval stays outside Sentinel and Python.

## 1. What exists today (verified in code)

| Item | Fact | Evidence |
|---|---|---|
| Exchange | `agio.events`, topic, durable | `config/rabbitmq.php`, `OutboxPublisherService::declareTopology` |
| Routing key | The envelope `event_type` (for example `order.created`) | `OutboxPublisherService::publish` |
| Existing queue | `agio.investigation`, bound with `#`, dead-letters to `agio.dlx` | `OutboxPublisherService::declareTopology` |
| Delivery | Persistent messages, publisher confirms, relay marks `PUBLISHED` after broker ack | `PublishOutboxEvents`, `OutboxPublisherService` |
| Message body | `outbox_events.payload` JSON, published as is | `PublishOutboxEvents` |
| Python consumer | Validates the factory envelope, requires `event_version == "1.0"`, drops types outside its allow list, dedupes in `event_inbox` | `agio-investigation/app/schemas/events.py`, `app/messaging/handlers.py` |

## 2. Wire envelope (what a consumer receives)

The task wording uses `schema_version`, `aggregate_type/id` and `payload`. The wire format built by `OutboxEventFactory::envelope()` uses different names. Both layers exist:

| Concept | Wire envelope field | `outbox_events` row column |
|---|---|---|
| Event id | `event_id` (UUID) | `event_id` (a different UUID, see gap G2) |
| Type | `event_type` | `event_type` |
| Schema version | `event_version` (string `"1.0"`) | `schema_version` |
| Aggregate | `entity.type`, `entity.id` | `aggregate_type`, `aggregate_id` (null for factory events) |
| Correlation | `correlation_id` | `correlation_id` (null for factory events) |
| Causation | `causation_id` (null) | `causation_id` |
| Time | `occurred_at` (ISO-8601 Zulu) | `created_at` |
| Body | `data` | `payload` (holds the whole envelope) |
| Producer | `producer` = `agio-paymentexchange` | none |

Consumers read the wire names. The contract keeps them. Renaming would break the existing Python validator.

## 3. Event types published for investigation

Bound individually on the dedicated queue (section 5). Schema version is `1.0` for all, `compatible_versions = ['1.0']`. "Emitted" means an outbox writer exists today.

| Event type | Emitted | Envelope | Source |
|---|---|---|---|
| `order.created`, `order.status_changed` | yes | factory | `OrderService` |
| `withdrawal.submitted` | yes | factory | `WalletWithdrawalController` |
| `withdrawal.approved`, `withdrawal.rejected` | no (factory only) | factory | none |
| `risk_case.opened` | yes | factory | `ScreeningService` |
| `reconciliation.run.completed`, `reconciliation.case.critical` | yes | legacy_raw | `ReconciliationService` |
| `workflow.dead_lettered` | yes | legacy_raw | `WorkflowEngine` |
| `system.dead_letter_detected` | yes | legacy_raw | `PublishOutboxEvents` |
| `reconciliation.case_opened`, `ledger.journal.posted/reversed/adjusted`, `ledger.period.closed`, `wallet.hold_placed/released/consumed`, `wallet.balance_changed`, `provider.execution.status_changed`, `webhook.received/rejected`, `adjustment.requested/approved`, `config.changed`, `permission.changed` | no | factory (planned) | registered only (FE-M07), no emitter |

`reconciliation.run.completed` and `reconciliation.case.critical` were written to the outbox but missing from the registry. FE-M11.3 registers them at `1.0`. Registering does not change emitters.

Excluded on purpose: `user.login.succeeded`, `user.login.failed` (email, IP), `kyc.approved`, `kyc.rejected` (personal data), and `deposit.*` / `payout.verified` (registered, never emitted; the lifecycle is carried by `order.status_changed.data.to_status`).

Guest Exchange: no guest-specific type is bound. Guest orders do write `order.created` and `order.status_changed` (with `data.user_id = null`). Consumers MUST drop any message whose `data.user_id` is null (`guest_filter` in the config) and must never fetch a guest order from the API (the API already excludes them).

## 4. Delivery semantics

- At-least-once. Duplicates come from relay retries (publish succeeded, `markPublished` failed), `fintech:replay-outbox` (new row, new outbox `event_id`, same payload) and consumer redelivery.
- Consumers dedupe on the wire `event_id`. Python does this in `event_inbox` (`insert_if_not_exists`). Because replay copies the payload, a replayed message carries the same wire `event_id` and is deduped.
- No global ordering. Order per entity is not guaranteed. Use `occurred_at` and fetch current state from the read-only API instead of trusting event order.
- Ack only after the inbox write commits. Malformed or unsupported-version messages are rejected to the dead-letter exchange.
- Events carry references and facts, not balances to trust. Python re-reads authoritative records through `/api/internal/investigation/v1/` before any finding.

## 5. Routing and dedicated consumer queue

Config only, nothing declares it yet:

- Queue: `agio.investigation.events.v1` (env `FINTECH_INVESTIGATION_EVENTS_QUEUE`), durable.
- Bound to exchange `agio.events` with one exact routing key per event type in section 3. No `#` binding.
- `x-dead-letter-exchange = agio.dlx`. The existing dead-letter queue (bound `#` on the DLX) receives rejects.
- Flag `FINTECH_INVESTIGATION_EVENTS_ENABLED`, default false.
- The existing `agio.investigation` queue, its `#` binding, `agio.dlx` and `agio.retry` are unchanged. The Python service keeps working on the old queue until the owner switches `RABBITMQ_QUEUE`.
- Broker credentials for the Python consumer need read on this queue only, no publish rights on `agio.events`.

Operator step when approved: create the queue and bindings from the config on the broker (policy or a one-off script). That is a deployment action, not part of this commit.

## 6. Transactional outbox requirements

1. The `OutboxEvent::create` call MUST run inside the same database transaction as the business change. A failed outbox insert on a financial write must roll back the write. Current exceptions: `AuthController` and `WorkflowEngine` swallow outbox failures with a warning, `ReconciliationService::emitCriticalCaseEvent` writes outside the case transaction. These are tolerable for monitoring events but not for ledger or wallet events.
2. Writers set `aggregate_type`, `aggregate_id`, `schema_version` (from `EventSchemaRegistry::currentVersion`) and `correlation_id` on the row, and the payload is the factory envelope.
3. The relay marks a row `PUBLISHED` only after the broker confirm. Rows stay `PENDING` otherwise.
4. Publishing is shadow-only: no financial path may wait for or depend on a consumer.
5. Payloads carry no secrets, tokens, raw provider bodies or free-text PII.
6. A new event type needs a registry entry before its first emission. A new payload shape needs a new version in `compatible_versions` first.

## 7. Known gaps (not fixed here, owner decision)

- G1. Four emitted types use `legacy_raw` payloads (no `event_id`, `event_version`, `entity`). The Python validator would reject them to the dead-letter queue. Fix is in the writers (wrap with the factory envelope) and changes what is published, so it needs approval.
- G2. For factory events, `outbox_events.event_id` and `payload.event_id` are different UUIDs, and `aggregate_*`/`correlation_id` columns stay null. Dedupe works on the wire id, but joining a message to its outbox row needs the payload id.
- G3. `ProcessOutboxEventJob` reads `event_version` from the envelope; legacy_raw payloads default to `1.0`.
- G4. `withdrawal.approved` and `.rejected` exist only as factory methods. Approval history is available from the API, not events.
- G5. No ledger, wallet, adjustment, config or webhook events are emitted yet, so most deterministic rules depend on API polling rather than events.
- G6. The Python `WIRED_EVENT_TYPES` allow list covers only order, withdrawal, risk_case, login and kyc types. Reconciliation, workflow and system events would be acked and ignored until the Python repo is changed (outside FE-M11).
