# FE-M02 design: authoritative double-entry ledger (shadow-only build)

Status: design for the three implementation steps. No application code is written in this step.
Inputs read: `m02-task.md`, `m02-baseline.md`, roadmap FE-M02 section, architecture 4.2, 4.2.1, 4.3, 14, 15.3, gap rows 2.1 to 2.7, and the existing code listed in section 1.
Scope rule: everything is additive, OFF by default and not called by any live flow. Guest Exchange is not touched, not wired and not read for posting (section 17).

Decisions below are labelled D-M02-n. Each has a one or two sentence reason. Items that need a human are labelled NEEDS_DECISION or NEEDS_VERIFICATION.

---

## 0. Design principles (the few rules every section follows)

1. **New code path, legacy path untouched.** `app/Services/LedgerService.php`, `WalletLedgerService`, `OrderService` and every live caller get zero edits. New rows are marked `engine = 'v2'`. Legacy rows keep `engine = 'legacy'` and keep working exactly as today.
2. **DB triggers change nothing for legacy writers except what legacy code never does** (DELETE, TRUNCATE, editing posted data). The one legacy UPDATE that exists, `LedgerService::reverse()` (`reversal_of` set on the new row, `status` set to `reversed` on the old row), stays allowed in the legacy branch of the trigger.
3. **Stricter rules (positive amounts, one-sided lines, per-asset balance, required metadata) apply to `v2` journals only.** Applying them to legacy rows would change live behaviour. Example: `recordOrderSellLeg` posts a zero fee line (debit 0, credit 0) today. A global CHECK would make that live call fail. Global CHECKs are stage 1 of section 6, after a data audit and owner approval.
4. **Policy is data, not code.** Account types, mappings and periods are tables. PROPOSED rows are seeded `enabled = false`. The posting service refuses to use anything not enabled.
5. **Money is a decimal string end to end** (`Money`, `AssetId`, `DecimalString` from FE-M01). No float, no `bc*` on user input in new code.
6. **Holds are off-ledger.** The ledger code never reads or writes `balance_holds`, and there is no reserved-funds account (INV-HOLD-1, D-01, D-02).

---

## 1. Reuse mapping (existing -> how reused)

| Existing item | Path | How FE-M02 reuses it | Edit to existing file |
|---|---|---|---|
| `ledger_accounts` table | `2026_08_31_140000_create_ledger_tables.php` | Remains the account table. Add columns for chart-of-accounts type, class, normal side, parent, purpose, dimensions. Legacy `account_type` enum stays untouched and is not extended (Postgres enum is a varchar + CHECK; extending it needs a rewrite of the CHECK, so the new type lives in a new column). | New migration only |
| `journal_entries` table | same | Remains the journal header. Reuse `uuid`, `reference_type`, `reference_id` (= source transaction reference), `description`, `status` (`pending` = draft inside a transaction, `posted`, `reversed`), `reversal_of`, `actor_type`, `actor_id`. Add idempotency, time, period, adjustment, approver, evidence columns. | New migration only |
| `ledger_postings` table | same | Remains the entry line (this is the "entry/posting" level). Reuse `debit`, `credit`, `currency_id`, `description`. Add dimensions, `line_no`. Widen amount scale (D-M02-3). | New migration only |
| `balance_holds` | same | Not touched (FE-M04). Documented only. | none |
| `outbox_events` + `OutboxEvent` | `2026_10_18_181524_*`, `app/Models/OutboxEvent.php` | Posting writes one `OutboxEvent` row in the same transaction. Relay is the existing `PublishOutboxEvents`. | none |
| `OutboxEventFactory` | `app/Services/OutboxEventFactory.php` | Pattern only. Its `envelope()` is private, so the ledger gets its own builder with the same envelope keys (`event_id`, `event_type`, `event_version`, `occurred_at`, `producer`, `correlation_id`, `causation_id`, `entity`, `data`). | none |
| `Money`, `AssetId`, `DecimalString` | `app/Domain/Money` | Every amount entering the posting service is parsed to `Money` at the asset's decimals. | none |
| `AssetRegistry`, `currencies.asset_key`, `currencies.legacy_pooled` | `app/Domain/Assets`, `2026_11_21_000002_*` | `currency_id` is the canonical asset (D-08: one `currencies` row = one `asset_key`). The service resolves `asset_key` and rejects `legacy_pooled` currencies except for `entry_kind = 'reclass'`. | none |
| `rate_snapshots` (immutable) | `2026_11_21_000001_*` | FX journals reference a snapshot via `rate_snapshot_id` (restrict FK). | none |
| `rate_snapshots_immutable()` trigger pattern | same file, lines 72 to 81 | Same `DB::unprepared` plpgsql style, pgsql-only guard (`DB::getDriverName() === 'pgsql'`), forward-only functions, explicit `down()`. | none |
| `config/fintech.php` | `config/fintech.php` | Add a `ledger` block (section 14). | Add keys only |
| `AssetRegistryBackfillPlan` | `app/Console/Commands` | Pattern for read-only commands that refuse `--apply`. | none |
| `LedgerAccount`, `JournalEntry`, `LedgerPosting` models | `app/Models` | Extended: `$fillable`, casts, relations, extra guards. Existing behaviour and the existing JSON shape returned by `InternalInvestigationController` are unchanged (the `decimal:8` cast on `LedgerPosting` stays). | Yes (additive), see section 18 |
| `LedgerService` | `app/Services/LedgerService.php` | Not called and not edited. Legacy callers keep using it. Its per-currency query `verifyGlobalBalance` and `ReconciliationService::reconcileLedgerInvariant` keep working because v2 journals are balanced per currency and share the tables. | none |
| `ReconciliationService::reconcileLedgerInvariant` | `app/Services/ReconciliationService.php:162` | Unchanged. The new trial balance command is the richer read-only check. Rewiring the reconciliation job is FE-M08. | none |
| `CurrencyController` reference check (H4) | `Admin/CurrencyController.php:22-23` | Already lists `ledger_accounts` and `ledger_postings`. Unchanged. | none |
| Test base | `tests/TestCase.php` | Uses `DatabaseTransactions` against the already-migrated `paymentexchange_test`. Migrations are applied by hand (`docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate --force`). New tests follow this. | none |

Not reused, with reason: `LedgerService::post/reverse` (per-asset check missing, no idempotency, no lock, status via update; replacing them in place would change live behaviour); `LedgerAccount::findOrCreateFor` (auto-creates accounts from any string, which contradicts a validated chart of accounts).

---

## 2. Additive schema delta

All migrations are PostgreSQL-first (`DB::getDriverName() === 'pgsql'` guard around trigger and CHECK SQL, as `rate_snapshots` does). They add columns, tables, indexes, functions and triggers. No existing column is dropped or retyped except the lossless widening in D-M02-3. Names use the `2026_11_22_*` prefix (latest existing is `2026_11_21_000002`).

### 2.1 Migration A `2026_11_22_000001_ledger_foundation_schema.php` (schema)

**New table `ledger_account_types`** (chart-of-accounts configuration)

| Column | Type | Notes |
|---|---|---|
| `code` | varchar(40) PK | e.g. `USER_LIABILITY` |
| `account_class` | varchar(12) | `ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, `EXPENSE`; CHECK in list |
| `normal_side` | char(1) | `D` or `C`; CHECK matches class (ASSET, EXPENSE = D; LIABILITY, EQUITY, REVENUE = C) |
| `allowed_owner_types` | jsonb | subset of `user`, `platform`, `provider`, `treasury`, `exchange` |
| `allow_negative_default` | boolean | default false |
| `legacy_account_type` | varchar(40) null | proposed link to the legacy enum value, informational |
| `status` | varchar(12) | `PROPOSED` or `APPROVED`; CHECK |
| `enabled` | boolean default false | only enabled types can create accounts |
| `approved_by`, `approved_at`, `approval_ref` | null | filled by the human review step |
| `notes` | text null | |
| `created_at`, `updated_at` | | |

**New table `ledger_account_mappings`** (posting-rule proposals; data only, nothing reads them to post in M02 except the resolver, which refuses disabled rows)

`id`, `event_type` (e.g. `deposit_confirmed`), `leg_role` (e.g. `customer`, `treasury`, `fee`), `side` (`D`/`C`), `account_type_code` (FK to `ledger_account_types.code`, `restrictOnDelete`), `owner_scope`, `status` (`PROPOSED`/`APPROVED`), `enabled` default false, `approved_by`, `approved_at`, `notes`, timestamps. Unique `(event_type, leg_role, side)`.

**New table `accounting_periods`**

`id`, `code` unique (e.g. `2026-11`), `starts_at` timestamptz, `ends_at` timestamptz, `status` (`open`, `closed`; the value `closing` is reserved, not used in M02), `closed_at`, `closed_by_type`, `closed_by_id`, `close_reason`, `trial_balance_hash` (sha256 of the per-asset, per-account totals at close), `created_at`, `updated_at`. CHECK `ends_at > starts_at`. Unique `starts_at`. Non-overlap is checked by the service under `pg_advisory_xact_lock` and by a trigger (section 4.5); a `btree_gist` exclusion constraint is not used because it needs an extension (NEEDS_VERIFICATION whether the managed DB allows extensions).

**New table `ledger_audit_events`** (append-only evidence written in the posting transaction; the full audit trail is FE-M03)

`id`, `event` (`journal_posted`, `journal_reversed`, `journal_adjusted`, `period_closed`, `period_opened`), `journal_entry_id` null (`restrictOnDelete`), `accounting_period_id` null (`restrictOnDelete`), `actor_type`, `actor_id`, `approver_type`, `approver_id`, `reason` null, `content_hash` char(64) null, `correlation_id` null, `request_id` null, `meta` jsonb (no PII, no secrets, validated by the writer against an allow-list of keys), `created_at`. Same immutability triggers as postings.

**New columns on `journal_entries`** (all nullable or defaulted, so existing rows are valid)

| Column | Type | Purpose |
|---|---|---|
| `engine` | varchar(8) default `legacy` | `legacy` or `v2`; CHECK in list; immutable |
| `idempotency_key` | varchar(191) null | plain UNIQUE index (Postgres allows many NULLs, and a plain unique index lets `ON CONFLICT (idempotency_key)` work) |
| `content_hash` | char(64) null | sha256 of canonical content; detects same key with different content |
| `posting_reference` | varchar(40) null, UNIQUE | returned to callers, `LJ-` + ULID |
| `entry_kind` | varchar(20) null | `standard`, `reversal`, `correction`, `adjustment`, `opening_balance`, `reclass`, `fx_conversion`; CHECK |
| `booked_at` | timestamptz null | system booking time, set by the service |
| `value_date` | date null | economic effect date; may be earlier than booking |
| `accounting_period_id` | FK `accounting_periods`, `restrictOnDelete`, null | period of `booked_at` |
| `posted_at` | timestamptz null | set at the draft to posted transition |
| `adjustment_of_id` | FK self, `restrictOnDelete`, null | original of a correction or adjustment |
| `reversed_by_id` | FK self, `restrictOnDelete`, null | filled on the original at reversal |
| `reversed_at`, `reversal_reason` | null | |
| `reason` | text null | required for reversal, correction, adjustment, opening_balance, reclass |
| `approver_type`, `approver_id` | null | structural approver evidence (maker-checker engine is M09b) |
| `correlation_id`, `workflow_id`, `source_event_id` | varchar(64) null | joins with audit, outbox and AGIO (architecture 4.2) |
| `rate_snapshot_id` | FK `rate_snapshots`, `restrictOnDelete`, null | FX evidence |

Existing `reversal_of` (self FK, `nullOnDelete`) is reused for the reversal row pointing at its original. It is not altered here (stage 2). Indexes: `(engine, status)`, `(accounting_period_id)`, `(reference_type, reference_id, entry_kind)` (non-unique; D-M02-2), unique partial `(reversal_of) WHERE engine = 'v2' AND reversal_of IS NOT NULL` (one reversal per original), `(adjustment_of_id)`, `(correlation_id)`.

CHECKs on `journal_entries` (cannot affect legacy rows because they are conditional on `engine = 'v2'`):

- `je_v2_posted_complete`: `engine = 'legacy' OR status = 'pending' OR (idempotency_key IS NOT NULL AND content_hash IS NOT NULL AND posting_reference IS NOT NULL AND entry_kind IS NOT NULL AND booked_at IS NOT NULL AND posted_at IS NOT NULL AND value_date IS NOT NULL AND accounting_period_id IS NOT NULL)`.
- `je_v2_reversal_link`: `engine = 'legacy' OR ((entry_kind = 'reversal') = (reversal_of IS NOT NULL))`.
- `je_v2_reason_required`: `engine = 'legacy' OR entry_kind IN ('standard','fx_conversion') OR (reason IS NOT NULL AND length(trim(reason)) > 0)`.
- `je_v2_adjustment_link`: `engine = 'legacy' OR (entry_kind IN ('correction','adjustment')) = (adjustment_of_id IS NOT NULL)`.

**New columns on `ledger_accounts`**

`account_type_code` (varchar(40) null, FK `ledger_account_types.code`, `restrictOnDelete`), `account_class`, `normal_side` (copied from the type at creation, immutable), `parent_id` (self FK `restrictOnDelete`, null; hierarchy for reporting), `purpose` varchar(40) null (e.g. `fx`, `rounding`, `pooled_legacy`), `engine` varchar(8) default `legacy`, dimension defaults `dim_provider_id`, `dim_treasury_id`, `dim_exchange_id` (bigint null). User and wallet dimensions come from `owner_type = 'user'` / `owner_id`. Unique index for v2 accounts: `(owner_type, COALESCE(owner_id, 0), currency_id, account_type_code, COALESCE(purpose, '')) WHERE engine = 'v2'`. Legacy accounts keep `account_type_code NULL` until an accountant reviews the mapping (no automatic reclassification).

**New columns on `ledger_postings`** (append-only table; nullable)

`line_no` smallint null (unique `(journal_entry_id, line_no)` partial where not null), `dim_user_id`, `dim_wallet_id`, `dim_provider_id`, `dim_treasury_id`, `dim_exchange_id` (bigint null, indexed with `currency_id`). Dimensions are plain bigints without FK on purpose: an FK to `users` or `wallets` with any delete action would either cascade (forbidden) or add a restrict coupling to tables other milestones own. Existence is validated by the service. `wallet_id` is `wallets.id` (NEEDS_VERIFICATION of the `wallets` column names in step 3, read the migration before writing the validator).

### 2.2 Migration B `2026_11_22_000002_ledger_widen_amount_scale.php` (D-M02-3)

**Problem found.** `ledger_postings.debit/credit` are `decimal(30,8)`. Assets with more than 8 decimals (ETH has 18) would be silently rounded by Postgres on insert. That breaks per-asset balance and exactness.
**Decision D-M02-3.** Widen `ledger_postings.debit` and `credit` to `numeric(40,18)`. This is lossless for existing values. It is a separate migration so it can be approved or held independently. The `down()` refuses to narrow if any row has a non-zero digit beyond scale 8. Existing `decimal:8` model cast is kept (legacy JSON shape unchanged); v2 code reads raw strings (`getRawOriginal`, query builder).
**Risk.** Changing scale rewrites the table under an ACCESS EXCLUSIVE lock. Test DB has 0 rows; production size is NEEDS_VERIFICATION, so this migration is never run outside the test DB without the start-gate 3 and 4 evidence (staging copy, backup and restore test). Until then the service reads `config('fintech.ledger.amount_scale')` (default 8) and rejects amounts with more digits; the test DB sets 18.

### 2.3 Migration C `2026_11_22_000003_ledger_immutability_triggers.php` (forward-only functions and triggers, pgsql only)

Described in section 4. Separate file so triggers can be dropped by a documented manual rollback without touching columns. `down()` drops triggers and functions and is documented as break-glass only.

### 2.4 Migration D `2026_11_22_000004_seed_proposed_chart_of_accounts.php`

Inserts PROPOSED rows into `ledger_account_types` and `ledger_account_mappings`, all `enabled = false`, `status = 'PROPOSED'`. Idempotent (`insertOrIgnore` by key). `down()` deletes only rows where `status = 'PROPOSED'` and `approved_at IS NULL`. Seeds are in a migration, not a seeder, so the test DB has them (section 3 lists them). Seeding is data, not behaviour: with everything disabled, the service cannot create an account.

### 2.5 Backfill notes

- New columns on existing tables are nullable or defaulted (`engine = 'legacy'`). No existing row is rewritten. `ADD COLUMN ... DEFAULT 'legacy'` is metadata-only on PostgreSQL 11+.
- Legacy journals are never converted to v2. The opening balance of each customer account at cut-over is an `entry_kind = 'opening_balance'` journal approved by a human (Q9 proposed default). Applying it is blocked; M02 ships only the read-only plan in section 11 (`fintech:ledger-shadow-compare`).
- Pre-checks that the later FK and CHECK stages need are in section 6 (duplicate audit queries on `journal_entries`, zero/negative lines).
- `down()` of Migration A drops new tables and columns in reverse order, but refuses (throws) if any `engine = 'v2'` journal exists, because dropping would destroy posted financial records. Rolling back with v2 data present is a restore-from-backup operation, documented in `DOUBLE_ENTRY_LEDGER.md`.

---

## 3. Chart-of-accounts configuration model and validation

**Model.** `ledger_account_types` is the configurable chart skeleton (class, normal side, owner scopes, negative policy). `ledger_accounts` are instances per owner and asset. `ledger_account_mappings` map business events to account types. `parent_id` gives optional hierarchy for reporting.

**Required subtypes (from the brief)**, class and normal side as PROPOSED, needing accountant review (Q32, G1):

| Code | Class | Normal | Owner scopes | allow_negative |
|---|---|---|---|---|
| CASH | ASSET | D | platform | no |
| BANK | ASSET | D | platform, treasury | no |
| CUSTODY | ASSET | D | platform, treasury | no |
| USER_LIABILITY | LIABILITY | C | user | no |
| PROVIDER_RECEIVABLE | ASSET | D | provider | yes |
| PROVIDER_PAYABLE | LIABILITY | C | provider | yes |
| CLEARING | ASSET | D | platform | yes |
| SUSPENSE | LIABILITY | C | platform | yes |
| FEE_REVENUE | REVENUE | C | platform | no |
| NETWORK_FEE_EXPENSE | EXPENSE | D | platform | no |
| FX_GAIN | REVENUE | C | platform | no |
| FX_LOSS | EXPENSE | D | platform | no |
| OPERATIONAL_EXPENSE | EXPENSE | D | platform | no |

Additional PROPOSED types, also disabled: `FX_CLEARING` (class ASSET, normal D, allow_negative yes; per-asset account used by section 8), `ROUNDING_ADJUSTMENT` (EXPENSE, D; Q4 residual), `FUNDS_IN_TRANSIT` (ASSET, D; architecture 15), `OPENING_BALANCE_EQUITY` (EQUITY, C; only for `opening_balance` journals). Legacy mapping column `legacy_account_type` is informational (`customer_asset` and `customer_liability` both look like `USER_LIABILITY`; the legacy code treats `customer_asset` as credit-positive, which is why no automatic reclassification is done).

**Validation (service `ChartOfAccounts`, `app/Domain/Ledger/ChartOfAccounts.php`)** when creating or resolving an account:

1. Type exists and `enabled = true`. Disabled or unknown type: `AccountTypeNotEnabledException`. (This is why PROPOSED defaults are inert.)
2. `owner_type` is in the type's `allowed_owner_types`; `owner_id` present exactly when the owner type needs one.
3. Currency exists, `status = active`, `asset_key` not null; `legacy_pooled` currencies only for a `purpose = 'pooled_legacy'` account.
4. `account_class` and `normal_side` are copied from the type and then immutable (trigger).
5. `allow_negative` defaults from the type and can only be set to true if the type's default is true.
6. Uniqueness by the v2 unique index; `createOrGet` is race-safe with `INSERT ... ON CONFLICT DO NOTHING` then select.
7. Parent, if given, has the same currency and a compatible class; no cycles (depth check up to 5).
8. Account `code` generated by the service (`<OWNER>-<ownerId>-<ASSETKEY-slug>-<TYPE>[-<PURPOSE>]`); callers never pass it.

`ChartOfAccounts::resolveMapping(event, role)` returns an account type only when the mapping row is `enabled` and `status = 'APPROVED'`; otherwise `MappingNotApprovedException`. No live code calls it in M02.

Nothing here enables an accounting policy: a human flips `enabled` and `status` through a reviewed SQL or the future M09b flow; M02 provides no endpoint or command that does it.

---

## 4. Immutability design

### 4.1 Journal states

`pending` (draft) exists only inside the service's DB transaction. The service inserts the journal as `pending`, inserts the lines, validates, then performs one `UPDATE ... SET status = 'posted'`. A failed or rolled-back transaction leaves nothing. Therefore no committed v2 journal is ever in `pending`; any such row is an integrity finding (trial balance check 7).

### 4.2 Trigger functions (pgsql; one migration; `SECURITY INVOKER`; `SET search_path = public` inside each function)

**`ledger_postings`**

| Trigger | Event | Rule |
|---|---|---|
| `ledger_postings_no_update` | BEFORE UPDATE, row | always `RAISE EXCEPTION 'ledger_postings are immutable'` |
| `ledger_postings_no_delete` | BEFORE DELETE, row | always raise. This also stops FK cascades from `journal_entries`, `ledger_accounts` and `currencies` (referential cascade actions fire row triggers on the referencing table). |
| `ledger_postings_no_truncate` | BEFORE TRUNCATE, statement | always raise |
| `ledger_postings_insert_guard` | BEFORE INSERT, row | Look up the parent journal `FOR SHARE`. If `engine = 'v2'`: parent `status` must be `pending`; `debit >= 0`, `credit >= 0`, exactly one is `> 0`; `currency_id` equals the account's `currency_id`; account `active` and `engine = 'v2'`. If `engine = 'legacy'`: no check (live behaviour unchanged). |

**`journal_entries`**

| Trigger | Event | Rule |
|---|---|---|
| `journal_entries_guard_update` | BEFORE UPDATE, row | see below |
| `journal_entries_no_delete` | BEFORE DELETE, row | always raise (this also blocks the `reversal_of` `nullOnDelete` path) |
| `journal_entries_no_truncate` | BEFORE TRUNCATE | always raise |

`journal_entries_guard_update` logic:

1. `NEW.engine IS DISTINCT FROM OLD.engine` or `NEW.id`, `NEW.uuid`, `NEW.created_at` changed: raise.
2. **Legacy branch** (`OLD.engine = 'legacy'`). Allowed: `updated_at` change; `status` `pending -> posted`; `status` `posted -> reversed`; `reversal_of` `NULL -> value`. Anything else raises. These are exactly the writes `LedgerService::reverse()` and the status argument of `post()` can cause. NEEDS_VERIFICATION in step 3: run `tests/Unit/LedgerServiceTest.php` (all 11) and the Order/Wallet ledger tests against the migrated DB to confirm no other legacy UPDATE exists.
3. **v2 branch.** Compute `jsonb` difference ignoring the permitted columns: `(to_jsonb(NEW) - permitted) IS DISTINCT FROM (to_jsonb(OLD) - permitted)` raises, where `permitted = ARRAY['status','posted_at','reversed_by_id','reversed_at','reversal_reason','updated_at']`. This is future-proof: any column added later is immutable by default. Then check the transition:
   - `pending -> posted`: require at least 2 postings; per-`currency_id` `SUM(debit) = SUM(credit)` and both `> 0` for every currency present; the referenced period is `open` (`SELECT ... FROM accounting_periods WHERE id = NEW.accounting_period_id FOR SHARE`); `booked_at` within `[starts_at, ends_at)`; the `je_v2_posted_complete` CHECK then applies; `posted_at` must be non-null.
   - `posted -> reversed`: require `reversed_by_id`, `reversed_at`, `reversal_reason` non-null, and that `reversed_by_id` references a journal with `reversal_of = OLD.id` and `entry_kind = 'reversal'`.
   - Any other `status` change (including `posted -> pending`, `reversed -> *`) raises.

**`accounting_periods`**: BEFORE UPDATE: `open -> closed` once (sets `closed_*` and `trial_balance_hash` non-null; no other column change); `closed -> *` raises; DELETE and TRUNCATE raise; BEFORE INSERT: new period must not overlap an existing one (`SELECT 1 ... WHERE tstzrange(starts_at, ends_at) && tstzrange(NEW.starts_at, NEW.ends_at)`), serialised by `pg_advisory_xact_lock(hashtext('accounting_periods'))`.
**`ledger_audit_events`**: UPDATE, DELETE, TRUNCATE raise.
**`ledger_accounts`**: BEFORE UPDATE: if the account has any posting, `currency_id`, `owner_type`, `owner_id`, `account_type_code`, `account_class`, `normal_side`, `engine` are immutable. `active` may be set to false (deactivation stops new v2 postings; the insert guard checks it). BEFORE TRUNCATE raises. DELETE of an account with postings is already blocked by the postings trigger (cascade). DELETE of an empty account is allowed (nothing financial is lost).
**`ledger_account_types`**: BEFORE UPDATE: `account_class` and `normal_side` immutable once any account references the type. (Enabling or approving is allowed.)

### 4.3 How the service's own transitions stay permitted

The service only ever issues: INSERT journal (`pending`), INSERT postings, UPDATE journal `pending -> posted`, and for reversals UPDATE original `posted -> reversed`. Those match the whitelisted transitions. A direct `UPDATE journal_entries SET description = ...` by anyone, including a superuser who has not disabled triggers, fails.

### 4.4 Application-level guards

1. `JournalEntry::creating`: if `engine = 'v2'`, require the in-process scope flag `LedgerWriteScope::active()` (a depth counter that only `LedgerPostingService` raises, inside its transaction); otherwise throw `LogicException`. Same for `LedgerPosting::creating` when the parent is v2.
2. `JournalEntry::updating`: v2 rows may change only the permitted columns and only inside the scope. `JournalEntry::deleting`, `LedgerPosting::deleting` and `updating` (already present), `LedgerAccount::deleting` (when postings exist) throw.
3. `LedgerPosting` and `JournalEntry` expose no `save` path for v2 outside the scope. Query-builder and raw SQL bypass hooks by design, which is why section 4.2 exists (the DB is the enforced control; hooks are early, friendly errors).
4. Existing hook that only protects `reference_type/reference_id/description` stays as is for legacy rows.

### 4.5 Limits (documented, not hidden)

- The test role `dbuser` is a PostgreSQL superuser. A superuser can `ALTER TABLE ... DISABLE TRIGGER` or `SET session_replication_role = replica`. Triggers are the enforced control against application code and ordinary roles; REVOKE of `UPDATE, DELETE, TRUNCATE` from a non-owner application role is the runbook step (Q12). Superuser disabling triggers is detected, not prevented: the verifier hashes closed periods (section 10) and `ledger_audit_events` records each close.
- `TRUNCATE ... CASCADE` firing the trigger on dependent tables must be asserted by the pg test (NEEDS_VERIFICATION, AT-M02-03).
- The daily external hash anchor is FE-M03.

---

## 5. Journal, entry, posting, period, reversal, adjustment structures

| Concept | Table / column | Rule |
|---|---|---|
| Journal | `journal_entries` row, `engine = 'v2'` | One business event. At least 2 postings. Spans one or more assets; balanced per asset. |
| Entry / posting line | `ledger_postings` row | One side only, amount `> 0` (v2), `currency_id` = account's asset. |
| Posting reference | `journal_entries.posting_reference` | Unique, returned to the caller. |
| Source transaction reference | `reference_type` + `reference_id` | Must pass the validator in section 7 step 3. |
| Booking time | `booked_at` | System clock at post time. Caller cannot set it. |
| Value date | `value_date` | Caller may set it, not later than today (UTC) and not earlier than `fintech.ledger.max_backdate_days` (default 31, PROPOSED) before booking. |
| Period | `accounting_period_id` | Period containing `booked_at`. |
| Reversal | new journal `entry_kind = 'reversal'`, `reversal_of = original.id`; original gets `status = 'reversed'`, `reversed_by_id`, `reversed_at`, `reversal_reason` | Full mirror (debit and credit swapped, same accounts, same assets). Booked now in the open period. |
| Partial correction | new journal `entry_kind = 'correction'`, `adjustment_of_id = original.id` | Caller supplies balanced compensating lines. Original stays `posted`. |
| Difference adjustment | new journal `entry_kind = 'adjustment'`, `adjustment_of_id = original.id` | Caller supplies the corrected target amounts per account and asset; the service computes the delta against the original's net per account and posts only the delta. Zero delta rejected. |
| Opening balance, reclass | `entry_kind = 'opening_balance'` / `'reclass'` | Structure supported, execution blocked (Q9, Q22, M09a). The service refuses these kinds unless `fintech.ledger.allow_manual_kinds` is true (default false). |

**Reversal rules (AT-M02-08).** Reason required; actor required; approver required when `fintech.ledger.require_approver` is true (default true) and must differ from the actor; original must be v2, `posted`, not itself a reversal, not already reversed (checked under row lock and enforced by the unique partial index on `reversal_of`); refused if the original has an `adjustment`/`correction` child that is not itself reversed (reverse the newest correction first; PROPOSED rule, needs accountant review). A reversal of a reversal is refused. A reversal does not need the original's period to be open; it books in the current open period.

**Actor rules.** `actor_type` is one of `system`, `user`, `admin`, `provider`. `agio` and any value containing `agio` is rejected with `NonAuthoritativeActorException` (INV-AGIO-1). The service has no HTTP surface in M02.

**Closed periods.** Posting always uses the current booking time, so a post can only land in the open period containing now. A correction to something booked in a closed period is a new journal in the current open period with `adjustment_of_id` or `reversal_of` linking back. The DB trigger rejects any `posted` transition into a closed period (AT-M02-07).

---

## 6. Per-asset balance rule, FX clearing, staged cascade plan

**Per-asset rule.** For every journal and for every `currency_id` (canonical asset) present: `SUM(debit) = SUM(credit)`, and both are `> 0`. No comparison across assets, ever. Enforced three times: service validation, the `pending -> posted` trigger, and the trial balance integrity check. A journal with a single asset needs at least one debit and one credit line in that asset.

**FX clearing approach (D-M02-4).** A conversion is one journal containing two per-asset balanced groups joined by one `FX_CLEARING` account per asset (a single journal keeps atomicity; linked per-asset journals would need a second idempotency link). Example, customer sells 100 USDT for 10,000 BDT at a snapshot rate:

| Asset | Line | Debit | Credit |
|---|---|---|---|
| USDT | customer `USER_LIABILITY` | 100 | |
| USDT | `FX_CLEARING` (USDT) | | 100 |
| BDT | `FX_CLEARING` (BDT) | 10,000 | |
| BDT | customer `USER_LIABILITY` | | 10,000 |

Each asset balances alone. The per-asset `FX_CLEARING` balances are the platform's open FX position and are settled by later treasury journals; unrealised revaluation and `FX_GAIN`/`FX_LOSS` recognition are not automated in M02 (Q18 accounting policy). `entry_kind = 'fx_conversion'` requires `rate_snapshot_id` when two or more assets appear. This mapping is PROPOSED (G1, Q32). Fee and rounding residual lines use `FEE_REVENUE` and `ROUNDING_ADJUSTMENT` in the same asset group, disabled until Q4 and Q32 are answered.

**Staged plan for existing cascade FKs and CHECKs (not changed in M02).**

| Stage | Change | Gate | M02 state |
|---|---|---|---|
| 0 | Triggers make every cascading delete into postings, journals and accounts-with-postings fail closed. New tables and columns use `restrictOnDelete`. | none | implemented, pg-tested |
| 1 | Duplicate and data audit queries (read-only): zero or negative lines, `journal_entries` duplicates by `(reference_type, reference_id)`, unbalanced legacy journals. Then global CHECKs `NOT VALID`, then `VALIDATE`. | staging copy, backup and restore test (start gates 3, 4), owner approval | SQL drafted in docs only |
| 2 | `ALTER` FK to `RESTRICT`, one table per migration: `ledger_postings.journal_entry_id`, `ledger_postings.ledger_account_id`, `ledger_accounts.currency_id`, `journal_entries.reversal_of`. (`balance_holds` belongs to M04.) | same, plus maintenance window | SQL drafted in docs only |
| 3 | Role split and `REVOKE UPDATE, DELETE, TRUNCATE` (Q12) | DBA runbook | runbook text only |

AT-M02-10 is therefore reported as PARTIAL: behaviour verified (deleting a currency, account or journal that has postings fails and removes nothing), catalog-level `RESTRICT` on the old FKs is stage 2.

---

## 7. LedgerPostingService API (`app/Domain/Ledger/LedgerPostingService.php`)

Namespace `App\Domain\Ledger`. Files: `LedgerPostingService`, `JournalDraft`/`JournalLine` (immutable DTOs holding `Money`), `PostingResult`, `ChartOfAccounts`, `AccountingPeriodService`, `LedgerBalanceReader`, `LedgerOutboxWriter` (interface) + `OutboxTableWriter`, `LedgerWriteScope`, `LedgerFlags`, exceptions in `Exceptions/`.

```
post(JournalDraft $draft): PostingResult
reverse(string $originalPostingReference, ReversalRequest $req): PostingResult
correct(string $originalPostingReference, JournalDraft $compensating, ...): PostingResult
adjustDifference(string $originalPostingReference, array $targetLines, ...): PostingResult
```

`JournalDraft` fields: `idempotencyKey` (required, 8 to 191 chars, `[A-Za-z0-9:_\-.]`), `entryKind`, `referenceType`, `referenceId`, `description`, `valueDate`, `actorType`, `actorId`, `approverType/Id` (nullable), `reason` (nullable), `correlationId`, `workflowId`, `sourceEventId`, `rateSnapshotId` (nullable), `lines[]` (`accountId`, `Money amount`, `side` `D|C`, dimensions, description).
`PostingResult`: `journalId`, `uuid`, `postingReference`, `contentHash`, `bookedAt`, `periodCode`, `replayed` (bool).

**`post()` sequence** (everything inside one `DB::transaction`, isolation READ COMMITTED, with `LedgerWriteScope` raised):

1. **Gate.** `LedgerFlags::enabled()` must be true, else `LedgerDisabledException`. `authoritative` is not read here.
2. **Static validation, before any query.** Idempotency key format; at least 2 lines; each amount `Money`, `> 0`, scale within `amount_scale`; `entryKind` in the allowed list (manual kinds only when `allow_manual_kinds`); `actorType` allowed (no AGIO); reason and approver rules by kind; value date window; line count at most `fintech.ledger.max_lines` (default 100).
3. **Source reference validation.** `reference_type` must be in `fintech.ledger.reference_types` (config map type to table, PROPOSED list: `deposit_request` -> `deposit_requests`, `withdraw_request` -> `withdraw_requests`, `order` -> `orders`, `provider_execution`, plus table-less manual types `opening_balance`, `asset_reclass`, `adjustment`, `fx_conversion`, `ledger_period`). For table-backed types the row must exist. **Guest guard:** an `order` row with `user_id IS NULL` (guest) is rejected with `GuestFlowNotPostableException`. This is a read only; no guest class is imported. Guest types are not in the allow-list.
4. **Idempotency pre-check** (no lock): select by `idempotency_key`. If found: same `content_hash` -> return the original `PostingResult` with `replayed = true` (no new rows, no new outbox event); different hash -> `IdempotencyConflictException`. Content hash = sha256 of canonical JSON of `entry_kind`, `reference_type`, `reference_id`, `value_date`, and lines sorted by `(account_id, side, amount)` with amounts in exact decimal strings. Actor, description and correlation ids are excluded so that a retry from another worker with different trace ids is still a replay.
5. **Lock, in the fixed order (D-M02-5):** (a) original journal row (reverse, correct, adjust only) `FOR UPDATE`; (b) the current open `accounting_periods` row `FOR SHARE`; (c) all involved `ledger_accounts` rows with `SELECT ... WHERE id IN (...) ORDER BY id FOR UPDATE`. Rule: journal, then period, then accounts ascending by id, never in any other order. Closing a period takes `FOR UPDATE` on the period row first, so it waits for in-flight posts and then blocks new ones. Deadlock-free because every path takes locks in the same global order. A `deadlock_detected` (SQLSTATE 40P01) or `lock_not_available` is retried at most 3 times with jittered backoff by a wrapper outside the transaction; the idempotency key makes retries safe.
6. **Account validation (under lock).** Each account exists, `engine = 'v2'`, `active`, its type `enabled`, `account.currency_id` = line asset, currency active and not `legacy_pooled` (except `reclass`), line owner dimensions consistent with account owner.
7. **Per-asset balance.** Group lines by `currency_id`; each group `SUM(D) = SUM(C)` and `> 0`, using `Money` (same-asset arithmetic only; `AssetMismatchException` otherwise). Multi-asset journals require `entryKind = fx_conversion` and an `FX_CLEARING` account per asset group.
8. **Non-negative check (under lock).** For each account with `allow_negative = false`, compute the post-journal balance by `normal_side` from committed postings plus this journal's lines, reading `SUM` inside the transaction after the lock. Negative result: `InsufficientBalanceException`. Holds are not read (D-M02-6): available-versus-hold checks belong to FE-M04 and posting never reduces available twice because reservations post nothing.
9. **Persist.** Insert journal `pending` with `INSERT ... ON CONFLICT (idempotency_key) DO NOTHING RETURNING id`. If it returns no row, a concurrent transaction won: select it, compare hash, return replay or conflict (the second transaction waited on the first's unique index entry until commit, so the winner is visible; READ COMMITTED). Insert lines with `line_no`. Update journal to `posted` with `posted_at`, `booked_at`, `value_date`, period id, `posting_reference` (`LJ-` + ULID), `content_hash`.
10. **Audit evidence.** Insert `ledger_audit_events` (`journal_posted`) with actor, approver, reason, hash, correlation id.
11. **Outbox event, same transaction.** `LedgerOutboxWriter::write()` inserts an `outbox_events` row, event type `ledger.journal.posted`, version `1.0`, entity `journal_entry`/uuid, data: `posting_reference`, `entry_kind`, `reference_type`, `reference_id`, per-asset debit totals (`asset_key`, decimal string), `period` code, `booked_at`. No user id, no names, no addresses (PII-free). Reversal and adjustment add `reversal_of` and `adjustment_of` posting references and use types `ledger.journal.reversed`, `ledger.journal.adjusted`.
12. **Return** `PostingResult`. On any exception the transaction rolls back and no journal, line, audit row or outbox row remains (AT-M02-04, atomicity test). The exception is logged by class and reference only, no amounts tied to users beyond ids (existing `Log` usage, no PII).

**Exceptions.** All extend `LedgerException` (a `RuntimeException`), distinct classes per rule so tests assert the rule, not the message.

**`reverse()` / `correct()` / `adjustDifference()`** run steps 1 to 12 with the lock step (a) first, then build lines from the original's raw postings (reverse: swap sides; adjustment: delta by `(account, asset)`), reuse the original `reference_type`/`reference_id`, set the links and reason, and update the original to `reversed` only for reversals. They require their own idempotency key (callers derive it, for example `reversal:<posting_reference>`).

**Reads.** `LedgerBalanceReader::balance(accountId, asOf?)` returns `Money` signed by normal side; `trialBalance(...)` is section 10.

---

## 8. Dimensions

Sub-ledger dimensions are columns on `ledger_postings`: `dim_user_id`, `dim_wallet_id`, `dim_provider_id`, `dim_treasury_id`, `dim_exchange_id` (the last means "exchange" as in a venue or exchange operation record, not Guest Exchange; NEEDS_VERIFICATION of the intended referent with the owner: if it means `exchange_requests`, this stays a plain id and no Guest table is read). Defaults derive from the account (`owner_type = user` fills `dim_user_id`; account dimension columns fill the others); a line may add more. Rules: a line's `dim_user_id` must equal the account owner when the owner is a user; dimension ids are validated for existence by the service for `user`, `wallet`, `provider`; `treasury` and `exchange` ids are accepted as opaque until FE-M12 creates those tables (NEEDS_VERIFICATION). Sub-ledger reports are `GROUP BY dim_*` queries; the control-account parity check (sub-ledger sum = GL control) is a trial balance option (`--by=user`).

---

## 9. Period close policy (PROPOSED, Q18)

- Periods are rows created by `AccountingPeriodService::open(code, starts_at, ends_at)`. Proposed calendar: monthly in UTC, no auto-creation (`fintech.ledger.auto_create_periods` default false). With no open period for now, posting fails with `NoOpenPeriodException` (fail closed).
- `close(periodCode, actor, reason)`: takes the period `FOR UPDATE` (waits for in-flight posts, blocks new ones), requires: no `pending` v2 journals in it, per-asset trial balance of v2 postings in the period is zero (debits = credits), no integrity finding in the period. It records `trial_balance_hash` (sha256 over sorted `(account_id, currency_id, sum_debit, sum_credit)` rows), `closed_at`, actor, writes `ledger_audit_events` (`period_closed`) and an outbox event, all in one transaction.
- No reopen in M02. A closed period is final; errors are corrected in the open period (section 5). A reopen would be an owner-approved, break-glass action (M09b), recorded as a requirement, not built.
- Close needs the later human control: M02 does not schedule or automate closing. Approver required when `require_approver` is true.

---

## 10. Trial balance command (`app/Console/Commands/LedgerTrialBalance.php`)

Signature: `fintech:ledger-trial-balance {--asset=} {--as-of=} {--period=} {--scope=all} {--accounts} {--by=} {--json} {--fail-on-imbalance}`. Read only. It opens no write transaction, takes no locks, writes nothing and corrects nothing. `--apply` and any fix option do not exist.

- **Totals per asset** (`currency_id` plus `asset_key`): total debit, total credit, difference, `BALANCED|UNBALANCED`. `--scope` is `all`, `v2` or `legacy`. As-of uses `booked_at` for v2 and `created_at` for legacy postings. Money formatting through `Money`/`DecimalString`, never float.
- `--accounts` adds per-account balance signed by normal side (legacy accounts use the legacy credit-minus-debit convention and are labelled). `--by=user|provider|treasury` groups by dimension.
- **Integrity checks** (each prints count and up to 20 ids): (1) a posted journal not balanced per asset; (2) fewer than 2 postings; (3) posting `currency_id` differs from the account's; (4) v2 journals missing period, booking time, key, hash, reference or audit row, or with no `outbox_events` row of the matching type; (5) `pending` v2 journal committed; (6) reversal pair does not sum to zero or original not `reversed`; (7) non-negative account with a negative balance; (8) closed period whose recomputed hash differs from `trial_balance_hash`; (9) posting in a period that was closed before `booked_at`; (10) duplicate idempotency content (hash mismatch across same reference).
- Exit code 0 when balanced and no finding; 1 with `--fail-on-imbalance` (or any finding). Output contains no user names or emails (ids only). Legacy findings are reported separately and are not an M02 regression.
- The command may be called by the existing daily reconcile job later (FE-M08); M02 does not wire it into the scheduler.

---

## 11. Shadow compare and backfill plan command (design and read-only)

`fintech:ledger-shadow-compare {--json} {--sample=} {--apply}`: reads `wallets` and the ledger customer balances per user and canonical asset, prints differences and the proposed opening-balance lines (Q9 proposed default: opening balances at cut-over). `--apply` is refused (pattern of `AssetRegistryBackfillPlan`). It opens no reconciliation cases (FE-M08) and writes nothing. It excludes wallets of guest users (none exist; guest orders have `user_id NULL`) and records the pooled-USDT legacy bucket separately (Q22). Column names of `wallets` are confirmed by reading its migration at the start of step 4 (NEEDS_VERIFICATION now). AT-M02-11 is reported as "tool implemented, real-data run blocked" because the test DB has 0 ledger rows.

---

## 12. Architectural test spec (no-direct-balance-update rule)

File `tests/Architecture/NoDirectBalanceUpdateTest.php`, plain PHPUnit, scans `app/**/*.php` as text plus token checks. It does not boot the DB.

1. **Ledger write monopoly.** Outside the allow-list (`app/Services/LedgerService.php` for the legacy engine, `app/Domain/Ledger/**`, `app/Models/{JournalEntry,LedgerPosting,LedgerAccount}.php`, and `database/`), no file may contain a write to ledger tables: `LedgerPosting::(create|insert|upsert|query\(\)->(update|delete))`, `JournalEntry::(create|insert|upsert|update|where.*->(update|delete))`, `DB::table\('(ledger_postings|journal_entries|ledger_accounts)'\)->(insert|update|delete|upsert|truncate)`, raw `INSERT INTO|UPDATE|DELETE FROM|TRUNCATE` on those tables.
2. **No direct balance write by new code.** Patterns for balance mutation: `->increment\(['"]balance`, `->decrement\(['"]balance`, `['"]balance['"]\s*=>` inside `update(`/`forceFill(`, `DB::table\('wallets'\)->.*balance`, `provider_accounts` balance updates. A frozen baseline file `tests/Architecture/baseline_balance_writers.txt` lists the current legacy writers; the implementer **generates it by running the scan** (it must not be hand-written from memory) and it records file and pattern, not line numbers. The test fails if a file not in the baseline matches, or if a baseline file loses its match without the baseline being edited (keeps the list honest). The baseline is documented as technical debt for FE-M05 and FE-M04.
3. **Domain isolation.** Files under `app/Domain/**` (including `Ledger`) contain none of the balance patterns of rule 2; `app/Domain/Ledger/**` does not reference `balance_holds`, `BalanceHold`, `wallets`, `Wallet`, `ExchangeService`, `ExchangeRequest`, or any `Guest*` class or namespace; controllers, jobs, webhooks and provider adapters (`app/Http/**`, `app/Jobs/**`, `app/Providers/**`, `app/Console/**` except the two new read-only commands) may not import `App\Domain\Ledger\LedgerPostingService` (no wiring in M02; the allow-list is empty and the test message tells the next milestone to edit the allow-list consciously).
4. **Read-only commands.** The two new commands do not contain write patterns and do not inject `LedgerPostingService`.
5. **AGIO.** `app/Domain/Ledger/**` accepts no actor type containing `agio` (assert the constant list).
6. A positive control: a scanner self-test feeds a fixture string with a violation and asserts the scanner flags it, so the test cannot pass vacuously.

---

## 13. Tests mapped to roadmap traceability IDs

Location: `tests/Unit/Ledger/` (pure: hashing, DTO validation, per-asset grouping, property tests with seeded `mt_srand`), `tests/Feature/Ledger/` (DB, `DatabaseTransactions`), `tests/Feature/Ledger/Concurrency/` (committing tests, section 13.1), `tests/Architecture/`. Invariants helper `assertLedgerInvariants()` (trial balance zero per asset, every posted v2 journal balanced per asset and has >= 2 lines, no pending, evidence rows present) is called after every operation test.

| ID | Test class (planned) | Covers |
|---|---|---|
| AT-M02-01 | `PostingBalanceTest` | balanced single-asset journal; unbalanced rejected; per-asset check rejects "balanced in total, unbalanced per asset"; FX journal through two `FX_CLEARING` accounts balances per asset |
| AT-M02-02 | `PostingIdempotencyTest` | replay returns original posting reference and creates no rows or events; same key with different content raises `IdempotencyConflictException`; missing key rejected |
| AT-M02-03 | `ImmutabilityTriggerTest` (pgsql) | Eloquent, query builder and raw SQL UPDATE, DELETE, TRUNCATE on postings, journals (non-permitted columns), audit events, closed periods all fail; allowed transitions `pending -> posted`, `posted -> reversed` succeed; legacy `LedgerService::reverse()` still works; TRUNCATE CASCADE case |
| AT-M02-04 | `PostingAtomicityTest` | forced exception from a swapped `LedgerOutboxWriter` and from a failure after the journal insert leaves no journal, line, audit row or outbox row; an exception inside an outer business transaction rolls the business row back too |
| AT-M02-05 | `Concurrency/ParallelDebitTest` | two real connections debit the same non-negative account; total never overdraws; lock order test: two journals touching accounts in opposite order complete without deadlock |
| AT-M02-06 | `Unit/Ledger/TrialBalancePropertyTest` | random sequences (seeded, 200 runs) of posts, reversals and adjustments keep the trial balance zero per asset |
| AT-M02-07 | `PeriodTest` | post with no open period fails; close with unbalanced or pending fails; after close the DB rejects a posted transition into it; correction posts in the open period linked to the original; close writes hash and audit row |
| AT-M02-08 | `ReversalTest` | reason required; reversal of reversal refused; double reversal refused (service and unique index); approver rules; AGIO actor rejected; partial correction and difference adjustment compute the delta; zero delta refused; reversal blocked by un-reversed child |
| AT-M02-09 | `NoReservationPostingTest` | the service has no hold API; a hold-like flow posts nothing; `balance_holds` untouched; marked PARTIAL (fixture replay of live flows is blocked: no wiring) |
| AT-M02-10 | `CascadeProtectionTest` | deleting a currency, an account with postings or a journal fails and deletes nothing; new FKs are `restrict` (query `pg_constraint.confdeltype = 'r'`); legacy FKs listed as stage-2 findings in the test output (not asserted `r`) |
| AT-M02-11 | `ShadowCompareCommandTest` | command is read-only, refuses `--apply`, reports a seeded difference without writing; real-data run blocked |
| AT-M02-12 | not implemented | pooled reclass blocked (Q22, M09a, M09b). The service supports the structure (`reclass` kind is refused unless `allow_manual_kinds`); one test asserts the refusal. |
| AT-M02-13 | `ChartOfAccountsTest` | disabled and PROPOSED types cannot create accounts or resolve mappings; seeded rows are all `enabled = false`; validation rules in section 3; PARTIAL (posting rules not approved, so no fee/rounding/suspense posting is exercised beyond structure) |
| AT-M02-14 | `GuestRegressionTest` + existing `GuestLiveOrderTest` | guest order reference rejected by the service; existing `GuestLiveOrderTest.php:341-347` (no new `LedgerPosting` rows from guest deposit) still passes; `git diff` path check confirms no Guest file changed |
| (new) | `TrialBalanceCommandTest` | per-asset totals, each integrity check detects a seeded defect (defects seeded with `session_replication_role = replica` inside the test transaction), exit codes, no writes, `--apply` absent |
| (new) | `FeatureFlagTest` | `fintech.ledger.enabled` default false makes `post()` throw; `authoritative` true while governance not enforced is refused by `LedgerFlags::assertAuthoritativeAllowed()` |
| (new) | `LegacyLedgerCompatibilityTest` | `tests/Unit/LedgerServiceTest.php` (11) and `OutboxEventTest` pass unchanged; legacy zero-fee leg still posts |
| (new) | `NoDirectBalanceUpdateTest` | section 12 |

Related roadmap IDs touched for traceability: INV-LEDGER-1 (AT-M02-03, 10), INV-HOLD-1/2 (AT-M02-09), INV-ASSET-2 (per-asset rule, AT-M02-01), INV-GATE-1 (FeatureFlagTest), INV-AGIO-1 (ReversalTest actor check, architecture test 5), INV-GUEST-1 (AT-M02-14), AT-QA-05 (baseline comparison).

### 13.1 Concurrency test method

`DatabaseTransactions` hides uncommitted data from other connections, so concurrency tests are a separate group (`@group ledger-concurrency`) that use committed data with unique-per-run codes and a test-only cleanup. A worker script `tests/Support/ledger_concurrency_worker.php` (boots the app, reads a JSON job from argv, posts, prints the result) is started with `proc_open` while the parent holds an open transaction on the same idempotency key or account. Cleanup runs `SET session_replication_role = replica` on the superuser test connection, deletes only the test's own rows, then restores. This is test-only and is documented as the reason triggers are not defeated in production. If `proc_open` of PHP is unavailable in the container, fall back to `pcntl_fork` (NEEDS_VERIFICATION `pcntl` loaded) and, last, to a sequential test that asserts the unique-violation SQLSTATE `23505` path of `ON CONFLICT` plus a lock-wait probe using `pg_locks`; the report must state which method ran.

---

## 14. Feature flags and configuration (`config/fintech.php`, add keys only)

```
'ledger' => [
  'enabled'               => (bool) env('FINTECH_LEDGER_ENABLED', false),        // shadow capability; service refuses to post when false
  'authoritative'         => (bool) env('FINTECH_LEDGER_AUTHORITATIVE', false),  // INV-GATE-1; refused by LedgerFlags unless governance enforced and signed off
  'amount_scale'          => (int) env('FINTECH_LEDGER_AMOUNT_SCALE', 8),
  'require_approver'      => (bool) env('FINTECH_LEDGER_REQUIRE_APPROVER', true),
  'allow_manual_kinds'    => (bool) env('FINTECH_LEDGER_ALLOW_MANUAL_KINDS', false),
  'auto_create_periods'   => false,
  'max_backdate_days'     => 31,
  'max_lines'             => 100,
  'reference_types'       => [ ... ],  // section 7 step 3
],
```

All values are PROPOSED. `LedgerFlags::assertAuthoritativeAllowed()` throws unless `config('fintech.governance.enforce')` and `config('fintech.governance.signed_off')` are both true (neither key exists today, so it always throws; M09a defines them). No `AppServiceProvider` change, no scheduler change. Existing config keys untouched. `.env` and `.env.docker` are not read or edited.

---

## 15. Production-activation gates (recorded in docs and report)

Owner context: production activation depends on business and regulatory approval of the company (Q17), after which the system goes to functional production. Until all gates below are cleared in writing, everything stays OFF or shadow-only:

1. Owner written approval for activation.
2. Legal and compliance approval of the entity and licence class (Q17; G4 where licensing applies).
3. Accountant approval of the chart of accounts and posting rules (Q32, G1), accounting basis and period calendar (Q18), rounding residual (Q4), custody and settlement treatment (Q2, Q3, Q31).
4. G2 independent ledger and custody review of design and a sample of postings.
5. FE-M09a enforced and signed off (G3, INV-GATE-1) before `fintech.ledger.authoritative` or any live wiring or reclass.
6. Start gates 3 and 4: staging verification of the five NEEDS_VERIFICATION items, fresh backup and restore test; DB role split (Q12); stage 1 and 2 of section 6.
7. Owner decisions Q9 (opening balance vs backfill) and Q22 (pooled USDT option).

---

## 16. Risks, rollback, approvals

| Risk | Mitigation / rollback |
|---|---|
| R-A: triggers block a legitimate legacy write not seen in the code | Step 3 runs the whole ledger-related test set (`LedgerServiceTest`, `OutboxEventTest`, Wallet and Order tests). Rollback: `down()` of Migration C drops triggers and functions only (no data change). |
| R-B: Migration B rewrites a large table in production | Never run outside the test DB until start gates 3 and 4 pass; separate file; `down()` guarded. |
| R-C: wrong accounting mappings | Seeds disabled and PROPOSED; no code uses them; accountant review (G1). |
| R-D: per-asset rule confusion for multi-asset journals | Only `fx_conversion` may span assets; trigger enforces per asset. |
| R-E: superuser bypass | documented limit (4.5); hash anchoring FE-M03; REVOKE runbook. |
| R-F: idempotency key collision across different business events | key is caller-supplied and namespaced by convention (`<type>:<id>:<kind>`); hash mismatch raises; format validated. |
| R-G: performance of balance sum under lock | full-scan `SUM` per touched account is acceptable for a shadow build; a running-balance projection is a recorded follow-up; step 5 records a measured post latency on the test DB (no NFR claim). |
| R-H: test DB shared with other suites | committing concurrency tests clean up their own rows and are excluded from the default `phpunit.xml` group unless run with `--group ledger-concurrency` (decision made in step 5 after checking `phpunit.xml`). |
| R-I: `dbuser` superuser hides privilege problems | stated in report; REVOKE test deferred to a non-superuser role (NEEDS_VERIFICATION). |

**Rollback of the milestone:** nothing is wired in, so switching the flag off (default) is the full rollback. Schema rollback: Migration D, C, B, A `down()` in reverse order; A refuses if v2 data exists (then restore from backup). No data is deleted by rollback of C or D.

**Human approvals required** (none are given by this design): owner approval of this design and of D-M02-1 to D-M02-7; accountant review (G1, Q32) of types and mappings before any `enabled = true`; G2 review before `authoritative`; M09a sign-off (G3); Q9, Q12, Q17, Q18, Q22 answers. Owner authorisation (explicitly not proposed) would be needed for any Guest Exchange wiring (GX-1) and for Q-new-2 below.

**New open questions raised by this design** (to be added to the report, not yet to the roadmap register):
- Q-M02-1: approve widening `ledger_postings` amounts to `numeric(38,18)` (D-M02-3) and when to run it outside the test DB.
- Q-M02-2: confirm the referent of the `dim_exchange_id` dimension (section 8).
- Q-M02-3: confirm the PROPOSED rule that a reversal is refused while un-reversed corrections exist, and the 31-day back-date window.

---

## 17. Guest Exchange protection (INV-GUEST-1)

- No file under Guest paths is edited, imported or extended. `ExchangeService.php`, `Admin/ExchangeRequestController`, `GuestLiveOrderTest` and everything in `.agents/tasks/guest-live-exchange/` stay as they are.
- The posting service rejects guest-originated `order` references (read-only check on `orders.user_id IS NULL`) and never accepts a guest reference type. No guest flow is posted.
- Existing guest tests run before and after (section 19). `git diff --name-only` against `m02-git-status-before.txt` must show no Guest path.
- Anything that would post or reconcile guest flows is recorded as REQUIRES EXPLICIT OWNER AUTHORIZATION and not built.

---

## 18. Files

**New (code)** under `app/Domain/Ledger/`: `LedgerPostingService.php`, `JournalDraft.php`, `JournalLine.php`, `PostingResult.php`, `ReversalRequest.php`, `ChartOfAccounts.php`, `AccountingPeriodService.php`, `LedgerBalanceReader.php`, `TrialBalance.php` (query object shared by the command and tests), `LedgerOutboxWriter.php`, `OutboxTableWriter.php`, `LedgerWriteScope.php`, `LedgerFlags.php`, `ContentHasher.php`, `Exceptions/*.php`. Commands: `app/Console/Commands/LedgerTrialBalance.php`, `LedgerShadowCompare.php`. Models: `app/Models/AccountingPeriod.php`, `LedgerAccountType.php`, `LedgerAccountMapping.php`, `LedgerAuditEvent.php`. Migrations A to D (section 2). Tests listed in section 13, plus `tests/Support/ledger_concurrency_worker.php` and `tests/Architecture/baseline_balance_writers.txt`.

**Modified (additive only):** `app/Models/JournalEntry.php`, `LedgerPosting.php`, `LedgerAccount.php` (fillable, casts, relations, v2 scope guards; legacy behaviour and JSON shape unchanged), `config/fintech.php` (new `ledger` block). Nothing else. Specifically not modified: `LedgerService`, `WalletLedgerService`, `OrderService`, `ReconciliationService`, `OutboxEventFactory`, `PublishOutboxEvents`, `AppServiceProvider`, `routes/*`, any controller, any Guest file, `.env*`, `agio-investigation`.

**Docs:** `docs/fintech/CHART_OF_ACCOUNTS.md`, `DOUBLE_ENTRY_LEDGER.md` (includes stage 1 and 2 SQL drafts, runbook, rollback, backfill plan), `FINANCIAL_INVARIANTS.md`; append implementation status to the roadmap FE-M02 section (same format as the FE-M01 status block); `docs/fintech/milestone-reports/FE-M02-REPORT.md`.

**API endpoints:** none. **RabbitMQ events:** outbox types `ledger.journal.posted`, `ledger.journal.reversed`, `ledger.journal.adjusted`, `ledger.period.closed`, written to `outbox_events` only when the service is called (never in M02 live paths). No consumer exists; the relay is unchanged.

---

## 19. Ordered work split for the three implementation steps

Common rules for every step: work in `e:/laravel/payments/PaymentExchange`; no commit, no staging; run everything through `docker exec payment-exchange-app ...` (the `db` host exists only in Docker); run migrations only with `-e DB_DATABASE=paymentexchange_test`; do not open `.env*`; do not touch Guest files, `.env.docker` or `agio-investigation`. Baseline: 559 tests, 511 passed, 48 failed (names in `m02-baseline-failed-names.txt`); any failure not in that list is new and must be fixed or reported.

### Step 3: `impl-schema` (schema, models, immutability, config flag)

1. Read `wallets` and `ledger`-adjacent migrations and `tests/Unit/LedgerServiceTest.php` fully; confirm the legacy UPDATE inventory for the trigger legacy branch.
2. Write Migration A (schema), B (widen), C (triggers), D (seeds) as in section 2 and 4, with `down()` and pgsql guards. Apply to `paymentexchange_test` only.
3. Add models `AccountingPeriod`, `LedgerAccountType`, `LedgerAccountMapping`, `LedgerAuditEvent`; extend `JournalEntry`, `LedgerPosting`, `LedgerAccount` additively; add `LedgerWriteScope`, `LedgerFlags`; add the `ledger` block to `config/fintech.php`.
4. Write `ImmutabilityTriggerTest`, `CascadeProtectionTest`, `ChartOfAccountsSchemaTest` (seed rows disabled, CHECKs, restrict FKs, unique index) and `LegacyLedgerCompatibilityTest`.
   Verify: `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate --force` succeeds; then `docker exec payment-exchange-app php artisan test --compact tests/Feature/Ledger tests/Unit/LedgerServiceTest.php tests/Feature/OutboxEventTest.php` all pass; migrate `rollback --step=4` then `migrate` again succeeds on the empty ledger tables; guest subset (`GuestLiveOrderTest`) still passes.

### Step 4: `impl-service` (posting service, reversals, periods, trial balance)

1. Implement `ChartOfAccounts`, `AccountingPeriodService`, `ContentHasher`, DTOs, exceptions, `LedgerBalanceReader`, `LedgerOutboxWriter` + `OutboxTableWriter`.
2. Implement `LedgerPostingService` with the 12-step `post()` sequence and `reverse`, `correct`, `adjustDifference` (section 7).
3. Implement `TrialBalance` and `fintech:ledger-trial-balance`; implement `fintech:ledger-shadow-compare` (read-only).
4. Write tests `PostingBalanceTest`, `PostingIdempotencyTest`, `PostingAtomicityTest`, `PeriodTest`, `ReversalTest`, `NoReservationPostingTest`, `FeatureFlagTest`, `TrialBalanceCommandTest`, `ShadowCompareCommandTest` with the invariants helper after every operation.
   Verify: `docker exec payment-exchange-app php artisan test --compact tests/Feature/Ledger tests/Unit/Ledger` passes; run `php artisan fintech:ledger-trial-balance --scope=all` on the test DB and record output; `--apply` refused.

### Step 5: `impl-tests-docs` (remaining tests, architecture test, docs, report)

1. Property test, lock-order and concurrency tests (section 13.1), `GuestRegressionTest`, architecture test with generated baseline (section 12). Decide group handling of committing tests after reading `phpunit.xml`.
2. Write `CHART_OF_ACCOUNTS.md`, `DOUBLE_ENTRY_LEDGER.md`, `FINANCIAL_INVARIANTS.md`; append the FE-M02 implementation status block to the roadmap (status words: implemented, blocked, skipped; AT-M02-01..14 table with honest PARTIAL/blocked entries as in section 13).
3. Run the full suite in the container (`php artisan test --compact --log-junit /tmp/m02-final.xml`); compare failed names with `m02-baseline-failed-names.txt`; report new failures separately. Confirm Guest untouched with `git status --porcelain` against `m02-git-status-before.txt`. Record post latency and trial balance timing measured on the test DB (no NFR claim).
4. Write `docs/fintech/milestone-reports/FE-M02-REPORT.md` with every field in the brief (implemented, files modified, new files, migrations, API endpoints: none, events, tests and results vs baseline, performance, security, limitations, approvals, activation gates, next-milestone dependencies, Guest untouched). Write the review hand-off.
   Verify: full suite shows 0 new failures versus baseline; all new tests pass; trial balance command exits 0 on the test DB.

### Review loop contract (unchanged)

`m02-review-loop` (max 3, abort on max): fixer first, then `semantic_reviewer` last, writing `e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/review-m02.json` with `{"verdict":"APPROVED"|"CHANGES_REQUESTED","findings":[...],"reviewDoc":"<path>"}`; the loop stops at `APPROVED`. Reviewer checklist: every D-M02 decision implemented as written; per-asset rule at service and trigger; no live wiring; legacy tests unchanged; Guest diff empty; docs state PARTIAL/blocked items honestly; no secrets or PII; flags default false.

---

## 20. Decisions recorded

| ID | Decision | Reason |
|---|---|---|
| D-M02-1 | New `engine` column; v2 rules apply to v2 rows, triggers allow the legacy writes that exist today | Keeps live behaviour identical while making new data strict |
| D-M02-2 | No unique `(reference_type, reference_id, entry_kind)`; idempotency key is the control | Partial settlements post several journals per reference; a unique index would reject valid data. The roadmap text lists it; this is a recorded deviation for owner review. |
| D-M02-3 | Widen posting amounts to `numeric(38,18)` in a separate, test-DB-only migration | `decimal(30,8)` cannot hold 18-decimal assets exactly |
| D-M02-4 | One multi-asset journal for conversions with per-asset `FX_CLEARING` | One transaction and one idempotency key; balance still checked per asset |
| D-M02-5 | Lock order: original journal, period, accounts ascending by id | One global order removes lock-order deadlocks |
| D-M02-6 | Posting service ignores holds | Reservations are off-ledger (INV-HOLD-1); FE-M04 owns available-vs-hold |
| D-M02-7 | No auto-created accounts from strings, no `findOrCreateFor` for v2; accounts come from enabled, validated types | A chart of accounts must be validated configuration, not an implicit side effect |
