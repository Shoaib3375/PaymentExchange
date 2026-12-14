# Phase 2B-3 drills: summary (STAGING-EQUIVALENT, not a real staging environment)

Both drills ran on the test database `paymentexchange_test` inside the local Docker stack, one PHP process per step, through the real HTTP kernel, middleware, Sanctum token auth, controllers and artisan commands. Flags reached each process only through `docker exec -e` (no `.env`, config default or fixture was changed). Base env of every step: `APP_ENV=staging`, `DB_DATABASE=paymentexchange_test`, read replicas disabled for the process, `QUEUE_CONNECTION=database` (no job was executed or published), `LOG_CHANNEL=stderr` (log lines are in the transcripts), `FINTECH_AUDIT_ENABLED=true`. **A real staging drill is still required before activation.**

Image and runtime for every step: container image `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf`, PHP 8.4.28 (header of each transcript), built from the working-tree `Dockerfile` with the uncommitted owner change; database `postgres:16-alpine`. Release-candidate evidence must be regenerated from one committed image.

Test database handling: before the drills the test DB was dumped (`pg_dump -Fc`, sha256 `0f192ad4...1665c`, 116 migrations, no rows in the drill tables). It was restored from that dump after each drill: `drill-test-db-restores.txt`. Scripts: `drill-scripts/drill.php` (one step per call; refuses any database other than `paymentexchange_test`), `restore-test-db.sh`, `schema-diff.sh`, `canary-candidates.sql`.

Incident: the first emergency-stop attempt kept running after the agent's tool call returned; the agent deleted its transcript and state file mid-run. That partial output is kept as `drill-emergency-stop-INVALID-partial.txt` and is not evidence. The test DB was restored and the drill repeated from the start.

## D.3 Emergency stop: `drill-emergency-stop.txt`

Wallet 1000.00, hold-backed withdrawals w1 = 100 and w2 = 200 (reserved 300, available 700).

| Step | Result |
|---|---|
| 1 Stop: `WITHDRAWAL_HOLDS_ENABLED=false`, master on; submit w3 = 50 | 201 without `hold_reserved`, no hold, legacy population +1; reserved unchanged 300 |
| 2 Verify | status shows 2 active holds; rollback-check exit 1 listing w1 and w2 with "approve OR reject" |
| X Wrong order: master off with active holds | approve w1 and reject w2: 409 `HOLD_SERVICE_DISABLED`, wallet, holds and statuses unchanged; `fintech.hold.service_disabled` logged; status and rollback-check log `fintech.holds.active_while_disabled count=2` (critical); rollback-check exit 1 |
| 3 Drain (master on again) | approve w1: one debit, hold SETTLED (balance 900); reject w2: hold RELEASED, no debit; approve legacy w3: one debit without hold (850); repeat approve w1: `already_approved`, still 2 debits |
| 4 Verify | rollback-check exit 0, wallet-integrity-check exit 0 (PASSED), detect-orphan-holds exit 0 |
| 5 Master off | status `active_withdrawal_holds=0`, rollback-check exit 0 |
| 6 Resume (both flags on) | submit w4 = 20: `hold_reserved`, reserved 20, available 830 |

Observation (pre-existing, for the ledger review): every debit logged `WalletLedgerService: failed to emit journal entry ... would make account [...] negative` because the drill wallet was seeded without an opening ledger posting; the wallet debit committed (the legacy journal mirror swallows failures, `WalletLedgerService.php:319-323`). Recorded as question 3 of `docs/fintech/PHASE2-LEDGER-REVIEW-REQUEST.md`.

## D.4 Rollback drill: `drill-rollback-staging-equivalent.txt`, `drill-rollback-schema-compare.txt`

Setup: wallet 1000.00; w1 = 100 (pending, hold-backed), w2 = 200 (hold-backed, status set to `rejected` out of band: stranded hold), w3 = 300 (hold-backed, status set to `approved` without debit: O4 defect). The two defects are fabricated with direct status updates, the same technique the feature tests use. Three terminal `wallet_holds` history rows (RELEASED 12, SETTLED 30, EXPIRED 7.123456789012345678) were inserted and copied by `fintech:holds-migrate-storage --execute` (per-state counts and sums EQUAL).

| Step | Result |
|---|---|
| 02 UNSAFE | rollback-check exit 1 (each withdrawal with its resolution); preflight `--steps=1` and `--steps=5` UNSAFE, exit 1 (3 active holds, 1 hold-backed pending); `migrate:rollback --step=1` refused by `PhaseTwoRollbackGuard` at `2027_06_02_000003` (exit 1), schema fingerprint and migration count identical before and after |
| 03 Drain | reject w1: hold RELEASED. Manual release of w2: maker files (201), maker's own approve refused (422 "Checker cannot be the same as the maker."), checker approves: hold RELEASED, no debit. Repair of w3: dry-run plans branch A (no debit exists), maker files HOLD_REPAIR (201), checker approves: one debit of 300 and hold SETTLED (balance 700), a second approve 422 (not PENDING), still one debit |
| 03 Verify | rollback-check exit 0; detect-orphan-holds exit 0; **wallet-integrity-check exit 1 with 4 violations, all on the 3 fabricated `wallet_holds` history copies** (their references `legacy-r1..r3` are not real withdrawals: (e) hold without a withdrawal x3, (b) settled hold without a debit x1). None concerns w1-w3. Real copied history would reference real withdrawals; this is a drill-fixture artifact and also shows the check does flag such history. |
| 04 After drain | preflight `--steps=1` still UNSAFE: the 2 approval records (`MANUAL_HOLD_RELEASE`, `HOLD_REPAIR`) are audit trail and block every Phase 2 migration; `2027_06_02_000001` is also blocked by 3 non-copy wallet-kind holds (the drained holds' history) |
| 05 Drill-only archive | **stand-in for an owner/finance-approved archive procedure that does not exist (OD-9/OD-12)**: the drill exported, then deleted (with triggers bypassed for the session), its own 2 approval records and 3 non-copy hold rows; the export is printed in the transcript. Production must never do this ad hoc. Then preflight `--steps=5` SAFE, exit 0 |
| 06 Single-step rollbacks | for each of `2027_06_02_000003`, `..._000002`, `2027_06_02_000001`, `2027_06_01_000002`, `2027_06_01_000001`: preflight `--steps=1` SAFE (exit 0), then `migrate:rollback --step=1` DONE, then a schema check (fingerprint changed at every step; `hold_repair_ambiguous` gone after the first, `hold_kind` gone after the third, `funds_reserved_at` gone after the fifth; migrations 116 to 111). The next migration (`2027_05_01_000001_create_guest_document_events_table`) is not Phase 2: preflight SKIPPED (exit 3) and the drill stopped |
| 06.7 Not rolled back | `2026_12_01_000001/2` (`wallet_holds`) sit under 35 unrelated migrations, incl. guest review and guest document migrations. Preflight `--steps=37` (read-only) lists them NOT_EVALUATED and warns; `2026_12_01_000001` is UNSAFE while `wallet_holds` has history rows. Rolling back guest migrations is outside Phase 2 and Guest Exchange is protected, so these two were evaluated, not executed |
| 07 Re-apply | `migrate --force` re-applied the 5 migrations (116 applied). The md5 fingerprint differed from step 00a. `drill-rollback-schema-compare.txt` (`pg_dump -s` of the whole DB, after-drill vs a fresh restore of the pre-drill dump) shows the only difference: the text rendering of 6 equivalent IN-list expressions (3 CHECKs on `balance_holds`, 3 partial indexes). The baseline had been re-rendered by the dump/restore round trip; the re-applied form is what the migrations themselves produce. Columns, constraint names, indexes, triggers and value sets are identical |
| 07 Data migration | after re-apply the copies were gone (the extension's down() removes wallet-kind rows; `wallet_holds` history kept: 3 rows); `holds-migrate-storage --execute` copied 3, per-state counts and sums EQUAL; a second run `to_copy=0` |
| 07 Final | preflight `--steps=5` SAFE; status: no active hold |

The test database was then restored from the pre-drill dump (`drill-test-db-restores.txt`).

## What this does not prove

- Nothing ran on a real staging environment, with production-like data volume, a real deploy, or the committed release image.
- The archive of operation records is a drill-only stand-in; no approved procedure exists.
- The `2026_12_01_*` rollbacks were not executed.
