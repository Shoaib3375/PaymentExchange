# FE-M02 Part 1 implementation record (schema, models, chart of accounts, immutability)

Scope: Part 1 of `m02-design.md`. No posting service, no reversal/adjust/close logic, no trial balance command (Part 2). Nothing committed or staged. No `.env*` file opened. Guest Exchange untouched. No existing live flow calls any new code.

## Target database check
`phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`. Migrations were run only with `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app ...`. `php artisan db:show` printed `Database: paymentexchange_test`, PostgreSQL 16.15.

## New files
- Migrations (additive, pgsql guards, `down()` present):
  - `2026_11_22_000001_ledger_foundation_schema.php`: tables `ledger_account_types`, `ledger_account_mappings`, `accounting_periods`, `ledger_audit_events`; new nullable/defaulted columns on `ledger_accounts`, `journal_entries`, `ledger_postings` (`engine` default `legacy`); CHECKs conditional on `engine = 'v2'`; partial unique indexes. All new FKs `RESTRICT`. `down()` refuses if any v2 journal exists.
  - `2026_11_22_000002_ledger_widen_amount_scale.php`: `ledger_postings.debit/credit` numeric(30,8) -> numeric(40,18). Deviation from design (38,18): keeps 22 integer digits so the widening is lossless. `down()` refuses if any value has more than 8 decimals. Rewrites the table under a lock: test DB only until start gates 3 and 4.
  - `2026_11_22_000003_ledger_immutability_triggers.php`: plpgsql triggers (see below). `down()` drops triggers and functions only.
  - `2026_11_22_000004_seed_proposed_chart_of_accounts.php`: seeds types and mappings from config via `ChartOfAccounts::syncProposedDefaults()`, all `PROPOSED`, `enabled = false`. `down()` removes only unapproved PROPOSED rows that are unreferenced.
- `app/Domain/Ledger/`: `ChartOfAccounts`, `AccountingPeriodService` (open and lookup only), `Dimensions`, `LedgerWriteScope`, `Exceptions/{LedgerException, AccountTypeNotEnabledException, InvalidAccountException, MappingNotApprovedException, PeriodException}`.
- Models: `AccountingPeriod`, `LedgerAccountType`, `LedgerAccountMapping`, `LedgerAuditEvent`.
- Test: `tests/Feature/Ledger/LedgerSchemaTest.php` (33 tests).

## Modified files (additive)
- `config/fintech.php`: `ledger` block. `enabled` and `authoritative` default false; `require_approver` true; `allow_manual_kinds` false; PROPOSED `chart_of_accounts.types` (the 13 required subtypes plus `FX_CLEARING`, `ROUNDING_ADJUSTMENT`, `FUNDS_IN_TRANSIT`, `OPENING_BALANCE_EQUITY`) and 8 PROPOSED event mappings.
- `app/Models/JournalEntry.php`, `LedgerPosting.php`, `LedgerAccount.php`: new `$fillable` columns, `$hidden` for every new column (serialised JSON shape for `InternalInvestigationController` unchanged, asserted by a test), v2 guards via `LedgerWriteScope` (v2 create/update/delete rejected outside the scope; v2 journal columns limited to the trigger's allow-list; a v2 posting attribute (line_no, dim_*) outside the scope rejected without any extra query; account with postings cannot be deleted). Legacy hooks and the `decimal:8` cast are unchanged.

## Immutability (migration C)
- `ledger_postings`, `ledger_audit_events`: UPDATE, DELETE, TRUNCATE always raise. DELETE triggers also stop FK cascades.
- `journal_entries`: DELETE/TRUNCATE raise. UPDATE: legacy rows may only change `status` (pending->posted, posted->reversed), `reversal_of` (NULL->value) and `updated_at`, which is exactly what `LedgerService::reverse()` does. v2 rows may only change an allow-list (`status, posted_at, reversed_by_id, reversed_at, reversal_reason, updated_at`) through `pending->posted` (needs >= 2 postings, balanced and positive per asset, open period, booking time inside period) or `posted->reversed` (needs a posted reversal journal). v2 inserts must be `pending`.
- `ledger_postings` insert guard for v2 parents: parent pending, exactly one positive side, account active and v2, posting currency equals account currency. Legacy inserts pass untouched (one PK lookup).
- `accounting_periods`: advisory-lock overlap check on insert, one open->closed transition (needs hash), never reopened or deleted.
- `ledger_accounts`: identity frozen once postings exist; v2 classification always frozen. `ledger_account_types`: class/side frozen once used.
- Limit (documented): a superuser (`dbuser` is one) can disable triggers. REVOKE for a non-owner app role is a runbook step (Q12).

## Items not done / open (not guessed)
- Existing cascade FKs (`ledger_postings.*`, `ledger_accounts.currency_id`, `journal_entries.reversal_of`) are not altered. Triggers make cascading deletes fail closed (tested via DELETE of account and currency with postings). Catalog-level RESTRICT is stage 2 (needs staging gates).
- v2 accounts store the placeholder `suspense` in the legacy NOT NULL `account_type` enum (it cannot be extended without rewriting the CHECK). No code reads that column; classification is `account_type_code`. Accountant should confirm this placeholder is acceptable (flag for report).
- `dim_exchange_id` referent still needs owner confirmation (Q-M02-2). Dimension existence checks (user, wallet, provider) are Part 2.
- Seeded mappings and types are proposals needing accounting review (Q32/G1). No policy was activated.
- Part 1 asset money handling: no amounts are computed in Part 1; amount scale config (`amount_scale`, default 8) is consumed by Part 2 through `Money`.

## Commands run and results
1. `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate --force` -> 4 migrations DONE.
2. `php artisan migrate:rollback --step=4 --force` -> all four `down()` DONE; then `migrate --force` again -> all four DONE (up/down/up verified).
3. `php artisan test --compact tests/Feature/Ledger tests/Unit/LedgerServiceTest.php tests/Feature/OutboxEventTest.php` -> 50 passed (193 assertions): 33 new schema tests plus the 11 legacy `LedgerServiceTest` and outbox tests.
4. Full suite in container: `php artisan test --compact --log-junit /tmp/m02-part1.xml` -> 592 tests, 544 passed, 48 failed. Baseline was 559 tests, 511 passed, 48 failed. Failed-name lists are identical (`Compare-Object` of `m02-baseline-failed-names.txt` vs `m02-part1-failed-names.txt`: no differences). New failures: 0. Artifacts: `m02-part1.xml`, `m02-part1-failed-names.txt`.
5. `git status --short`: no Guest path modified; `ExchangeService.php` unmodified; `.env.docker` modification pre-existed (before-status file) and was not touched by this step.

## Test DB state
Left migrated (all four new migrations applied, 17 PROPOSED types and 8 PROPOSED mappings seeded, all disabled).

## Approvals needed before Part 2 or activation
Owner approval of D-M02-3 (scale widening outside the test DB), accountant review of the PROPOSED chart (Q32/G1), confirmation of the `suspense` placeholder and `dim_exchange_id` referent. Activation still requires business/regulatory approval of the company, G2 review and the FE-M09a gate.
