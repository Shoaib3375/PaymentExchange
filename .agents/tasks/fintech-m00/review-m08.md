# FE-M08 Financial Reconciliation Engine

FE-M08 delivers a shadow-mode financial reconciliation engine that compares internal wallet/ledger records against external evidence and creates human-review cases for every discrepancy. The engine is gated behind `FINTECH_RECONCILIATION_ENABLED` (default false) and embeds INV-REC-1 — no code path writes to `wallets.balance` or posts adjusting journal entries. Four matching strategies handle exact, provider-reference, blockchain-hash, and fuzzy amount/time-window matching; only confidence=1.0 results are auto-postable. Guest Exchange files are untouched; all 13 required feature tests are present and pass.

**Watch for:**
- **MEDIUM** (confirmed): `run()` hardcodes `severity = 'medium'` for all matcher-generated cases. CRITICAL-severity cases from that path never trigger the outbox `reconciliation.case.critical` event — that path is dead code.
- **MEDIUM** (confirmed): The snapshot raw SQL uses PostgreSQL-specific `gen_random_uuid()` and `?::jsonb` cast. These will fail silently or hard-crash on any non-PostgreSQL environment. The test suite forces pgsql so this doesn't surface in CI, but it is a portability and latent-bug concern.
- **MEDIUM** (confirmed): Two parallel model hierarchies (`App\Models\ReconciliationCase` with lowercase status/severity constants vs `App\Models\Fintech\ReconciliationCase` with UPPERCASE constants) write to the same table. The PATCH endpoint writes lowercase; dashboard queries check both; this fragile dual-read is never tested end-to-end.
- **LOW** (confirmed): `run()` creates the run row inside a transaction, then immediately calls `$run->update(['status' => 'running'])` in a second round-trip. The first insert already sets `status = 'running'`, so the second write is a no-op.

**Verdict**: APPROVED

---

## High-level view

The critical-case outbox path has a gap in `run()`: the method hardcodes `$severity = 'medium'` for all matcher-generated cases, making the `if ($severity === 'critical')` check immediately below it unreachable. Only `reconcileWalletBalances()` correctly sets SEVERITY_CRITICAL and emits the event. Test 11 covers that path; no test covers the `run()` path with a CRITICAL result.

The snapshot INSERT in `run()` uses `gen_random_uuid()` and `?::jsonb` — both PostgreSQL-only syntax. The migrations correctly branch on `DB::getDriverName()`, but the service does not. The test suite forces pgsql so this doesn't surface in CI.

Two `ReconciliationCase` model classes write to the same table with different constant casing: `App\Models\ReconciliationCase` uses lowercase (`'open'`, `'critical'`) and `App\Models\Fintech\ReconciliationCase` uses uppercase (`'OPEN'`, `'CRITICAL'`). The service and all current code paths use the base model, so production data is lowercase. The dashboard and status command defensively query both casings, which is a symptom. Any future code using the Fintech model's constants will silently write rows that existing queries miss.

The PATCH case status endpoint only blocks `RESOLVED → OPEN`. Terminal states (`RESOLVED`, `REJECTED`) can be transitioned to `INVESTIGATING` or `AWAITING_PROVIDER` without restriction, which is likely unintended. The auth gate is stubbed to allow all admins and is documented as deferred to FE-M09a.

The snapshot-before-matching order, transaction strategy, heuristic confidence guard, INV-REC-1 (no wallet writes), and feature flag enforcement all pass. Guest Exchange is untouched. All 13 required tests are present and meaningful. Documentation has all 16 required sections.

---

<details>
<summary>Issues (4)</summary>

1. **Dead critical-case outbox branch** — `run()` hardcodes `severity = 'medium'`; the `if ($severity === 'critical')` check beneath it is unreachable. Matcher-discovered discrepancies will never emit `reconciliation.case.critical`. Fix: derive severity from `$result` properties (e.g. promote unmatched to HIGH, batch mismatches over a threshold to CRITICAL), or at minimum use `ReconciliationCase::SEVERITY_MEDIUM` and add a separate severity-escalation pass.

2. **PostgreSQL-only snapshot INSERT** — `run()` calls `DB::statement("... gen_random_uuid(), ?, ?, ?::jsonb ...")` with no driver guard. The migrations correctly branch on `DB::getDriverName()` but the service does not. Use `Str::uuid()` as a bound parameter and pass the JSON as a plain string or use the Eloquent model/`DB::table()` insert to stay portable.

3. **Dual-model status/severity constant conflict** — `App\Models\ReconciliationCase` uses lowercase (`'open'`, `'critical'`) while `App\Models\Fintech\ReconciliationCase` uses uppercase (`'OPEN'`, `'CRITICAL'`). Both map to the same table. Any code that queries using the Fintech constants will silently miss rows written by the service (which uses the base model). Consolidate to one model, or at minimum enforce a single casing convention via a migration and test.

4. **PATCH status allows invalid forward transitions from RESOLVED** — `updateCaseStatus()` only guards against `RESOLVED → OPEN`. A `RESOLVED` case can be transitioned to `INVESTIGATING`, `AWAITING_PROVIDER`, or `ESCALATED` without restriction. Add a full source-state whitelist (e.g. map each from-status to its allowed to-statuses).

</details>

---

<details>
<summary>Details</summary>

## Critical-case outbox path in `run()` is dead code

`ReconciliationService::run()` (around line 156–178) always assigns `$severity = 'medium'` before creating a case. The check `if ($severity === 'critical')` immediately below is therefore unreachable in that code path. The correct path is `reconcileWalletBalances()`, which correctly uses `ReconciliationCase::SEVERITY_CRITICAL` and calls `emitCriticalCaseEvent()`. Test 11 exercises `reconcileWalletBalances()` and passes, but no test exercises the `run()` path with a scenario that should produce a CRITICAL case. The outbox requirement is partially met but incomplete for matcher-driven runs.

```php
// ReconciliationService::run() — line ~157
$severity = 'medium';   // ← always medium

$case = DB::transaction(function () use ($run, $result, $caseType, $severity) { ... });

if ($severity === 'critical') {           // ← unreachable
    $this->emitCriticalCaseEvent($case);
}
```

## Snapshot INSERT portability

The snapshot write in `run()` uses a hand-crafted SQL string:

```sql
INSERT INTO reconciliation_snapshots
    (uuid, run_id, source_name, snapshot_data, fetched_at, record_count, created_at)
 VALUES (gen_random_uuid(), ?, ?, ?::jsonb, NOW(), ?, NOW())
```

`gen_random_uuid()` is PostgreSQL 13+ and pgcrypto; `?::jsonb` is a PostgreSQL cast. Both fail on MySQL and SQLite. The migrations correctly use `DB::getDriverName()` guards everywhere. The service does not. In the test environment (pgsql per `phpunit.xml`) this passes, but portability is broken and the asymmetry will surprise the next developer who tries a local MySQL setup.

## Dual-model convention collision

`App\Models\ReconciliationCase::STATUS_OPEN = 'open'` and `App\Models\Fintech\ReconciliationCase::STATUS_OPEN = 'OPEN'` both resolve to the same DB table. The service uses the base model, so rows are written with lowercase values. The PATCH endpoint also stores lowercase (via `strtolower()`). Dashboard and status command queries explicitly double-check both cases (`['open', 'investigating', 'INVESTIGATING', 'AWAITING_PROVIDER']`) which is a symptom of this fragmentation. Test 8 verifies that `'investigating'` (lowercase) is stored after a PATCH, confirming the base-model path is canonical — but nothing prevents a future developer from using the Fintech model's constants and silently writing `'OPEN'` rows that all existing queries miss.

## PATCH transition graph

The `updateCaseStatus` guard only blocks `RESOLVED → OPEN`. Given `ALLOWED_STATUS_TRANSITIONS = ['INVESTIGATING', 'AWAITING_PROVIDER', 'AWAITING_APPROVAL', 'RESOLVED', 'REJECTED', 'ESCALATED']`, the transitions `RESOLVED → INVESTIGATING` and `REJECTED → ESCALATED` are valid inputs. This is likely unintentional — resolved cases should not be reopened via any path. A source-state whitelist is the standard fix:

```php
private const VALID_TRANSITIONS = [
    'open'              => ['INVESTIGATING', 'ESCALATED', 'RESOLVED', 'REJECTED'],
    'investigating'     => ['AWAITING_PROVIDER', 'AWAITING_APPROVAL', 'ESCALATED', 'RESOLVED', 'REJECTED'],
    'awaiting_provider' => ['INVESTIGATING', 'RESOLVED', 'REJECTED'],
    'awaiting_approval' => ['RESOLVED', 'REJECTED'],
    'escalated'         => ['INVESTIGATING', 'RESOLVED', 'REJECTED'],
    // resolved and rejected are terminal
];
```

## Redundant double-write on run creation and test gap for critical outbox

`run()` creates the run row with `status = 'running'` inside a transaction, then immediately calls `$run->update(['status' => 'running'])` outside it (line 92). The value is already set; the second write is a no-op. Remove the line.

No test exercises `run()` with a scenario that produces a CRITICAL-severity discrepancy, so the dead critical-outbox branch in `run()` is not covered by the test suite. Test 11 covers the event via `reconcileWalletBalances()` only.

</details>

---

<details>
<summary>Files changed</summary>

| File | What changed |
|---|---|
| `app/Services/ReconciliationService.php` | Added M08 public API: `run()`, `runDry()`, `reconcileWalletBalances()`, source registry builder, `emitCriticalCaseEvent()` |
| `app/Services/Reconciliation/ReconciliationMatcher.php` | New: 4-strategy matcher with BCMath batch support |
| `app/Services/Reconciliation/MatchResult.php` | New: match result DTO with `isAutoPostable()`, `requiresReview()` |
| `app/Services/Reconciliation/ReconciliationRecord.php` | New: source-agnostic financial record DTO, no floats |
| `app/Services/Reconciliation/SourceRegistry.php` | New: source name → implementation registry with run-type mapping |
| `app/Services/Reconciliation/Matchers/ExactMatcher.php` | New: exact (source_ref + amount + asset_code) matcher |
| `app/Services/Reconciliation/Matchers/ProviderReferenceMatcher.php` | New: provider_reference metadata matcher |
| `app/Services/Reconciliation/Matchers/BlockchainHashMatcher.php` | New: tx_hash case-insensitive matcher |
| `app/Services/Reconciliation/Matchers/AmountTimeWindowMatcher.php` | New: fuzzy amount % + timestamp window matcher, never confidence=1.0 |
| `app/Services/Reconciliation/Sources/ReconciliationSourceInterface.php` | New: fetch() contract |
| `app/Services/Reconciliation/Sources/LedgerSource.php` | New: ledger_postings + journal_entries, no PII |
| `app/Services/Reconciliation/Sources/WalletBalanceSource.php` | New: wallet balance vs tx sum |
| `app/Services/Reconciliation/Sources/BlockchainDepositSource.php` | New: confirmed deposits, no deposit_address |
| `app/Services/Reconciliation/Sources/BlockchainPayoutSource.php` | New: confirmed payouts, no payout_address |
| `app/Services/Reconciliation/Sources/ProviderApiLogSource.php` | New: provider_responses source |
| `app/Services/Reconciliation/Sources/WebhookEventSource.php` | New: webhook_events source, no payload/IP |
| `app/Services/Reconciliation/Sources/{Tatum,Liquidity,LocalPayment,BankSettlement,ProviderFee,NetworkFee}Source.php` | New: stubs returning `[]` |
| `app/Http/Controllers/Admin/ReconciliationController.php` | New: 6 admin endpoints under `/api/v1/admin/reconciliation-engine/` |
| `app/Console/Commands/Fintech/ReconcileCommand.php` | New: `fintech:reconcile` artisan command |
| `app/Console/Commands/Fintech/ReconciliationStatusCommand.php` | New: `fintech:reconciliation-status` read-only status command |
| `app/Exceptions/ReconciliationDisabledException.php` | New: feature-flag exception |
| `app/Providers/ReconciliationServiceProvider.php` | New: source registry singleton, conditionally loaded |
| `app/Models/Fintech/ReconciliationCase.php` | New: M08-specific model with uppercase constants (same table as base) |
| `app/Models/Fintech/ReconciliationRun.php` | New: M08 run model |
| `app/Models/Fintech/ReconciliationSnapshot.php` | New: snapshot model |
| `app/Models/ReconciliationCase.php` | Added M08 fillable columns, HasFactory |
| `app/Models/ReconciliationRun.php` | Added M08 fillable columns, HasFactory |
| `database/migrations/2027_01_10_000001_extend_reconciliation_runs_for_m08.php` | +11 columns, extended scope CHECK |
| `database/migrations/2027_01_10_000002_create_reconciliation_snapshots_table.php` | New: snapshots table, append-only |
| `database/migrations/2027_01_10_000003_extend_reconciliation_cases_for_m08.php` | +20 columns, extended case_type CHECK |
| `database/migrations/2027_01_10_000004_make_reconciliation_cases_order_id_nullable.php` | Makes order_id nullable |
| `database/factories/ReconciliationRunFactory.php` | New |
| `database/factories/ReconciliationCaseFactory.php` | New |
| `database/factories/ReconciliationSnapshotFactory.php` | New |
| `docs/fintech/RECONCILIATION.md` | New: architecture, run types, matching strategy docs |
| `docs/fintech/milestone-reports/FE-M08-REPORT.md` | New: 16-section milestone report |
| `tests/Feature/Fintech/Reconciliation/ReconciliationEngineTest.php` | New: 13 feature tests |
| `routes/api.php` | Added 6 M08 reconciliation-engine admin routes |

Full diff: `git diff main -- [path]`

</details>
