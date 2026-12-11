# Financial Reconciliation Engine

**Milestone:** FE-M08  
**Feature flag:** `config('fintech.reconciliation.enabled')` — defaults `false`  
**Branch:** `fintechEngineeringIntegration`  
**Status:** COMPLETED (shadow mode — flag off in production)
**Admin API spec:** [openapi/admin-reconciliation-v1.yaml](openapi/admin-reconciliation-v1.yaml) (OpenAPI 3.0; contract test: tests/Feature/Fintech/Reconciliation/AdminReconciliationOpenApiContractTest.php)

---

## 1. Overview

The Financial Reconciliation Engine detects discrepancies between internal records (wallet balances, ledger postings, journal entries) and external evidence (provider responses, blockchain transactions, webhook events). Every discrepancy becomes a **ReconciliationCase** for human review. The engine never auto-corrects balances or posts adjusting journal entries (INV-REC-1).

Key properties:

- Shadow-only until feature flag is enabled
- All monetary comparisons use BCMath strings — no floats
- Outbox events signal critical findings and run completion
- Cases carry severity, SLA deadline, and evidence references
- No PII in snapshots, cases, or outbox payloads

---

## 2. Architecture

```
┌─────────────────────────────────────────────────────────┐
│                   ReconciliationService                  │
│  run() / runDry() / reconcileWalletBalances()           │
└──────────────┬──────────────────────────────────────────┘
               │ fetches
  ┌────────────▼─────────────┐    ┌─────────────────────┐
  │      SourceRegistry      │    │  ReconciliationMatcher│
  │  (registered sources)    │    │  (4 strategies)       │
  └────────────┬─────────────┘    └────────┬────────────┘
               │                           │
  ┌────────────▼──────────────────────────▼────────────┐
  │             ReconciliationRecord (DTO)              │
  │  source, sourceRef, amount (string), assetCode,    │
  │  direction (DR/CR), status, timestamp, metadata    │
  └─────────────────────────────────────────────────────┘
               │ writes
  ┌────────────▼──────────────────────────────────────┐
  │   reconciliation_snapshots  │  reconciliation_cases │
  │   reconciliation_runs       │  outbox_events         │
  └────────────────────────────────────────────────────┘
```

**Sources** implement `ReconciliationSourceInterface::fetch(DateRange, filters): ReconciliationRecord[]`.

The **matcher** receives left (internal) and right (external) arrays and returns `MatchResult[]`. Results with `confidenceScore < 1.0` require human review — they are never auto-posted.

**ReconciliationService** orchestrates: creates a run row, writes snapshots per source, runs the matcher, creates cases for discrepancies, emits outbox events on completion and on critical cases.

---

## 3. Run Types and What They Check

| Type | Scope | Sources |
|---|---|---|
| `LEDGER_INTEGRITY` | Global debit == credit invariant per currency | LedgerSource |
| `WALLET_BALANCE` | wallet.balance vs SUM(wallet_transactions.amount) | WalletBalanceSource |
| `BLOCKCHAIN_DEPOSIT` | Confirmed deposits vs internal orders | BlockchainDepositSource, LedgerSource |
| `BLOCKCHAIN_PAYOUT` | Completed payouts vs internal orders | BlockchainPayoutSource, LedgerSource |
| `PROVIDER_SETTLEMENT` | Provider responses vs executions | ProviderApiLogSource |
| `FEE_RECONCILIATION` | Fees charged vs fee revenue ledger | ProviderFeeSource, NetworkFeeSource |

The legacy `runAll()` / `runScope()` path continues to run the original 5 scopes plus 4 M12 swap scopes via the existing scheduler.

---

## 4. Matching Strategies

Strategies are applied in priority order. The first to return `confidence = 1.0` wins and removes records from the unmatched pool.

### ExactMatcher
Matches on `(source_ref, amount, asset_code)` after `bccomp($a, $b, 8) === 0`. Confidence `1.0`. Used for internal-vs-internal cross-checks.

### ProviderReferenceMatcher
Matches on `metadata['provider_execution_id']` or `metadata['reference']`. Confidence `1.0` when reference and amounts agree; `0.8` when reference matches but amounts differ within tolerance. Used for provider responses vs blockchain deposits.

### BlockchainHashMatcher
Matches on `metadata['tx_hash']` (hex, case-insensitive). Confidence `1.0` when hash and amounts agree; `0.9` when hash matches but amounts differ (possible fee deduction). Used for deposits vs payouts vs statement lines.

### AmountTimeWindowMatcher
Fuzzy match: amount within configured `%` tolerance AND timestamp within configured minute window. Confidence capped at `0.95` — never `1.0`. Config keys: `fintech.reconciliation.amount_tolerance_pct`, `fintech.reconciliation.time_window_minutes`. All fuzzy matches require human review. Used for bank statement matching, MFS settlement.

### Batch Matching
`matchBatch()` groups records by `asset_code`, sums amounts, then compares totals. Confidence `1.0` only when totals match exactly. Used for bank batch settlement where one credit covers many deposits.

---

## 5. Case Types and Severity Guide

| Case Type | Description | Default Severity |
|---|---|---|
| `MISSING_INTERNAL` | External record has no matching internal entry | medium |
| `MISSING_EXTERNAL` | Internal record has no matching external evidence | medium |
| `AMOUNT_MISMATCH` | Amounts differ beyond tolerance | medium |
| `DUPLICATE_DETECTED` | Two internal records share the same ref/amount | high |
| `wallet_ledger_drift` | wallet.balance != ledger customer account | high |
| `hold_reserved_mismatch` | wallet_holds sum != wallet reserved amount | high |
| `trial_balance_break` | Debit != credit per asset per period | critical |
| `duplicate_posting` | Duplicate journal entries or ledger_postings | high |
| `missing_journal` | Completed order/request with no journal entry | high |
| `orphan_journal` | Journal entry with no matching business record | medium |
| `outbox_parity_break` | Outbox event without a business record | medium |
| `external_statement_break` | External statement line cannot be matched | medium |

**Severity levels:** `critical` (4h SLA) → `high` (12h) → `medium` (24h) → `low` (72h). SLA defaults from `fintech.reconciliation.default_sla_hours`.

A wallet balance discrepancy (wallet.balance vs tx sum) is always `severity=critical` because it indicates a potential custody issue.

---

## 6. Admin API Reference

All endpoints live under `/api/v1/admin/reconciliation-engine/`. They require `auth:sanctum` + `admin` middleware and check `config('fintech.reconciliation.enabled')` — returning `503` when disabled. The `can:reconcile` permission check is stubbed to allow all admins (real RBAC comes in FE-M09).

### GET /runs
List reconciliation runs. Query params: `type`, `status`, `period_from`, `period_to`. Paginated (15/page).

### GET /runs/{id}
Show a single run with case summary counts grouped by `case_type`, `severity`, `status`.

### GET /runs/{id}/cases
List cases for a run. Query params: `case_type`, `severity`, `status`. Paginated.

### GET /cases/{id}
Show a single case with full evidence, refs, and resolution details.

**Evidence shape (additive, backward compatible).** `evidence` is the original list of source refs (as at base `6f701b0`), e.g. `["ledger_posting:1","tx:abc"]`. `severity_normalization` is a new sibling field: an object when severity was derived from an amount (`method`, `normalized_unit`, `normalized_amount`, `rate_source`, `rate_timestamp`, or `reason`/`detail` for the fail-safe path), otherwise `null`. Clients that ignore the new field are unaffected. Stored rows come in several forms (JSON string inside the JSON column from the old double `json_encode`; list plus a top-level `severity_normalization` key for new rows; a short-lived `{match_evidence, severity_normalization}` form), and `App\Support\Reconciliation\CaseEvidence::normalize()` maps all of them to the shape above on read. Stored data is never rewritten. The list endpoint (`/runs/{id}/cases`) does not include either field. The internal Investigation API does not expose evidence or `severity_normalization` at all (`evidence` is a forbidden key in its contract), so its schemas are unchanged.

### PATCH /cases/{id}/status
Update case status. Allowed transitions: `INVESTIGATING`, `AWAITING_PROVIDER`, `AWAITING_APPROVAL`, `RESOLVED`, `REJECTED`, `ESCALATED`. Body: `{ "status": "INVESTIGATING", "notes": "..." }`.

### GET /dashboard
Returns `by_status`, `by_severity`, `aging` (over 1d/7d/30d), and `outstanding_discrepancy` per asset. No PII.

---

## 7. Artisan Commands

### fintech:reconcile
```
php artisan fintech:reconcile {type} {--from=} {--to=} {--dry-run} {--allow-skip}
```
Runs a named reconciliation type. `--dry-run` calls `runDry()` and writes no DB rows except the run record. Exits `0` on clean, `1` if breaks found, `2` if the run itself failed or the type is unknown, `3` (SKIPPED, first line `SKIPPED: Reconciliation is disabled ...`) while `fintech.reconciliation.enabled` is false. Before Phase 2B-2 the disabled case also exited `2`, the same code as a failed run. `--allow-skip` turns `3` into `0`. The daily scheduled run is unchanged and still exits non-zero (now `3`) while the flag is off. See `COMMAND_OUTCOMES.md`.

### fintech:reconciliation-status
```
php artisan fintech:reconciliation-status
```
Prints feature flag status, last run summary, open case counts, overdue SLAs, and dead-man switch status. Always exits `0`.

---

## 8. Feature Flag

**Config key:** `fintech.reconciliation.enabled`  
**Env var:** `FINTECH_RECONCILIATION_ENABLED`  
**Default:** `false`

Every entry point checks this flag:
- `ReconciliationService::run()` / `runDry()` — throw `ReconciliationDisabledException`
- `FintechReconcile` command — reports `SKIPPED: ...` and exits `3` (Phase 2B-2; `--allow-skip` exits `0`)
- Admin API routes — return `503 Service Unavailable`
- Scheduled jobs — skip silently

To enable in tests: `Config::set('fintech.reconciliation.enabled', true)`.

---

## 9. Operational Runbook

### Investigating a case

1. Find the case via dashboard or `GET /api/v1/admin/reconciliation-engine/dashboard`.
2. Retrieve full details: `GET /api/v1/admin/reconciliation-engine/cases/{id}`.
3. Check `evidence` field — it contains source refs from both sides.
4. Look up the source records directly:
   - `internal_ref` prefix `ledger_posting:N` → query `ledger_postings` by id
   - `internal_ref` prefix `wallet:N` → query `wallets` by id
   - `external_ref` prefix `provider_response:N` → query `provider_responses`
5. Cross-reference with `reconciliation_snapshots` for the run (`run_id` on the run record).
6. Update case status: `PATCH /api/v1/admin/reconciliation-engine/cases/{id}/status` with `{ "status": "INVESTIGATING" }`.

### Resolving a case

Reconciliation cases are resolved by humans with explicit notes. Resolution does NOT modify any balance or post any journal entry. If a financial adjustment is required, that goes through the M09b maker-checker approval process (not yet implemented).

1. Determine root cause from evidence.
2. `PATCH .../cases/{id}/status` with `{ "status": "RESOLVED", "notes": "Explanation..." }`.
3. If the discrepancy requires a financial adjustment, raise a manual M09b adjustment request (see `adjustment_request_id` column, populated once M09b is live).

### CRITICAL case SLA (4 hours)

When an outbox event `reconciliation.case.critical` appears in RabbitMQ, the operations team has 4 hours to investigate. Steps:
1. Identify the wallet or account from the case's `internal_ref`.
2. Compare `expected_amount` (tx sum) vs `actual_amount` (wallet balance).
3. If the discrepancy is large, consider temporarily freezing the wallet (requires separate approval).
4. Mark case `INVESTIGATING` to pause the SLA clock.

---

## 10. Known Limitations and Stubs

The following sources are **stubs** — they implement `ReconciliationSourceInterface` but return `[]` from `fetch()`:

| Stub Class | Waiting For |
|---|---|
| `TatumSource` | On-chain verification via Tatum API (Q8 / M06) |
| `LiquidityProviderSource` | Provider-reported balance API (Q3 / M12) |
| `LocalPaymentSource` | BDT/MFS payment records (M13 MFS adapter) |
| `BankSettlementSource` | Bank statement line imports (M12 treasury) |
| `ProviderFeeSource` | Fee lines from `provider_responses` (M12 treasury) |
| `NetworkFeeSource` | Network fees from `blockchain_payouts.network_fee` (M12) |

External statement ingestion (`POST /api/v1/admin/reconciliation/statements`) is designed but the matching pipeline for external statement lines is deferred to M12.

---

## 11. Production Activation Requirements

Before setting `FINTECH_RECONCILIATION_ENABLED=true` in production, the FE-M09 governance gate must:

1. Implement real `can:reconcile` RBAC permission (currently stubbed to allow all admins)
2. Define and test the M09b maker-checker approval flow for adjustment cases
3. Establish SLA monitoring and alert routing (Prometheus alert rules → Alertmanager → PagerDuty/Slack)
4. Run a shadow period in staging with the flag ON, verifying false-positive rate stays below 1%
5. Implement dead-man switch alerting for missed scheduled runs
6. Get written sign-off from the project owner on the case types and SLA thresholds
7. Confirm external statement sources (M12) are ready before enabling `external_statement` scope
