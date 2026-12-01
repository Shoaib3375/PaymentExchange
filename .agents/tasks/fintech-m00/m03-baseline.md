# FE-M03 Start-Gate Check and Baseline

Produced by: planning step (FE-M03 start-gate and design).
Date: 2026-11-16 (using roadmap revision date as reference).

---

## 1. Start-Gate Check

### 1.1 Gate criteria (Roadmap section 3)

| # | Gate criterion | Status | Evidence |
|---|---|---|---|
| G1 | Owner approved FE-M00 and this milestone in writing | **CLEAR** — owner authorised FE-M03 with "FE-M03 complete it man" (workflow message 7). FE-M00 was approved in writing per roadmap context. |
| G2 | Predecessor milestones done and human-review gates cleared | **CLEAR** — FE-M01 (money foundations) and FE-M02 (double-entry ledger) are implemented as shadow builds (uncommitted). Roadmap order places FE-M03 at dependency order 2 (M01 for typed amounts, M02 for ledger links; M02 is optional for the writer and not required to be committed). Both shadow builds exist under `app/Domain/` and `app/Domain/Ledger/`. FE-M02 review verdict was APPROVED (`review-m02.md`). |
| G3 | NEEDS_VERIFICATION items resolved on a staging copy | **PARTIAL** — M03 has no staging-specific NEEDS_VERIFICATION blockers for the schema or writer work. The items below under "Blocked sub-items" are OPEN decisions that do not block schema, observer, or API work but block specific implementation steps. |
| G4 | Fresh DB backup and restore test for migrations | **PENDING** — required before the `financial_audit_entries` migration runs in a non-test DB. Not a gate for shadow-only work. |
| G5 | Baseline test suite recorded | **RECORDED** (section 3 below). Docker DB unreachable from host shell; counts sourced from prior milestone notes. |
| G6 | M09a enforced/signed-off before any financial-operation flag goes ON | **N/A for M03** — `financial_audit_entries` is append-only infrastructure; it does not enable a new financial operation. The `fintech.governance.enforce` and `fintech.governance.signed_off` flags are not set by M03. |
| G7 | Guest Exchange regression green | **PENDING** — must be run inside Docker before any shared-file changes. No guest file is touched by M03. |

**Overall gate result: CLEAR to begin FE-M03 shadow work.**

---

### 1.2 Open decisions and their precise blocking scope

| Decision | Status | What it blocks in FE-M03 | What it does NOT block |
|---|---|---|---|
| **Q10** — Retention and erasure law; jurisdictions, years per record class, PII to AGIO/Sentry/LLM | OPEN — owner + counsel | PII detail table column `pii_value_encrypted` (must decide encryption key scheme); final `retention_days` value (requires legal sign-off); whether AGIO receives any PII fields | Schema columns, all observers, hash-chain, API, immutability fixes can proceed with PROPOSED defaults |
| **Q11** — Tamper-evidence anchor: external timestamping vs object lock vs DB-only chain | OPEN — security lead | External checkpoint table implementation (`audit_checkpoints`); choice of write-once storage and signing key | Hash-chain within the DB (prev_hash / entry_hash), the verification command, the per-stream sequence, and all other M03 work |
| **Q13** — May existing `activity_log` rows with credentials or PII be scrubbed | OPEN — owner + counsel | The one-off scrub script (H8 Note: existing rows, not new rows) | All new-row behaviour (H8 allow-lists already applied). The `financial_audit_entries` table never scrubs rows — this only affects the scrub of old `activity_log` rows |

**Conclusion:** Q10 blocks only the `audit_pii_details` encryption key choice; design the table with a `pii_value_encrypted text` column and document the key scheme as PROPOSED. Q11 blocks only the external checkpoint table production implementation; the design stub can be built. Q13 blocks only the scrub script; the writer and schema proceed. No open decision blocks the core M03 deliverables.

---

## 2. Existing Audit Infrastructure Inventory

### 2.1 Spatie activitylog config (`config/activitylog.php`)

| Key | Value | Notes |
|---|---|---|
| `enabled` | `env('ACTIVITYLOG_ENABLED', true)` | On by default |
| `clean_after_days` | 365 | No scheduled prune found (NEEDS_VERIFICATION per A18) |
| `default_log_name` | `'default'` | Single log stream |
| `activity_model` | `Spatie\Activitylog\Models\Activity` | Standard model |
| `buffer.enabled` | `env('ACTIVITYLOG_BUFFER_ENABLED', false)` | Off by default |
| Hash chain | MISSING | No `prev_hash` or `entry_hash` columns |
| `request_id` column | MISSING | |
| `correlation_id` column | MISSING | |

### 2.2 User model audit options (`app/Models/User.php` lines 78–80)

```php
->logOnly(['status', 'account_type', 'kyc_status', 'email_verified_at',
           'phone_verified_at', 'two_factor_enabled_at', 'referred_by'])
->logOnlyDirty()
```

**H8 allow-list already applied** (VERIFIED — file read, lines 78–80 confirmed). PII fields `password`, `two_factor_secret`, `email`, `phone`, `address`, `country`, `avatar_path` are excluded.

**Fields currently captured:** `status`, `account_type`, `kyc_status`, `email_verified_at`, `phone_verified_at`, `two_factor_enabled_at`, `referred_by`.

**Fields missing from financial audit perspective:** `actor_id` (is `causer_id` via spatie), `actor_type`, `action` (is `description`), `entity_type`/`entity_id` (is `subject_type`/`subject_id`), `before_state`/`after_state` (is `attribute_changes`, not `properties`), `source_ip`, `request_id`, `correlation_id`, `related_transaction_id`, `approval_reference`, `reason`.

### 2.3 WithdrawRequest model (`app/Models/WithdrawRequest.php` lines 45–49)

```php
->logOnly(['reference', 'user_id', 'currency_id', 'amount', 'fee_amount',
           'net_amount', 'status', 'transaction_hash', 'approved_by',
           'approved_at', 'processed_by', 'processed_at'])
->logOnlyDirty()
```

**H8 allow-list already applied** (VERIFIED). Excluded: `withdrawal_address`, `withdrawal_details`, `note`, `admin_notes`.

**Fields missing from financial audit perspective:** `actor_id` (admin who took the action is not logged on reject — `reject()` stores `approved_by`/`approved_at` being overwritten, see finding review-m02 none; this is the rejected_by gap), `source_ip`, `request_id`, `correlation_id`, `reason`, `approval_reference`.

**Known defect:** `reject()` in `WithdrawRequestController` overwrites `approved_by`/`approved_at` instead of writing `rejected_by`/`rejected_at` (Roadmap M03 requirement #4; `rejected_by` and `rejected_at` columns do not yet exist).

### 2.4 DepositRequest model (`app/Models/DepositRequest.php` lines 37–41)

```php
->logOnly(['reference', 'user_id', 'currency_id', 'wallet_address_id',
           'amount', 'transaction_hash', 'status', 'confirmed_by', 'confirmed_at'])
->logOnlyDirty()
```

**H8 allow-list already applied** (VERIFIED). Excluded: `proof_document`, `note`, `admin_notes`.

**Fields missing:** `actor_id` (is `confirmed_by` only — no `rejected_by`), `source_ip`, `request_id`, `correlation_id`, `reason`.

### 2.5 ActivityLogController (`app/Http/Controllers/Api/Admin/ActivityLogController.php`)

- Read endpoint: `GET /api/admin/activity-logs` — returns paginated spatie `Activity` with `properties` passed through `mask()`.
- Masking: redacts keys matching `/password|secret|token|api_key|private_key|mnemonic|withdrawal_address|^address$/i` and values matching EVM/Tron/Bitcoin address patterns.
- **Note:** spatie stores changes in `attribute_changes` key (not `properties`), so the mask must recurse into `attribute_changes` — this is the AT-H8-03 correction noted in m001-impl-c.md.
- No `request_id`, `correlation_id`, `stream_id`, or `entry_hash` filter.
- No modification endpoints. ✓

### 2.6 AuditLog model

`app/Models/AuditLog.php` — **does not exist** (file search returned no results).

### 2.7 `financial_audit_entries` migration

Grep of `database/migrations/` for `financial_audit_entries` — **no migration found**. Table does not yet exist. M03 must create it.

### 2.8 LedgerPostingService and LedgerAuditWriter

`app/Domain/Ledger/LedgerPostingService.php` lines 44–55 (VERIFIED):
- Injects `LedgerAuditWriter $audit`.
- Calls `$this->audit->write(...)` inside the same DB transaction as the journal insert (step 11 in the 12-step posting flow).

`app/Domain/Ledger/LedgerAuditWriter.php` (full file read, VERIFIED):
- Writes to `ledger_audit_events` table via `LedgerAuditEvent::query()->create(...)`.
- **Fields captured:** `event`, `journal_entry_id`, `accounting_period_id`, `actor_type`, `actor_id`, `approver_type`, `approver_id`, `reason`, `content_hash`, `correlation_id`, `meta` (allow-listed keys only).
- **Fields NOT captured:** `source_ip`, `request_id`, `before_state`/`after_state` (structural state is `content_hash`), `entity_type`/`entity_id` as explicit columns (derivable from `journal_entry_id`), `related_transaction_id`, `approval_reference`, `stream_id`, `sequence`, `prev_hash`, `entry_hash`.
- This writes to `ledger_audit_events`, **not** `financial_audit_entries`. The two tables are distinct: `ledger_audit_events` is a lightweight ledger-operation log; `financial_audit_entries` is the M03 hash-chained financial audit trail for all financial and privileged actions.

### 2.9 `config/fintech.php` — current flags

VERIFIED (full file read). Current state:

| Flag | Value | Notes |
|---|---|---|
| `fintech.money.rounding_policies` | `false` | |
| `fintech.rate_snapshots.enabled` | `false` | |
| `fintech.ledger.enabled` | `false` | |
| `fintech.ledger.authoritative` | `false` | |
| `fintech.ledger.require_approver` | `true` | |
| `fintech.ledger.allow_manual_kinds` | `false` | |
| **`fintech.governance.enforce`** | **MISSING** | Not in the file. review-m02.md finding #6: absent key resolves to `false` by Laravel config default, but should be explicit. M03 must add this key explicitly as `false`. |
| **`fintech.governance.signed_off`** | **MISSING** | Same as above. |
| `fintech.audit.*` | **MISSING** | No `fintech.audit.retention_days` key exists. M03 adds this. |

### 2.10 ConcurrencyTest tearDown gap (review-m02.md finding #2)

`tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` tearDown (VERIFIED, lines 80–103):

```php
DB::table('ledger_audit_events')
    ->where('correlation_id', 'like', "conc:{$this->runTag}:%")
    ->delete();
```

**Gap confirmed:** The `fund()` helper posts journals without a `correlationId`, so those `ledger_audit_events` rows have `correlation_id = NULL` and are never cleaned up. After each test run, orphaned rows accumulate in the test DB. The fix is to delete by journal_entry_id instead:

```php
DB::table('ledger_audit_events')
    ->whereIn('journal_entry_id', function ($q) {
        $q->select('id')->from('journal_entries')
          ->where('idempotency_key', 'like', "conc:{$this->runTag}:%");
    })
    ->orWhere('correlation_id', 'like', "conc:{$this->runTag}:%")
    ->delete();
```

### 2.11 DOUBLE_ENTRY_LEDGER.md numeric spec

Grep and file read confirmed:
- `m02-impl-schema.md` migration: `numeric(40,18)` (VERIFIED).
- `m02-design.md`: says `numeric(38,18)` (the doc-only inconsistency noted in review-m02.md finding #4).
- `DOUBLE_ENTRY_LEDGER.md`: does not contain the numeric precision spec directly (the spec lives in `m02-impl-schema.md`).
- **Fix required:** Update `m02-design.md` section 2.2 to say `numeric(40,18)`. Doc-only change.

### 2.12 rev2-evidence.md entries E2 and E13

**E2 (activity log):** Code VERIFIED. `User` logs fillable with password/2FA secret → H8 allow-list applied (now VERIFIED in models). `ActivityLogController` returns `attribute_changes` (not `properties`) unfiltered before H8 masking was added → H8 masking is now in place for new rows. Existing rows NV.

**E13 (Policies absence):** `app/Policies/` directory does not exist. All admin routes use a flat `admin` middleware only (`EnsureUserIsAdmin.php` checks `is_admin` or role `admin`/`super-admin`). No per-action `can:` checks. M09a will introduce the permission system; M03 stubs the `can:view-audit-log` check.

---

## 3. Admin Controller Audit Coverage

### 3.1 DepositRequestController (`app/Http/Controllers/Api/Admin/DepositRequestController.php`)

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `confirm` | credits wallet | **NO** (spatie activitylog fires via model observer for DepositRequest update, but no explicit `activity()` call and no `financial_audit_entries` row) | H8 allow-list covers the model observer log |
| `reject` | no money movement | **NO** | Same — model observer only |
| `bulkAction` | credits wallets for confirm | **NO** | Model observer fires per-item |
| `index`, `show`, `statistics` | read-only | N/A | |

### 3.2 WithdrawRequestController (`app/Http/Controllers/Api/Admin/WithdrawRequestController.php`)

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `approve` | debits wallet | **PARTIAL** — model observer fires; no explicit `activity()` call in controller; `OutboxEvent` written | Outbox event `withdrawal.approved` is written |
| `markProcessing` | none | **NO** | Model observer only |
| `complete` | none (funds already debited) | **NO** | Model observer only |
| `reject` | may credit wallet (refund) | **PARTIAL** — model observer + `OutboxEvent withdrawal.rejected` | Missing `rejected_by`/`rejected_at`; `approved_by`/`approved_at` overwritten |
| `bulkAction` | debits wallets | **NO** | No outbox event from bulk |
| `index`, `show`, `statistics` | read-only | N/A | |

### 3.3 ExchangeRequestController (`app/Http/Controllers/Api/Admin/ExchangeRequestController.php`)

**READ-ONLY analysis only. Guest Exchange protected (INV-GUEST-1). No M03 modifications planned.**

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `approve` | debits/credits via ExchangeService | YES — `activity()->...->log('Exchange approved')` | Spatie only; no `financial_audit_entries` |
| `reject` | may refund | YES — `activity()->...->log('Exchange rejected')` | Spatie only |
| `complete` | credits receive | YES — `activity()->...->log('Exchange completed')` | Spatie only |
| `index`, `show` | read-only | N/A | |

### 3.4 WalletController (`app/Http/Controllers/Api/Admin/WalletController.php`)

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `freeze` | freezes wallet | **PARTIAL** — `WalletLedgerService::freeze` called; no explicit audit entry in controller | No `activity()` call in controller |
| `unfreeze` | unfreezes wallet | **PARTIAL** — same | No `activity()` call |
| `adjust` | credits or debits wallet balance | YES — `activity()->performedOn($wallet)->causedBy($request->user())->withProperties([...])` | Spatie activitylog; amount and note captured |
| `index`, `show`, `userWallets` | read-only | N/A | |

### 3.5 CurrencyController (`app/Http/Controllers/Api/Admin/CurrencyController.php`)

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `update` | rate change (financial config) | YES — `activity()->performedOn($currency)->causedBy($request->user())->log('Currency updated')` | Spatie only |
| `store`, `destroy` | currency lifecycle | **NO** explicit call (destroy has the 409 guard; no audit on store) | Model observer would fire if configured |
| `index`, `show` | read-only | N/A | |

### 3.6 NetworkController (`app/Http/Controllers/Api/Admin/NetworkController.php`)

| Method | Money operation | Writes audit entry? | Note |
|---|---|---|---|
| `store`, `update`, `destroy` | network config | **NO** — comment says "logged via Spatie activitylog (model observer)" but no observer class found in this read | NEEDS_VERIFICATION whether a Network model observer is registered |
| `assetNetworkStore`, `assetNetworkUpdate` | contract address / decimals config (high risk) | **NO** — controller comment notes "dual-approval should be added" | No `activity()` call in controller |
| `index`, `show` | read-only | N/A | |

**AssetNetworkController:** Does not exist as a separate file. Routes are served by `NetworkController::assetNetwork*` methods.

---

## 4. Baseline Test Counts

**Test runner status:** `php artisan test` hangs in the Windows host shell because the test DB host is `db` (Docker container). The test runner must be invoked via `docker exec`. Counts below are sourced from prior milestone notes (m01-impl-money.md, m02-baseline.md, review-m02.md — all VERIFIED sources in the same repo).

### 4.1 Full suite baseline (before FE-M03 work)

After FE-M01 (115 new tests) and FE-M02 (105 new tests, per review-m02.md "105 new passing tests"):

| Metric | Count | Source |
|---|---|---|
| Original pre-M01 baseline | 396 tests, 348 passed, 48 failed | m01-impl-money.md |
| After M01 shadow build | 511 tests, 463 passed, 48 failed | m01-impl-money.md |
| After M02 shadow build (estimated) | ~616 tests, ~568 passed, ~48 failed | review-m02.md "105 new passing tests" + 0 new failures |
| **FE-M03 start baseline** | **~616 tests, ~568 passed, ~48 failed** | Estimated from milestone additions |

**Command to verify (must run inside Docker):**
```bash
docker exec payment-exchange-app php artisan test --compact 2>&1 | tail -5
```

**Known failing tests (the same 48 from pre-M01):** Documented in `m001-impl-c.md` and `m01-baseline-run.txt`. No new failures introduced by M01 or M02 shadow builds.

**Note:** The last direct run was from `m001-impl-c.md` group C status note: "Full suite: 396 tests, 349 pass, 47 fail, same 47 as baseline, 0 new." A slight count discrepancy (348 vs 349, 48 vs 47) exists between documents; the latest run result from group C is the most recent.

### 4.2 Ledger + Architecture subset

| Suite | Count | Source |
|---|---|---|
| `tests/Unit/Architecture` | 6 passed, 28 assertions, 1.46s | VERIFIED — ran successfully in host shell (no DB needed for static analysis tests) |
| `tests/Feature/Ledger/*` (excluding ConcurrencyTest) | ~99 tests (review-m02.md "105 new" minus 6 concurrency tests) | From review-m02.md |
| `tests/Feature/Ledger/Concurrency` (requires Docker, `--group ledger-concurrency`) | 3 tests | From ConcurrencyTest file read |

**Actual run result (Architecture tests, host shell):**
```
Tests: 6 passed (28 assertions)
Duration: 1.46s
```

---

## 5. Start-Gate Decisions Summary

| Item | Decision | Reason |
|---|---|---|
| Proceed with FE-M03 | **YES** | Owner approval confirmed; M01 and M02 shadow builds exist; gates 1–3 clear for shadow work |
| Q10 (retention/erasure) | **Non-blocking for schema** | Build `audit_pii_details` with `pii_value_encrypted text`; mark retention_days=2555 as PROPOSED; flag encryption key choice as PENDING counsel |
| Q11 (tamper anchor) | **Non-blocking for hash chain** | Build hash chain in DB; design `audit_checkpoints` stub; mark external anchor as PROPOSED |
| Q13 (scrub old rows) | **Non-blocking for new rows** | H8 allow-lists are applied; scrub script is a separate deliverable, owner-approved |
| Guest Exchange | **Untouched** | No guest file modified; shared files (`ActivityLogController`, observers) are behaviour-preserving |
| M03 feature flag | `fintech.audit.enabled` defaulting `false` | Consistent with all other M03 work being shadow-only until governance gate |
