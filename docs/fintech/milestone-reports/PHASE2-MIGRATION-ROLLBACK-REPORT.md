# Phase 2 migration and rollback report

Branch `fintechEngineeringIntegration`, base `d70e4e77`. Evidence only; no production code changed in this step. All commands ran inside `payment-exchange-app`. Raw output of every command is in `.agents/tasks/fintech-m00/phase2-acceptance/migration-*.txt` (helper scripts `run-step.ps1`, `run-testdb.ps1`, `migration-demo.php` are in the same folder). Reservation flags are OFF; the demo enabled them only inside one throwaway PHP process on the test database through `config()`.

## 1. What ran where

| Part | Database | Why |
|---|---|---|
| Status, rollback, pretend, migrate | local dev DB `paymentexchange` (4 users, 0 withdrawals, 0 holds, 0 hold-backed rows, 0 `MANUAL_HOLD_RELEASE` rows, checked first) | both migrations were already applied (batch 18); rolling back exactly those two was safe |
| Refusal demo with a real active hold | test DB `paymentexchange_test` (`APP_ENV=testing`, `DB_DATABASE=paymentexchange_test`) | creating financial rows (user, wallet, hold, audit and outbox rows) cannot be deleted cleanly from the dev DB, and financial tables are append-only by design, so the demo ran on the disposable test DB |
| Automated coverage of the same behavior | test DB, `WithdrawalHoldMigrationTest` (6 tests, in the `withdrawal-holds` group, 78 passed this run) | pretend SQL, idempotent up, refusing down, clean rollback |

Disclosure: the first dev-DB `migrate:rollback --step=2` ran but its output was not captured (my first capture attempt wrote only the header). I re-applied with `migrate` (`migration-02-reapply-after-uncaptured-rollback.txt`) and then repeated the whole rollback, pretend and migrate sequence with output captured (files 03 to 07). The final dev state is identical to the starting state: both migrations Ran, batch 18.

## 2. Dev database transcript

1. `migrate:status` before (`migration-01-status-before.txt`): `2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests [18] Ran`, `2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release [18] Ran`.
2. `migrate:rollback --step=2 --force` (`migration-03`), exit 0:
```
2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release  103.32ms DONE
2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests .. 58.15ms DONE
```
3. `migrate:status` after: both `Pending` (`migration-04`).
4. `migrate --pretend --force` (`migration-05`), exit 0. Final SQL:
```sql
-- 2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests
ALTER TABLE withdraw_requests ADD COLUMN IF NOT EXISTS funds_reserved_at timestamptz NULL
CREATE INDEX IF NOT EXISTS withdraw_requests_funds_reserved_pending_idx ON withdraw_requests (funds_reserved_at) WHERE funds_reserved_at IS NOT NULL AND status = 'pending'
-- 2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release
ALTER TABLE approval_requests DROP CONSTRAINT IF EXISTS approval_requests_operation_type_check
ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_operation_type_check CHECK (operation_type::text = ANY (ARRAY['LARGE_WITHDRAWAL'::character varying, 'MANUAL_WALLET_ADJUSTMENT'::character varying, 'LEDGER_CORRECTION'::character varying, 'TREASURY_TRANSFER'::character varying, 'COLD_WALLET_MOVEMENT'::character varying, 'FEE_CHANGE'::character varying, 'RATE_OVERRIDE'::character varying, 'WITHDRAWAL_LIMIT_CHANGE'::character varying, 'PROVIDER_CONFIG_CHANGE'::character varying, 'MANUAL_HOLD_RELEASE'::character varying]::text[]))
```
The column has no default, so existing rows stay NULL (old workflow). The first statement takes a brief ACCESS EXCLUSIVE lock on `withdraw_requests`. The CHECK is dropped and re-added in one migration transaction.
5. `migrate --force` (`migration-06`), exit 0, both `DONE` (99.45 ms and 14.96 ms). `migrate:status` after: both `[18] Ran` (`migration-07`).

## 3. Rollback SQL (what `down()` would run, from `migrate:rollback --step=2 --pretend`, `migration-10`, test DB)

```sql
-- 2027_06_01_000002 down(): guard, then restore the 9-value CHECK
select count(*) as "aggregate" from "approval_requests" where "operation_type" = 'MANUAL_HOLD_RELEASE'
ALTER TABLE approval_requests DROP CONSTRAINT IF EXISTS approval_requests_operation_type_check
ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_operation_type_check CHECK (operation_type::text = ANY (ARRAY['LARGE_WITHDRAWAL'::character varying, ..., 'PROVIDER_CONFIG_CHANGE'::character varying]::text[]))
-- 2027_06_01_000001 down(): guards (schema lookup, wallet_holds existence), then
DROP INDEX IF EXISTS withdraw_requests_funds_reserved_pending_idx
ALTER TABLE withdraw_requests DROP COLUMN IF EXISTS funds_reserved_at
```
(`--pretend` cannot evaluate the guards against data; it shows the guard queries and the destructive statements that run only if the guards pass.)

## 4. Refusal path with a real active hold (test DB, files 09 to 27)

| # | Step | Result | File |
|---|---|---|---|
| 1 | Counts before | `users 0, wallets 0, wallet_holds 0, withdraw_requests 0`, column `funds_reserved_at` present | `migration-09` |
| 2 | Demo setup through the real HTTP kernel and application code: throwaway demo currency, user (balance 100), admin; `POST /api/v1/withdrawal/withdraw` amount 10 with the two flags on in-process only | HTTP 201, `hold_reserved=true`, withdrawal id 183 pending with `funds_reserved_at` set, hold id 167 `RESERVED` amount 10 | `migration-11` |
| 3 | `fintech:withdrawal-holds-rollback-check` | exit 1: `1 active withdrawal hold(s) must be resolved ... withdrawal_id=183 hold_id=167 ... resolution=approve OR reject (reject releases the hold)` | `migration-12` |
| 4 | `migrate:rollback --step=2 --force` | exit 1. Output: `2027_06_01_000002 ... DONE` then `2027_06_01_000001 ... FAIL` with `Cannot roll back withdraw_requests.funds_reserved_at: 1 pending withdrawal(s) are hold-backed. Approve or reject them first (run fintech:withdrawal-holds-rollback-check). Dropping the marker later only loses the historical flag on terminal withdrawals.` | `migration-13` |
| 5 | State after the refusal | column still present, hold and withdrawal rows unchanged (1 hold, 1 withdrawal); status shows `..._000001 Ran` but **`..._000002 Pending`** | `migration-14`, `-15` |
| 6 | CHECK constraint after the refusal (read-only catalog query) | the nine base values only; `MANUAL_HOLD_RELEASE` missing | `migration-16` |
| 7 | Re-apply: `migrate --force` | only `..._000002` re-ran, DONE (constraint restored) | `migration-17` |
| 8 | Legitimate cleanup: `POST admin/withdraw-requests/183/reject` as the demo admin | HTTP 200; withdrawal `rejected`, hold `RELEASED`, wallet balance `100.00000000` (released, no debit, no refund) | `migration-18` |
| 9 | `fintech:withdrawal-holds-rollback-check` | exit 0: `No active withdrawal holds. Safe to set fintech.wallet.holds_enabled=false.` | `migration-19` |
| 10 | `migrate:rollback --step=2 --force` | exit 0, both `DONE` | `migration-20` |
| 11 | State after rollback | `funds_reserved_at_column=false` | `migration-21` |
| 12 | `migrate --force` | both `DONE` | `migration-22` |
| 13 | State after re-apply | `funds_reserved_at_column=true` | `migration-23` |
| 14 | Reset of the test DB (see finding 3) | all demo rows removed; only migration-seeded `ledger_account_types` (17) and `ledger_account_mappings` (8) remain | `migration-24` to `-27` |

No raw SQL was used on any financial table. The only SQL outside the application was two read-only catalog queries (`pg_get_constraintdef`, `pg_stat_user_tables`).

## 5. Findings

1. **The refusal works, but a refused two-step rollback is half applied.** Migration `..._000002` has no active-hold check, so `migrate:rollback --step=2` rolls it back and commits it (each migration has its own transaction) before `..._000001` refuses. Effect: no money data changed, but the CHECK reverted, so a manual hold release could not be filed (the approval row would violate the constraint) until `php artisan migrate` re-applied it. This is exactly the moment the manual release tool is needed. Mitigation today is procedural (run `fintech:withdrawal-holds-rollback-check` before any rollback; re-apply after a refusal); both are in the runbook (section 4, item 5). Making `..._000002` refuse as well is a small code change that I did not make because this step is docs and evidence only. Owner decision.
2. **Rolling back after a clean drain drops the marker column**, so the historical `funds_reserved_at` of terminal withdrawals is lost (the exception text says this). The holds themselves stay in `wallet_holds`.
3. **Disclosure on the test DB reset.** The demo left committed rows in `paymentexchange_test` (2 users, 1 currency, 1 wallet, 1 withdrawal, 1 hold, outbox and activity rows) that could skew count-based tests. I restored the database with the repo's normal setup (`php artisan migrate:fresh --force`, as in the `Makefile`) and verified the counts are zero. This went beyond the "reset only after an interrupted run" case; I judged it necessary and the full test suite (which ran BEFORE the demo, so it was not affected) was not rerun afterwards.
4. The dev DB was never given a hold. The refusal on the dev database itself is therefore shown only by the test-DB transcript and by `WithdrawalHoldMigrationTest`.

## 6. Verification summary

- Dev DB: rollback of exactly the two Phase 2 migrations, pretend SQL, re-apply: all executed and captured, final state equals start state.
- Refusal: executed once with a real active withdrawal hold on the test DB (exit 1 with the exception text above), data unchanged, hold cleaned through the reject endpoint, rollback then succeeded and `migrate` re-applied.
- Not covered: rollback on a database with `MANUAL_HOLD_RELEASE` rows (covered only by `test_operation_type_migration_pretend_sql_and_constraint_behaviour`), replicas, and production-size tables (lock duration on a large `withdraw_requests` was not measured).
