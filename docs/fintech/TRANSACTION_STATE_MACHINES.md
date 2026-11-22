# Transaction State Machines — FE-M05

**Status:** IMPLEMENTED (shadow-only, `fintech.workflows.enabled=false`)  
**Branch:** fintechEngineeringIntegration  
**Feature flag:** `FINTECH_WORKFLOWS_ENABLED` (default `false`)

---

## 1. Overview

Financial workflows are durable, retryable, compensable state machines. Each workflow represents a single financial operation (deposit, withdrawal, exchange, transfer, settlement, refund) modelled as an ordered sequence of named steps. The engine persists every state transition to the database, so a process restart or crash can recover the workflow from wherever it left off rather than re-running from the beginning.

**Design goals:**

- **Durability:** Workflow state survives process crashes (persisted to `financial_workflows` + `workflow_steps` + `workflow_events`).
- **Idempotency:** Starting a workflow twice with the same idempotency key returns the same `FinancialWorkflow` record.
- **Compensability:** Any workflow can be rolled back via ordered compensation steps (like a saga).
- **Auditability:** Every lifecycle transition is recorded as an append-only event in `workflow_events`.
- **Shadow safety:** No financial effects are executed while `fintech.workflows.enabled=false`. All step closures are stubs.

---

## 2. Workflow States

```
                        ┌──────────────────────────────────────────────────────────┐
                        │                                                          │
  start() ──► PENDING ──► RUNNING ──────────────────────────────────► COMPLETED   │
                                │                                                  │
                                │  failStep(TRANSIENT, retries exhausted)          │
                                │  failStep(PERMANENT)                             │
                                ▼                                                  │
                        AWAITING_MANUAL_REVIEW                                    │
                                │                                                  │
                                │  compensate()                                    │
                                ▼                                                  │
                          COMPENSATED ◄── compensate() (from any non-terminal)    │
                                                                                  │
                        FAILED ──► compensate() ──► COMPENSATED                  │
                        └──────────────────────────────────────────────────────────┘

Terminal states: COMPLETED, FAILED, COMPENSATED, AWAITING_MANUAL_REVIEW
```

| State | Meaning |
|---|---|
| `PENDING` | Created but step execution not started |
| `RUNNING` | Actively executing steps |
| `COMPLETED` | All steps completed successfully |
| `FAILED` | A step failed and retry budget exhausted (pre-manual-review path) |
| `AWAITING_MANUAL_REVIEW` | Dead-lettered; requires human intervention |
| `COMPENSATED` | Compensation steps completed; operation rolled back |

---

## 3. Step States

```
                   ┌────────────────────────────────────────────────────────┐
                   │                                                        │
  created ──► PENDING ──► RUNNING ──► COMPLETED                           │
                   │          │                                            │
                   │          │  (failure)                                │
                   │          ▼                                            │
                   │        FAILED ──► (retry: back to PENDING) ──────────┘
                   │
                   │  (skipped by engine — optional future feature)
                   ▼
                SKIPPED
                   │
                   │  (compensation path)
  PENDING ────────►▼
              COMPENSATING ──► COMPENSATED
```

| State | Meaning |
|---|---|
| `PENDING` | Not yet started; waiting to be dispatched |
| `RUNNING` | In execution (not currently set by the stub engine — reserved for future) |
| `COMPLETED` | Step succeeded; output stored |
| `FAILED` | Step failed; `attempt_count` and `failed_reason` updated |
| `SKIPPED` | Step bypassed by engine logic (not currently used) |
| `COMPENSATING` | Compensation in progress |
| `COMPENSATED` | Compensation complete |

---

## 4. The 10 Workflow Types

| Type | Steps | Compensation Steps | Timeout (min) |
|---|---|---|---|
| `BlockchainDeposit` | detect_deposit → confirm_deposit → credit_wallet → emit_receipt | reverse_credit | 60 |
| `BlockchainWithdrawal` | lock_funds → broadcast_tx → confirm_tx → release_lock_or_debit | release_lock | 60 |
| `FiatDeposit` | receive_notification → verify_amount → credit_wallet → emit_receipt | reverse_credit | 120 |
| `FiatWithdrawal` | lock_funds → initiate_transfer → confirm_transfer → release_debit | release_lock | 120 |
| `CryptoExchange` | lock_source → execute_swap → credit_target → release_source_debit | release_source_lock | 30 |
| `FiatCryptoConversion` | lock_fiat → execute_conversion → credit_crypto → release_fiat_debit | release_fiat_lock | 60 |
| `CryptoFiatConversion` | lock_crypto → execute_conversion → credit_fiat → release_crypto_debit | release_crypto_lock | 60 |
| `InternalTransfer` | lock_source → debit_source → credit_target → release_lock | reverse_debit → reverse_credit (reversed) | 10 |
| `ProviderSettlement` | aggregate_period → compute_net → initiate_settlement → confirm_settlement | reverse_settlement | 240 |
| `Refund` | lock_original → reverse_original → credit_refund_target → emit_receipt | reverse_refund_credit | 30 |

**Notes:**
- `max_retries` defaults to `config('fintech.workflows.max_retries_default', 3)` (open decision Q33).
- `max_attempts = max_retries + 1` (the initial attempt plus retries).
- All step financial effects are **stubs** in FE-M05. They log a debug message and return `null`. Real financial wiring is deferred.
- GuestExchange is intentionally absent from this registry (see Section 8).

---

## 5. Recovery Protocol

The `fintech:recover-workflows` command (registered on a 10-minute schedule) finds RUNNING workflows whose `updated_at` is older than `recovery_staleness_minutes` (PROPOSED default: 10 minutes) and re-enqueues their current step.

**Recovery algorithm:**

1. Query `financial_workflows` for `state='RUNNING'` and `updated_at < now() - staleness_threshold`.
2. For each stale workflow, call `WorkflowEngine::recover($workflowId)`.
3. `recover()` determines the resume step by finding the last COMPLETED step in the type's step list; the resume step is the one after it (or step 0 if none completed).
4. The resume step is reset to `PENDING` and `RetryWorkflowStep::dispatch()` is called.
5. A `workflow.recovered` event is appended to `workflow_events`.

**`--dry-run` flag:** Lists stale workflows and their ids without making changes. Used to verify the recovery mechanism is working.

**Command idempotency:** Re-running when no stale workflows exist returns exit code 0 without side effects.

---

## 6. Dead-Letter and Manual Review

When a workflow is dead-lettered (`AWAITING_MANUAL_REVIEW`), it means:

- A step's `attempt_count` reached `max_attempts` on a TRANSIENT error, OR
- A step failed with `errorType='PERMANENT'`.

**On dead-letter:**

1. `workflow.state` → `AWAITING_MANUAL_REVIEW`.
2. `workflow_events` row with `event_type='workflow.dead_lettered'` is inserted (payload: workflow_id, type, failed_step, reason, error_type, attempt).
3. An outbox event `workflow.dead_lettered` is written to `outbox_events` (skipped gracefully if the outbox table does not exist).

**Human intervention required.** No automated path exits `AWAITING_MANUAL_REVIEW`. An operator must:

1. Investigate the root cause (inspect `workflow_events` and `workflow_steps.failed_reason`).
2. Either call `compensate()` to roll back the workflow, or manually advance the step after fixing the underlying issue.
3. Approval required: **owner or nominated finance team member** must authorise any manual state override (see FE-M09a governance gate).

---

## 7. Compensation Invariants

**INV-COMP-1: Reverse order.** Compensation steps run in reverse order relative to the type definition. If the type defines `compensation_steps = ['A', 'B']`, they run as `['B', 'A']`.

**INV-COMP-2: Independent idempotency.** Each compensation step must be independently idempotent. If compensation is interrupted and re-run, re-executing a compensation step that already completed must be a no-op.

**INV-COMP-3: No money movement in FE-M05.** All compensation step closures are stubs. Real reversal logic is wired in later milestones.

**INV-COMP-4: State guard.** `compensate()` only accepts workflows in `FAILED` or `AWAITING_MANUAL_REVIEW` state.

**INV-COMP-5: Single outcome.** A workflow transitions to `COMPENSATED` exactly once. Re-calling `compensate()` on an already-COMPENSATED workflow will throw `\RuntimeException`.

---

## 8. Guest Exchange Exclusion

**PROTECTED MODULE: Guest Exchange is not managed by this engine.**

The `WorkflowTypeRegistry::GUEST_EXCHANGE` constant (`'GuestExchange'`) exists solely to allow `WorkflowEngine::start()` to reject that type with a clear error. It is not a registered workflow type.

```
WorkflowEngine::start(type: 'GuestExchange', ...) 
  → throws \InvalidArgumentException('...protected...')
```

Guest Exchange is an existing, implemented feature with intentional limitations determined by provider capabilities. It must not be refactored, replaced, or managed by the durable workflow engine without explicit written authorisation from the project owner.

---

## 9. Open Decisions

### Q33 — Workflow max_retries defaults (OPEN)

The current PROPOSED default is `max_retries_default=3` (4 total attempts). The owner must decide:

1. Should `max_retries` vary by workflow type (e.g. blockchain operations warrant more retries than internal transfers)?
2. What is the acceptable maximum wall-clock delay before dead-lettering (backoff formula: `60 × 2^(n-1) + jitter(0,30)` seconds)?
3. Should `recovery_staleness_minutes` (PROPOSED: 10) differ by operation type?

These values must be reviewed before activating `fintech.workflows.enabled=true`.

---

## 10. NEEDS_VERIFICATION Items

| Item | Detail |
|---|---|
| NV-WF-01 | Real financial effects — all step closures are stubs; wiring deferred |
| NV-WF-02 | `RetryWorkflowStep` job — stub only (logs and returns); no real queue dispatch |
| NV-WF-03 | Workflow timeout enforcement — `timeout_minutes` is defined but not enforced by any scheduled sweep |
| NV-WF-04 | `outbox_events` table — workflow uses graceful skip if table absent; not guaranteed to exist |
| NV-WF-05 | Load behaviour of `fintech:recover-workflows` under high volume — recovery is O(n stale workflows); should be bounded in production |
| NV-WF-06 | Cross-step context passing — context JSON is set at start; steps do not currently update it |
| NV-WF-07 | Multi-primary / replica-lag safety — `SELECT FOR UPDATE` and `lockForUpdate()` only protect against concurrent writes on the same PostgreSQL primary |
