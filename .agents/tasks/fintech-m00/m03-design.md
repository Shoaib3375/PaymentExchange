# FE-M03: Complete Financial Audit Trail — Design Document

Status: DESIGN ONLY. Shadow build. `fintech.audit.enabled` defaults OFF.
No code, migration, test or config change until the owner approves this document.
No FE-M04 work is started here.

Companion: `m03-baseline.md` (gate result, inventory, baseline counts).
Roadmap reference: `FINTECH_IMPLEMENTATION_ROADMAP.md` section FE-M03.

---

## A. Schema: `financial_audit_entries`

### A.1 Table definition

```sql
CREATE TABLE financial_audit_entries (
    id               bigserial            PRIMARY KEY,

    -- Hash-chain partitioning
    stream_id        varchar(64)          NOT NULL,
    sequence         bigint               NOT NULL,
    prev_hash        char(64)             NOT NULL,  -- '0000...0' (64 zeros) for stream-first entry
    entry_hash       char(64)             NOT NULL,  -- SHA-256 of canonical serialisation (see B)

    -- Attribution
    actor_id         bigint               NULL,
    actor_type       varchar(64)          NULL,      -- e.g. 'App\Models\User', 'System', 'AGIO-read-only'

    -- Action and subject
    action           varchar(128)         NOT NULL,
    entity_type      varchar(128)         NOT NULL,
    entity_id        varchar(64)          NOT NULL,

    -- State snapshot
    before_state     jsonb                NULL,
    after_state      jsonb                NULL,

    -- Causality
    reason           text                 NULL,
    source_ip        varchar(45)          NULL,      -- IPv4 or IPv6
    request_id       varchar(64)          NULL,
    correlation_id   varchar(64)          NULL,
    related_transaction_id varchar(64)    NULL,
    approval_reference     varchar(128)   NULL,

    created_at       timestamptz          NOT NULL DEFAULT now(),

    CONSTRAINT uq_financial_audit_stream_seq UNIQUE (stream_id, sequence)
);
```

### A.2 Immutability constraints

Three layers, applied by the migration:

1. **DB trigger — block UPDATE:** A `BEFORE UPDATE` row-level trigger on `financial_audit_entries` raises `SQLSTATE P0001` with message `'financial_audit_entries rows are immutable'`. It fires for every UPDATE regardless of which columns are changed.

2. **DB trigger — block DELETE:** A `BEFORE DELETE` row-level trigger on `financial_audit_entries` raises the same exception. No row may be hard-deleted; only `audit_pii_details` rows are redacted.

3. **DB trigger — block TRUNCATE:** A `BEFORE TRUNCATE` statement-level trigger on `financial_audit_entries` raises the same exception. This is the gap identified in review-m02.md finding #3 (applied here from the outset, not a retrofit).

The triggers are bypassed by `session_replication_role = replica`, which is acceptable for the test-teardown pattern documented in `ConcurrencyTest` — that pattern is acknowledged and documented. No production code sets `session_replication_role`.

### A.3 Indexes

```sql
-- Primary lookup: by entity
CREATE INDEX idx_fae_entity ON financial_audit_entries (entity_type, entity_id, created_at DESC);

-- Correlation join: links to outbox events, ledger journals, order events
CREATE INDEX idx_fae_correlation ON financial_audit_entries (correlation_id) WHERE correlation_id IS NOT NULL;

-- Actor audit
CREATE INDEX idx_fae_actor ON financial_audit_entries (actor_id, created_at DESC) WHERE actor_id IS NOT NULL;

-- Stream verification (sequential scan per stream, ordered)
CREATE INDEX idx_fae_stream_seq ON financial_audit_entries (stream_id, sequence ASC);

-- Time-range queries
CREATE INDEX idx_fae_created ON financial_audit_entries (created_at DESC);

-- Action filter
CREATE INDEX idx_fae_action ON financial_audit_entries (action, created_at DESC);
```

### A.4 Stream-ID convention

Stream IDs partition the hash chain to avoid a single global serialisation bottleneck. Each stream is a logical write path that can tolerate sequential appends at a moderate rate without locking every other writer.

| Stream ID pattern | Covers | Approximate write rate |
|---|---|---|
| `ledger:YYYY-MM` | All `LedgerAuditWriter` events (posted, reversed, corrected) | Low to medium |
| `deposit:YYYY-MM` | DepositRequest lifecycle transitions | Low |
| `withdraw:YYYY-MM` | WithdrawRequest lifecycle transitions | Low |
| `wallet:YYYY-MM` | Wallet freeze/unfreeze/adjust | Very low |
| `config:YYYY-MM` | Currency, network, asset-network, provider config changes | Very low |
| `permission:YYYY-MM` | Role assignment, permission changes, admin creation | Very low |
| `exchange:YYYY-MM` | ExchangeRequest transitions (spatie-only today; `financial_audit_entries` added in M03 for the non-guest side only; guest path is read-only per INV-GUEST-1) | Low |

**Rationale for per-stream design:** A single global sequence would require every writer to acquire a table-level sequence lock, serialising all concurrent audit writes. Per-stream sequences confine contention to writers of the same stream. Streams are coarse enough (one per entity class per month) that a single stream never has more than a few concurrent writers. The monthly rotation bounds chain length for practical verification.

### A.5 Sequence allocation

Sequence numbers within a stream are allocated using a **per-stream advisory lock combined with a `SELECT MAX(sequence) + 1` under a row-lock on the stream's latest entry**, executed inside the same business transaction as the audit write. The alternative of a PostgreSQL named sequence (`CREATE SEQUENCE financial_audit_entries_stream_seq_<stream_id>`) was considered but rejected because stream IDs include variable suffixes (`YYYY-MM`), which would require dynamic sequence creation per month — a DDL operation that cannot run inside a user transaction.

**Chosen approach:** 
```sql
-- Inside the business transaction, after acquiring a stream advisory lock:
SELECT pg_advisory_xact_lock(hashtext('fae_stream:' || :stream_id));
SELECT COALESCE(MAX(sequence), 0) + 1 AS next_seq
FROM financial_audit_entries
WHERE stream_id = :stream_id;
-- Use the returned next_seq for this entry's sequence value.
```

The advisory lock is transaction-scoped (`pg_advisory_xact_lock`, not session-level), so it is released when the business transaction commits or rolls back. Two concurrent writers for the same stream will queue on the lock. Deadlock risk is eliminated because: (a) the advisory lock is always acquired before any row-level lock; (b) the calling code acquires advisory locks in a consistent stream-name order when multiple streams are written in one transaction.

---

## B. Hash-Chain Strategy

### B.1 Canonical serialisation

The canonical form is deterministic JSON with the following rules:

1. All object keys are sorted lexicographically (UTF-8 byte order, ascending).
2. All values are serialised as strings: numbers as their decimal string representation with no trailing zeros past the decimal point, booleans as `"true"` or `"false"`, nulls as the string `"null"`.
3. No key with a null-string value (`"null"`) is omitted — the key must be present.
4. The `entry_hash` key itself is **excluded** from the serialisation.
5. Array values preserve their existing order (not sorted).

**Fields included in the serialisation (in key-sorted order at the top level):**

```json
{
  "action": "...",
  "actor_id": "...",
  "actor_type": "...",
  "after_state": {...},
  "approval_reference": "...",
  "before_state": {...},
  "correlation_id": "...",
  "created_at": "2026-11-16T10:00:00.000000Z",
  "entity_id": "...",
  "entity_type": "...",
  "id": "...",
  "prev_hash": "...",
  "reason": "...",
  "related_transaction_id": "...",
  "request_id": "...",
  "sequence": "...",
  "source_ip": "...",
  "stream_id": "..."
}
```

`created_at` is formatted as ISO 8601 UTC with microseconds (`Y-m-d\TH:i:s.u\Z`). `id` is included as its string representation. `before_state` and `after_state` are themselves canonically sorted (recursive).

### B.2 Hash computation

```
prev_hash = entry_hash of the previous entry in the same stream
          = '0' × 64  (for the first entry: stream sequence = 1)

canonical_json = canonical_serialise(all fields except entry_hash)
entry_hash = lowercase_hex(sha256(utf8_bytes(canonical_json)))
```

PHP implementation uses `hash('sha256', $canonicalJson)`, which returns a lowercase hex string. The `FinancialAuditWriter` service computes `entry_hash` and passes it to the insert, which stores both.

### B.3 Chain verification command

Artisan command: `fintech:audit-verify --stream=<stream_id> [--from=<sequence>] [--to=<sequence>]`

Algorithm:
1. Load all entries for `stream_id` ordered by `sequence ASC`.
2. For the first entry: assert `prev_hash = '0000...0' (64 zeros)`.
3. For each entry: re-compute `canonical_json` from stored fields (excluding `entry_hash`), re-compute `sha256`, compare to stored `entry_hash`. On mismatch: report `CHAIN_BREAK at stream=<id> sequence=<n> stored=<stored_hash> computed=<computed_hash>` and stop.
4. For each pair of consecutive entries: assert `entry[n].prev_hash == entry[n-1].entry_hash`. On mismatch: report `LINK_BREAK`.
5. Exit code 0 on clean, 1 on any break. Output is JSON: `{"stream_id": "...", "checked": N, "result": "ok"|"chain_break"|"link_break", "first_break_sequence": null|N}`.

The command is **read-only**. It never writes.

Scheduled daily: `Schedule::command('fintech:audit-verify --all-streams')->daily()->onFailure(fn() => OperatorAlert::raise('audit-chain-break'))`.

### B.4 Trust limitation

**Hash chaining does NOT prevent a privileged DBA from rewriting history.** A superuser can set `session_replication_role = replica`, disable the triggers, delete and re-insert rows, and re-compute all hashes. This is the same superuser-bypass gap acknowledged for `ledger_postings` immutability (design 4.5 in DOUBLE_ENTRY_LEDGER.md).

**Mitigation — external signed checkpoints (Q11, PROPOSED/future):**

A periodic signing job reads the latest `entry_hash` from each active stream, signs it with an independent private key, and writes the signed digest to a write-once external store (Q11 options: external timestamping authority, S3 Object Lock, Glacier, or a Merkle-tree notarisation service). An `audit_checkpoints` table captures the evidence:

```sql
CREATE TABLE audit_checkpoints (
    id              bigserial    PRIMARY KEY,
    stream_id       varchar(64)  NOT NULL,
    sequence        bigint       NOT NULL,
    entry_hash      char(64)     NOT NULL,
    signed_at       timestamptz  NOT NULL DEFAULT now(),
    signer_key_id   varchar(128) NOT NULL,  -- Key identifier (rotation-safe)
    signature       text         NOT NULL,  -- Base64-encoded signature over (stream_id, sequence, entry_hash, signed_at)
    external_ref    text         NULL,      -- URL or reference to the external timestamping proof
    CONSTRAINT uq_checkpoint_stream_seq UNIQUE (stream_id, sequence)
);
```

This table is marked `PROPOSED`. Its implementation is deferred until Q11 is answered by the security lead and owner approval is given. The `FinancialAuditWriter` has a hook point for checkpoint creation but it is a no-op until Q11 is resolved.

---

## C. PII Separation Model

### C.1 Principle

`financial_audit_entries` contains **no PII fields**. Actor attribution uses integer IDs only (`actor_id bigint`). `before_state` and `after_state` JSONB may contain operational data (amounts, statuses, references) but must never contain names, email addresses, phone numbers, physical addresses, identity documents, or free-text notes. Writers enforce this via an allow-list in `FinancialAuditEntryData::fromModel()`.

### C.2 `audit_pii_details` table

PII that must be retained for legal purposes (operator liability, compliance evidence) is stored separately and can be redacted without affecting the main audit trail:

```sql
CREATE TABLE audit_pii_details (
    id                  bigserial    PRIMARY KEY,
    audit_entry_id      bigint       NOT NULL REFERENCES financial_audit_entries(id) ON DELETE RESTRICT,
    subject_type        varchar(128) NOT NULL,   -- e.g. 'App\Models\User'
    subject_id          bigint       NOT NULL,
    pii_key             varchar(64)  NOT NULL,   -- e.g. 'email', 'phone', 'ip_address'
    pii_value_encrypted text         NOT NULL,   -- AES-256-GCM encrypted (key scheme: PROPOSED, Q10)
    redacted_at         timestamptz  NULL,
    redacted_by         bigint       NULL,
    UNIQUE (audit_entry_id, subject_type, subject_id, pii_key)
);
```

**Encryption key scheme:** PROPOSED (blocked by Q10 — counsel to decide jurisdiction and key management). Default proposal: Laravel's `encrypt()` / `decrypt()` using `APP_KEY` as the master key, with a note that production activation requires a dedicated audit-encryption key separate from the application key.

**Retention policy:** `config/fintech.php` key `fintech.audit.retention_days`. PROPOSED default: `2555` (7 years). **This value requires legal review (Q10) before production activation.** A data-retention job reads this value and schedules redaction (not deletion) of `audit_pii_details` rows.

### C.3 Redaction workflow

`FinancialAuditRedactionService::redact(int $entryId, string $piiKey, string $reason, int $redactedBy): void`

1. Find the `audit_pii_details` row for `(audit_entry_id, pii_key)`.
2. Set `redacted_at = now()` and `redacted_by = $redactedBy`.
3. Set `pii_value_encrypted = '[REDACTED]'` (the encrypted value is replaced, not the column; `'[REDACTED]'` is not a valid ciphertext so the system treats it as redacted on read).
4. Write a `financial_audit_entries` row in stream `config:YYYY-MM` recording `action = 'audit_pii_redacted'`, `entity_type = 'AuditPiiDetail'`, `entity_id = (string)$piiDetailId`, `reason = $reason`.
5. The `financial_audit_entries` row for the original action is **never modified**.

**Rule:** A GDPR or similar data-subject erasure request triggers redaction of `audit_pii_details` rows for that subject. It never deletes any `financial_audit_entries` row. Financial audit entries are immutable for the full retention period.

---

## D. Observer Map

Each event below is captured in both `activity_log` (spatie — not removed) and `financial_audit_entries` (new). The spatie log is not replaced; the `FinancialAuditWriter` runs alongside it in the same transaction.

### D.1 LedgerPostingService events

**Existing:** `LedgerAuditWriter` already writes `ledger_audit_events` inside the posting transaction.

**M03 addition:** `LedgerAuditWriter::write()` additionally calls `FinancialAuditWriter::write()` within the same transaction, writing to `financial_audit_entries` with:
- `stream_id = 'ledger:' . date('Y-m')`
- `action` from the `$event` parameter (e.g. `ledger.journal.posted`, `ledger.journal.reversed`, `ledger.journal.corrected`)
- `entity_type = 'App\Models\JournalEntry'`, `entity_id = (string)$journalId`
- `before_state = null` (journals are immutable; state is captured by the journal's own content_hash)
- `after_state = ['posting_reference' => ..., 'entry_kind' => ..., 'reference_type' => ..., 'reference_id' => ...]` (from the allow-listed meta)
- `actor_id`, `actor_type`, `reason`, `correlation_id` forwarded from the existing `LedgerAuditWriter` parameters
- `related_transaction_id` = `$meta['reference_id']` where `reference_type` is a financial reference type

### D.2 WithdrawRequest lifecycle

Observer class: `App\Observers\WithdrawRequestAuditObserver` (new, registered in `AppServiceProvider::boot`).

| Transition | Trigger point | Action string | Fields in before/after_state |
|---|---|---|---|
| `pending → approved` | `WithdrawRequestController::approve` — after `$withdrawRequest->update(...)` | `withdraw_request.approved` | before: `{status: 'pending', amount, currency_id}` / after: `{status: 'approved', approved_by, approved_at}` |
| `approved → processing` | `::markProcessing` | `withdraw_request.mark_processing` | before: `{status: 'approved'}` / after: `{status: 'processing', processed_by, transaction_hash}` |
| `processing/approved → completed` | `::complete` | `withdraw_request.completed` | before: `{status}` / after: `{status: 'completed', transaction_hash}` |
| `pending/approved/processing → rejected` | `::reject` | `withdraw_request.rejected` | before: `{status, amount}` / after: `{status: 'rejected', rejected_by, rejected_at}` |
| `pending → approved` (bulk) | `::bulkAction` | `withdraw_request.bulk_approved` | as per single approve; one entry per item |
| `pending → rejected` (bulk) | `::bulkAction` | `withdraw_request.bulk_rejected` | as per single reject |

Stream: `withdraw:YYYY-MM`.

**Note:** The observer fires inside the same `DB::transaction` block as the wallet debit, so the audit row commits or rolls back with the financial operation.

**Spatie already fires:** `WithdrawRequest` uses `LogsActivity` with the H8 allow-list. The observer does NOT remove spatie logging.

### D.3 DepositRequest lifecycle

Observer class: `App\Observers\DepositRequestAuditObserver` (new).

| Transition | Action string | Fields |
|---|---|---|
| `pending → confirmed` | `deposit_request.confirmed` | before: `{status: 'pending', amount}` / after: `{status: 'confirmed', confirmed_by, confirmed_at}` |
| `pending → rejected` | `deposit_request.rejected` | before: `{status: 'pending'}` / after: `{status: 'rejected', confirmed_by}` |
| `pending → confirmed` (bulk) | `deposit_request.bulk_confirmed` | one entry per item |
| `pending → rejected` (bulk) | `deposit_request.bulk_rejected` | one entry per item |

Stream: `deposit:YYYY-MM`.

### D.4 ExchangeRate / rate changes

Observer class: `App\Observers\ExchangeRateAuditObserver` or extend the existing `CurrencyController::update` explicit `activity()` call.

| Event | Action string | Fields | Stream |
|---|---|---|---|
| Rate updated (`CurrencyController::update`, rate changed) | `currency.rate_updated` | before: `{rate_to_base: old}` / after: `{rate_to_base: new, code}` | `config:YYYY-MM` |
| Currency `stale` flag set (H2 implementation) | `currency.rate_stale` | after: `{code, stale: true}` | `config:YYYY-MM` |

The existing `activity()->performedOn($currency)->causedBy($request->user())->log('Currency updated')` call in `CurrencyController::update` is NOT removed. The `FinancialAuditWriter` call is added alongside it.

### D.5 AssetNetwork / Currency / Network config changes

Observer class: `App\Observers\AssetConfigAuditObserver` (new, covers Currency, Network, AssetNetwork models).

| Event | Action string | Stream |
|---|---|---|
| Currency created | `currency.created` | `config:YYYY-MM` |
| Currency updated (non-rate fields) | `currency.updated` | `config:YYYY-MM` |
| Currency deleted | `currency.deleted` | `config:YYYY-MM` |
| Network created/updated/deleted | `network.created`, `.updated`, `.deleted` | `config:YYYY-MM` |
| AssetNetwork created | `asset_network.created` | `config:YYYY-MM` |
| AssetNetwork updated (esp. `contract_address`, `decimals`) | `asset_network.updated` | `config:YYYY-MM` |

The `before_state` for update events captures the old values of changed columns only (using Eloquent `$model->getOriginal()`). No PII is present in these models.

**Note on NetworkController comment:** The controller says "logged via Spatie activitylog (model observer)" — no model observer for Network/AssetNetwork was verified as registered. The M03 implementation registers `AssetConfigAuditObserver` explicitly in `AppServiceProvider::boot` and also registers it as a spatie subject model if not already present.

### D.6 Permission and role changes

**Spatie/laravel-permission events:** `ModelHasRoles` and `ModelHasPermissions` are pivot tables, not Eloquent models with lifecycle events. Spatie fires `roleAttached`, `roleDetached` events on the `HasRoles` trait (verify `Spatie\Permission\Traits\HasRoles` for event dispatch — NEEDS_VERIFICATION for the exact event names in the installed version).

Observer approach: **Listener on spatie events** — `App\Listeners\PermissionChangeAuditListener` registers for `Spatie\Permission\Events\*` or, if those are not fired by the installed version, wraps `RoleController` methods directly.

| Event | Action string | Stream |
|---|---|---|
| Role assigned to user | `permission.role_assigned` | `permission:YYYY-MM` |
| Role removed from user | `permission.role_revoked` | `permission:YYYY-MM` |
| Permission granted | `permission.granted` | `permission:YYYY-MM` |
| Permission revoked | `permission.revoked` | `permission:YYYY-MM` |
| Admin user created | `admin.user_created` | `permission:YYYY-MM` |
| Admin password reset | `admin.password_reset` | `permission:YYYY-MM` |
| 2FA enrolled | `admin.2fa_enrolled` | `permission:YYYY-MM` |
| 2FA reset | `admin.2fa_reset` | `permission:YYYY-MM` |

**Note:** Permission/role events fire from `RoleController` (VERIFIED in routes: `POST /admin/roles/assign`, etc.). If spatie events are not available, the observer is a service-layer wrapper instead.

### D.7 Wallet freeze/unfreeze

The `WalletController::freeze` and `::unfreeze` methods call `WalletLedgerService::freeze/unfreeze` with no current audit output. M03 adds explicit `FinancialAuditWriter` calls in `WalletController::freeze` and `::unfreeze`:

```php
// In freeze():
$this->audit->write(
    stream: 'wallet:' . date('Y-m'),
    action: 'wallet.frozen',
    entityType: Wallet::class,
    entityId: (string) $wallet->id,
    actorId: auth()->id(),
    actorType: User::class,
    beforeState: ['status' => $wallet->status],
    afterState: ['status' => 'frozen'],
    sourceIp: request()->ip(),
    requestId: request()->header('X-Request-ID'),
    correlationId: request()->header('X-Correlation-ID'),
);
```

**Spatie activitylog:** No explicit `activity()` call currently exists in `freeze`/`unfreeze`. M03 adds one alongside the financial audit entry. `adjust()` already calls `activity()` — the M03 addition writes a `financial_audit_entries` row alongside the existing spatie log. No spatie call is removed.

### D.8 Observer summary table

| Observer/Listener class | Model/event covered | Existing spatie log? | financial_audit_entries added? |
|---|---|---|---|
| `LedgerAuditWriter` extension | `LedgerPostingService` events | No (ledger_audit_events only) | Yes |
| `WithdrawRequestAuditObserver` | WithdrawRequest transitions | Yes (H8 allow-list) | Yes |
| `DepositRequestAuditObserver` | DepositRequest transitions | Yes (H8 allow-list) | Yes |
| `ExchangeRateAuditObserver` | Currency rate change | Yes (CurrencyController explicit) | Yes |
| `AssetConfigAuditObserver` | Currency, Network, AssetNetwork CRUD | Partial (Currency update only) | Yes |
| `PermissionChangeAuditListener` | Role/permission assignment, admin lifecycle | No (no existing audit confirmed) | Yes |
| `WalletController` (inline) | Wallet freeze/unfreeze/adjust | Partial (adjust only) | Yes |

---

## E. Read-Only Admin API

### E.1 Route

```
GET /api/admin/audit-log
```

Registered inside the existing `Route::prefix('admin')->middleware(['auth:sanctum', 'admin', 'throttle:admin'])` group (confirmed from `routes/api.php` line 275). Controller: `App\Http\Controllers\Api\Admin\FinancialAuditLogController` (new).

**Permission stub:** `can:view-audit-log` check added as a second gate. The permission is seeded in `M03` with `Permission::firstOrCreate(['name' => 'view-audit-log'])`. Because `app/Policies/` does not exist and spatie permissions are not currently enforced on money routes (A7 VERIFIED), this is a **stub** — the route will work for any `admin` user until M09a wires up the permission enforcement. The stub is a no-op guard:

```php
// Stub: uncomment when M09a enforces permissions
// $this->authorize('view-audit-log');
// Or: abort_if(!$request->user()->can('view-audit-log'), 403);
```

The permission name is seeded and documented so M09a can enable it without a code change.

### E.2 Filters (all optional, combinable)

| Parameter | Type | Description |
|---|---|---|
| `entity_type` | string | Filter by entity class (e.g. `WithdrawRequest`) |
| `entity_id` | string | Filter by entity ID |
| `actor_id` | integer | Filter by actor user ID |
| `action` | string | Exact match or `action_prefix*` wildcard |
| `date_from` | ISO 8601 | `created_at >= date_from` |
| `date_to` | ISO 8601 | `created_at <= date_to` |
| `correlation_id` | string | Exact match |
| `stream_id` | string | Filter by stream |
| `per_page` | integer | 1–100, default 50 |
| `page` | integer | Default 1 |

### E.3 Response shape

```json
{
  "data": [
    {
      "id": 1,
      "stream_id": "withdraw:2026-11",
      "sequence": 42,
      "prev_hash": "a3f1...",
      "entry_hash": "b7c2...",
      "actor_id": 5,
      "actor_type": "App\\Models\\User",
      "action": "withdraw_request.approved",
      "entity_type": "App\\Models\\WithdrawRequest",
      "entity_id": "123",
      "before_state": {"status": "pending", "amount": "500.00000000"},
      "after_state": {"status": "approved", "approved_by": 5, "approved_at": "2026-11-16T10:00:00Z"},
      "reason": null,
      "source_ip": "192.168.1.1",
      "request_id": "req-abc123",
      "correlation_id": "corr-xyz789",
      "related_transaction_id": "123",
      "approval_reference": null,
      "created_at": "2026-11-16T10:00:00.000000Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 50,
    "total": 143
  }
}
```

**Amount values in `before_state`/`after_state`:** Stored as decimal strings (the observer captures them from Eloquent decimal-cast attributes). They are returned as strings in the response without any `float` cast. This satisfies the "decimal strings for any amounts" requirement.

**PII fields:** `before_state` and `after_state` contain no PII (enforced at write time by the observer allow-list). `source_ip` is included in the response — this is operational data for security audit, not PII in the financial sense. If the client must redact IPs for GDPR display, that is a frontend responsibility; the API does not mask IPs.

**No modification endpoints.** The route group contains only `GET`. No `POST`, `PUT`, `PATCH`, or `DELETE` route is registered for `financial_audit_entries` from any admin or user endpoint.

---

## F. Immutability Fixes Bundled from review-m02.md

### F.1 Finding #3: TRUNCATE trigger on `ledger_accounts`

**Gap:** `ledger_accounts` has row-level `BEFORE DELETE` and `BEFORE UPDATE` triggers, but no `BEFORE TRUNCATE` trigger. `TRUNCATE ledger_accounts CASCADE` could bypass the row-level triggers. `TRUNCATE currencies CASCADE` traverses to `ledger_accounts` and is also untested.

**Fix (migration `2026_12_xx_000001_ledger_accounts_no_truncate_trigger.php`):**

```sql
CREATE OR REPLACE FUNCTION fn_ledger_accounts_no_truncate()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'TRUNCATE on ledger_accounts is not permitted';
END;
$$;

CREATE TRIGGER trg_ledger_accounts_no_truncate
BEFORE TRUNCATE ON ledger_accounts
FOR EACH STATEMENT EXECUTE FUNCTION fn_ledger_accounts_no_truncate();
```

`down()` drops the trigger and the function. This is a pure protection addition; no data is changed.

**Verification test:** Add a test in the existing `LedgerSchemaTest` class: attempt `DB::statement('TRUNCATE ledger_accounts')` inside a savepoint and assert it throws a `QueryException` containing "not permitted".

### F.2 Finding #6: Explicit `governance` block in `config/fintech.php`

**Gap:** `fintech.governance.enforce` and `fintech.governance.signed_off` are absent from `config/fintech.php`. They resolve to `false` today (safe), but a future package or migration could inadvertently introduce truthy values before M09a is built.

**Fix (edit `config/fintech.php`):** Add the governance block with explicit `false` defaults and the M03 audit block:

```php
// Governance gate (FE-M09a). Both must be explicitly set to true by the M09a build.
// Boot validation in AppServiceProvider refuses any financial-operation flag = true while
// enforce is false. These keys are referenced by LedgerFlags::assertAuthoritativeAllowed().
'governance' => [
    'enforce'    => (bool) env('FINTECH_GOVERNANCE_ENFORCE', false),
    'signed_off' => (bool) env('FINTECH_GOVERNANCE_SIGNED_OFF', false),
],

// Financial audit trail (FE-M03). Shadow build. No live flow reads this until enabled.
'audit' => [
    'enabled'        => (bool) env('FINTECH_AUDIT_ENABLED', false),
    // PROPOSED default 2555 days (7 years). Requires legal review (Q10) before production.
    'retention_days' => (int) env('FINTECH_AUDIT_RETENTION_DAYS', 2555),
],
```

**Verification:** `php artisan config:show fintech` returns the `governance` and `audit` blocks with the documented defaults. The existing `LedgerFlags::assertAuthoritativeAllowed()` checks `config('fintech.governance.enforce')` — with this change it now reads an explicitly defined key rather than relying on a null-coalesced false.

### F.3 Finding #2: Fix `ConcurrencyTest` tearDown cleanup gap

**Gap:** `tearDown` deletes `ledger_audit_events` by `correlation_id LIKE "conc:{runTag}:%"`, but the `fund()` helper posts do not set `correlationId`. Those rows accumulate in the test DB.

**Fix (edit `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` tearDown, lines ~90):**

Replace:
```php
DB::table('ledger_audit_events')->where('correlation_id', 'like', "conc:{$this->runTag}:%")->delete();
```

With:
```php
// Delete audit events by journal_entry_id (covers fund() posts with null correlationId)
// then also by correlationId for any events that have no journal link.
DB::table('ledger_audit_events')
    ->whereIn('journal_entry_id', function ($q) {
        $q->select('id')->from('journal_entries')
          ->where('idempotency_key', 'like', "conc:{$this->runTag}:%");
    })
    ->orWhere('correlation_id', 'like', "conc:{$this->runTag}:%")
    ->delete();
```

**Ordering:** This delete must run before `DB::table('journal_entries')->where(...)` delete, since `ledger_audit_events.journal_entry_id` references `journal_entries.id` (FK on delete RESTRICT in the trigger-enforced tables). Both operations run with `session_replication_role = replica` already set, so FK constraints are bypassed — ordering is not strictly required, but explicit ordering matches the teardown intent and is more readable.

**Verification:** Run `php artisan test --group ledger-concurrency` inside Docker before and after. Confirm that `SELECT COUNT(*) FROM ledger_audit_events WHERE journal_entry_id IS NOT NULL AND correlation_id IS NULL` does not grow between runs.

### F.4 Finding #4: Update `docs/fintech/DOUBLE_ENTRY_LEDGER.md` (or `m02-design.md`) numeric spec

**Gap:** `m02-design.md` section 2.2 specifies `numeric(38,18)`. The actual migration (`2026_11_22_000002_ledger_widen_amount_scale.php`) and all implementation notes use `numeric(40,18)`.

**Fix:** This is a documentation-only change. Edit `m02-design.md` section 2.2:

Replace every occurrence of `numeric(38,18)` with `numeric(40,18)` and add a note:
> Implementation uses `numeric(40,18)` (40 total digits, 18 decimal places, 22 integer digits). Revised from the design spec of `numeric(38,18)` to allow 22 integer digits instead of 20, ensuring lossless widening from `numeric(30,8)`. The choice of 40 vs 38 total digits is immaterial to precision; 40 is what the migration delivers.

`DOUBLE_ENTRY_LEDGER.md` does not need changing (it does not contain the numeric spec directly — the spec lives in `m02-impl-schema.md` and `m02-design.md`).

**Files to edit:** `e:\laravel\payments\PaymentExchange\.agents\tasks\fintech-m00\m02-design.md` (documentation file, not application code — no migration change needed).

**Verification:** Grep `m02-design.md` for `numeric(38,18)` after the fix returns no matches. Grep for `numeric(40,18)` returns the updated spec.

---

## G. Additional Design Notes

### G.1 `FinancialAuditWriter` service

New class: `app/Domain/Audit/FinancialAuditWriter.php`

Responsibilities:
1. Accept a typed `FinancialAuditEntryData` DTO.
2. Acquire the per-stream advisory lock.
3. Compute `sequence = MAX(sequence) + 1` for the stream.
4. Load `prev_hash` from the latest entry for the stream (or `'0' × 64` if first).
5. Compute `canonical_json` and `entry_hash`.
6. Insert the row via `DB::table('financial_audit_entries')->insert(...)`.
7. No Eloquent model needed for the writer (avoids observer loops and event overhead).

The service must be called **inside** the caller's DB transaction. It does not open its own transaction. Callers that have no active transaction must wrap the call. The service raises a `LogicException` if called outside a transaction (checked via `DB::transactionLevel() > 0`).

**Flag guard:** The writer checks `config('fintech.audit.enabled')`. When `false` (default), it logs a debug-level message and returns without writing. This allows the entire observer stack to be registered without side effects until the flag is enabled.

### G.2 `FinancialAuditEntryData` DTO

New class: `app/Domain/Audit/FinancialAuditEntryData.php`

```php
readonly class FinancialAuditEntryData {
    public function __construct(
        public string  $stream,
        public string  $action,
        public string  $entityType,
        public string  $entityId,
        public ?int    $actorId,
        public ?string $actorType,
        public ?array  $beforeState,
        public ?array  $afterState,
        public ?string $reason,
        public ?string $sourceIp,
        public ?string $requestId,
        public ?string $correlationId,
        public ?string $relatedTransactionId,
        public ?string $approvalReference,
    ) {}
}
```

### G.3 Interaction with `ledger_audit_events`

`ledger_audit_events` (written by `LedgerAuditWriter`) and `financial_audit_entries` (written by `FinancialAuditWriter`) are distinct tables with distinct purposes:

| | `ledger_audit_events` | `financial_audit_entries` |
|---|---|---|
| Scope | Ledger operations only | All financial and privileged actions |
| Hash chain | No | Yes |
| PII | None (allow-listed meta) | None (separated into `audit_pii_details`) |
| Immutability | Via Eloquent model hooks (soft protection) | Via DB triggers (hard protection) |
| Verification command | None yet | `fintech:audit-verify` |

The `LedgerAuditWriter` extension in D.1 writes to **both** tables in the same transaction. The `ledger_audit_events` row is not changed in structure; only the additional `FinancialAuditWriter::write()` call is added.

### G.4 Route registration

New route added to `routes/api.php` inside the existing admin group:

```php
// ── Admin: Financial audit log (FE-M03) ─────────────────────────────────
Route::get('audit-log', [FinancialAuditLogController::class, 'index']);
```

This sits alongside the existing `Route::get('activity-logs', ...)` route. No modification to that route.

### G.5 Withdrawal `rejected_by` / `rejected_at` schema fix

`WithdrawRequestController::reject` currently overwrites `approved_by`/`approved_at` on rejection. This is a data integrity defect listed in the M03 roadmap.

Required migration: `2026_12_xx_add_rejected_by_to_withdraw_requests.php`

```sql
ALTER TABLE withdraw_requests
    ADD COLUMN rejected_by bigint  NULL REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN rejected_at timestamptz NULL;
```

`down()`: `ALTER TABLE withdraw_requests DROP COLUMN IF EXISTS rejected_by, DROP COLUMN IF EXISTS rejected_at;`

After the migration:
- `WithdrawRequestController::reject` sets `rejected_by = auth()->id()` and `rejected_at = now()` instead of `approved_by`/`approved_at`.
- The spatie `logOnly` allow-list for `WithdrawRequest` is updated to include `rejected_by` and `rejected_at` (and remove the `approved_by`/`approved_at` write-on-reject path).

---

## H. File Map

### New files

| File | Purpose |
|---|---|
| `app/Domain/Audit/FinancialAuditWriter.php` | Core writer service (flag guard, sequence, hash chain, insert) |
| `app/Domain/Audit/FinancialAuditEntryData.php` | DTO |
| `app/Domain/Audit/FinancialAuditRedactionService.php` | PII redaction workflow |
| `app/Domain/Audit/HashChain.php` | Canonical serialisation + SHA-256 helpers |
| `app/Observers/WithdrawRequestAuditObserver.php` | WithdrawRequest lifecycle events |
| `app/Observers/DepositRequestAuditObserver.php` | DepositRequest lifecycle events |
| `app/Observers/AssetConfigAuditObserver.php` | Currency, Network, AssetNetwork config events |
| `app/Listeners/PermissionChangeAuditListener.php` | Role/permission assignment events |
| `app/Http/Controllers/Api/Admin/FinancialAuditLogController.php` | Read-only API controller |
| `app/Console/Commands/AuditVerifyCommand.php` | `fintech:audit-verify` chain verifier |
| `database/migrations/2026_12_xx_000001_create_financial_audit_entries.php` | Main table + triggers |
| `database/migrations/2026_12_xx_000002_create_audit_pii_details.php` | PII detail table |
| `database/migrations/2026_12_xx_000003_create_audit_checkpoints.php` | Checkpoint stub |
| `database/migrations/2026_12_xx_000004_ledger_accounts_no_truncate.php` | F.1 TRUNCATE trigger |
| `database/migrations/2026_12_xx_000005_add_rejected_by_to_withdraw_requests.php` | G.5 schema fix |

### Modified files

| File | Change |
|---|---|
| `config/fintech.php` | Add `governance` block (F.2) and `audit` block |
| `app/Domain/Ledger/LedgerAuditWriter.php` | Add `FinancialAuditWriter::write()` call alongside existing `ledger_audit_events` write |
| `app/Http/Controllers/Api/Admin/WalletController.php` | Add `FinancialAuditWriter` calls in `freeze`, `unfreeze`, `adjust` |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | Use `rejected_by`/`rejected_at` on reject; call `FinancialAuditWriter` |
| `app/Providers/AppServiceProvider.php` | Register observers and listeners |
| `routes/api.php` | Add `GET admin/audit-log` route |
| `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` | Fix tearDown (F.3) |
| `.agents/tasks/fintech-m00/m02-design.md` | Update `numeric(38,18)` to `numeric(40,18)` (F.4, doc only) |

---

## I. Open Questions and Assumptions

| Item | Status | Impact |
|---|---|---|
| Q10: retention/erasure law | OPEN — counsel | `audit_pii_details.pii_value_encrypted` uses `encrypt()` as PROPOSED default; retention_days=2555 is PROPOSED |
| Q11: external tamper anchor | OPEN — security lead | `audit_checkpoints` stub built; external store and signing key are PROPOSED |
| Q13: existing `activity_log` scrub | OPEN — owner + counsel | Scrub script is NOT built in M03; described as a separate owner-approved deliverable |
| Spatie permission events | NEEDS_VERIFICATION | Exact event names in the installed spatie/laravel-permission version; fallback is wrapping `RoleController` methods |
| `network`/`AssetNetwork` model observers | NEEDS_VERIFICATION | No registered observer confirmed; M03 registers one explicitly |
| Test suite baseline in Docker | NEEDS_VERIFICATION | Cannot run from host shell; counts derived from prior milestone notes (see m03-baseline.md §3) |
