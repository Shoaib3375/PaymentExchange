# FE-M08 Baseline Snapshot

**Branch:** `fintechEngineeringIntegration`
**Captured:** FE-M08 start-gate check (read-only, no application code changed)
**Docker status:** Docker Desktop was NOT running at capture time. All test counts are carried forward from the FE-M07 final run record (`m07-final-test-results.txt`). See blocker note in section 4.

---

## 1. Start-Gate Results

| Gate | Requirement | Result | Detail |
|------|-------------|--------|--------|
| G-M08-a | Branch is `fintechEngineeringIntegration` | ✅ **PASS** | `git branch --show-current` → `fintechEngineeringIntegration` |
| G-M08-b | FE-M07 is COMPLETED | ✅ **PASS** | `docs/fintech/milestone-reports/FE-M07-REPORT.md` status = COMPLETED. `review-m07.md` verdict: **APPROVED**. Commits up to `ddcac7e` (M06) plus 4 subsequent M07 commits on branch. |
| G-M08-c | `outbox_events` table exists (required by M08 outbox integration) | ✅ **PASS** | Migration `2026_10_18_181524_create_outbox_events_table.php` creates it. M07 adds 10 columns via `2026_12_11_000001_add_m07_columns_to_outbox_events_table.php`. |
| G-M08-d | `provider_api_logs` table exists | ✅ **PASS (renamed)** | No table named `provider_api_logs` exists. FE-M06 created the equivalent as `provider_responses` (migration `2026_12_10_000001_create_provider_responses_table.php`). `ProviderApiLogger` writes to `provider_responses`. The M06 baseline notes explicitly state: "No `provider_api_logs` table migration exists. The roadmap instead plans a `provider_responses` table as an append-only evidence store (FE-M06 required change)." The table is present under its design name. |
| G-M08-e | `webhook_events` table exists | ✅ **PASS** | Migration `2026_08_31_150000_create_webhook_events_table.php` creates it; M06 adds columns via `2026_12_10_000002_add_m06_columns_to_webhook_events_table.php`. |
| G-M08-f | `ledger_postings` table exists | ✅ **PASS** | Migration `2026_08_31_140000_create_ledger_tables.php` creates it. M02 extends via `2026_11_22_000001_ledger_foundation_schema.php`. |

**All six hard gates PASS. FE-M08 implementation work may begin.**

---

## 2. Existing ReconciliationService

**File:** `app/Services/ReconciliationService.php`

### Methods present

| Method | Scope | What it does |
|--------|-------|--------------|
| `runAll(Carbon $date): array` | All scopes | Runs 9 scopes (5 original + 4 M12 swap-specific), returns `[runs, total_breaks]`. Logs warning/info. Alerting delegated to calling job. |
| `runScope(string $scope, Carbon $date): ReconciliationRun` | Single scope | Creates `ReconciliationRun`, delegates swap scopes to `SwapReconciliationService`, invokes the matching private method, marks run failed on exception. |
| `reconcileWalletBalances(ReconciliationRun $run): void` | `wallet_balance` | Chunks `Wallet` rows; compares `wallet.balance` to `SUM(wallet_transactions.amount)` using `bccomp`. Creates `ReconciliationItem` for each drift. |
| `reconcileLedgerInvariant(ReconciliationRun $run): void` | `ledger_invariant` | Queries `ledger_postings` grouped by `currency_id`; checks `SUM(debit) == SUM(credit)` per currency. |
| `reconcileOrderLedger(ReconciliationRun $run, Carbon $date): void` | `order_ledger` | Checks all `completed` orders in a 7-day rolling window have ≥ 2 `journal_entries` rows. |
| `reconcileProviderExposure(ReconciliationRun $run): void` | `provider_exposure` | Flags `ProviderExecution` rows in `pending` for > 2 hours; flags `Order` rows stuck in `provider_execution_pending` > 2 hours. |
| `reconcileWebhookEvents(ReconciliationRun $run): void` | `webhook_events` | Flags `WebhookEvent` rows in `failed` for > 1 hour; flags rows still `received` after 30 minutes. |

### Wallet balance check logic

The existing `reconcileWalletBalances` method compares `wallet.balance` against `SUM(wallet_transactions.amount)` using `bccomp(..., 8)`. It does NOT yet compare against the double-entry ledger (`ledger_postings` / `ledger_accounts`). This is the key gap 8.1: the wallet-vs-ledger parity scope is missing (the existing scope only checks wallet vs transaction log, not vs the authoritative double-entry ledger added by M02).

### Models used by ReconciliationService

- `LedgerPosting` — `ledger_postings` (groupBy currency)
- `Order` — for completed and stuck orders
- `ProviderExecution` — for stuck provider executions
- `ReconciliationItem` — creates break records
- `ReconciliationRun` — creates/marks run rows
- `Wallet` — balance comparison
- `WebhookEvent` — failed/stuck webhook detection

### Additional services

- `SwapReconciliationService` — handles 4 M12 swap-specific scopes (`payout_missing`, `provider_status_mismatch`, `deposit_mismatch`, `settlement_pending_too_long`).
- `ReconcileWalletBalances` job — calls `runAll()`.
- `ReconcileBlockchainDeposits` job — blockchain-specific reconciliation.
- `RunSwapReconciliation` job — drives swap scopes.
- `DetectStuckSwaps` job — detects stuck swap orders.
- `ReconciliationRun`, `ReconciliationItem`, `ReconciliationCase`, `RecoveryAction` models.

### INV-REC-1 compliance

Reviewed: none of the five `reconcile*` private methods calls `Wallet::update`, `DB::table('wallets')->update`, `LedgerService::postJournal`, or any balance-writing method. All findings are written to `reconciliation_items` only. INV-REC-1 is respected in the existing code.

---

## 3. Existing Schema

### Reconciliation-related tables — confirmed present (via migrations)

| Table | Migration file | Approximate column count | Notes |
|-------|---------------|--------------------------|-------|
| `ledger_postings` | `2026_08_31_140000_create_ledger_tables.php` + `2026_11_22_000001_ledger_foundation_schema.php` | ~8 base cols + M02 extensions | `id, journal_entry_id, ledger_account_id, debit, credit, currency_id, description, created_at`. M02 adds `booked_at`, `idempotency_key`, `hash`, period FK, etc. |
| `ledger_accounts` | `2026_08_31_140000_create_ledger_tables.php` + M02 | ~12 base + M02 | Standard chart-of-accounts |
| `journal_entries` | Same | ~12 | Reference-type/id, status, actor, reversal_of |
| `balance_holds` | Same | ~9 | `ledger_account_id`, amount, reason, reference polymorphic, status, timestamps |
| `wallet_holds` | `2026_12_01_000001_create_wallet_holds_table.php` | ~18 | M04 off-ledger encumbrance; wallet_id, user_id, asset_id, amount, settled_amount, purpose, reference, state, expires_at, etc. |
| `wallets` | `2026_07_29_101300_create_agio_core_tables.php` | ~8 | user_id, currency_id, balance, frozen_balance, pending_balance |
| `wallet_transactions` | Same | ~8 | wallet_id, amount, type, reference, timestamps |
| `webhook_events` | `2026_08_31_150000_create_webhook_events_table.php` + M06 | ~16+ | provider_id, event_type, payload, raw_body, status lifecycle, M06 dedup/IP columns |
| `outbox_events` | `2026_10_18_181524_create_outbox_events_table.php` + M07 | ~19 | M07 adds aggregate_type/id, schema_version, correlation_id, causation_id, status, retry_count, max_retries, scheduled_at, replay_of |
| `processed_outbox_events` | `2026_12_11_000002_create_processed_outbox_events_table.php` | 6 | Consumer idempotency guard (M07) |
| `blockchain_deposits` | `2026_09_29_000003_create_blockchain_deposits_table.php` + `2026_11_12_000002` + M06 | ~20 | tx_hash, network_identifier, amounts, confirmations, status, raw_data, M06 adds raw_amount_units, asset_decimals, from_address |
| `blockchain_payouts` | `2026_09_29_000004_create_blockchain_payouts_table.php` + M06 | ~15 | Payout tracking |
| `provider_responses` | `2026_12_10_000001_create_provider_responses_table.php` + fix migration | ~20 | Append-only provider HTTP evidence (FE-M06 equivalent of "provider_api_logs") |
| `reconciliation_runs` | `2026_08_31_160000_create_reconciliation_tables.php` | 13 | period_date, scope enum (5 values), status, counts, timestamps |
| `reconciliation_items` | Same | 14 | run FK, reference_type/id, break_type enum (11 values), status enum (5 values), expected/actual/difference, resolution |
| `reconciliation_cases` | `2026_09_29_000005_create_reconciliation_cases_table.php` | ~12 | M12 extended (scope enum); case lifecycle |
| `financial_audit_entries` | `2026_11_24_000002_create_financial_audit_entries_table.php` | 20 | Hash-chain audit log (M03); append-only via triggers |

### Tables NOT yet present — required for FE-M08

| Table | Purpose | Roadmap reference |
|-------|---------|-------------------|
| `external_statements` | Import and store external provider/bank/MFS statements; source file hash for tamper-detection | M08 required change §4; also used by M12 (treasury) and M13 (MFS) |
| `external_statement_lines` | Individual line items within an imported statement | Same |
| `reconciliation_rules` | Matching tolerances per asset, scope SLAs, ownership | M08 required change §4 |

### Columns missing on existing tables (M08 adds)

| Table | Missing columns | Purpose |
|-------|----------------|---------|
| `reconciliation_items` | `scope`, `severity`, `sla_due_at`, `adjustment_request_id` | Severity-driven SLAs, link to M09b approval |
| `reconciliation_cases` | `owner_id`, `sla_due_at`, `adjustment_request_id` | Same |
| `reconciliation_items` | numeric `expected_value`/`actual_value`/`difference` | Current columns are `string` type, not `decimal`; gap 8.1 notes "tolerance in decimal" |

### Scope enum gap on reconciliation_runs

The current `scope` enum in `reconciliation_runs` has 5 values: `wallet_balance`, `ledger_invariant`, `order_ledger`, `provider_exposure`, `webhook_events`. M08 will add new scopes (wallet-vs-ledger parity, holds verifier, trial balance, duplicate postings, duplicate provider executions, duplicate tx hashes, unprocessed webhooks, stuck orders, rounding residuals, external statement). This requires extending the enum or using a plain `string` column via `2026_09_29_000007_extend_reconciliation_runs_scope_enum.php` (which already exists and extends it for swap scopes).

---

## 4. Baseline Test Count

**Docker Desktop was NOT running at capture time.** No live `php artisan test` could be executed.

Carrying forward the last verified count from `m07-final-test-results.txt` (FE-M07 completion run):

| Metric | Value | Source |
|--------|-------|--------|
| Total tests | **854** | `m07-final-test-results.txt` |
| Passed | **852** | Same |
| Failed | **1** | Pre-existing: `SensitiveRedactionTest::test_logger_response_does_not_store_secrets` |
| Skipped | **1** | Pre-existing: `ProviderExecutionGuardTest` — awaiting M09a governance gate |
| Assertions | ~5,900 est. | Extrapolated from M06 (5,912) + 108 M07 assertions |
| New tests added by M07 | 28 | All pass |

**Action before writing any M08 code:** Start Docker Desktop and run `docker exec payment-exchange-app php artisan test` to get a live count. Update this file with the live result before the first M08 test is written.

**Known pre-existing failures (carry forward — do not fix in M08):**
1. `SensitiveRedactionTest` — stale assertion vs the two-row `direction='response'` insert pattern introduced by M06's `ProviderApiLogger` fix.
2. `ProviderExecutionGuardTest` — skipped, requires M09a governance gate.

---

## 5. Decisions / Assumptions for Design Step

### Hard decisions

| # | Decision | Detail |
|---|----------|--------|
| D1 | `provider_api_logs` = `provider_responses` | The gate check for "provider_api_logs table exists" is satisfied by `provider_responses`, which is the design name per M06. No rename needed. |
| D2 | outbox_events columns sufficient | M07 added `aggregate_type`, `aggregate_id`, `status`, `scheduled_at`, `retry_count`, `max_retries`, `correlation_id`, `causation_id`, `replay_of`. These are the columns M08 reconciliation needs to query outbox-vs-business-event parity. |
| D3 | `reconciliation_runs.scope` must be extended | Current enum has 5 values + swap scopes via a later migration. M08 will add more scopes. The design should use the existing `extend_reconciliation_runs_scope_enum` pattern or switch to `string`. |
| D4 | `reconciliation_items` amount columns are strings | Current schema: `expected_value`, `actual_value`, `difference` are `string`. M08 must decide whether to add parallel `decimal` columns or migrate. The roadmap says "numeric columns instead of strings." Additive (new decimal columns, keep string for backward compat) is safest. |

### Open questions / assumptions

| # | Item | Assumption for M08 design |
|---|------|--------------------------|
| Q1 | Docker must be running for test execution | M08 implementation cannot proceed until Docker Desktop is started and the live baseline is recorded. |
| Q2 | External statement scopes (Q3) | M08 will create the `external_statements` and `external_statement_lines` tables per roadmap §4, but leave their sources as NEEDS_VERIFICATION (Q3). Import will be runnable but sources are mocked/manual until Q3 is answered. |
| Q3 | `provider_responses` is the M08 "provider source" | M08 provider-exposure reconciliation should read from `provider_responses` for evidence. Existing `reconcileProviderExposure` reads `provider_executions`. M08 may augment this with `provider_responses` data. |
| Q4 | M09b not yet done | Resolving a reconciliation case with an adjustment (gap 8.2) requires the M09b maker-checker engine. M08 will implement the case-creation and resolution flow but leave the linked `adjustment_request_id` nullable until M09b. |
| Q5 | Decimal tolerance columns | The design step should propose adding `decimal` columns (`expected_value_decimal`, `actual_value_decimal`, `difference_decimal`) to `reconciliation_items` rather than dropping the existing string columns, to avoid breaking existing queries. |

### Scope reminder for M08 (from roadmap §5 FE-M08)

New scopes to implement:
- Wallet balance vs ledger (wallet-vs-ledger parity, gap 8.1 primary item)
- Holds vs wallet reserved (INV-HOLD-2 verifier)
- Trial balance per asset (from M02 `TrialBalance` command)
- Duplicate postings detector
- Duplicate provider executions detector
- Duplicate tx hashes detector
- Journal without matching business record (and reverse)
- Outbox vs business events parity
- Unprocessed webhooks (extends existing scope)
- Stuck orders (extends existing `provider_exposure` scope)
- Rounding residuals

New infrastructure:
- `external_statements` and `external_statement_lines` tables (with source file hash)
- `reconciliation_rules` table (tolerances per asset, SLAs)
- Severity + SLA columns on `reconciliation_items` and `reconciliation_cases`
- Dead-man switch for the daily run
- Prometheus alert rules file (Q12 — Alertmanager decision deferred)

Acceptance tests to satisfy: AT-M08-01, AT-M08-02, AT-M08-03, AT-M08-04, AT-M08-05, AT-M08-06 (static INV-REC-1), AT-M08-07 (file hash tamper), AT-M08-08 (wallet-vs-ledger drift detection).

### Guest Exchange constraint

Reconciliation services read `orders` (including guest orders with `user_id = NULL`). No M08 component writes to guest records, changes guest limits, or modifies guest routes. Guest regression: AT-QA-08 must remain green.

---

*This document was produced by read-only inspection. No application code, migration, or test file was changed.*
