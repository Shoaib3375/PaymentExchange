# Withdrawal Holds Activation Runbook

Status: DRAFT for owner review. Nothing described here has been executed in any environment where a flag is on; both flags are OFF everywhere. Production activation needs a separate explicit written owner approval. Guest Exchange is not part of this procedure.

Evidence for this runbook (Phase 2 acceptance package, `.agents/tasks/fintech-m00/phase2-acceptance/`): migration pretend, rollback and refusal transcripts in `docs/fintech/milestone-reports/PHASE2-MIGRATION-ROLLBACK-REPORT.md`; ledger and reconciliation command output and test results in `docs/fintech/milestone-reports/PHASE2-ACCEPTANCE-SUMMARY.md`; threat model in `docs/fintech/PHASE2-SECURITY-REVIEW.md`. The owner's sign-off sheet is section 7 (blank).

Storage (Phase 2B-1): withdrawal holds live in `balance_holds` with `hold_kind = 'wallet'`. `wallet_holds` is deprecated, frozen and read-only by convention (optionally by trigger after `fintech:holds-migrate-storage --execute --seal`). See `HOLD_STORAGE_MIGRATION.md`.

Flags (all default false):
- `FINTECH_WALLET_WITHDRAWAL_HOLDS_REPAIR_ENABLED` (`fintech.wallet.withdrawal_holds.repair_enabled`), the switch for the repair operation in section 8. It also needs the master switch, because `HoldService` refuses writes while holds are disabled.
- `FINTECH_WALLET_HOLDS_ENABLED` (`fintech.wallet.holds_enabled`), master switch for `HoldService`.
- `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` (`fintech.wallet.withdrawal_holds.enabled`), creation of holds at withdrawal submit. Requires the master switch.
- `FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES` (default unset, no automatic expiry) and `..._EXPIRY_WARN_MINUTES` (default 60).
- `FINTECH_GOVERNANCE_ENFORCE` is a separate flag and is not part of this sequence.

## 1. Preconditions (all must be true and recorded)

1. Written owner approval for activation, and for the open decisions in the Phase 2, 2B-1 and 2B-2 reports (TTL, audit flag, OD-12, and the 2B-2 decisions OD-B2-1 to OD-B2-12 in `milestone-reports/PHASE2B2-AVAILABLE-BALANCE-REPORT.md`). Since Phase 2B-2, admin wallet debits and registered-user exchange debits respect available balance while holds are on (O2).
2. Full backend suite and the `withdrawal-holds` group green on the release candidate; concurrency and crash tests green.
3. `php artisan fintech:wallet-integrity-check` and `php artisan fintech:detect-orphan-holds` both exit 0 (PASSED, 0 suspects). Exit 3 means SKIPPED (holds are still disabled, the check did not run) and is NOT a pass; before step 2.4 of the activation these two checks can only report SKIPPED. Never pass `--allow-skip` when recording a precondition. Exit codes for every check: `COMMAND_OUTCOMES.md`.
4. Reconciliation is green for the period.
5. Finance staff with the `release-wallet-hold` permission exist in two distinct people (maker and checker).
6. Decision on `fintech.audit.enabled` (hold audit rows are written only when it is on).
7. Mixed mode accepted (section 3) or the pending queue drained.

## 2. Ordered activation steps (each step needs its own approval)

1. Deploy the code with both flags OFF.
2. Run migrations (`2027_06_01_000001`, `2027_06_01_000002`, `2027_06_02_000001` balance_holds extension, `2027_06_02_000002` HOLD_REPAIR, `2027_06_02_000003` reconciliation case type). Preview with `php artisan migrate --pretend`. `2027_06_01_000001` takes a short ACCESS EXCLUSIVE lock on `withdraw_requests` (metadata-only add of a nullable column); `2027_06_02_000001` alters `balance_holds` (widens `amount` to numeric(40,18), which rewrites the table; it is small).
3. Run `php artisan fintech:holds-migrate-storage` (dry-run) and, if it reports rows to copy, `--execute` with holds disabled; the per-state counts and sums must match (exit 0). Then run `php artisan fintech:withdrawal-holds-status`. Expected: every withdrawal is in the legacy population, no active holds.
4. Set `FINTECH_WALLET_HOLDS_ENABLED=true`. Run the integrity check (exit 0 PASSED; exit 3 SKIPPED means the flag did not reach the process, stop and check the configuration).
5. Set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=true` for a canary window. New submissions now reserve funds.
6. Monitor (section 5). Continue only if success metrics hold.

Canary scope (to be filled in and approved by the owner; nothing is pre-selected):
- Canary wallets: an explicit list of wallet ids and currencies named in the approval. Since Phase 2B-3 a per-wallet allow-list exists: `FINTECH_WALLET_WITHDRAWAL_HOLDS_CANARY_WALLET_IDS` (`fintech.wallet.withdrawal_holds.canary_wallet_ids`, comma-separated wallet ids, empty by default). While both hold flags are on and the list is non-empty, only listed wallets reserve at submit; every other wallet takes the legacy path. An EMPTY list means no restriction, so the list must be set BEFORE step 5. Full proposal, selection criteria and abort rules: `PHASE2-CANARY-PROPOSAL.md`.
- Window: a stated start and end (suggested: a low-traffic period of a few hours with both maker and checker finance staff on shift), after the pending queue was drained (section 3).
- Staff: at least two holders of `release-wallet-hold`, one person running the monitoring commands every 15 minutes, and a named person with authority to abort.
- Volume cap: the owner states the maximum number of hold-backed withdrawals accepted before review. There is no automatic cap in code.

Success metrics: integrity check exit 0 (PASSED, not 3 SKIPPED) at each run; `fintech:detect-orphan-holds` exit 0 (zero `suspect` holds; exit 1 means suspects were found); every hold-backed pending withdrawal has an ACTIVE hold; no `HOLD_*` approve failures other than expected; no negative `available`.

Abort criteria: any integrity violation, any orphan hold, any approved withdrawal whose hold is still active, any unexplained `HOLD_MISSING` or `HOLD_STATE_INVALID`. Abort means the rollback in section 4.

## 3. Mixed mode (no backfill)

Withdrawals pending at activation have `funds_reserved_at = NULL`. They finish through the old workflow: debit at approval, no hold. Holds are never backfilled automatically. Their funds are not encumbered, so a wallet can show `available` that later cannot cover an old pending withdrawal; approve then fails safe with insufficient funds and the request stays pending. To avoid this, drain the pending queue before step 5. A backfill would need separate finance approval, reconciliation and a reviewed migration plan; none is built.

`fintech:withdrawal-holds-status` reports hold-backed and legacy populations separately, by status.

## 4. Rollback and drain

1. Set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=false`. New submissions become legacy. Existing hold-backed withdrawals still settle and release because the master switch is still on. Always safe.
2. Run `php artisan fintech:withdrawal-holds-rollback-check`. It is read-only and exits 1 while any active withdrawal hold exists, listing withdrawal ids with the permitted resolution. Resolve each by approving it, rejecting it, or, only if the hold is stranded (withdrawal missing or rejected), the maker-checker manual release. For an already approved withdrawal it names the repair procedure (section 8: `fintech:withdrawal-holds-repair` dry-run, then a `HOLD_REPAIR` maker-checker approval). Exit 0 is PASSED (no active withdrawal hold). Exit 3 is SKIPPED (the wallet-hold storage columns do not exist, nothing was checked) and is not a green light.
3. **Hard precondition (Phase 2B-3, C1): `php artisan fintech:withdrawal-holds-rollback-check` must exit 0 (PASSED) in a run made immediately before this step. Never set `FINTECH_WALLET_HOLDS_ENABLED=false` otherwise.** Exit 1 (active holds listed) and exit 3 (SKIPPED) both mean stop. **Audit must be on for this run (review R2, decision A):** while the master switch is on, the check also exits 1 when `fintech.audit.enabled` is false, whether the AUDIT_REQUIRED gate line says FAILED or DISABLED (`COMMAND_OUTCOMES.md`). Set `FINTECH_AUDIT_ENABLED=true` for the whole drain; do not work around it with `FINTECH_AUDIT_REQUIRED_FOR_ACTIVATION=false`. Record the transcript with the change ticket. Reason: with the master switch off, `AvailableBalanceGuard` returns before any query, so leftover active holds are ignored by the spending check. An admin negative adjustment or a registered-user exchange debit can then spend funds that are still reserved for a pending withdrawal, and that withdrawal itself cannot be approved or rejected (409 `HOLD_SERVICE_DISABLED`). Skipping the drain therefore puts reserved funds at risk, not just blocks the queue. `fintech:withdrawal-holds-status` and the rollback check log `fintech.holds.active_while_disabled count=<n>` (critical) whenever they find active holds with the master switch off; the Grafana alert "Active holds while master switch off" fires on it (section 5).
4. If the master switch is turned off while holds are active, approve and reject for those withdrawals return 409 `HOLD_SERVICE_DISABLED` and write nothing. Turn the master switch back on and finish the drain. The drain must complete before the master switch is turned off.
5. Schema rollback and the partial-rollback problem (rewritten in Phase 2B-1). `migrate:rollback --step=N` runs one `down()` per migration, newest first, and commits each one separately. In the Phase 2 acceptance run, `--step=2` rolled back and committed the newer operation-type migration before the older marker migration refused, which left `MANUAL_HOLD_RELEASE` disallowed while holds were active. Phase 2B-1 fixes this for the common conditions: every Phase 2 and 2B-1 migration `down()` calls `App\Support\Fintech\PhaseTwoRollbackGuard::assertSafe()` as its first statement. The guard checks the four common conditions in every migration, so they refuse at whichever Phase 2 migration runs first, before any schema change. The two migration-specific conditions (last two bullets) are checked only by their own migration. **Remaining partial-rollback case (observed in the step 4 test-DB demo):** after a drain, a wallet hold created directly in `balance_holds` stays as RELEASED history. `--step=5` would then roll back and commit `2027_06_02_000003` and `..._000002` (HOLD_REPAIR disallowed) before `..._000001` refuses. Preflight reports this as UNSAFE with a `PARTIAL ROLLBACK RISK` warning and exit 1; `--step=2` is SAFE. Making the newer migrations also check the older migrations' specific conditions is an open owner decision (OD-12) because it would also block a `--step=2` rollback. The conditions are:
   - any wallet-kind hold in PENDING, RESERVED, PARTIALLY_SETTLED or DISPUTED (in `balance_holds`, or in `wallet_holds` if the storage migration is not applied);
   - any `approval_requests` row of type `MANUAL_HOLD_RELEASE` or `HOLD_REPAIR`, in ANY status;
   - any hold-backed pending withdrawal (`funds_reserved_at IS NOT NULL AND status = 'pending'`);
   - any `reconciliation_cases` row of type `hold_repair_ambiguous`;
   - for the `balance_holds` extension only: any wallet-kind row that is not an exact copy of a `wallet_holds` row (OD-9: once real holds exist this migration cannot be rolled back without an approved archive step);
   - for the `wallet_holds` create migration only: remaining `wallet_holds` rows.
   Migrations not in the guard registry (anything outside Phase 2) are not protected by it.
6. Preflight before every rollback (MANDATORY). `php artisan fintech:migration-rollback-preflight --steps=N` must run before ANY `migrate:rollback` that could touch a Phase 2 migration, with the same N you intend to pass to `migrate:rollback --step=N`; no rollback without a preflight run immediately before it. It also exits 1 while an activation flag is on and audit is off (AUDIT_REQUIRED gate FAILED or DISABLED, review R2); with every activation flag off the gate is NOT_APPLICABLE and does not change the result. It is read-only, lists the migrations that would roll back in order, reports SAFE or UNSAFE per migration (with counts only) and overall, lists non-Phase-2 migrations as NOT_EVALUATED (never SAFE), warns `PARTIAL ROLLBACK RISK` when SAFE migrations would roll back before the first UNSAFE one, and exits 0 only when every listed Phase 2 migration is SAFE. Exit 1 means do not roll back. Exit 3 (SKIPPED) means nothing was evaluated (no migration would roll back, or none of them is a Phase 2 migration); it is not a SAFE result for Phase 2 migrations. Exit 2 is a usage error. **Single-step rule (OD-12, owner decision pending; migration semantics unchanged):** whenever the preflight reports `PARTIAL ROLLBACK RISK`, roll back one migration at a time only: `migrate:rollback --step=1`, and run the preflight again (`--steps=1`) before every further step. Never run a multi-step rollback while that warning is shown. If a rollback was attempted anyway and some migration refused, run `php artisan migrate` to re-apply whatever had already rolled back, then drain.
7. Drain order summary: flag `..._WITHDRAWAL_HOLDS_ENABLED` off; approve or reject every remaining hold-backed pending withdrawal; manual release of any stranded hold (maker and checker are different people, reason of at least 10 characters, withdrawal reference); repair any approved withdrawal with an active hold (section 8); `fintech:withdrawal-holds-rollback-check` exit 0; the master switch off; then, only if the schema must go, `fintech:migration-rollback-preflight` exit 0 followed by the migration rollback. Operation records (`MANUAL_HOLD_RELEASE`/`HOLD_REPAIR` approvals, `hold_repair_ambiguous` cases) also block the schema rollback; removing them is an owner and finance decision with an archive, never an ad-hoc delete. Never bypass a refusal with SQL. Rehearse the whole sequence on staging before production activation (checklist item in section 7). The test-DB version of this drill is `tests/Feature/Phase2b1/StagingRollbackDrillTest.php`; the transcript is in `PHASE2B1-HOLD-STORAGE-REPORT.md`.
8. Approved withdrawals whose hold is still active are a defect, not a drain case. Do not release them by hand. Use the repair procedure in section 8.

## 5. Monitoring and verification

Commands (all report-only, none corrects data). Exit codes follow `COMMAND_OUTCOMES.md`: 0 PASSED, 1 FAILED, 3 SKIPPED (the check did not run; never treat 3 as green). The required checks (`wallet-integrity-check`, `detect-orphan-holds`, `withdrawal-holds-rollback-check`, `migration-rollback-preflight`, `wallet-ledger-compare`) never exit 0 when skipped unless `--allow-skip` is passed, which monitoring and activation evidence must not use:
- `php artisan fintech:wallet-integrity-check` (exit 1 on any violation; withdrawal checks a-g; exit 3 while holds are disabled).
- `php artisan fintech:detect-orphan-holds` (exit 1 when any suspect hold is found; exit 3 while holds are disabled).
- `php artisan fintech:wallet-ledger-compare` (operational balance vs ledger; exit 1 on DRIFT, 3 while the ledger is disabled; see `LEDGER_AUTHORITY.md`).
- `php artisan fintech:withdrawal-holds-status`.
- `php artisan fintech:withdrawal-holds-expiry-monitor` (not scheduled; `fintech:expire-holds` is scheduled every 15 minutes in `routes/console.php`). With no TTL nothing expires. With a TTL, an expired hold on a pending withdrawal blocks approval with `HOLD_EXPIRED`; the operator rejects it. Expired holds are terminal and never reactivated (O3). `HoldService` can create a new attempt for the same reference after fresh validation, but no operator retry path exists in this phase; the user submits a new withdrawal.

Dashboards and alerts (Phase 2B-3, prepared, not verified live): dashboard `.docker/monitoring/grafana/dashboards/wallet-holds-governance.json` ("PaymentExchange — Wallet Holds and Governance", uid `paymentexchange-wallet-holds`) and Grafana alert rules `.docker/monitoring/grafana/provisioning/alerting/wallet-holds-governance.yml`. Both are Loki-only (no hold, audit or governance metric is exported to Prometheus) and match these log lines: `fintech.hold.lifecycle event=<reserved|settled|released|expired|...>`, `fintech.available_balance_guard.refused`, `fintech.audit.unavailable`, `fintech.audit.required_refused`, `fintech.hold.service_disabled`, `fintech.holds.active_while_disabled`, `fintech.check.outcome command=<name> outcome=<PASSED|FAILED|SKIPPED>`, `fintech.wallet_ledger_drift`, `fintech:withdrawal-holds-expiry-monitor: expired_on_pending_withdrawal`. Limits: only the container's main process (web, scheduler, queue) reaches Loki; a command run by hand with `docker exec` does not. The check commands (`wallet-integrity-check`, `withdrawal-holds-rollback-check`, `wallet-ledger-compare`, `withdrawal-holds-expiry-monitor`) are not scheduled, so their alerts fire only after the owner schedules them (approved change). No contact point is provisioned. Owner actions are listed in `docs/fintech/milestone-reports/PHASE2-ACTIVATION-GATES.md`.

Example queries (read-only):

```sql
-- active withdrawal holds with their withdrawal state
SELECT h.id, h.attempt, h.state, h.amount, h.settled_amount, h.expires_at, w.status
FROM balance_holds h LEFT JOIN withdraw_requests w ON w.id::text = h.reference_key
WHERE h.hold_kind = 'wallet' AND h.reference_type = 'withdraw_request'
  AND h.state IN ('PENDING','RESERVED','PARTIALLY_SETTLED');

-- populations
SELECT status, (funds_reserved_at IS NOT NULL) AS hold_backed, count(*)
FROM withdraw_requests GROUP BY 1, 2;
```

## 6. What to tell operators and users

Operators: approving a hold-backed withdrawal debits and settles in one step; rejecting a pending one releases the reservation with no refund because nothing was debited. Never edit `balance_holds` or `wallet_holds` in the database (the trigger refuses most edits of wallet rows anyway). Stranded holds are released only through the maker-checker endpoints (`admin/wallet-holds/release-requests`), which need a reason and the withdrawal reference, and the maker cannot approve their own request.

Users: with the feature on, funds for a pending withdrawal are shown as reserved; available balance is lower than total until the request is approved or rejected. Since Phase 2B-2 every wallet response (user and admin wallets, `withdrawal/currencies`) always carries `total_balance`, `reserved_balance` and `available_balance` as 8-decimal strings; `reserved_balance` is `0.00000000` while the master switch is off. When the switch is turned on, `available_balance` on `withdrawal/currencies` becomes smaller than the total for wallets with reserved funds; `legacy_total_balance` keeps the old total and is deprecated (`API_BALANCE_FIELDS.md`). The submit response adds `hold_reserved: true`.

Spending reserved funds: while the master switch is on, an admin negative adjustment, a registered-user exchange debit or a legacy (non-hold) withdrawal approval that would exceed `available_balance` is refused with 422 and code `INSUFFICIENT_AVAILABLE_BALANCE` (exchange endpoints return their existing `{message}` shape without the code). There is no override; to free reserved funds, the hold must be settled or released through the normal paths above.

## 7. Activation approval checklist (owner sign-off; intentionally blank)

Nothing below is signed. Production activation needs the owner's separate explicit written approval in addition to this sheet. This sheet is an internal engineering aid, not a compliance or legal attestation.

| # | Item | Evidence to attach | Decision / sign-off | Name | Date |
|---|---|---|---|---|---|
| 1 | Independent security review done (reviewer other than the implementer; `PHASE2-SECURITY-REVIEW.md` is an internal review only) | reviewer report | | | |
| 2 | Governance gaps closed (admin withdrawal routes have no per-permission check; self-approval only under enforce; see security review sections 5 and 9) | list of gaps and fixes | | | |
| 3 | `FINTECH_GOVERNANCE_ENFORCE` decision (currently false; separate flag from the reservation flags) | written decision, value, date | | | |
| 4 | Open decisions O1 to O6 made (O1 table choice, O2 admin adjust/exchange debits vs holds, O3 expired-hold re-reservation, O4 repair path, O5 ledger reader vs wallet balance, O6 audit flag) | decision record per item | | | |
| 5 | `fintech.audit.enabled` decision (hold audit rows exist only when on) | written decision | | | |
| 6 | Canary wallet list, window, volume cap and abort authority (section 2) | named list | | | |
| 7 | Monitoring dashboards and alerts configured (section 5) | screenshots or rule ids | | | |
| 8 | Rollback drill rehearsed on staging (section 4, including the migration refusal) | drill log | | | |
| 9 | Finance sign-off (maker and checker staff named, `release-wallet-hold` assigned to two people) | finance approval | | | |
| 10 | TTL value and expiry-monitor schedule decided | written decision | | | |
| 11 | Mixed-mode handling accepted or pending queue drained (section 3) | status command output | | | |
| 12 | Fresh full test run and ledger/reconciliation commands on the release candidate | outputs | | | |

Approval to activate the reservation flags: ______________________   Date: ____________

## 8. Repair procedure: approved withdrawal with an active hold (Phase 2B-1, O4)

Applies only to a registered-user withdrawal (`reference_type = withdraw_request`, purpose WITHDRAWAL) whose status is approved, processing or completed while its hold is still RESERVED or PARTIALLY_SETTLED. It never applies to guest orders or any other reference type. Rejected, cancelled or failed withdrawals with no debit stay with the manual release (section 6). The switch `FINTECH_WALLET_WITHDRAWAL_HOLDS_REPAIR_ENABLED` is OFF by default; turning it on is an owner decision for the duration of the repair only.

1. Find candidates: `php artisan fintech:withdrawal-holds-rollback-check` or `fintech:wallet-integrity-check` lists approved withdrawals with active holds. The rollback check and the manual-release refusal (code `requires_finance_investigation`, unchanged) both point to this section for such a withdrawal.
2. Dry-run (writes nothing, works with the switch off): `php artisan fintech:withdrawal-holds-repair <withdrawal_id>`. It prints the branch, evidence ids and a confirm token.
   - A: no debit exists. The repair will debit once and settle the hold in one transaction.
   - B: exactly one matching debit exists (and one matching journal when the ledger is on). The repair settles the hold as reconciled. No debit is posted and the wallet balance does not change.
   - C: anything else (duplicate or mismatched debits, amount mismatch, partial settlement, missing wallet, ledger disagreement, debit on a rejected withdrawal, insufficient balance). The repair opens one `hold_repair_ambiguous` reconciliation case and changes no money. Finance investigates the case; nothing is released or debited automatically.
3. Maker submits: `POST admin/wallet-holds/repair-requests` with `withdrawal_id`, `withdrawal_reference` (must match the withdrawal) and `reason` (minimum length `manual_release_min_reason_length`). One pending request per withdrawal. Needs permission `repair-wallet-hold` (seeded for `finance_admin` and `super_admin`).
4. A different person (checker) approves: `POST admin/wallet-holds/repair-requests/{id}/approve` with `reason`. Approval and repair run in ONE transaction; maker = checker is refused by the service and by the DB constraint `chk_maker_checker_differ`. Reject with `.../reject`.
5. CLI alternative after approval: `php artisan fintech:withdrawal-holds-repair <id> --execute --confirm=<token> --approval=<APPROVED HOLD_REPAIR id> --actor=<user id>`. The CLI cannot bypass maker-checker. A token that no longer matches the locked evidence is refused (`stale_evidence`); run the dry-run again.
6. Exit codes: 0 OK (applied, or dry-run plan), 1 FAILED (nothing changed), 2 USAGE, 3 NOTHING_TO_DO (for example an idempotent re-run), 4 AMBIGUOUS_CASE_CREATED, 5 AMBIGUOUS_CASE_EXISTS, 6 SKIPPED (`--execute` while the switch is off; nothing checked or done). Never treat 6 as success.
7. Verify: `fintech:wallet-integrity-check` exit 0 (PASSED, not 3 SKIPPED), the hold is SETTLED, and for branch B the wallet balance is unchanged. Turn the switch off again.
8. A repair request and an ambiguous case are operation records: they block a schema rollback (section 4).

## 9. Emergency stop (Phase 2B-3, D.3)

Use this to stop reservations at once, for example on an abort criterion of the canary (`PHASE2-CANARY-PROPOSAL.md` section 7). Anyone named in the canary approval may start it; resuming needs the owner. Guest Exchange is not affected by any step.

The single sequence (each command's expected result in brackets):

1. **Stop new reservations:** set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=false` and reload the app processes (config is read per process). Leave `FINTECH_WALLET_HOLDS_ENABLED=true`. New submissions take the legacy path immediately (no hold, no `hold_reserved` key). Existing holds stay intact and stay approvable and rejectable.
2. **Verify:** `php artisan fintech:withdrawal-holds-status` [`withdrawal_holds.enabled=false`, active holds counted] and `php artisan fintech:withdrawal-holds-rollback-check` [exit 1 while holds exist, one line per withdrawal with its resolution].
3. **Drain** (master switch still on), per withdrawal as listed: approve or reject pending ones (approve debits once and settles; reject releases once); stranded holds through the maker-checker manual release; approved withdrawals with an active hold through the repair procedure (section 8). Every case is in `ACTIVE_HOLD_RECOVERY.md`.
4. **Verify again:** `fintech:withdrawal-holds-rollback-check` [exit 0, hard precondition], `fintech:wallet-integrity-check` [exit 0], `fintech:detect-orphan-holds` [exit 0]. Audit must be on (`FINTECH_AUDIT_ENABLED=true`): with the master switch on and audit off, the rollback check exits 1 (AUDIT_REQUIRED gate FAILED or DISABLED, section 4 item 3).
5. Only now, if required: `FINTECH_WALLET_HOLDS_ENABLED=false`, then `fintech:withdrawal-holds-status` [`active_withdrawal_holds=0`].
6. **Resume** (owner approval): master switch on, integrity check exit 0, then `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=true`; one canary submit must return `hold_reserved: true`.

Wrong order: if the master switch is turned off while holds are active, approve and reject of those withdrawals return 409 `HOLD_SERVICE_DISABLED` and write nothing, the spending guard stops protecting the reserved funds, and both status commands log `fintech.holds.active_while_disabled` (critical; Grafana alert). Turn the master switch back on and continue at step 3.

Tested: `tests/Feature/Phase2b3/ActivationGatesTest.php` (`#[Group('phase2b3-gates')]`: withdrawal flag off stops new reservations while existing holds settle and release; master off gives 409 with no write for single and bulk; the full stop / verify / drain / resume sequence) and a recorded STAGING-EQUIVALENT drill on the test database inside Docker, including the wrong-order case: `.agents/tasks/fintech-m00/phase2b3-runs/drill-emergency-stop.txt`. There is no real staging environment; a real staging rehearsal is still required before activation.

## 10. Staging-equivalent rollback drill (Phase 2B-3, D.4)

Recorded on the test database inside Docker (not a real staging environment): `.agents/tasks/fintech-m00/phase2b3-runs/drill-rollback-staging-equivalent.txt`, summary in `.agents/tasks/fintech-m00/phase2b3-runs/drill-summary.md`. It covers: preflight UNSAFE with active holds and the refused `migrate:rollback`; drain by reject, maker-checker manual release and HOLD_REPAIR branch A; preflight still UNSAFE because the operation records and released-hold history are audit trail; a drill-only archive stand-in (there is no approved archive procedure, OD-9/OD-12); preflight SAFE; `--step=1` rollback of each of the five `2027_06_*` Phase 2 migrations with a preflight before every step; re-apply and data-migration verification. The two `2026_12_01_*` `wallet_holds` migrations were not rolled back: reaching them needs 35 unrelated migrations rolled back first, including guest migrations. A real staging drill is still required before activation.
