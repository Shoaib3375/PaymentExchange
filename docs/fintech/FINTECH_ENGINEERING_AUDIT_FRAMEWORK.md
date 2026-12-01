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
| `wallet:YYYY-MM` | Wallet freeze/unfreeze/adjust |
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

The lock is released at transaction commit or rollback. Two concurrent writers for the same stream queue on the lock. Deadlock risk is eliminated because the advisory lock is always acquired before any row-level lock, and multiple streams are always locked in consistent name order.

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

Scheduled daily (PROPOSED, production only):
```php
Schedule::command('fintech:audit-verify --all-streams')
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

| Class | Model / event | Action strings | Stream |
|---|---|---|---|
| `WithdrawRequestAuditObserver` | `WithdrawRequest::updated` (status changed) | `withdrawal.approved`, `withdrawal.rejected`, `withdrawal.processing`, `withdrawal.completed` | `withdraw:YYYY-MM` |
| `DepositRequestAuditObserver` | `DepositRequest::updated` (status changed) | `deposit.confirmed`, `deposit.rejected` | `deposit:YYYY-MM` |
| `ExchangeRateAuditObserver` | `Currency::updated` (rate changed) | `exchange_rate.updated`, `exchange_rate.created` | `config:YYYY-MM` |
| `AssetConfigAuditObserver` | `Currency`, `Network`, `AssetNetwork` CRUD | `currency.*`, `network.*`, `asset_network.*` | `config:YYYY-MM` |
| `RoleChangeAuditListener` | Spatie role/permission events | `permission.role_assigned`, `permission.role_revoked`, `permission.granted`, `permission.revoked` | `permission:YYYY-MM` |
| `LedgerAuditWriter` extension | `LedgerPostingService` events | `ledger.journal.posted`, `ledger.journal.reversed`, `ledger.journal.corrected` | `ledger:YYYY-MM` |
| `WalletController` (inline) | Wallet freeze/unfreeze/adjust | `wallet.frozen`, `wallet.unfrozen`, `wallet.adjusted` | `wallet:YYYY-MM` |

**Guest Exchange guard:** All observers skip rows where `user_id IS NULL`. Guest Exchange orders are never written to `financial_audit_entries`.

**Production-wiring status (NEEDS_VERIFICATION):** Observers are registered manually in tests. Production registration in `AppServiceProvider::boot()` is deferred until gate G-M03-3 (flag `fintech.audit.enabled = true`, governance cleared).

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
- **PostgreSQL-only:** Returns `0` silently on non-pgsql connections. The `financial_audit_entries` immutability triggers are PostgreSQL-specific.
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

*Document version: FE-M03 shadow build. Next revision: after production-activation gates cleared.*
