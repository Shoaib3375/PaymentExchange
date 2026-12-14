# Phase 2B-1 design: hold storage on `balance_holds`, terminal expiry, hold repair

Base: `9fa7843359ca7a196504fa9d77e2bc1e60b213ef` on `fintechEngineeringIntegration`.
Status: design only. No code written in this step. All flags stay OFF; production activation is NOT approved.
Docker was not running when this design was written (npipe error). Everything below comes from reading code, not from running it. Steps 2 to 4 need Docker.

Pre-existing git state: two untracked files (`.agents/tasks/fintech-m00/review-phase2.json`, `review-phase2.md`). Not touched.

## 1. Inventory of `balance_holds` (as migrated)

Only one migration touches it: `2026_08_31_140000_create_ledger_tables.php` (create). No later migration alters it.

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| ledger_account_id | bigint NOT NULL | FK `ledger_accounts` ON DELETE CASCADE |
| amount | numeric(30,8) NOT NULL | |
| reason | varchar(255) NOT NULL | |
| reference_type | varchar(255) NULL | |
| reference_id | bigint NULL | numeric, no UUIDs |
| status | enum active/released/consumed, default active | PostgreSQL: varchar plus CHECK `balance_holds_status_check` |
| released_at | timestamp NULL | |
| created_at, updated_at | timestamp NULL | |

Indexes: PK, `(ledger_account_id, status)`, `(reference_type, reference_id)`. No unique constraint, no triggers, no other CHECKs.

### Every reader/writer today

| Location | Access | Meaning |
|---|---|---|
| `app/Models/BalanceHold.php` | model, `$fillable`, `release()`/`consume()` update status | legacy ledger-era hold |
| `app/Models/LedgerAccount.php::holds()` (and `computeAvailableBalance` ~line 134) | READ: sums active holds per `ledger_account_id` | legacy available balance |
| `app/Services/LedgerService.php::placeHold/releaseHold/consumeHold` | WRITE (create, update status) | the only legacy writer in `app/` |
| `tests/Unit/LedgerServiceTest.php` (lines ~171-191) | exercises the three methods | only callers of `placeHold`; no `app/` code calls them |
| `tests/Feature/Ledger/LedgerGatesTest::test_posting_does_not_change_balance_holds` | counts rows before/after a ledger post | must stay green |
| `LedgerGatesTest` (line 60), `NoDirectBalanceUpdateTest` (line 189) | regex scan: ledger-domain files (`app/Domain/Ledger`, v2) must not mention `balance_holds`/`BalanceHold` | HoldService must live outside those directories (it does: `app/Services/Fintech`) |
| `GuestFilesDoNotReferenceGovernanceTest`, `GuestReviewRefundCancelResolveTest`, `MonitoringEvaluatorTest` | forbid the word `BalanceHold`/`WalletHold`/`HoldService` in guest, review and monitoring-evaluator files | unchanged; new code must not leak into those files |
| `WithdrawalHoldGuardsTest`, `WithdrawalHoldMigrationTest` | Phase 2 guards assert new files do not mention `balance_holds`; migrations 2027_06_01_* contain no `balance_holds` | both MUST be updated (documented below) |

Finding: `LedgerService::placeHold` is a legacy writer. `app/` has no caller, and v2 ledger code (`LedgerPostingService`, `app/Domain/Ledger`) never touches the table. Legacy rows are "ledger-account encumbrances", amounts at 8 dp, keyed by `ledger_account_id`. Dev DB has none created by app code (to be counted in step 2 before migrating).

### Decision needed: legacy writer vs "HoldService is the only writer"

`LedgerService::placeHold/releaseHold/consumeHold` is unused outside one unit test. Options: (a) leave it, allow-list it in the single-writer test as the legacy ledger-account kind with documentation; (b) delete it (behavior change, existing unit test). **Recommended default: (a).** HoldService's wallet-kind lifecycle is the thing O1 governs, and the legacy kind never overlaps with wallet-kind rows (see discriminator). Reported as owner decision OD-1.

## 2. Mapping `wallet_holds` onto `balance_holds`

### 2.1 Discriminator and legacy isolation

Add `hold_kind varchar(20) NOT NULL DEFAULT 'ledger_account'` with CHECK `hold_kind IN ('ledger_account','wallet')`. Every existing row and every row written by `LedgerService` (which never sets it) gets the default, so legacy behavior is unchanged without touching `LedgerService`.

- `WalletHold` model: `$table = 'balance_holds'`, plus a global scope `where hold_kind = 'wallet'`, and `creating` forces `hold_kind='wallet'`. It can never return a legacy row.
- `App\Models\BalanceHold` (legacy): add a global scope `hold_kind = 'ledger_account'` (so wallet rows never appear through `LedgerAccount::holds()` or `computeAvailableBalance`). Even without it, wallet rows have `ledger_account_id IS NULL` and are not selected by `ledger_account_id = X`; the scope is belt and braces. This is a one-line change to a legacy model, required for "legacy logic never sees wallet rows".
- Raw `DB::table('balance_holds')` readers (commands, dashboard, balance reader) always add `where hold_kind='wallet'` through one helper (`HoldStore::wallet()` query builder, see 4).

Decision on class naming: keep the class name `WalletHold` and repoint with `$table`. Reasons: ~25 files and 20+ tests reference `WalletHold` constants and queries; renaming adds churn with zero safety gain; the guest-isolation regexes already match `WalletHold\w*`. The class docblock is rewritten to say storage is `balance_holds`.

### 2.2 Column mapping (`wallet_holds` to `balance_holds`)

| wallet_holds | balance_holds column | Change |
|---|---|---|
| id | id | new rows get new ids; migrated rows keep their original id when free (see 3) |
| wallet_id (FK wallets RESTRICT) | `wallet_id bigint NULL` FK wallets RESTRICT | ADD (nullable because legacy rows have none) |
| user_id (FK users RESTRICT) | `user_id bigint NULL` FK users RESTRICT | ADD |
| asset_id (FK currencies RESTRICT) | `asset_id bigint NULL` FK currencies RESTRICT | ADD |
| purpose | `purpose varchar(30) NULL` | ADD, CHECK in WITHDRAWAL/EXCHANGE/FEE/TRANSFER/MANUAL |
| reference_type varchar(100) | `reference_type` (existing, varchar 255) | REUSE |
| reference_id varchar(100) | `reference_key varchar(100) NULL` | ADD. The existing `reference_id` is bigint and cannot hold UUIDs; widening it is not additive. For wallet rows `reference_id` stays NULL and `reference_key` carries the id. Legacy readers of `(reference_type, reference_id)` therefore never match wallet rows. |
| amount numeric(40,18) | `amount` (existing numeric(30,8)) | WIDEN to numeric(40,18). Lossless for legacy values (8 dp padded). Alternative of a second amount column was rejected: it would leave two money columns and force rounding for wallet rows. Table is tiny; documented as the only non-pure-ADD change. Legacy model cast `decimal:8` keeps returning 8 dp. |
| settled_amount | `settled_amount numeric(40,18) NOT NULL DEFAULT 0` | ADD |
| state (7 values) | `state varchar(20) NULL` | ADD, CHECK 7 states. NULL for legacy rows. |
| expires_at | `expires_at timestamp NULL` | ADD |
| settled_at | `settled_at timestamp NULL` | ADD |
| released_at | `released_at` (existing) | REUSE |
| released_reason | `released_reason varchar(255) NULL` | ADD (legacy `reason` NOT NULL stays; wallet rows write `reason = 'wallet_hold:<PURPOSE>'`) |
| actor_id (FK users SET NULL) | `actor_id bigint NULL` FK users SET NULL | ADD |
| metadata jsonb | `metadata jsonb NULL` | ADD |
| (new) | `attempt smallint NOT NULL DEFAULT 1` | ADD (O3) |
| (new) | `source_wallet_hold_id bigint NULL UNIQUE` | ADD (traceability of migrated rows) |
| status (legacy enum) | `status` (existing) | wallet rows must satisfy the legacy CHECK: a BEFORE INSERT/UPDATE trigger sets `status` from `state` (PENDING/RESERVED/PARTIALLY_SETTLED/DISPUTED to `active`, SETTLED to `consumed`, RELEASED/EXPIRED to `released`). Keeps any legacy report coherent and keeps HoldService from having to know the legacy column. |
| created_at/updated_at | same | REUSE |

### 2.3 `ledger_account_id`

Make it NULLABLE (additive relaxation) and add CHECK `hold_kind <> 'ledger_account' OR ledger_account_id IS NOT NULL` so legacy rows still cannot be created without it. Alternative considered: link wallet holds to the wallet's customer ledger account. Rejected on evidence: `ledger_accounts` has no wallet FK (only `owner_type/owner_id/currency_id/account_type_code`, plus journal-line `dim_wallet_id`), a wallet may have no account (ledger flag off), and the FK is `ON DELETE CASCADE`, which would let deleting a ledger account silently delete a wallet hold. NULL is the safest. The FK cascade stays untouched for legacy rows.

### 2.4 Wallet-kind CHECKs (all `hold_kind = 'wallet' ⇒ ...`)

- `bh_wallet_required`: wallet_id, user_id, asset_id, purpose, reference_type, reference_key, state NOT NULL; `ledger_account_id IS NULL`.
- `bh_wallet_state_values`: 7 states. `bh_wallet_purpose_values`: 5 purposes.
- `bh_wallet_amount_positive`: `amount > 0`. Spec says "amount >= 0" generically; the existing `wallet_holds` rule is `> 0`, kept (zero holds are meaningless). Noted.
- `bh_wallet_settled_bounds`: `settled_amount >= 0 AND settled_amount <= amount`.
- `bh_wallet_attempt_positive`: `attempt >= 1`.
- Terminal-field coherence: `state='SETTLED' ⇒ settled_amount = amount`; `state IN ('RELEASED','EXPIRED') ⇒ settled_amount <= amount` (no change needed).
- All added with `NOT VALID` then `VALIDATE` in the same migration (table is empty or tiny, wallet rows only exist after data migration).

### 2.5 Unique key and indexes (partial, wallet kind only)

- Unique `bh_wallet_unique_attempt` on `(wallet_id, asset_id, reference_type, reference_key, purpose, attempt) WHERE hold_kind='wallet'`.
- Unique `bh_wallet_one_active_per_ref` on `(wallet_id, asset_id, reference_type, reference_key, purpose) WHERE hold_kind='wallet' AND state IN ('PENDING','RESERVED','PARTIALLY_SETTLED','DISPUTED')`: at most one active attempt per reference at DB level (concurrent retries produce exactly one active hold).
- Index `bh_wallet_asset_state (wallet_id, asset_id, state) WHERE hold_kind='wallet'`.
- Index `bh_wallet_reference (reference_type, reference_key) WHERE hold_kind='wallet'`.
- Index `bh_wallet_expiry (expires_at, state) WHERE hold_kind='wallet' AND state IN ('PENDING','RESERVED','PARTIALLY_SETTLED')`.
- Unique `bh_source_wallet_hold (source_wallet_hold_id) WHERE source_wallet_hold_id IS NOT NULL` for idempotent migration.
- Legacy indexes unchanged.

DISPUTED is treated as active for uniqueness and rollback (no code can produce it today; dispute() is out of scope). `WalletHold::ACTIVE_STATES` (balance sum) stays PENDING/RESERVED/PARTIALLY_SETTLED, unchanged, so reserved-balance math is identical.

### 2.6 DB-level terminal guard (O3)

BEFORE UPDATE trigger `balance_holds_wallet_terminal_guard` (wallet rows only): if `OLD.state IN ('SETTLED','RELEASED','EXPIRED')` then raise unless NEW is identical in every column except `updated_at`/`metadata` (allow metadata annotation? No: simpler and stricter is no change at all except `updated_at`; decision: fully immutable, raise). Also refuse any change to `wallet_id, user_id, asset_id, amount, purpose, reference_type, reference_key, attempt, hold_kind` on any wallet row (identity frozen; this replaces the "wallet_id is immutable" application assumption in HoldService). Also refuse DELETE and TRUNCATE of wallet rows (holds are never deleted). A superuser can disable triggers; documented like the ledger triggers.
`wallet_holds` itself had no triggers; the DB-level guard is new.

## 3. Data migration of existing `wallet_holds`

Explicit artisan command `fintech:holds-migrate-storage` (not an auto-running migration, because it needs a dry-run and verification report and must be repeatable). The schema migration only adds columns. A small migration test seeds `wallet_holds`, runs the command, and asserts equality.

- Default `--dry-run`. `--execute` required to write. Output: row count and `SUM(amount)`, `SUM(settled_amount)` per state, in source and (after execute) destination, and a per-state diff; exit 1 if they differ.
- Idempotent: insert rows whose `id` is not yet in `source_wallet_hold_id` (`INSERT ... SELECT ... WHERE NOT EXISTS`). Second run copies 0 and reports "already migrated N".
- Copies: wallet_id, user_id, asset_id, amount, settled_amount, purpose, reference_type, `reference_key = reference_id`, state, expires_at, settled_at, released_at, released_reason, actor_id, metadata, created_at, updated_at; `attempt = 1`, `hold_kind='wallet'`, `reason='wallet_hold:'||purpose`, `source_wallet_hold_id = wallet_holds.id`. The new row's own `id` comes from the `balance_holds` sequence (original ids can collide with legacy rows); the mapping lives in `source_wallet_hold_id`. References from other tables that point at hold ids (audit/outbox payloads carry hold ids) are not rewritten; the report lists them and the mapping stays queryable.
- Concurrency/safety: one transaction, `LOCK TABLE wallet_holds IN SHARE ROW EXCLUSIVE MODE` during execute; refuses to run if `fintech.wallet.holds_enabled` is true (no writers during the copy).
- `wallet_holds` is never deleted from. After migration it is DEPRECATED: a BEFORE INSERT/UPDATE/DELETE trigger raises (read-only), created by the same additive migration only after the table exists and only once `source_wallet_hold_id` count equals row count (the command installs it on `--execute --seal`; the schema migration does not seal automatically to keep the rollback simple). Documented in `HOLD_STORAGE_MIGRATION.md`.
- Dev DB: expected 0 real holds. Counts are recorded in step 4; only local Docker DBs are used.
- down() of the storage migration refuses while any wallet-kind row exists in `balance_holds` that is not byte-equal to a `wallet_holds` source row (new-only rows, or modified migrated rows), and while any wallet-kind row is active. A fully drained migrated copy may be dropped.

## 4. Repoint plan

New small class `App\Services\Fintech\HoldStore`: single place that knows about the table name and `hold_kind='wallet'`, with `walletQuery()` (query builder) for raw readers. Reads use it; writes are only inside HoldService.

| Component | Change |
|---|---|
| `WalletHold` | `$table='balance_holds'`, global scope, `creating` sets `hold_kind`, `attempt` default; `reference_id` accessor/mutator maps to `reference_key` (so `$hold->reference_id` and `where('reference_id', ...)` call sites keep working: model `getReferenceIdAttribute` and a `scopeReference($type,$id)`; raw queries are rewritten to `reference_key`). Casts unchanged (strings for money). |
| `HoldService` | all writes through `WalletHold` on the new table; add `attempt` logic; add `settleReconciled()` for O4 branch B; lock order unchanged: withdrawal (caller), wallet row, hold row. |
| `WalletBalanceReader::computeReserved` | `DB::table('balance_holds')->where('hold_kind','wallet')...`; identical math. |
| `WithdrawalHoldCoordinator` | only docblocks/query base (`WalletHold::query()` already scoped). `classify` must pick the LATEST attempt for the reference (see 6). |
| `ManualHoldReleaseService` | unchanged logic (uses model); `lockForUpdate` goes through the scoped model. |
| `ExpireHoldsCommand`, `DetectOrphanHoldsCommand`, `WalletIntegrityCheckCommand`, `WithdrawalHoldsExpiryMonitorCommand/RollbackCheck/Status` | raw `wallet_holds` SQL to `balance_holds ... hold_kind='wallet'`, `reference_id` to `reference_key`. Duplicate detection groups by reference including `attempt`: more than one ACTIVE attempt per reference is the defect now. |
| `FinanceDashboardController`, `WalletHoldsController`, `WalletHoldReleaseController` | repoint reads (the latter two go through the model). |
| `WalletBalanceSource` (reconciliation) | LEFT JOIN on `wallet_holds` with states `['active','pending']` (lowercase, which never match the uppercase states). Pre-existing bug, reported, not silently fixed beyond repointing and uppercase states (OD-5: confirm fix). |
| `GuestOrderReconciliationService` | mentions HoldService only in a comment. NOT touched. |
| `LedgerService` / `App\Models\BalanceHold` | untouched except the legacy-kind global scope on `BalanceHold` (see 2.1). |
| Config/flags | unchanged, all OFF. |

Tests referencing `wallet_holds` that must change (documented per file in step 2 notes): `WalletBalanceReaderTest`, `InvariantEnforcementTest` (its "DB accepts mutation, no trigger" assertion is inverted by the new terminal guard: update and document), `HoldServiceTransitionsTest`, `HoldServiceReserveTest`, `HoldConcurrencyTest`, `HoldExpiryCommandTest`, `OrphanDetectionCommandTest`, `OverdraftFlaggingTest`, `PropertyBasedHoldTest`, `WalletIntegrityCheckCommandTest`, `Admin/WalletHoldsTest`, the `tests/Feature/WithdrawalHolds/*` files, `tests/Support/withdrawal_governance_worker.php` (SQL fault-point matchers `insert into "wallet_holds"` become `insert into "balance_holds"`), `WithdrawalHoldGuardsTest` and `WithdrawalHoldMigrationTest` (they currently assert new code never mentions `balance_holds`; inverted for HoldService/HoldStore, still forbidding `wallet_holds` writes). Investigation fixtures (`InvestigationFixtures`, `InvestigationArchitectureTest`, `InvestigationPythonClientTest`) insert/inspect `wallet_holds` for the investigation data contract (`agio-investigation/docs/AGIO_INVESTIGATION_DATA_CONTRACT.md` lines ~161 and ~176 mention it). Owner decision OD-2: if the investigation API exposes holds, the contract needs a compatibility view `wallet_holds_v` or an update; default is to repoint the fixtures and flag the data-contract doc for owner review rather than change `agio-investigation`.

Guest guard tests (`GuestFlowHelpers`, `GuestManualReviewTest`, `GuestReconciliationFixtures`, `GuestWalletHardeningIsolationTest`, `GuestReviewRefundCancelResolveTest`, `MonitoringFixtures`) count the `wallet_holds` table. They must stay UNCHANGED and keep passing, but after repoint they guard a frozen table. Add NEW `phase2b1` guest isolation tests that count wallet-kind rows in `balance_holds` (and legacy rows) before and after guest flows. Owner decision OD-3: allow the old guard tests to remain as is (default) or approve editing them to also count `balance_holds`.

## 5. Single-writer enforcement (O1)

- Architecture test (`tests/Unit/Architecture/HoldSingleWriterTest`, group `phase2b1`): scan `app/` (comments stripped) for writes to the table: `DB::table('balance_holds')` followed by `insert|update|delete|upsert|truncate|increment|decrement`, raw SQL (`INSERT INTO|UPDATE|DELETE FROM|TRUNCATE` with `balance_holds`), `WalletHold::` `create|insert|forceCreate|update|upsert|destroy|truncate`, `->save()/->update()/->delete()/->forceDelete()` on a `WalletHold` typed variable, and `BalanceHold::create|update|...`.
- Allow-list with written justification: `app/Services/Fintech/HoldService.php` (the writer); `app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php` (explicit data migration, `source_wallet_hold_id` copy only, inserts historical state as is); `app/Services/LedgerService.php` + `app/Models/BalanceHold.php` (legacy kind, `hold_kind='ledger_account'`, cannot touch wallet rows because of the scope and the DB trigger). Database migrations are outside `app/`.
- Scanner self-test: feeds sample sources (a fake offending file string) into the scanner function and asserts it flags each pattern and ignores the allow-listed ones.
- DB guard: the trigger in 2.6 also enforces who may change what in terms of state (terminal immutable, identity frozen, no delete). It cannot prove "only HoldService wrote" at DB level, so the application-level architecture test is the enforcement of O1. Stated honestly in the report.
- `ManualHoldReleaseService`, `WithdrawalHoldCoordinator`, repair service: call `HoldService` only.

## 6. O3: expiry is terminal; retries are new attempts

- Terminal: SETTLED, RELEASED, EXPIRED at app (`isTerminal`, `assertSourceStates`) and DB (trigger). DISPUTED is terminal at app level today and stays so; the trigger leaves DISPUTED rows modifiable only to a future dispute-resolution path (documented, no code path exists).
- `HoldService::reserve()` for a reference: lock wallet, then read the LATEST attempt (`ORDER BY attempt DESC LIMIT 1`, `FOR UPDATE`). Cases: active latest to return it (idempotent, as today); none to attempt 1; latest EXPIRED (or RELEASED) to a NEW row with `attempt = max + 1`. Today's code would hit the old unique constraint for a terminal row; that gap is closed. The old row is never updated.
- Fresh validation under the wallet lock before a new attempt: available funds recomputed (`WalletBalanceReader`), caller-supplied check that the withdrawal is still pending, no active hold for the reference (DB partial unique index is the backstop), holds enabled flag. The coordinator performs the withdrawal-status check; HoldService gets an optional `retryOf` guard parameter requiring the previous attempt's state to be EXPIRED for `attempt > 1`.
- Authorization: default is NO operator retry path in this phase. A new reservation happens only when the user submits a fresh withdrawal (different `withdraw_request` id, so `attempt = 1`, trivial). The attempt mechanism exists for same-reference retries (e.g. system re-reserve inside the submit path after expiry) and for the repair/future operator path. No new maker-checker. Owner decision OD-4: confirm no operator retry in this phase.
- Every attempt writes the existing `hold.reserved` outbox + audit rows in the caller's transaction. Payload gains `attempt` and `previous_hold_id` (ids only). Existing event names unchanged.
- Expired withdrawals: `WithdrawalHoldCoordinator::classify` keeps returning EXPIRED for a pending withdrawal whose latest attempt is EXPIRED (approval blocked as today, response identical). Rejecting it releases nothing (already terminal). No hold is revived.

## 7. O4: `RepairWithdrawalHold`

New `App\Services\Fintech\RepairWithdrawalHold` (non-controller). Entry: `plan(withdrawalId)` (read-only, returns decision and evidence, deterministic confirm token = HMAC over withdrawal id, hold id, hold state, hold amount, evidence ids using `APP_KEY`) and `execute(withdrawalId, confirmToken, actorId, approvalRequestId?)`.

Eligibility: `WithdrawRequest` of a registered user (not guest: `reference_type = 'withdraw_request'` only, withdrawal must belong to a user with a wallet row), status in approved/processing/completed, and an ACTIVE wallet-kind hold exists for it (RESERVED/PARTIALLY_SETTLED). No other reference type is repaired. Anything else returns NOTHING_TO_DO.

Locks: withdrawal row, wallet row, hold row (documented order). All in ONE DB transaction with audit + outbox.

Evidence: `wallet_transactions` rows where type is withdrawal and reference is `withdraw_request/<id>`; when `fintech.ledger.enabled`, journal reference(s) linked to that transaction (checked for existence and amount). Amounts via BCMath only.

Decision table:

| Case | Evidence | Action |
|---|---|---|
| A | zero debit rows, hold amount == withdrawal amount, `wallets.balance >= amount` (locked) | debit via `WalletLedgerService` and `HoldService::fullSettle`-equivalent in one transaction; wallet balance falls by amount, reserved falls by amount (available unchanged) |
| B | exactly one debit, amount == hold amount == withdrawal amount, journal reference verified when ledger on | `HoldService::settleReconciled()`: hold becomes SETTLED with `metadata.reconciled_debit_ref`; NO wallet write; test asserts balance bytes unchanged and no new `wallet_transactions` |
| C | everything else (0 or >1 debits with mismatches, amount mismatch, missing wallet, ledger disagrees with wallet, withdrawal rejected/cancelled with a debit, partially settled, hold amount != withdrawal amount, insufficient balance in A) | create ONE `reconciliation_cases` row, no financial change, hold untouched |

Idempotency: A and B leave the hold SETTLED, so a re-run finds no active hold and returns NOTHING_TO_DO (no audit/outbox/tx duplicate; verified by counting rows). C uses the existing partial-unique-index pattern (new index `rec_cases_hold_repair_open_unique` on `(case_type, internal_ref)` for the new case type while open), so a re-run returns the existing case id and writes no second case. Audit action names: `hold.repair.settled_with_debit`, `hold.repair.reconciled`, `hold.repair.case_created`, `hold.repair.noop`. A no-op writes no audit row (nothing happened) but the command prints it; the first execution always audits.

Reconciliation case: new `case_type` `hold_repair_ambiguous` (lowercase, matching guest/ledger types) via an additive migration that drops and re-adds `reconciliation_cases_case_type_check` (same pattern as `2027_02_02_000001`), refusing `down()` while any row uses it; `source_a='wallet_hold'`, `internal_ref='withdraw_request:<id>'`; severity: `critical` when a debit exists and the withdrawal is rejected/cancelled or debits are duplicated (money possibly paid and held), otherwise `high`, following the existing `SeverityClassifier` convention (to be read and matched in step 3; if the classifier has no matching rule I will add the case type to its table and report it). Evidence: ids and hashes only (withdrawal id, hold id, wallet transaction ids, journal ids, amounts as strings, evidence hash). No PII.

Command `fintech:withdrawal-holds-repair {withdrawal} {--execute} {--confirm=}`:
- default dry-run: prints the decision, evidence ids, and a confirm token. No writes.
- `--execute` requires `--confirm=<token>` (token recomputed under lock, so stale evidence is refused) and config `fintech.wallet.withdrawal_holds.repair_enabled` (default false, added to `config/fintech.php`, env `FINTECH_WITHDRAWAL_HOLDS_REPAIR_ENABLED`, not set anywhere).
- Exit codes: 0 OK (A or B applied), 3 NOTHING_TO_DO, 4 AMBIGUOUS_CASE_CREATED, 1 FAILED (2 left for usage errors). "Skipped because switch off" exits 1 with an explicit SKIPPED message (never a misleading 0, per the owner's command-status rule).
- The CLI path is an operator emergency tool; it requires `--actor=<user id>` of a user holding `repair-wallet-hold` and still requires an approved ApprovalRequest id (`--approval=`) unless run with `--dry-run`. Decision: no execute without an approved HOLD_REPAIR approval, so the CLI cannot bypass maker-checker. (Owner decision OD-6: if a break-glass CLI without an approval is wanted, say so.)

Authorized admin path:
- `ApprovalRequestService` new operation type `HOLD_REPAIR`: additive migration `2027_06_02_*` extending `approval_requests_operation_type_check` (same drop/re-add as MANUAL_HOLD_RELEASE, base list now includes MANUAL_HOLD_RELEASE). `down()` refuses via the shared guard.
- Permission `repair-wallet-hold` added to `RolesAndPermissionsSeeder`, granted to `finance_admin` and `super_admin` only.
- Maker != checker: already enforced at DB level by `chk_maker_checker_differ`; the service additionally checks and the tests assert both.
- Payload: `withdrawal_id`, `withdrawal_reference`, `reason` (required), `confirm_token`. Idempotency: the existing `idx_approval_pending_maker_type` plus a payload `idempotency_key`; the repair itself is idempotent by hold state, so double approval executes once.
- The repair executes ONLY inside the approval execution handler (same shape as `ManualHoldReleaseService`). No HTTP controller is added in this phase beyond the existing approval flow; an admin endpoint to submit a HOLD_REPAIR request (route + controller mirroring `WalletHoldReleaseController`, `can:repair-wallet-hold`) is included.

Guest: refuse when the reference is not `withdraw_request` or the withdrawal belongs to no registered user; HoldService's existing `assertNotGuestExchange` stays.

## 8. Migration order, rollback guard and preflight

### 8.1 Phase 2 migrations and their current `down()`

| Migration | down() today | Gap |
|---|---|---|
| `2026_12_01_000001/2` wallet_holds create / unique fix | drop table (no guard); 000002 restores the narrow constraint | no refusal. With rows present, dropping destroys data. Tightened by the shared guard (only when wallet_holds has rows not present in balance_holds). |
| `2027_06_01_000001` funds_reserved_at | refuses on hold-backed PENDING withdrawals and active `withdraw_request` holds in `wallet_holds`; checks table `wallet_holds` only | must read `balance_holds` (wallet kind) now; no check of dependent approval records |
| `2027_06_01_000002` MANUAL_HOLD_RELEASE | refuses only if MANUAL_HOLD_RELEASE rows exist | does not check active holds; does not check HOLD_REPAIR; and a two-step rollback runs `…000002` first, so `…000001` can still refuse after `…000002` already ran (the partial rollback finding) |
| new 2B-1 migrations | n/a | |

### 8.2 `App\Support\Fintech\PhaseTwoRollbackGuard`

One class, pure DB reads, returns a list of violations, with `assertSafe(string $migrationName)` throwing a `RuntimeException` that lists them. EVERY Phase 2 and 2B-1 `down()` calls `PhaseTwoRollbackGuard::assertSafe(...)` as its FIRST statement, before any schema change. Conditions evaluated together every time (so whichever migration runs first in a multi-step rollback refuses before changing anything):

1. any wallet-kind hold in PENDING/RESERVED/PARTIALLY_SETTLED/DISPUTED in `balance_holds` (or in `wallet_holds` if the storage migration has not run);
2. any `approval_requests` row with `operation_type IN ('MANUAL_HOLD_RELEASE','HOLD_REPAIR')` in ANY status;
3. any hold-backed pending withdrawal (`funds_reserved_at IS NOT NULL AND status='pending'`);
4. any `reconciliation_cases` row with `case_type='hold_repair_ambiguous'`;
5. wallet-kind `balance_holds` rows that are not an exact copy of a `wallet_holds` source row (only for the storage migration's down), or `wallet_holds` rows not yet migrated;
6. SETTLED/RELEASED/EXPIRED history rows: not blocking by default for the operation-type migrations (history survives as plain data), blocking for the `balance_holds` column drop (which would destroy them), because the drop deletes columns that carry the history.

The guard checks tables/columns exist before querying (rolled-back-already states are not an error, they are skipped).

### 8.3 `fintech:migration-rollback-preflight {--steps=N}`

Read-only. Uses the `Migrator` repository to list the last N batches' migrations in the exact order `migrate:rollback --step=N` would reverse them (default N = 1 batch step as artisan; documented). For each, it maps the migration to its guard conditions (a static registry in the guard class, with a test asserting every Phase 2/2B-1 migration is registered) and evaluates them WITHOUT running anything. Prints a table: migration, status SAFE/UNSAFE, reasons. Always prints the warning that multi-step rollback can partially apply and that, since all Phase 2 `down()` calls share the guard, the first one to run refuses. Exit 0 all SAFE, 1 any UNSAFE. It does not write to the DB. Honest limit: it checks only the registered Phase 2 conditions, not arbitrary migrations (listed as "not evaluated by preflight").

### 8.4 Staging drill tests (test DB, in Docker)

`phase2b1` group, class named `StagingRollbackDrillTest`:
1. Seed an active hold, a HOLD_REPAIR approval row and a MANUAL_HOLD_RELEASE row; snapshot schema (columns, constraints, indexes, trigger names for `balance_holds`, `approval_requests`, `withdraw_requests`, `reconciliation_cases`); run a multi-step rollback through `Artisan::call('migrate:rollback', ['--step'=>N])` capturing the exception/exit; assert refusal and snapshot identical (nothing changed). Preflight reports UNSAFE and exit 1.
2. Drain: settle/release holds, delete only test rows through the test fixtures (operation records cannot be deleted in prod; the drill uses a fresh DB without those rows). Preflight SAFE, exit 0. Rollback succeeds, schema differs from before as expected; re-apply `migrate` restores the schema (snapshot equals original); data-migration verification re-run.
Caveat: rollback tests change the shared test DB schema. The drill runs in its own class inside a transaction-less section and ALWAYS re-applies migrations in `tearDown`; it is excluded from parallel runs (suites run sequentially anyway). If the process is killed mid-drill, the test DB must be reset via the repo's normal test setup (noted in the run log).

## 9. Migrations to add (all additive, PostgreSQL only, idempotent, refusing `down()`)

Numbering continues after `2027_06_01_000002`:

1. `2027_06_02_000001_extend_balance_holds_for_wallet_holds` : columns, relaxations, CHECKs, indexes, status trigger, terminal guard trigger. `down()`: guard, then (only if no wallet-kind rows remain, or all are exact migrated copies and drained) drop triggers/indexes/constraints/columns and restore `ledger_account_id NOT NULL`, `amount numeric(30,8)` only if every value fits (else refuse).
2. `2027_06_02_000002_extend_approval_requests_operation_type_hold_repair`.
3. `2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair`.
4. `2027_06_02_000004_phase_two_down_guards`: not a migration with schema; the existing three migrations (`…12_01_000001`, `…06_01_000001`, `…06_01_000002`) get a one-line call to the guard at the start of `down()` (editing existing migration files is deliberate: the owner requires MANUAL_HOLD_RELEASE to be modified; the other edits are the minimum required for the shared guard; `up()` untouched; migration checksum is not tracked by Laravel).
The data migration is the command, not a migration (see 3).

## 10. Test plan (group `phase2b1`)

Storage mapping; data-migration (dry-run, execute, second-run no-op, sum by state, source ids); single writer + scanner self-test; terminal states app + DB; O3 retry (attempt+1, old row untouched, insufficient funds, audit/outbox per attempt, unique key, concurrent retries = one active); O4 A/B/C with numeric examples (e.g. withdrawal 100.00, hold 100.00, balance 500.00: A leaves 400.00; B leaves 500.00 untouched; C: hold 100.00 vs withdrawal 90.00 creates a case, balance and hold unchanged), idempotent rerun, maker != checker, permission, dry-run default, switch, token, guest/non-withdrawal refusal, BCMath-only scan, injected failure rolls back; migration guard + preflight + drill; real parallel-process tests (extend `tests/Support/withdrawal_governance_worker.php`): parallel submits (exact fit), approve vs reject, two repairs, retry vs expiry; crash kill points around reserve/settle/repair with `pg_sleep`/SQL fault matchers retargeted to `balance_holds`; guest regression unchanged; new guest isolation counts on `balance_holds`; no-float static scan over changed files. Baseline to hold: 1681 passed, 6 skipped, 0 failed, 14665 assertions.
`--list-tests --group=phase2b1` check is a step-2/3 acceptance item.

Docker: tests, migrate, pint, concurrency all run via `docker exec payment-exchange-app ...` (not available during this step).

## 11. super_admin (ADDITIONAL FIX 3)

Verify only. Run `EnsureUserIsAdminTest` and the route/permission tests in step 4; record that commit `d70e4e7` is an ancestor of base and untouched (`git log --follow`, `git diff 9fa7843...HEAD -- <files from d70e4e7>` empty). No change.

## 12. Risks and assumptions

- A1: no real holds exist in dev/prod (per the task); the data migration is exercised on seeded test rows only, so verification of real data is unproven.
- A2: widening `amount` rewrites the table; fine because the table is tiny (legacy holds are rare); confirm the dev row count in step 2.
- A3: the investigation module may read `wallet_holds` (data contract and fixtures). Not changed in `agio-investigation` (OD-2).
- A4: `wallet_holds` stays as a deprecated read-only table; dropping it is a later owner-approved step.
- A5: `reference_id` accessor shim keeps callers working; any raw SQL I miss would fail loudly in tests (column does not exist on wallet rows of `balance_holds` as a string).
- A6: the `status` sync trigger is a legacy compatibility choice; if the owner prefers `status` nullable for wallet rows instead, that is a one-line change (OD-7).
- A7: pre-existing bug found: `WalletBalanceSource` uses lowercase states, so it never counted holds. Fix included as part of repointing; flagged.
- A8: DB triggers can be disabled by superusers; documented only.

## 13. Owner decisions needed (defaults chosen if no answer)

- OD-1: legacy `LedgerService::placeHold/releaseHold/consumeHold` writes `balance_holds` (legacy kind). Default: keep, allow-list in the single-writer test, document. Alternative: remove the unused methods.
- OD-2: investigation module/data contract references `wallet_holds`. Default: repoint test fixtures, flag the contract doc, do not edit `agio-investigation`.
- OD-3: guest guard tests count the old `wallet_holds`. Default: leave them untouched, add new guard tests for `balance_holds`.
- OD-4: no operator retry path in this phase (only fresh submission). Confirm.
- OD-5: confirm fixing `WalletBalanceSource` lowercase-state bug while repointing it.
- OD-6: repair CLI executes only with an approved HOLD_REPAIR approval (no break-glass without approval). Confirm.
- OD-7: `status` legacy column on wallet rows is trigger-synced. Confirm or choose NULL.
- OD-8: widening `amount` from numeric(30,8) to numeric(40,18) (not purely additive, lossless). Confirm.
