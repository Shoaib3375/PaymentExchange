# AGIO rule handoff (FE-M11.4): PROPOSED, NOT IMPLEMENTED

Purpose: map the 14 deterministic rule categories to what `agio-investigation` already has, what data each rule needs from the FE-M11.1 API (`/api/internal/investigation/v1/`), and what is missing. Nothing here was added to any repository. `agio-investigation` and `agio-sentinel` were inspected read-only.

Rules produce findings for human review. They do not freeze accounts, approve withdrawals, change balances or execute exchanges, and they are not a compliance or AML determination. Guest Exchange records are excluded by the API and must stay excluded in rule inputs.

Existing finding codes referenced below are in `agio-investigation/app/investigation/rules/*.py` (rule version `1.0.0`).

## 1. Coverage summary

| # | Rule category | In agio-investigation | In agio-sentinel |
|---|---|---|---|
| 1 | Unbalanced journals | EXISTS (partial) | no |
| 2 | Duplicate postings / provider txs / webhooks | PARTIAL (blockchain tx hash only) | no |
| 3 | Missing ledger entries | EXISTS (partial) | no |
| 4 | Projection drift | MISSING | no |
| 5 | Negative balances | MISSING | no |
| 6 | Orphaned reservations | MISSING | no |
| 7 | Stalled workflows | PARTIAL (orders only) | no |
| 8 | Unverified provider status | PARTIAL | no |
| 9 | Amount / asset-network mismatches | PARTIAL | no |
| 10 | Delayed settlements | PARTIAL | no |
| 11 | Unauthorized adjustments | MISSING | no |
| 12 | Maker-checker violations | MISSING | no |
| 13 | Suspicious configuration changes | MISSING | no |
| 14 | Unexplained treasury movements | MISSING | no |

Common gaps for every row:
- C1. The Python Laravel client has no module for the 12 new endpoint families (`approval-events`, `audit-events`, `ledger/journals`, `outbox-events`, `permission-changes`, `provider-records`, `reconciliation/cases|runs`, `wallet-holds`, `wallet-movements`, `webhook-evidence`, `workflows`). It uses the older order/user-scoped endpoints.
- C2. Python rules run per investigation (one order or user at hand). Categories 4, 5, 6, 7, 11, 12, 13, 14 are system-wide scans and need a scheduled sweep mode, which the Python service does not have.
- C3. Python token uses ability `service:internal`. The new API needs `service:investigation:read` and the dedicated service identity (`fintech:investigation-issue-token`).
- C4. Opaque ids: the new API returns opaque ids and `investigation_ref`. Evidence records in Python must store them as references and never treat them as ledger keys.
- C5. Only some event types arrive by RabbitMQ (`EVENT_CONTRACTS.md`). The Python allow list does not include reconciliation, workflow or system events.

## 2. Per-rule detail

Endpoint names below are relative to `/api/internal/investigation/v1/`. Field names come from `docs/fintech/investigation/schemas/v1/`.

### 1. Unbalanced journals
- Exists: `LEDGER_POSTING_IMBALANCE` (CRITICAL, tolerance 1e-8, Decimal).
- Needs: `ledger/journals` and `ledger/journals/{id}`: `total_debit`, `total_credit`, `entries[].currency|debit|credit`, `status`.
- Gaps: sums all postings across currencies in one total. It reads `postings`, while the new schema names the list `entries`. Only runs for completed orders. Proposed: balance per currency per journal, scan posted journals in a time window, also compare header `total_debit/total_credit` against the entry sums.

### 2. Duplicate postings / provider transactions / webhooks
- Exists: `BLOCKCHAIN_DUPLICATE_TX_HASH` (deposits within one order).
- Needs: `ledger/journals` (`posting_reference`, `content_hash`, `source_event_id`), `reconciliation/cases` (`provider_transaction_id`, `case_type`), `provider-records` (`provider_execution_id`, `request_body_hash`), `webhook-evidence` (`provider_event_id`, `payload_hash`, `processing_attempts`).
- Gaps: no rule for duplicate `posting_reference` or `content_hash`, duplicate `provider_event_id` processed more than once, or one provider transaction id linked to several orders.

### 3. Missing ledger entries
- Exists: `LEDGER_EVIDENCE_MISSING`, `LEDGER_MISSING_JOURNAL` (completed orders with no journal).
- Needs: `orders/{uuid}/ledger`, `ledger/journals`, `wallet-movements` (`reference`), `withdrawals/{id}`.
- Gaps: no check for wallet movements without a journal, withdrawals without a journal, or journals with `entry_count = 0`. The Laravel ledger is shadow-only behind a flag (FE-M03), so absence can mean "flag off". A rule must read the flag state first (NEEDS_VERIFICATION, not exposed by the API today).

### 4. Projection drift
- Exists: none.
- Needs: `users/{id}/wallets` or `wallet-movements` (`balance_after`, `amount`, `type`) compared with the sum of posted `ledger/journals` entries for the same wallet account.
- Gaps: whole rule is new. No API field exposes the ledger-derived balance for a wallet account directly. A comparison would be computed in Python from movements and entries. Laravel's own drift reconciler result (reconciliation cases of drift type) is available through `reconciliation/cases`; the exact `case_type` value for drift is NEEDS_VERIFICATION.

### 5. Negative balances
- Exists: none.
- Needs: `wallet-movements` (`balance_after`, `currency`), `users/{id}/wallets`.
- Gaps: new rule: any `balance_after < 0` for a non-overdraft wallet. Ledger accounts that may legitimately go negative (for example clearing accounts) must be listed by the owner.

### 6. Orphaned reservations
- Exists: none.
- Needs: `wallet-holds` (schema `reservation`: `state`, `expires_at`, `reference`, `settled_amount`, `released_reason`).
- Gaps: new rule: `state` active past `expires_at`; reference points to an order or withdrawal that is terminal or missing; `settled_amount` greater than `amount`.

### 7. Stalled workflows
- Exists: `ORDER_STUCK_INTERMEDIATE_STATUS`, `ORDER_AWAITING_DEPOSIT_TIMEOUT` (orders only).
- Needs: `workflows` (`state`, `current_step`, `retry_count`, `max_retries`, `expires_at`, `updated_at`, `has_failure`, `steps`).
- Gaps: no workflow evidence collected. New rule: non-terminal state with `updated_at` older than a threshold or `expires_at` passed; `retry_count >= max_retries`; failed or compensated without a follow-up. Event `workflow.dead_lettered` is emitted but the Python allow list ignores it, and its payload is `legacy_raw` (EVENT_CONTRACTS gap G1).

### 8. Unverified provider status
- Exists: partial. `PROVIDER_COMPLETED_ORDER_NO_EXECUTION`, `PROVIDER_EXECUTION_PENDING_TIMEOUT`, `ORDER_COMPLETED_MISSING_PAYOUT_EVIDENCE`.
- Needs: `orders/{uuid}/provider`, `providers/{identifier}/executions`, `provider-records` (`is_error`, `http_status`, `response_body_hash`), `webhook-evidence` (`signature_present`, `processing_status`).
- Gaps: no rule that a terminal order or payout rests on a provider status confirmed by a signed webhook or a provider query record. Proposed: completed payout with no `provider-records` read after the status change, or confirmed only by an unsigned webhook (`signature_present = false`).

### 9. Amount / asset-network mismatches
- Exists: `ORDER_AMOUNT_MISMATCH` (status-based), `PROVIDER_EXECUTION_AMOUNT_MISMATCH`, `BLOCKCHAIN_PAYOUT_ADDRESS_MISMATCH`.
- Needs: `orders/{uuid}`, `orders/{uuid}/blockchain`, `orders/{uuid}/provider`, `reconciliation/cases` (`expected_amount`, `actual_amount`, `difference_amount`, `asset_code`), `ledger/journals` entry `currency`.
- Gaps: no asset or network comparison (deposit on the wrong network or asset, journal currency different from order currency). Needs the canonical asset key from the asset registry (FE-M02); check whether the API exposes it (NEEDS_VERIFICATION). Existing amount rules compare status, not tolerance-based values against the ledger.

### 10. Delayed settlements
- Exists: partial. `ORDER_DEPOSIT_UNCONFIRMED_TIMEOUT`, `BLOCKCHAIN_CONFIRMATION_DELAY`, `PROVIDER_EXECUTION_PENDING_TIMEOUT`, `LEDGER_JOURNAL_PENDING`.
- Needs: `reconciliation/cases` (`sla_due_at`, `status`, `opened_at`), `outbox-events` (`status`, `scheduled_at`, `published_at`), `workflows`.
- Gaps: no rule on reconciliation SLA breach, unpublished outbox backlog, or journal pending beyond a threshold with no time check (the current pending rule has no age test).

### 11. Unauthorized adjustments
- Exists: none.
- Needs: `ledger/journals` (`entry_kind`, `actor`, `approver`, `reference`), `approval-events` (`operation_type`, `status`, `payload_hash`), `audit-events` (`action`, `approval_reference`), `wallet-movements` (`type`, `created_by`).
- Gaps: new rule: adjustment-kind journal or manual wallet movement with no matching approved `approval-events` row, or approval status not approved, or `approval_reference` missing in the audit event. Linking approval to the adjustment by `payload_hash` needs NEEDS_VERIFICATION of how the hash is computed (payload is hashed in the API, so Python cannot recompute it).

### 12. Maker-checker violations
- Exists: none.
- Needs: `approval-events` (`maker_id`, `checker_id`, `emergency_override`, `requires_step_up`, `escalated_to_id`), `ledger/journals` (`actor`, `approver`).
- Gaps: new rule: `maker_id == checker_id`; approved with null checker; `emergency_override` true (always surface for review); journal `actor == approver`; checker lacks the approval role at decision time (role history is only partly available through `permission-changes`).

### 13. Suspicious configuration changes
- Exists: none.
- Needs: `audit-events` (`action`, `entity`, `before_state_keys`, `after_state_keys`, `before_state_hash`, `after_state_hash`, `actor`), `permission-changes`.
- Gaps: new rule on config or permission changes outside an approval, repeated changes by one actor in a window, role grants shortly before a large adjustment or withdrawal. The `config.changed` and `permission.changed` events are registered but not emitted. Whether config changes are written to the audit stream at all is NEEDS_VERIFICATION. The API hides state values (keys and hashes only), so rules see which keys changed, not the values.

### 14. Unexplained treasury movements
- Exists: none.
- Needs: `ledger/journals` entries on treasury or hot-wallet accounts, `reconciliation/cases`, `orders/{uuid}/blockchain` payouts, `provider-records`.
- Gaps: the API has no treasury or hot-wallet balance or on-chain movement endpoint. A rule needs: outgoing on-chain transfers from treasury addresses with no linked order, withdrawal or approved adjustment. Requires an owner-supplied list of treasury accounts and addresses and a new read-only endpoint if the data is held in Laravel (new endpoint is a Laravel change, not proposed for implementation here).

## 3. Placement proposal (for the owner to decide)

| Placement | Suits | Reason |
|---|---|---|
| agio-investigation (deterministic, evidence-backed) | 1, 2, 3, 4, 5, 6, 7, 9, 10 | Needs history and joins across evidence, uses the Decimal helpers and evidence ids already there |
| agio-investigation with sweep mode | 11, 12, 13, 14 | Control-plane checks over approvals and audit streams, reviewed by humans |
| agio-sentinel (velocity and event-driven) | Real-time subset of 5, 6 and 12 only if events exist | Needs the event adapter and context fetch first (see `AGIO_SENTINEL_VERIFICATION.md`) |

Both services stay read-only toward PaymentExchange. Findings are written to their own stores. Writing findings back to Laravel remains out of scope and needs separate authorization.

## 4. Suggested Python work items (not started)

1. Client modules for the 12 endpoint families, token ability `service:investigation:read`, pagination and `correlation_id` filters.
2. Sweep runner and finding-code namespace for categories 4 to 7 and 11 to 14, rule version `1.0.0`, idempotent per finding code and subject.
3. Per-currency journal balance and header-versus-entry check; rename `postings` handling to `entries`.
4. Unit tests with Decimal fixtures per rule, including guest-excluded cases (rows must never appear).
5. Prompt redaction: extend to emails, wallet and destination addresses, and align the pattern with its docstring (`key`, `2fa`), before the LLM layer is enabled.
6. Allow list update for reconciliation, workflow and system events once their payloads follow the factory envelope.

## 5. Open questions for the owner

1. Which accounts may be negative, and which are treasury accounts or addresses?
2. Severity and thresholds per rule (ages, SLAs, retry limits).
3. Do rules 11 to 14 run as scheduled sweeps, and who reviews the findings?
4. Is ledger posting enabled in production, so that "missing ledger entry" is a defect rather than expected?
5. Does the owner approve new read-only fields (canonical asset key, ledger-derived wallet balance, treasury movements) in the Laravel API?
