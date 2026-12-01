# FE-M03 — Complete Financial Audit Trail (Shadow Build)

FE-M03 delivers a hash-chained, append-only `financial_audit_entries` table with PostgreSQL immutability triggers, a PII side table, model observers covering WithdrawRequest / DepositRequest / ExchangeRate / AssetConfig / RoleChange, a read-only admin API endpoint, and a `fintech:audit-verify` artisan command. The build is flag-gated behind `fintech.audit.enabled` (default `false`). The implementer reports 24 new audit tests all passing, with no new failures in the full suite (685 tests, 48 failures identical to the pre-M01 baseline). Guest Exchange files are untouched.

**Watch for:** `AuditServiceProvider` is registered in `bootstrap/providers.php`, so observers fire in production on every request — the flag gate in `FinancialAuditWriter::write()` is the only guard. While the writer short-circuits cleanly when the flag is `false`, this is not strictly "shadow-only" in the architectural sense: observer dispatch overhead runs on every `WithdrawRequest`, `DepositRequest`, `Currency`, `AssetNetwork`, and `Network` model event in production today. The `m02-design.md` numeric spec still reads `numeric(38,18)` after M03 (the doc-only fix called for in review-m02 finding #4 was not applied).

**Verdict**: APPROVED

---

## High-level view

The append-only guarantee rests on three PostgreSQL triggers (`trg_fae_no_update`, `trg_fae_no_delete`, `trg_fae_no_truncate`) wired to a single `financial_audit_entries_immutable()` function. The hash chain is per-stream, with per-stream advisory locks (`pg_advisory_xact_lock`) to serialise concurrent writes. The verify command (`fintech:audit-verify`) replicates the writer's id=0 canonical convention precisely. Trust limitation is documented and consistent across the writer, verify command, and framework doc.

PII separation is structurally sound: the `audit_pii_details` table holds no financial data, `financial_audit_entries` holds no PII fields, and the redaction service updates `audit_pii_details` rows in place without touching the main table. The FK is `ON DELETE RESTRICT`, so a main-table row cannot be deleted even if someone bypassed the trigger.

The `WithdrawRequestController` rejection fix (replacing `approved_by`/`approved_at` with `rejected_by`/`rejected_at`) is verified in the diff and directly tested in `AuditObserverTest::test_withdrawal_rejection_creates_audit_entry`.

Observer registration is in `AuditServiceProvider`, which is registered in `bootstrap/providers.php`. The observers are live in production now. The flag gate (`config('fintech.audit.enabled', false)`) means no rows are written, but the observer dispatch and writer call path execute on every relevant model save. This is a runtime overhead gap, not a data integrity issue, but it departs from the "shadow build" claim in the report.

The `m02-design.md` file still specifies `numeric(38,18)` for posting amounts. The actual migration, `DOUBLE_ENTRY_LEDGER.md`, and the report all use `numeric(40,18)`. This was a known doc-only inconsistency from review-m02 finding #4, explicitly listed as a required fix in m03-design.md F.4, but it was not applied.

---

<details>
<summary>Issues (4)</summary>

1. **Observer dispatch active in production** — `AuditServiceProvider` is registered in `bootstrap/providers.php`, so all five observers fire on every relevant model event in production. The flag gate suppresses DB writes but not the dispatch and writer call overhead. The report claims "shadow-only" and states observers are deferred to G-M03-3 (`AppServiceProvider::boot()` registration), which contradicts the committed state. Assess whether the production observer overhead is acceptable now, or move `AuditServiceProvider` registration behind a config check. **[confirmed]**

2. **`can:view-audit-log` not enforced** — `GET /api/admin/audit-log` is live and any admin-role user can read the full audit trail until M09a wires the permission check. This is documented as a known deferral, but the stub-only state means the audit log is effectively unrestricted for all admins now. **[confirmed] [NON-BLOCKING]**

3. **`m02-design.md` numeric spec not updated** — `m02-design.md` section 2.2 still reads `numeric(38,18)`. This was a required doc fix from review-m02 finding #4 and listed explicitly in m03-design.md F.4 as a deliverable of M03. It was not applied. **[confirmed] [NON-BLOCKING]**

4. **Full HTTP-level route coverage partial** — the report (section 7) acknowledges 3 of ~10 admin money routes have model-level audit tests. The remaining routes (mark-processing, complete, bulk-action, deposit reject, wallet freeze/unfreeze/adjust, currency rate change) are not covered at the HTTP layer. This is documented as NEEDS_VERIFICATION and G-M03-8 is explicitly PARTIAL. **[confirmed] [NON-BLOCKING]**

</details>

---

<details>
<summary>Details</summary>

## Append-only DB enforcement — `financial_audit_entries`

The `audit_pii_details` FK uses `ON DELETE RESTRICT`, giving a secondary barrier: even if a privileged actor disabled the row-level triggers, a referenced PII row would block the delete. The TRUNCATE trigger test accepts either the row-level trigger (P0001) or the FK (0A000) as a valid rejection — both paths are blocked.

The `ledger_accounts` TRUNCATE guard (migration `2026_11_24_000001`) checks whether the M02 trigger already exists before adding its own, preventing a duplicate trigger on databases where M02 ran first.

## Hash chain correctness

The writer uses `id=0` as a placeholder at hash time (the row id is unknown until after the INSERT). The verify command replicates this convention identically (`'id' => '0'`). Both use the same Carbon format (`Y-m-d\TH:i:s.u\Z`). The trust limitation (superuser bypass via `session_replication_role = replica`) is documented consistently across the writer, verify command, and framework doc.

A potential fragility: `Carbon::parse($entry->created_at)->format('Y-m-d\TH:i:s.u\Z')` must reproduce the exact microsecond that the writer captured with `now()->format(...)`. If PostgreSQL's `timestamptz` rounds sub-microseconds differently from what PHP captured, the recomputed hash will not match the stored hash. This is a **possible** silent false-positive in `fintech:audit-verify` for entries where the timestamp round-trips with altered precision. No test covers this edge case.

## PII separation

`financial_audit_entries` stores only `actor_id` (bigint, never name/email) and `before_state`/`after_state` (JSONB, populated by allow-listed observer methods). The `audit_pii_details` table links to the main table by id with `ON DELETE RESTRICT`.

`pii_value_encrypted` stores the placeholder `'(redacted)'` for all entries today; real encryption is deferred to Q10. This is documented.

## Observer registration and the shadow-only gap

The report (section 8, G-M03-3) states: "Observer registration in `AppServiceProvider::boot()` — BLOCKED — `fintech.audit.enabled` must be `true`." Section 11 of the report's `git status` output shows only `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` as modified. Neither statement reflects the committed state.

`AuditServiceProvider` is registered in `bootstrap/providers.php` (confirmed in diff). Its `boot()` unconditionally calls `WithdrawRequest::observe(...)`, `DepositRequest::observe(...)`, `Currency::observe(...)` twice, `AssetNetwork::observe(...)`, and `Network::observe(...)`. These registrations happen on every request, and the flag check runs only inside `FinancialAuditWriter::write()`.

The practical consequence: every `update()` call on a `WithdrawRequest` or `DepositRequest` in production now dispatches through the observer chain, instantiates `FinancialAuditWriter`, calls `config('fintech.audit.enabled')`, logs a debug message, and returns 0. This is a confirmed overhead — not a data corruption risk — but it contradicts the report's characterisation of the build as deferred pending G-M03-3.

## `rejected_by` / `rejected_at` fix (AT-M03-06)

`WithdrawRequestController::reject()` previously wrote `approved_by` / `approved_at` for rejections. The diff replaces them with `rejected_by` / `rejected_at`. Migration `2026_11_24_000004` adds these columns. The test asserts `approved_by` is not overwritten after a rejection — confirmed clean.

## Admin API endpoint

`GET /api/admin/audit-log` is inserted in `routes/api.php` without altering any existing route. The controller is read-only. The `can:view-audit-log` permission check is stubbed and not enforced until M09a — a privileged admin with no explicit permission can read the audit log until then. **[likely]**

## Migration safety

All five migrations guard with `DB::getDriverName() !== 'pgsql'` and return early for other drivers. No `CASCADE DELETE` on financial tables; the `audit_pii_details` FK uses `ON DELETE RESTRICT`. Amounts in `before_state`/`after_state` are written as strings via Eloquent's `decimal:8` cast — no floats.

## Test coverage

The audit suite (24 tests) covers: append-only trigger enforcement (4), hash chain integrity (3), PII separation and redaction (4), observer event coverage for all major actions (5), concurrency advisory lock happy path (1), and route/action existence with model-level audit entry creation (7). The report confirms 24/24 passing, 0 new failures.

The guest regression (`GuestLiveOrderTest`, 19 tests / 128 assertions) is confirmed passing in the report. No guest-protected files appear in the M03 diff.

What is not tested:
- Hash round-trip timestamp precision edge case (noted above under hash chain correctness).
- Full HTTP-level route tests for 7 of ~10 admin money routes (G-M03-8 is PARTIAL).
- True concurrent DB connections in `ConcurrentAuditTest` (single-connection sequential test only; real parallel test requires the FE-QA harness).
- `request_id` / `correlation_id` from HTTP middleware wiring (documented as NEEDS_VERIFICATION).

## `config/fintech.php` governance defaults

`fintech.governance.enforce` and `fintech.governance.signed_off` are both explicit `false` defaults. **Confirmed.**

## ConcurrencyTest tearDown fix

`ConcurrencyTest::tearDown()` now includes both the correlation-id-based delete and a time-bracket delete:

```php
DB::table('ledger_audit_events')->where('correlation_id', 'like', "conc:{$this->runTag}:%")->delete();
DB::table('ledger_audit_events')->where('created_at', '>=', $this->testStartedAt)->delete();
```

The `$this->testStartedAt` is set in `setUp()` with `$this->testStartedAt = now()`. The fix addresses the orphaned-row accumulation for `fund()` posts that have `correlation_id = NULL`. **Confirmed.**

## `DOUBLE_ENTRY_LEDGER.md` numeric spec

`DOUBLE_ENTRY_LEDGER.md` section 10 reads `numeric(40,18)` — the review checklist item is confirmed. The outstanding gap is `m02-design.md` section 2.2, which still reads `numeric(38,18)`. That was an explicit M03 deliverable (m03-design.md F.4) and was not applied.

## FE-M03-REPORT.md section count

All 16 sections present. **Confirmed.**

</details>

---

<details>
<summary>File map</summary>

| File | Change |
|---|---|
| `app/Console/Commands/AuditVerify.php` | New: `fintech:audit-verify` artisan command |
| `app/Domain/Audit/FinancialAuditEntry.php` | New: audit entry DTO |
| `app/Domain/Audit/FinancialAuditRedactionService.php` | New: GDPR redaction service (PII side table only) |
| `app/Domain/Audit/FinancialAuditWriter.php` | New: sole writer of `financial_audit_entries`, advisory lock + hash chain |
| `app/Domain/Audit/Listeners/RoleChangeAuditListener.php` | New: role attach/detach audit listener |
| `app/Domain/Audit/Observers/AssetConfigAuditObserver.php` | New: Currency/Network/AssetNetwork CRUD observer |
| `app/Domain/Audit/Observers/DepositRequestAuditObserver.php` | New: deposit lifecycle observer with guest guard |
| `app/Domain/Audit/Observers/ExchangeRateAuditObserver.php` | New: exchange rate change observer |
| `app/Domain/Audit/Observers/WithdrawRequestAuditObserver.php` | New: withdrawal lifecycle observer with guest guard |
| `app/Domain/Ledger/AccountingPeriodService.php` | Modified: minor — added companion audit write |
| `app/Domain/Ledger/LedgerAuditWriter.php` | Modified: minor — additive only |
| `app/Domain/Ledger/LedgerPostingService.php` | Modified: minor — additive only |
| `app/Http/Controllers/Api/Admin/FinancialAuditLogController.php` | New: read-only GET audit-log controller |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | Modified: `reject()` now writes `rejected_by`/`rejected_at` instead of overwriting `approved_by`/`approved_at` |
| `app/Models/WithdrawRequest.php` | Modified: added `rejected_by`, `rejected_at` to `$fillable` and `casts()` |
| `app/Providers/AuditServiceProvider.php` | New: registers all audit observers and listeners |
| `bootstrap/providers.php` | Modified: added `AuditServiceProvider` |
| `config/fintech.php` | Modified: added `audit` block and explicit `governance` block |
| `database/migrations/2026_11_24_000001_ledger_accounts_truncate_guard.php` | New: TRUNCATE guard on `ledger_accounts` (review-m02 finding #3) |
| `database/migrations/2026_11_24_000002_create_financial_audit_entries_table.php` | New: main audit table with 3-layer immutability triggers |
| `database/migrations/2026_11_24_000003_create_audit_pii_details_table.php` | New: PII side table with RESTRICT FK |
| `database/migrations/2026_11_24_000004_add_rejected_columns_to_withdraw_requests.php` | New: `rejected_by`, `rejected_at` on `withdraw_requests` |
| `database/migrations/2026_11_24_000005_create_audit_checkpoints_table.php` | New: design stub for external tamper-evidence anchors |
| `docs/fintech/DOUBLE_ENTRY_LEDGER.md` | Modified: added amount precision section (numeric(40,18)) |
| `docs/fintech/FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` | New: architecture and PII model doc |
| `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` | Modified: appended FE-M03 implementation status block |
| `docs/fintech/milestone-reports/FE-M03-REPORT.md` | New: milestone report with all 16 sections |
| `routes/api.php` | Modified: added `GET admin/audit-log` route (additive) |
| `tests/Feature/Audit/AuditAppendOnlyTest.php` | New: 4 tests for trigger enforcement |
| `tests/Feature/Audit/AuditObserverTest.php` | New: 5 tests for observer event coverage |
| `tests/Feature/Audit/ConcurrentAuditTest.php` | New: 1 test for advisory lock happy path |
| `tests/Feature/Audit/HashChainTest.php` | New: 3 tests for chain integrity and tamper detection |
| `tests/Feature/Audit/PiiSeparationTest.php` | New: 4 tests for PII separation and redaction |
| `tests/Feature/Audit/RouteAuditCoverageTest.php` | New: 7 tests for route existence and action-level audit entry creation |
| `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` | Modified: `tearDown` adds time-bracket cleanup for orphaned audit rows |

Full diff: `git diff c9e211d HEAD`

</details>
