# Financial Audit Trail — Engineering Framework

**Milestone:** FE-M03  
**Status:** SHADOW BUILD — `fintech.audit.enabled` defaults `false`. No live flow reads or writes `financial_audit_entries` until the production-activation gates (section 9) are cleared.  
**Distinct from:** `docs/fintech/FINTECH_ENGINEERING_AUDIT.md` (the FE-M00 audit of the existing codebase). This document describes the new hash-chained financial audit trail infrastructure.  
**Detailed design reference:** `.agents/tasks/fintech-m00/m03-design.md`

---

## 1. Purpose and scope

The financial audit trail provides an immutable, hash-chained, append-only log of every financial and privileged action on the platform. It answers the question: "who did what, to which entity, when, in what context, and what did it change?"

**In scope:**
- WithdrawRequest lifecycle transitions (pending → approved / rejected / processing / completed).
- DepositRequest lifecycle transitions (pending → confirmed / rejected).
- Currency / exchange-rate changes.
- Wallet freeze, unfreeze, adjust.
- Asset-network, network, and currency config changes.
- Permission and role assignment changes.
- Ledger journal postings (linked from `LedgerAuditWriter`).
- PII redaction events.

**Out of scope (this milestone):**
- Guest Exchange orders (`user_id = null`) — explicitly excluded by the Guest Exchange protection rule.
- Full HTTP-level route coverage (observers are not wired into production controllers yet — see section 9, gate G-M03-3).
- External signed checkpoints (Q11 — deferred, design stub only).
- One-off scrub of existing `activity_log` rows (Q13 — deferred, owner approval required).

**Relationship to `activity_log`:** The existing Spatie `activity_log` is NOT replaced. `FinancialAuditWriter` runs alongside it in the same DB transaction. Both records are written.

---

## 2. Architecture

### 2.1 `financial_audit_entries` table

The central table. Schema (see migration `2026_11_24_000002_create_financial_audit_entries_table.php`):

| Column | Type | Purpose |
|---|---|---|
| `id` | `bigserial PK` | Row identity |
| `stream_id` | `varchar(64) NOT NULL` | Hash-chain partition (e.g. `withdraw:2026-11`) |
| `sequence` | `bigint NOT NULL` | Monotonically increasing per stream; unique with `stream_id` |
| `prev_hash` | `char(64) NOT NULL` | SHA-256 of the previous entry in the stream; 64 zeros for the first |
| `entry_hash` | `char(64) NOT NULL` | SHA-256 of the canonical serialisation of this row |
| `actor_id` | `bigint NULL` | Integer user id — no PII |
| `actor_type` | `varchar(64) NULL` | PHP class name or `'System'` |
| `action` | `varchar(128) NOT NULL` | Action string (e.g. `withdrawal.approved`) |
| `entity_type` | `varchar(128) NOT NULL` | PHP model class |
| `entity_id` | `varchar(64) NOT NULL` | Entity primary key as string |
| `before_state` | `jsonb NULL` | Allow-listed state snapshot before the action (no PII) |
| `after_state` | `jsonb NULL` | Allow-listed state snapshot after the action (no PII) |
| `reason` | `text NULL` | Human-readable reason |
| `source_ip` | `varchar(45) NULL` | IPv4 or IPv6 |
| `request_id` | `varchar(64) NULL` | `X-Request-ID` header value |
| `correlation_id` | `varchar(64) NULL` | `X-Correlation-ID` header value |
| `related_transaction_id` | `varchar(64) NULL` | Linked transaction reference |
| `approval_reference` | `varchar(128) NULL` | Approval reference number |
| `created_at` | `timestamptz NOT NULL` | Write timestamp |

**Immutability:** Three PostgreSQL trigger layers on the table:
1. `BEFORE UPDATE FOR EACH ROW` — raises `SQLSTATE P0001` with message `'financial_audit_entries rows are immutable'`.
2. `BEFORE DELETE FOR EACH ROW` — same exception.
3. `BEFORE TRUNCATE FOR EACH STATEMENT` — same exception.

Rows cannot be modified or deleted after insert. The only write operation allowed is `INSERT`.

### 2.2 `audit_pii_details` table

Stores PII separately from financial facts. Can be redacted without touching `financial_audit_entries`.

| Column | Type | Purpose |
|---|---|---|
| `id` | `bigserial PK` | Row identity |
| `audit_entry_id` | `bigint NOT NULL REFERENCES financial_audit_entries(id) ON DELETE RESTRICT` | Link to the financial audit row |
| `subject_type` | `varchar(128) NOT NULL` | Model class of the PII subject |
| `subject_id` | `bigint NOT NULL` | Subject's integer id |
| `pii_key` | `varchar(64) NOT NULL` | PII field name (e.g. `email`, `phone`) |
| `pii_value_encrypted` | `text NOT NULL` | Encrypted value (encryption scheme: PROPOSED, Q10) |
| `redacted_at` | `timestamptz NULL` | Set when redacted |
| `redacted_by` | `bigint NULL` | User id who performed the redaction |

UNIQUE constraint on `(audit_entry_id, subject_type, subject_id, pii_key)`.

### 2.3 `audit_checkpoints` table (PROPOSED — Q11 deferred)

Design stub only. Holds external signed checkpoint evidence once Q11 is resolved by the security lead. Schema in `.agents/tasks/fintech-m00/m03-design.md §B.4`.

### 2.4 Stream partitioning

The hash chain is partitioned into streams to avoid a global serialisation bottleneck.

| Stream ID pattern | Covers |
|---|---|
| `withdraw:YYYY-MM` | WithdrawRequest transitions |
| `deposit:YYYY-MM` | DepositRequest transitions |
| `ledger:YYYY-MM` | LedgerAuditWriter events |
| `wallet:{wallet_id}:YYYY-MM` | Wallet balance movements, freeze/unfreeze, adjust: one stream per wallet (Phase 2B-3 review R1; `WalletLedgerService::auditStreamId()`) |
| `config:YYYY-MM` | Currency, network, asset-network, permission config |
| `permission:YYYY-MM` | Role and permission changes, admin lifecycle |
| `exchange:YYYY-MM` | Non-guest ExchangeRequest transitions |

Monthly rotation bounds chain length for practical verification. Streams are coarse-grained; a single stream never has more than a few concurrent writers.

### 2.5 Sequence allocation

Per-stream sequences are allocated inside a DB transaction using a PostgreSQL transaction-scoped advisory lock:

```sql
SELECT pg_advisory_xact_lock(hashtext('fae_stream:' || :stream_id));
SELECT COALESCE(MAX(sequence), 0) + 1 AS next_seq
FROM financial_audit_entries WHERE stream_id = :stream_id;
```

The lock is released at transaction commit or rollback. Two concurrent writers for the same stream queue on the lock.

Deadlock risk is NOT eliminated (corrected in Phase 2B-3 review R1; an earlier version of this paragraph said it was). The writer is called inside the caller's transaction, usually after the caller has already locked rows, and the advisory lock is held until the outermost transaction commits. A transaction that takes a stream lock and then waits for a row lock, while another transaction holds that row and waits for the same stream, deadlocks. PostgreSQL aborts one side (SQLSTATE 40P01). With fail-closed audit, a deadlock raised inside the writer is reported as `AUDIT_UNAVAILABLE` (503) and nothing changes. Rules that keep this from happening:

- Key a stream by the entity whose row lock the writer already holds. Wallet audit rows use `wallet:{wallet_id}:YYYY-MM`, so the advisory lock follows the wallet row lock and adds no new ordering. The earlier month-wide `wallet:YYYY-MM` stream deadlocked a multi-wallet transaction with an adjust of its second wallet; `tests/Feature/Ledger/Concurrency/AuditStreamLockOrderTest.php` reproduces the 40P01 on the old key and passes on the new one.
- Two streams in one transaction must be taken in the order listed in section 11.6.
- Month-wide streams written inside multi-row transactions remain a risk (section 11.6).

---

## 3. Hash-chain strategy

### 3.1 Canonical serialisation

The entry hash covers all schema fields except `entry_hash` itself, with keys sorted lexicographically and all scalar values cast to strings (`null` → `"null"`, `true` → `"true"`, etc.). The `id` field uses the placeholder `"0"` during insert (the real id is not known until after `RETURNING id`). The `AuditVerify` command uses the same `id=0` convention when recomputing hashes.

```
entry_hash = lowercase_hex(sha256(utf8_bytes(canonical_json)))
prev_hash  = entry_hash of the previous entry, or str_repeat('0', 64) for sequence=1
```

### 3.2 Trust limitation — DBA bypass

**Hash chaining does NOT prevent a privileged DBA from rewriting history.** A PostgreSQL superuser can:
1. Set `session_replication_role = replica` (or `DISABLE TRIGGER ALL`).
2. Delete and re-insert rows.
3. Recompute all hashes.

The chain detects accidental corruption and software bugs, not deliberate superuser tampering. This is the same superuser-bypass gap acknowledged for `ledger_postings` immutability.

**Production mitigation (Q11 — PROPOSED):** A daily signing job reads the latest `entry_hash` per stream, signs it with an independent private key, and writes the signed digest to a write-once external store (options: external timestamping authority, S3 Object Lock, Glacier, Merkle-tree notarisation service). The `audit_checkpoints` table is the evidence record. Implementation is deferred until Q11 is resolved.

### 3.3 Chain verification command

```
php artisan fintech:audit-verify --stream=<stream_id>
```

Exit code 0 on clean data, 1 on any chain break. Output is JSON. The command is read-only; it never writes. See `app/Console/Commands/AuditVerify.php`.

Options (verified in Phase 2B-3): `--stream` (required), `--from`, `--to`, `--report-path`. There is **no** `--all-streams` option; the schedule below is a PROPOSAL that needs one entry per stream (or a new option, not built).

Scheduled daily (PROPOSED, production only, one line per stream id):
```php
Schedule::command('fintech:audit-verify --stream=withdraw:'.now()->format('Y-m'))
    ->daily()
    ->onFailure(fn() => OperatorAlert::raise('audit-chain-break'));
```

---

## 4. PII separation model

### 4.1 Principle

`financial_audit_entries` contains **no PII fields**. All attribution is by integer id only (`actor_id bigint`). `before_state` and `after_state` JSONB are allow-listed by the observer before writing — names, email addresses, phone numbers, physical addresses and free-text notes are excluded at the writer level.

### 4.2 Redaction workflow

`FinancialAuditRedactionService::redact(int $entryId, string $reason, int $redactedBy)`:

1. Load all `audit_pii_details` rows for `audit_entry_id = $entryId` with `redacted_at IS NULL`.
2. Set `pii_value_encrypted = '[REDACTED]'`, `redacted_at = now()`, `redacted_by = $redactedBy`.
3. Write a `financial_audit_entries` row in stream `config:YYYY-MM` recording `action = 'audit_pii_redacted'`.
4. The original `financial_audit_entries` row is **never modified**.

A GDPR or similar data-subject erasure request triggers redaction of `audit_pii_details` rows for that subject. It never deletes any `financial_audit_entries` row. Financial audit entries are immutable for the full retention period.

### 4.3 Encryption key scheme (PROPOSED — Q10 blocked)

Default proposal: Laravel's `encrypt()` / `decrypt()` using `APP_KEY`. Production activation requires a dedicated audit-encryption key separate from the application key. Counsel decision required (Q10).

---

## 5. Retention policy

| Config key | PROPOSED default | Legal decision required |
|---|---|---|
| `fintech.audit.retention_days` | 2555 (7 years) | Q10 — counsel per jurisdiction |
| `fintech.audit.pii_retention_days` | 365 (1 year) | Q10 — counsel per jurisdiction |

**IMPORTANT:** These are PROPOSED defaults. The actual retention period requires legal/owner review (Q10) before production activation. Ordinary profile deletion requests **MUST NOT** delete `financial_audit_entries` rows; only `audit_pii_details` rows are redacted.

---

## 6. Observer / listener map

Each event is captured in both `activity_log` (Spatie — existing, not removed) and `financial_audit_entries` (new). The observers run alongside the Spatie log, never replacing it.

Actual writers, verified against the code in Phase 2B-3 (the earlier version of this table listed `wallet.*` actions that did not exist; they exist now). Observers and listeners are registered in `App\Providers\AuditServiceProvider::boot()`.

| Writer | Trigger | Action strings | Stream |
|---|---|---|---|
| `WithdrawRequestAuditObserver` | `WithdrawRequest::created` (Phase 2B-3) and `::updated` (status changed) | `withdrawal.submitted` (stream `withdraw-submit:YYYY-MM`, see 11.6), `withdrawal.approved`, `withdrawal.rejected`, `withdrawal.processing`, `withdrawal.completed` | `withdraw:YYYY-MM` |
| `DepositRequestAuditObserver` | `DepositRequest::updated` (status changed) | `deposit.confirmed`, `deposit.rejected` | `deposit:YYYY-MM` |
| `ExchangeRateAuditObserver` | `Currency::updated` (rate changed) | `exchange_rate.updated`, `exchange_rate.created` | `config:YYYY-MM` |
| `AssetConfigAuditObserver` | `Currency`, `Network`, `AssetNetwork` CRUD | `currency.*`, `network.*`, `asset_network.*` | `config:YYYY-MM` |
| `RoleChangeAuditListener` | Spatie `RoleAttached/Detached`, `PermissionAttached/Detached` (the permission handlers are Phase 2B-3) | `permission.role_assigned`, `permission.role_revoked`, `permission.granted`, `permission.revoked` | `permission:YYYY-MM` |
| `WalletLedgerService::record()` (Phase 2B-3) | every `wallets.balance` movement | `wallet.credited`, `wallet.debited` | `wallet:{wallet_id}:YYYY-MM` |
| `WalletLedgerService::freeze/unfreeze` (Phase 2B-3) | admin freeze / unfreeze | `wallet.frozen`, `wallet.unfrozen` | `wallet:{wallet_id}:YYYY-MM` |
| `Api\Admin\WalletController::adjust` (Phase 2B-3) | admin manual adjustment | `wallet.adjusted` (plus the `wallet.credited/debited` row of the movement) | `wallet:{wallet_id}:YYYY-MM` |
| `HoldService` | hold lifecycle | `hold.reserved`, `hold.settled`, `hold.partially_settled`, `hold.settled_reconciled`, `hold.released`, `hold.expired` | `default:YYYY-MM` |
| `ManualHoldReleaseService` | checker executes a manual release | `wallet_hold.manual_release` | `wallet-hold-release:YYYY-MM` |
| `RepairWithdrawalHold` | checker executes a repair | `hold.repair.settled_with_debit`, `hold.repair.reconciled`, `hold.repair.case_created` | `wallet-hold-repair:YYYY-MM` |
| `ApprovalRequestService` | maker-checker | `approval_request.submitted/approved/rejected/escalated/emergency_override/expired` | `governance:YYYY-MM` |
| `Admin\ReconciliationController::updateCaseStatus` (Phase 2B-3) | FE-M08 case status change | `reconciliation_case.status_changed` | `reconciliation:YYYY-MM` |
| `LedgerAuditWriter` | `LedgerPostingService` post/reverse/correct, period close | `ledger.journal.*` | `ledger:YYYY-MM` |

**Guest Exchange guard:** the withdrawal and deposit observers skip rows where `user_id IS NULL`. No guest code writes to `financial_audit_entries`; guest review decisions have their own chain (`guest_review_audit_entries`, not changed).

---

## 7. Read-only admin API

**Route:** `GET /api/admin/audit-log`  
**Controller:** `App\Http\Controllers\Api\Admin\FinancialAuditLogController`  
**Middleware:** `auth:sanctum`, `admin`, `throttle:admin`  
**Permission stub:** `can:view-audit-log` (seeded, not enforced until M09a)

**Filters (all optional):** `entity_type`, `entity_id`, `actor_id`, `action`, `date_from`, `date_to`, `correlation_id`, `stream_id`, `per_page` (1–100, default 50), `page`.

**Response:** Paginated JSON. Amounts in `before_state`/`after_state` are decimal strings (never floats). No modification endpoints exist — the route group is `GET` only.

---

## 8. `FinancialAuditWriter` — key design notes

The writer (`app/Domain/Audit/FinancialAuditWriter.php`) is the **only** write path to `financial_audit_entries`. Key properties:

- **Flag-gated:** When `config('fintech.audit.enabled')` is `false`, the writer logs a debug message and returns `0` without writing. This allows observers to be registered without side effects in production until the flag is turned on.
- **Fail-closed (Phase 2B-3):** with the flag on, ANY write failure (SQL error, lock failure, constraint) is wrapped into `App\Exceptions\Fintech\AuditUnavailableException` (code `AUDIT_UNAVAILABLE`), a PII-free `Log::critical('fintech.audit.unavailable action=<action>')` line is emitted, and the exception propagates. It never retries or continues (a failed PostgreSQL statement aborts the transaction).
- **PostgreSQL-only:** with the flag on, a non-pgsql connection throws `AuditUnavailableException` (it used to return `0` silently, which was fail-open). The `financial_audit_entries` immutability triggers are PostgreSQL-specific.
- **Transaction-aware:** Joins the caller's existing DB transaction if one is active; opens its own otherwise.
- **Advisory lock:** Acquires a transaction-scoped advisory lock per stream before allocating the next sequence number.
- **No Eloquent model:** Inserts via raw `DB::selectOne` with `RETURNING id` to avoid observer loops.
- **Canonical hash:** Uses `computeHash(array $fields): string` (public — used by `AuditVerify` command for recomputation).

---

## 9. Production-activation requirements

All gates must be cleared before `fintech.audit.enabled` is set to `true` in any environment with real financial data.

| Gate | Description | Owner / approver | Status |
|---|---|---|---|
| G-M03-1 | Owner written approval of FE-M03 shadow build | Project owner | CLEARED — "FE-M03 complete it man" (workflow message 7) |
| G-M03-2 | Q10 resolved: retention period, erasure law, encryption key scheme | Owner + counsel | OPEN |
| G-M03-3 | Observers registered in `AppServiceProvider::boot()` | Engineering lead | PENDING — shadow build only |
| G-M03-4 | Q11 resolved: external checkpoint implementation or explicit deferral | Security lead + owner | OPEN (design stub exists) |
| G-M03-5 | Q13 resolved: existing `activity_log` scrub approved | Owner + counsel | OPEN |
| G-M03-6 | `fintech.governance.enforce = true` and `fintech.governance.signed_off = true` (M09a gate) | Owner | BLOCKED — M09a not built |
| G-M03-7 | Guest Exchange regression green in staging | QA | PENDING |
| G-M03-8 | Full route-coverage test suite green (all admin money routes) | Engineering lead | PARTIAL — 3 routes covered |
| G-M03-9 | Privacy counsel sign-off on `audit_pii_details` column design and encryption key choice | Counsel | OPEN |

---

## 10. Known gaps and NEEDS_VERIFICATION items

| Item | Status | Note |
|---|---|---|
| Observers registered in `AppServiceProvider::boot()` | NEEDS_VERIFICATION | Currently registered manually in tests only |
| `request_id` / `correlation_id` from HTTP middleware | NEEDS_VERIFICATION | No `RequestId` middleware verified as wired |
| `AssetConfigAuditObserver` registered for Network and AssetNetwork models | NEEDS_VERIFICATION | Only Currency was verified with existing Spatie activitylog |
| Spatie permission events (exact event class names for installed version) | NEEDS_VERIFICATION | `RoleChangeAuditListener` may need adjustment |
| `ActivityLogController` masking of `attribute_changes` key | NEEDS_VERIFICATION | H8 masking must recurse into `attribute_changes` |
| Scheduled `activity_log` prune (`clean_after_days=365`, no job found) | NEEDS_VERIFICATION | No scheduled prune confirmed |
| `fintech.governance.enforce` / `signed_off` keys | IMPLEMENTED | Explicitly defined in `config/fintech.php` |
| Q10 encryption key scheme for `pii_value_encrypted` | OPEN | PROPOSED default: `APP_KEY`; dedicated audit key recommended for production |
| External checkpoint table (`audit_checkpoints`) | DESIGN STUB | Migration exists; implementation deferred (Q11) |

---

## 11. Phase 2B-3 (O6): fail-closed financial audit

Owner decision O6: "Enable FINTECH_AUDIT_ENABLED=true and verify all required financial actions are audited before production activation. Audit failures must not silently permit unaudited financial operations." This section is the engineering side. The flag itself stays off in every `.env` and config default; enabling it is an owner action (11.5).

### 11.1 Fail-closed rule

For every REQUIRED financial action, while `fintech.audit.enabled` is true:

1. the audit row is written inside the same database transaction as the financial effect;
2. any audit write failure aborts the operation: `AuditUnavailableException` propagates, the transaction rolls back, no financial effect remains;
3. an HTTP caller receives **503** `{"code": "AUDIT_UNAVAILABLE"}` (`bootstrap/app.php`); a CLI caller exits 1;
4. one PII-free `Log::critical('fintech.audit.unavailable action=<action>')` line is written (alert hook).

Bulk withdrawal actions stop at the first `AUDIT_UNAVAILABLE` item: that item rolled back, the remaining ids are reported `skipped` with the same code, earlier committed items stay. HTTP 503 if nothing succeeded, else 200 with `partial_failure: true` and `code: AUDIT_UNAVAILABLE`. `fintech:expire-holds` stops and exits 1 (`OUTCOME: FAILED`). With audit off nothing of this applies: no row is written and behavior is identical to before.

### 11.2 Coverage matrix (after Phase 2B-3)

"In txn" = written inside the transaction of the financial effect. Before/after evidence: `.agents/tasks/fintech-m00/phase2b3-audit-coverage-matrix.md` (state at base `8ada553`). Tests: `tests/Feature/Phase2b3/AuditCoverageTest.php` (group `phase2b3-audit`).

| # | Required action | Writer | Audited | In txn | Failure behavior now | Test (coverage / fail-closed) |
|---|---|---|---|---|---|---|
| 1 | every `wallets.balance` credit/debit | `WalletLedgerService::record()` | yes `wallet.credited/debited` | yes | thrown, rolled back | adjust, submit/approve, reject refund / `*_fails_closed` |
| 2 | admin wallet adjust | `Api\Admin\WalletController::adjust` | yes `wallet.adjusted` (+ row 1) | yes (one `DB::transaction`) | 503 | `test_admin_adjust_*` / `test_adjust_fails_closed` |
| 3 | freeze / unfreeze | `WalletLedgerService::freeze/unfreeze` | yes `wallet.frozen/unfrozen` | yes (row lock) | 503 | `test_freeze_and_unfreeze_*` / `test_freeze_fails_closed` |
| 4 | withdrawal submit | `WithdrawRequestAuditObserver::created` | yes `withdrawal.submitted` | yes | 503 (withdrawal, outbox, hold roll back) | `test_withdrawal_submit_*` / `test_submit_fails_closed_*` |
| 5-8 | approve / reject / mark-processing / complete | observer `updated` | yes | yes | 503; bulk stops (11.1) | `test_withdrawal_*`, `test_reject_with_refund_*` / approve, reject, processing, bulk tests |
| 9-12 | hold reserve / settle / release / expire | `HoldService` | yes | yes | 503; expire command exits 1 | `test_hold_*` / approve, reject, submit, `test_expire_holds_stops_*` |
| 13-16 | manual release, hold repair (maker files, checker executes) | `ApprovalRequestService`, `ManualHoldReleaseService`, `RepairWithdrawalHold` | yes | yes (the maker's filing is now one transaction too) | 503, request stays PENDING | `test_manual_release_and_repair_*` |
| 18, 22 | approval request submit / approve / reject / escalate / emergency override / expire | `ApprovalRequestService` (each in `DB::transaction`, row locked) | yes | yes (was NOT before: fail-open by ordering) | 503 | `test_approval_request_lifecycle_*` / `test_generic_approval_decision_fails_closed_*` |
| 19-20 | ledger posting / reversal / correction / period close | `LedgerPostingService`, `AccountingPeriodService` | yes | yes | thrown (now `AuditUnavailableException`) | existing ledger tests (no HTTP endpoint) |
| 23 | role assign / revoke | `RoleChangeAuditListener` | yes | yes (controllers wrap in `DB::transaction`) | 503 | `test_permission_changes_*` |
| 24 | direct permission grant / revoke | `RoleChangeAuditListener::handlePermissionAttached/Detached` | yes `permission.granted/revoked` (new) | yes | 503 | same |
| 25 | FE-M08 reconciliation case status | `Admin\ReconciliationController::updateCaseStatus` | yes `reconciliation_case.status_changed` (new) | yes (row lock) | 503 | `test_reconciliation_case_status_*` / `test_permission_changes_and_case_status_fail_closed` |
| 26 | legacy order reconciliation cases | `ReconciliationCasesController` (orders domain) | no | n/a | unchanged | inventory only (orders protected) |
| 28 | deposit confirm / reject | `DepositRequestAuditObserver` | yes | yes | thrown | deposits protected: not changed; the deposit credit also gets row 1 while audit is on |
| 29 | guest manual review decisions | `GuestReviewAuditWriter` (own chain) | yes (own chain) | yes | unchanged | guest protected: read-only inventory |

Correlation id: `AuditContext::correlationId()` (X-Correlation-ID, else the request id from the `RequestId` middleware, else one UUID per request/process). Hold rows keep their own per-operation id. Not changed: `DepositRequestAuditObserver` (deposit area) still takes the raw header.

PII: new payloads contain ids, statuses, decimal-string amounts and reference ids only. The adjust `note` is never copied. Tests assert that the owner's email and name do not appear in the payloads.

Non-financial swallowed writes left as they are (they guard no money): guest review rejected-attempt audit, `PermissionHistoryHealth::warnIfBroken`, the repair severity classifier fallback, the legacy journal bridge in `WalletLedgerService::emitJournalEntry` (ledger not authoritative, O5), Spatie `activity()` calls, audit-log read endpoints.

### 11.3 AUDIT_REQUIRED gate

Config `fintech.audit.required_for_activation` (`FINTECH_AUDIT_REQUIRED_FOR_ACTIVATION`, default **true**). When it is true, audit is off and any activation flag is on (`fintech.wallet.withdrawal_holds.enabled`, `fintech.wallet.holds_enabled`, `fintech.governance.enforce`), the hold paths (`HoldService`, reserving submit, manual release, repair) and governance paths (enforce branches, `governed.can`, maker-checker service) refuse with **503 `AUDIT_REQUIRED`** before any write, and `Log::critical('fintech.audit.required_refused path=<path>')` is written once per process. With every activation flag off (today) nothing changes.

Consequence for operations: while a holds flag is on and audit is off, approve, reject and release of hold-backed withdrawals refuse too, so the drain itself needs audit on (or the flag off again). Legacy (non-hold) approvals do not touch HoldService and are not refused by the holds flags.

Commands: `fintech:withdrawal-holds-rollback-check`, `fintech:migration-rollback-preflight` and `fintech:wallet-integrity-check` print `AUDIT_REQUIRED gate: PASSED | FAILED | NOT_APPLICABLE | DISABLED`. FAILED makes the command's overall outcome FAILED (exit 1). NOT_APPLICABLE (no activation flag on; the "skipped" case of the COMMAND_OUTCOMES convention for this sub-check, not spelled SKIPPED because that word is reserved for a command's overall outcome) does not change the exit. DISABLED (`required_for_activation=false` while an activation flag is on and audit is off) makes `withdrawal-holds-rollback-check` and `migration-rollback-preflight` FAILED (exit 1) since review R2 (owner-delegated decision A); `wallet-integrity-check` prints it and keeps its exit. The runtime refusal stays switchable. `fintech:withdrawal-holds-status` prints the same line and keeps exit 0. Details: `COMMAND_OUTCOMES.md`, section "AUDIT_REQUIRED gate sub-check".

Test default: `tests/TestCase.php` and the three hold/ledger test workers set `required_for_activation=false` so the older suites, which turn hold flags on without audit, keep their characterization. Every Phase 2B-3 gate test sets it to true. The production default stays true.

### 11.4 Audit-on verification run (this workflow)

Process env override only (no `.env` edit): `docker exec -e FINTECH_AUDIT_ENABLED=true payment-exchange-app php artisan test ...`. Probe: under `APP_ENV=testing`, tinker printed `fintech.audit.enabled=true` with the override and `false` without it. Limit: tests that set `fintech.audit.enabled` explicitly through `config()` keep their own value.

| Run | Result | Evidence |
|---|---|---|
| groups `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval`, `phase2b3-audit`, `phase2b3-governance` (final code) | 302 passed (2751 assertions) | `phase2b3-runs/step2-audit-on-groups.txt` (an earlier overlapping attempt is kept as `...-INVALID-overlapping.txt`, see `step2-run-incident-note.md`) |
| `tests/Feature/Governance`, `Audit`, `Fintech`, `Hotfix`, first run | 9 failed, 355 passed: all 9 were one data-provider test (`ReconciliationCaseStatusTransitionTest::test_same_status_patch_is_idempotent_noop`) whose admin fixture was created inside the measured window and now writes a `permission.granted` row. Not a fail-closed defect; the fixture was moved before the count (test-only change). Rerun of that file: 67 passed with audit on, 67 passed with audit off | `step2-audit-on-dirs-first.txt`, `step2-audit-on-reconciliation-rerun.txt`, `step2-reconciliation-transition-audit-off.txt` |
| same directories, final code | 364 passed (2818 assertions). One earlier attempt was lost to a Docker engine restart and is not counted (`step2-audit-on-dirs-LOST-engine-restart.txt`) | `step2-audit-on-dirs.txt` |
| Review iteration 2, after R1 and R2 (HEAD `5899fd5`): the four `phase2b3-*` groups + `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` | 327 passed (3006 assertions) | `phase2b3-runs/iter2-final-audit-on-groups.txt` |
| Review iteration 2, after R1: `tests/Feature/{Governance,Audit,Fintech,Hotfix}` | 364 passed (2818 assertions) | `phase2b3-runs/iter2-audit-on-dirs.txt` |
| Review iteration 2 (HEAD `5899fd5`): `tests/Feature/Ledger/Concurrency` by path, real parallel processes, the workers inherit the override | 53 passed (1074 assertions), including `AuditStreamLockOrderTest` | `phase2b3-runs/iter2-final-concurrency-dir-audit-on.txt` |

### 11.5 OWNER ACTION: enable audit

Not done by engineering. When the owner decides (before any activation, after the gates in section 9 and the Phase 2 activation gates):

1. Add this exact line to the environment of the target deployment:

   ```
   FINTECH_AUDIT_ENABLED=true
   ```

2. Reload configuration (`php artisan config:clear` or redeploy), then verify:

   ```
   php artisan tinker --execute="echo var_export(config('fintech.audit.enabled'), true);"   # must print true
   php artisan fintech:audit-verify --stream=withdraw:YYYY-MM                              # one call per stream id; exit 0 = chain intact
   ```

   Streams in use: `withdraw:`, `withdraw-submit:`, `deposit:`, `wallet:{wallet_id}:` (one stream per wallet), `governance:`, `permission:`, `reconciliation:`, `wallet-hold-release:`, `wallet-hold-repair:`, `ledger:`, `config:`, `default:` (hold lifecycle), each suffixed `YYYY-MM`.

3. Expect: every money action now writes rows; an audit store outage now returns 503 `AUDIT_UNAVAILABLE` instead of completing the money action. Monitor `fintech.audit.unavailable` log lines.

### 11.6 Known limits and findings

- `withdrawal.processing/completed` rows store `transaction_hash` in `related_transaction_id varchar(64)`. A longer hash makes the insert fail, so with audit on mark-processing/complete return 503 for such hashes and change nothing. Pre-existing; not changed (truncation would lose data). Owner/engineering decision: widen the column or store a hash.
- With audit on, every `WalletLedgerService::record()` call (deposits, registered-user exchange, referral credits included) writes one more row and takes the advisory lock of that wallet's stream `wallet:{wallet_id}:YYYY-MM` until its transaction commits. Movements of the same wallet already serialize on its row lock, so this adds no wait across wallets. (Review R1: the first 2B-3 version used one month-wide `wallet:YYYY-MM` stream, taken after the wallet row lock. It serialized every wallet movement of the month and deadlocked with multi-wallet transactions such as `DepositRequestController::bulkAction` and the exchange buy completion, which locks `toWallet` then `fromWallet`. Evidence: `.agents/tasks/fintech-m00/phase2b3-runs/iter2-r1-lock-order-BEFORE-fix.txt` shows the 40P01 and `...-AFTER-fix.txt` the pass.) Other streams stay month-wide (pre-existing design) and serialize their writers.
- Audit-on real-process run: `tests/Feature/Ledger/Concurrency` with `FINTECH_AUDIT_ENABLED=true` (review iteration 2: 53 passed, `iter2-final-concurrency-dir-audit-on.txt`; section 11.4). Throughput under production load is still not measured.
- Stream lock order. The writer's advisory lock is held until commit, so two transactions that take two streams in opposite order can deadlock (PostgreSQL aborts one; with fail-closed that caller gets 503 and nothing changes). Orders in use: approve `wallet:{id} -> default -> withdraw`; reject `default -> withdraw` or `wallet:{id} -> withdraw`; manual release `governance -> default -> wallet-hold-release`; repair `governance -> wallet:{id} -> default -> wallet-hold-repair`; submit `withdraw-submit -> default`. `withdrawal.submitted` has its own stream for exactly this reason. Any new audit writer must respect this order or use its own stream.
- Remaining advisory-after-row-lock paths (documented, not changed):
  - `deposit:YYYY-MM` is month-wide. `DepositRequestController::bulkAction` writes it after each item's wallet credit inside one transaction over several wallets. A single deposit confirm that already holds the next wallet's row lock then waits for `deposit:`: the same cycle shape as R1. The stream predates Phase 2B-3 (m03) and the deposit area is protected, so it is left as it is. PostgreSQL aborts one side; nothing is written by the aborted side.
  - `hashtext()` maps stream ids to 32-bit keys, so two different streams can share an advisory key and serialize (and in rare cases form a cycle).
- Deadlock classification (open owner decision): a 40P01 or 55P03 raised inside `FinancialAuditWriter::write()` is reported as `AUDIT_UNAVAILABLE` (503, critical `fintech.audit.unavailable`, bulk audit-stop), although the audit store is healthy. Mapping these SQLSTATEs to a retryable conflict (for example 409) would change the HTTP contract, so it is not implemented. With per-wallet streams it can only come from the remaining paths above.
- `fintech:audit-verify` has no all-streams option (section 3.3).
- Release-candidate evidence must be regenerated from one committed image on staging/CI; this run used the local image built from the working-tree `Dockerfile` (uncommitted owner change).
