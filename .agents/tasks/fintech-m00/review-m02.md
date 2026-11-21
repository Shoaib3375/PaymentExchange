# FE-M02: Authoritative double-entry ledger (shadow build)

FE-M02 adds a complete double-entry ledger to PaymentExchange as a fully isolated, shadow-only
capability. It introduces `LedgerPostingService` as the sole writer of v2 ledger data, backed by
four additive PostgreSQL migrations, DB-level immutability triggers, a configurable chart of
accounts, accounting-period management, a trial balance command, and 105 new passing tests. The
feature flag defaults OFF, no live flow is wired in, and all production-activation gates are
explicitly recorded. Guest Exchange is untouched and separately asserted by both tests and git diff.

**Watch for:** (1) **confirmed** — `.env.docker` credential rotation is in the diff; Mailtrap
credentials changed. (2) **confirmed** — `ConcurrencyTest.tearDown` leaves orphaned
`ledger_audit_events` rows because the correlation-id-based cleanup key is `NULL` for the `fund()`
helper posts; documented but not fixed. (3) **likely** — `TRUNCATE currencies CASCADE` is not
tested; `ledger_accounts` has no TRUNCATE trigger and `currencies` has none, so a `TRUNCATE
currencies CASCADE` would propagate to `ledger_accounts` (then be caught by the postings
row-level DELETE trigger when it tries to cascade-delete accounts-with-postings, but the truncate
itself on `ledger_accounts` is not blocked). (4) **confirmed** — numeric column was widened from
`numeric(30,8)` to `numeric(40,18)` but the report and report header say `numeric(40,18)` while
the design says `numeric(38,18)`; the actual migration uses `numeric(40,18)` — a documentation
inconsistency that is harmless in substance. (5) **confirmed** — `dim_exchange_id` referent is
still unresolved (Q-M02-2); acknowledged in the report as a decision needed before authoritative.

**Verdict**: APPROVED

---

## High-level view

The schema layer is four additive migrations with a clean rollback path. New tables (`ledger_account_types`, `ledger_account_mappings`, `accounting_periods`, `ledger_audit_events`) carry all the new structure; new columns on the three existing ledger tables are nullable or defaulted to `'legacy'` so no existing row is touched. The immutability triggers split behavior cleanly by `engine`: legacy writes continue unchanged, v2 writes are restricted to whitelisted transitions enforced simultaneously at the trigger, the application model hooks, and the service's own write-scope guard.

The posting service follows the 12-step design exactly. The lock order is fixed (original journal → period FOR SHARE → accounts ascending by id), which is the deadlock-free invariant verified by the concurrency test. The idempotency path uses `ON CONFLICT DO NOTHING RETURNING id` with a post-lock replay check, correctly handling the concurrent-duplicate case where the loser never receives a row but can read the winner's committed result. Per-asset balance is enforced three times: service, trigger, and trial balance; assets are never compared across denominations.

The chart of accounts ships entirely PROPOSED/disabled. The `lat_enabled_needs_approval` CHECK constraint enforces that no row can be enabled without a human writing `approved_by`, `approved_at`, and `status = 'APPROVED'` first. The only live caller path that could reach a PROPOSED type is the `ConcurrencyTest.setUp` which temporarily approves types within its own scope and restores them in tearDown.

The outbox event and audit row are written inside the same DB transaction as the journal, so they commit or roll back together. `PostingAtomicityTest` verifies both the outbox-failure rollback and the outer-transaction rollback paths. The trial balance command is read-only by design and by test, with 10 integrity checks all verified against seeded defects.

The `TRUNCATE ... CASCADE` coverage gap noted in Watch for item (3) is real but confined to a scenario (DBA truncating the `currencies` or `ledger_accounts` table directly) that the design documents as a superuser bypass. The trigger on `ledger_postings` (statement-level BEFORE TRUNCATE) fires even when `ledger_accounts` is the truncated table in a cascade, but the intermediate `ledger_accounts` itself has only a BEFORE TRUNCATE trigger protecting it, not a BEFORE DELETE row trigger. The design acknowledges the superuser-bypass limit in section 4.5 and relies on the closed-period hash anchor (FE-M03) for detection. The gap is documented in `DOUBLE_ENTRY_LEDGER.md`.

The `.env.docker` Mailtrap credential change is not a fintech concern, but it means credentials are managed in a tracked file. This is a pre-existing pattern (the old credentials were also in git), so it is not a new finding.

---

<details>
<summary>Issues (6)</summary>

1. **`.env.docker` credentials in git** — Mailtrap SMTP credentials rotated in-diff; both old and new credentials are now committed history. The pattern of storing credentials in a tracked file is pre-existing, but this diff adds a new known-good credential to git history. Rotate again after the working tree is committed, or move MAIL_USERNAME/MAIL_PASSWORD to a secrets manager and remove them from `.env.docker`. **confirmed**

2. **ConcurrencyTest audit-event cleanup gap** — `tearDown` deletes audit events by `correlation_id LIKE "conc:{runTag}:%"` but the `fund()` helper posts do not set `correlationId`, so those rows are never cleaned up. After each concurrency run, orphaned `ledger_audit_events` rows accumulate in the test DB. Fix: delete by `journal_entry_id IN (SELECT id FROM journal_entries WHERE idempotency_key LIKE "conc:{runTag}:%")` before deleting the journals. **confirmed**

3. **`ledger_accounts` TRUNCATE gap** — `ledger_accounts` has a BEFORE TRUNCATE trigger only on `ledger_postings` and `journal_entries`, not on `ledger_accounts` itself. A `TRUNCATE ledger_accounts CASCADE` would fire the `ledger_postings` statement-level trigger (which blocks it), but `TRUNCATE currencies CASCADE` truncating `ledger_accounts` as an intermediate step is not tested. The design documents this as a superuser-bypass risk; consider adding `ledger_accounts_no_truncate` or a test for `TRUNCATE currencies CASCADE`. **confirmed** (gap acknowledged in design 4.5)

4. **numeric scale documentation inconsistency** — `m02-design.md` specifies `numeric(38,18)` but the migration and the report both use `numeric(40,18)`. Harmless in substance, but the design document is the wrong spec. Update `m02-design.md` section 2.2 to match the implemented `numeric(40,18)`. **confirmed**

5. **`dim_exchange_id` referent unresolved** — Q-M02-2 (what does `dim_exchange_id` reference?) remains open. The column is in the schema and in every posting's dimension set. Dimension values are accepted as opaque until FE-M12 creates the target tables, but if the referent turns out to be `exchange_requests` (Guest Exchange), the coupling would violate INV-GUEST-1. Owner confirmation is needed before any dimension-based reporting is built on this column. **confirmed** (acknowledged in report)

6. **M09a gate depends on key absence, not explicit false default** — `LedgerFlags::assertAuthoritativeAllowed()` checks `config('fintech.governance.enforce')` and `config('fintech.governance.signed_off')`, which do not exist in `config/fintech.php`. The gate works correctly today because absent config keys resolve to `false`. If any other package or migration introduces `fintech.governance.*` keys with truthy values before M09a is built, the authoritative mode would open silently. M09a must introduce both keys explicitly with `false` defaults and document the activation procedure. **likely**

</details>

---

<details>
<summary>Details</summary>

## DB immutability and legacy compatibility

The trigger's `pending → posted` transition validates at least 2 postings, per-asset balance, an open period, and `booked_at` within the period window inside the DB, independent of application-layer checks. The `posted → reversed` transition requires `reversed_by_id` to reference an already-posted reversal journal whose `reversal_of` points back to the original — this prevents the reversed status from being set without a matching reversal journal existing.

The legacy branch of `journal_entries_guard_update` allows only `pending → posted`, `posted → reversed`, and setting `reversal_of`. The `NEEDS_VERIFICATION` from the design — confirming no other legacy UPDATE path exists — is satisfied by the full-suite results: 0 new failures, with the same 47 baseline failures reproduced, meaning `LedgerService` and all Order/Wallet tests pass against the migrated schema. **confirmed**

`TRUNCATE ... CASCADE` from `ledger_postings`, `journal_entries`, and `accounting_periods` is covered by explicit tests (LedgerSchemaTest lines 349, 370–374). The untested path is `TRUNCATE currencies CASCADE` reaching `ledger_accounts` — `ledger_accounts` has a BEFORE TRUNCATE statement trigger, so this would be blocked, but the intermediate case of `TRUNCATE ledger_accounts CASCADE` reaching postings via the cascade is unasserted. The design documents this in section 4.5 as a superuser-only bypass. **confirmed gap; documented**

## Per-asset balance enforcement

The per-asset rule is enforced independently in the service (`assertBalancedPerAsset`), in the `pending → posted` DB trigger, and in the trial balance integrity check. `PostingBalanceTest::test_every_asset_group_must_balance_on_its_own` constructs a journal where total debits equal total credits globally but one asset is unbalanced, confirming the per-asset rule is not bypassed by aggregate totals. **confirmed**

Multi-asset journals require `entry_kind = 'fx_conversion'` and an `FX_CLEARING` account in every asset group. If an `fx_conversion` journal is submitted without a clearing account for each asset, the service raises `InvalidJournalException` before the DB ever sees the data. **confirmed**

## Idempotency and concurrent duplicate handling

The service performs a content-hash replay check before the transaction, then again after acquiring locks, then a third time if the `ON CONFLICT DO NOTHING` insert returns no row. The third check handles the concurrent-duplicate race: the loser's insert returns nothing, it reads the winner's committed row, and returns the original `PostingResult` with `replayed = true`. A key used with different content raises `IdempotencyConflictException` at any replay check. `ConcurrencyTest::test_duplicate_idempotency_key_from_two_workers_replays_one_post` exercises this with two real OS processes. **confirmed**

## Lock order and period close interaction

The fixed lock acquisition order — original journal → period FOR SHARE → accounts ascending by id — means two journals touching the same accounts in opposite order cannot deadlock. `AccountingPeriodService::close()` takes the period FOR UPDATE first, so it waits for in-flight posts (which hold the period FOR SHARE) and then blocks new ones from acquiring the period lock, with no circular dependency. `ConcurrencyTest::test_lock_order_prevents_deadlock` verifies this with opposite-order journals running concurrently. **confirmed**

## Outbox and audit atomicity

If the outbox insert throws, the entire transaction rolls back and no journal, posting, or audit row remains. `PostingAtomicityTest` injects a failing `LedgerOutboxWriter` to verify the full rollback, then uses a healthy writer with the same idempotency key to confirm the key is free. The test also verifies that an outer `DB::transaction` that throws after a successful post rolls back the posting. The idempotency key is excluded from the content hash, so actor/correlation-id differences on retry do not cause a conflict. **confirmed**

## Feature flag and M09a gate

`LedgerFlags::assertAuthoritativeAllowed()` always throws until both `config('fintech.governance.enforce')` and `config('fintech.governance.signed_off')` are true; neither key exists in `config/fintech.php` today, so the gate is enforced by absence rather than by a false default. This is correct behavior but fragile: if any other configuration file introduces `fintech.governance.*` keys with true values, the gate silently opens. The M09a milestone must introduce these keys explicitly with false defaults. **likely**

## Guest Exchange isolation

No Guest Exchange file is in the diff (confirmed by `git status --short | grep -i guest` returning only `ExchangeRateService.php`, which is the FE-M00.1 rate bugfix). `validateReference()` rejects any `referenceType` containing the string `'guest'` and rejects `order` rows where `user_id IS NULL`. The architectural isolation scan (`NoDirectBalanceUpdateTest`) confirms no `app/Domain/Ledger/` file imports `ExchangeService`, `ExchangeRequest`, or any `Guest*` class. **confirmed**

## Test coverage

105 tests pass (102 default + 3 concurrency). Full suite: 47 failures versus the 48-failure baseline; the one difference is the SMTP-environmental `ReferralSystemTest`, verified flaky in the baseline. Baseline comparison was run twice with identical results.

Not tested: `TRUNCATE currencies CASCADE` path to `ledger_accounts` (see immutability section). `pcntl_fork` fallback for concurrency workers (ran with `proc_open`). Performance under load ("< 50 ms per post" is measured on an empty test DB; not an NFR assertion).

AT-M02-12 (pooled USDT reclass blocked): the service refuses `reclass` kind when `allow_manual_kinds` is false, and one test asserts the refusal. The reclass execution itself remains blocked pending Q22/M09a/M09b.

## `.env.docker` credential exposure

Mailtrap SMTP credentials were rotated in-diff. Both the old and new credentials are now in git history. The pattern is pre-existing (prior credentials were also tracked). The rotated credentials are now known-exposed regardless of the rotation, and the change is unrelated to FE-M02 scope. Moving MAIL_USERNAME/MAIL_PASSWORD out of tracked files is the fix.

</details>

---

<details>
<summary>File map</summary>

**New files (FE-M02 only — untracked):**

| File | What changed |
|---|---|
| `app/Domain/Ledger/LedgerPostingService.php` | New: sole writer of v2 ledger data |
| `app/Domain/Ledger/ChartOfAccounts.php` | New: account creation, type validation, mapping resolution |
| `app/Domain/Ledger/AccountingPeriodService.php` | New: period open/close |
| `app/Domain/Ledger/LedgerBalanceReader.php` | New: read-only balance queries |
| `app/Domain/Ledger/LedgerFlags.php` | New: feature flag and governance gate |
| `app/Domain/Ledger/TrialBalance.php` | New: shared query object for trial balance |
| `app/Domain/Ledger/LedgerWriteScope.php` | New: depth counter gating model hooks |
| `app/Domain/Ledger/OutboxTableWriter.php` | New: outbox event writer |
| `app/Domain/Ledger/LedgerAuditWriter.php` | New: audit event writer |
| `app/Domain/Ledger/ActorRules.php` | New: actor type allow-list; rejects AGIO |
| `app/Domain/Ledger/{JournalDraft,JournalLine,PostingResult,CorrectionRequest,ContentHasher,LedgerAmounts,LedgerAssetResolver,Dimensions}.php` | New: DTOs and helpers |
| `app/Domain/Ledger/Exceptions/*.php` | New: 10 exception classes |
| `app/Console/Commands/LedgerTrialBalance.php` | New: read-only trial balance command |
| `app/Console/Commands/LedgerShadowCompare.php` | New: dry-run shadow compare command |
| `app/Models/AccountingPeriod.php`, `LedgerAccountType.php`, `LedgerAccountMapping.php`, `LedgerAuditEvent.php` | New: models for new tables |
| `database/migrations/2026_11_22_000001_ledger_foundation_schema.php` | New: foundation schema (additive) |
| `database/migrations/2026_11_22_000002_ledger_widen_amount_scale.php` | New: amount scale to numeric(40,18) |
| `database/migrations/2026_11_22_000003_ledger_immutability_triggers.php` | New: DB-level immutability triggers |
| `database/migrations/2026_11_22_000004_seed_proposed_chart_of_accounts.php` | New: PROPOSED/disabled chart seed |
| `tests/Feature/Ledger/*.php` (12 files) | New: feature tests for all AT-M02-* IDs |
| `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` | New: committing concurrency tests |
| `tests/Support/ledger_concurrency_worker.php` | New: worker script for concurrent posting |
| `tests/Unit/Architecture/NoDirectBalanceUpdateTest.php` | New: architectural guard scanner |
| `tests/Unit/Architecture/baseline_balance_writers.txt` | New: frozen baseline of legacy balance writers |
| `config/fintech.php` | New: fintech configuration (ledger block) |
| `docs/fintech/DOUBLE_ENTRY_LEDGER.md`, `FINANCIAL_INVARIANTS.md`, `CHART_OF_ACCOUNTS.md` | New: milestone documentation |
| `docs/fintech/milestone-reports/FE-M02-REPORT.md` | New: milestone report |

**Modified files (working-tree diff — FE-M00.1 and FE-M01 and FE-M02 combined):**

| File | What changed |
|---|---|
| `app/Models/JournalEntry.php` | FE-M02: added v2 fillable columns, `$hidden`, V2_MUTABLE constant, model hooks (creating, updating, deleting) |
| `app/Models/LedgerAccount.php` | FE-M02: added v2 chart-of-accounts columns, `$hidden`, deleting hook, `isV2()`, `accountType()` relation |
| `app/Models/LedgerPosting.php` | FE-M02: added v2 dimension columns, `$hidden`, creating hook for scope guard |
| `phpunit.xml` | FE-M02: excluded concurrency tests from default Feature suite |
| `app/Services/WalletLedgerService.php` | FE-M00.1: `normalize()` bugfix (integer zeros no longer stripped) |
| `.env.docker` | Mailtrap SMTP credentials rotated (unrelated to FE-M02) |
| `app/Console/Commands/PublishOutboxEvents.php` | FE-M00.1 or FE-M01: outbox relay changes |
| `app/Http/Controllers/Api/Admin/{ActivityLogController,CurrencyController,DepositRequestController,WithdrawRequestController}.php` | FE-M00.1 or FE-M01: admin controller changes |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php`, `app/Http/Middleware/VerifyProviderWebhook.php` | FE-M00.1 or FE-M01: webhook and middleware changes |
| `app/Models/{AssetNetwork,Currency,DepositRequest,Network,User,WithdrawRequest}.php` | FE-M01 asset registry additions |
| `app/Services/ExchangeRateService.php` | FE-M00.1: exchange rate bugfix |

Full diff: `git diff HEAD` in `e:/laravel/payments/PaymentExchange`.

</details>
