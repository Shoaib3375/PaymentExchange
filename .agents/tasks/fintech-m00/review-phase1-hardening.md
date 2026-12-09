# Phase 1 wallet hardening: maker-checker, index, Spatie events, gate tests, severity, reconciliation model, custody network

Seven hardening items on `fintechEngineeringIntegration` (`7f1fe2c`..`df0cceb`, plus report commit `6f701b0`), reviewed against base `ae55132`. Each item is implemented as the brief asked, with tests that pin the behavior. The one non-trivial finding is a real gap in the withdrawal governance gate that the coder fixed minimally and reported first in its report. No financial flow, HoldService, Guest Exchange, `.env.docker` or agio-investigation change was found.

Watch for: (1) gate fix still accepts reference-only approval payloads, so binding is optional until the owner decides (confirmed, report discloses it); (2) `escalate()` actor check only runs when `actorId` is passed (confirmed, only caller passes it); (3) commit `354b8da` (user dashboard fix, frontend plus a one-filter `ExchangeRequestController::index` change) sits inside `ae55132..HEAD` but is not Phase 1, and the report's "25 files" count does not match the 40 files in that range (confirmed).

**Verdict**: APPROVED

## High-level view

Maker-checker is now enforced in the service for approve, reject and escalate with the same `DomainException` text, and the admin controller maps it to 422 for all three. The DB CHECK stays as a backstop. The only migration is an idempotent `(status, expires_at)` index with a `down()` that drops just that index.

Enabling Spatie events surfaced two listener bugs (double registration, ids stored instead of names). Both were fixed, and e2e tests go through the real Spatie API. The listener is now registered only by auto-discovery.

Writing the negative tests for the large-withdrawal gate exposed that a right reference with a wrong withdrawal id, user or amount passed the gate. The fix adds binding checks on fields present in the payload and moves the threshold check to `bccomp`. All of it is behind `fintech.governance.enforce`, which defaults to off.

Matcher severity comes from `SeverityClassifier` and config, using BCMath on strings and lowercase values. The critical outbox path is reachable and tested. Default floors change results for WALLET_BALANCE and LEDGER_INTEGRITY runs, and the report says so. The duplicate `ReconciliationCase` is now a deprecated subclass of the canonical model with no data or schema change. Custody network is derived read-only and falls back to null for ambiguous multi-network assets.

<details>
<summary>Issues (5)</summary>

1. **Optional gate binding fields** (confirmed, non-blocking) — reference-only `LARGE_WITHDRAWAL` payloads still pass the gate. Require `withdrawal_id`, `user_id` and `amount` at submission before turning `fintech.governance.enforce` on.
2. **Optional escalate actor** (confirmed, non-blocking) — `escalate()` skips the maker-as-actor check when `actorId` is null. Make it required once no other caller can exist, or keep the controller as the only entry point.
3. **Unrelated commit in range / inaccurate file count** (confirmed, non-blocking) — `354b8da` (frontend plus `ExchangeRequestController::index` status filter, read-only) is in `ae55132..HEAD`. The report's "25 files" and its "full suite at `df0cceb`" do not cover it. Correct the report's range, or confirm that commit's own report and tests are the verification for it.
4. **Listener depends on event auto-discovery** (likely, non-blocking) — `PermissionChangeListener` is no longer registered explicitly. If discovery is ever disabled, history silently stops. The e2e tests would catch this in CI. Keep them.
5. **No static analysis, new Pint debt** (confirmed, non-blocking) — no PHPStan is configured, and 8 of the 9 new PHP files fail Pint style. Run Pint on new files in a separate formatting commit.

</details>

<details>
<summary>Details</summary>

## Maker-checker on reject and escalate

`reject()` throws `DomainException('Checker cannot be the same as the maker.')`, the same message `approve()` uses. `escalate()` takes an optional `?int $actorId`, throws the same exception when the actor is the maker, and always refuses an escalatee equal to the maker. `ApprovalRequestController` wraps all three calls and returns 422 with `{message}`. `approve()` had no mapping before and returned 500, so adding it there is a small scope extension that the notes call out. Unit tests cover self-reject, self-escalate and escalate-to-maker, and assert the request stays PENDING with `escalated_to_id` null. One feature test covers the 422 mapping.

The weak point is the optional `actorId` default. It was chosen for backward compatibility. The controller is the only caller, so there is no gap today, but a future caller that omits it silently skips the actor check.

## Withdrawal governance gate

The gate previously matched only `payload->withdrawal_reference`. Per the notes, the old controller returned 200 and debited the wallet when the reference matched but the id, user or amount did not. The notes record this by running the new test against the reverted controller (1 failed, 7 passed). The fix is a private `approvalMatchesWithdrawal()` that rejects a candidate when `withdrawal_id`, `user_id` or `amount` is present in its payload and differs. Amount comparison is `bccomp(..., 8)` and non-numeric amounts fail. The threshold test moved from PHP `>` to `bccomp`. The change sits entirely inside the `enforce` branch, so the default path is untouched. The report puts this finding first. Tests cover cases (a) to (e): no request, wrong reference, wrong id/user/amount/non-numeric amount, PENDING/REJECTED/EXPIRED, fully bound and reference-only approvals, enforce off, and below threshold. Wrong-case tests assert balance and status are unchanged.

The remaining exposure is that a payload without binding fields still satisfies the gate, so a maker can submit an approval request carrying only a reference. The report discloses this as an owner decision.

## Index migration

`2027_01_21_000001_...` runs `CREATE INDEX IF NOT EXISTS approval_requests_status_expires_at_index ON approval_requests (status, expires_at)`. `down()` runs `DROP INDEX IF EXISTS` on the same name. It is the only file under `database/` in the range. A test asserts the index through `pg_indexes`, that `down` removes exactly one index, and that running up or down twice is safe.

## Spatie events and PermissionChangeListener

`events_enabled` reads `PERMISSION_EVENTS_ENABLED` with a default of true. The listener's type-hints (`RoleAttachedEvent`, `RoleDetachedEvent`, `PermissionAttachedEvent`, `PermissionDetachedEvent`) match what the installed Spatie package dispatches, per the notes. The explicit `Event::listen` calls were removed after `event:list` showed each handler twice, and ids are resolved to names with a fallback to the raw value. Tests use the real `assignRole`/`givePermissionTo`/`revokePermissionTo`/`removeRole` calls, assert `changed_by` is the authenticated actor or null, and assert that two more `GovernanceSeeder` runs write zero rows. The `InvestigationEndpointsTest` setUp change only deletes unrelated `permission_changes` rows. Endpoint code is unchanged. Registration now depends on auto-discovery (see Issues).

## SeverityClassifier and matcher severity

`SeverityClassifier` takes the highest of the case-type rule, the run-type floor and the amount threshold. Thresholds are decimal strings compared with `bccomp` at scale 8 on the absolute value, and invalid config falls back to `medium`. Values are lowercase, matching the schema CHECK. Run types are uppercase in both config and the `run()` callers (`WALLET_BALANCE`, `LEDGER_INTEGRITY`), so the floors apply. `run()` now stores `asset_code` and `difference_amount` on columns that already existed, and the critical check compares to `ReconciliationCase::SEVERITY_CRITICAL`. A test drives a matcher run to `critical` and asserts one `reconciliation.case.critical` outbox row and no wallet change. No auto-correction was added.

The default behavior does change. WALLET_BALANCE and LEDGER_INTEGRITY runs now yield `high`, and for one-sided cases (MISSING_INTERNAL) the whole record amount counts as the difference, so any one-sided record of 1000 or more becomes high. Both are config values and the report says the owner should confirm them. Several config keys are lowercase case-type names (`wallet_ledger_drift`, etc.) that the matcher path does not use.

## Single ReconciliationCase

`App\Models\Fintech\ReconciliationCase` now extends the canonical `App\Models\ReconciliationCase`, marked `@deprecated`. It inherits the lowercase constants and keeps its `TYPE_*` constants and helpers. The notes record 0 rows in both databases and no migration. The unfixed side finding (four status transitions return 500 because of the status CHECK) is documented and was left for an owner decision, which is the correct call because fixing it changes visible behavior.

## Custody network derivation

`custodyNetwork()` reads `asset_networks` joined to `networks` in one batched query. It matches the account `purpose` (optionally `custody_`-prefixed) to a network identifier or code, then falls back to the single registered network, then null. Balances are never split. The `asset_code`, `network` and `total` keys are unchanged, and a test covers USDT on two networks as two separate rows. Multi-network assets with untagged accounts show null.

## Report accuracy

Test arithmetic is consistent with the notes: baseline 1032 (verified in `m11-full-suite.txt`, line 1266), +22 in fix-a gives 1054, +20 in fix-b gives 1074. The per-class test counts add up (3+7+5+5 and 5+1+3+5+8). The notes carry tables of results and no raw log for the Phase 1 runs, so the 1074 figure rests on the coder's transcription. It is not contradicted anywhere, and the discarded 26-failure run is disclosed. The report's file range label (`ae55132..HEAD`, 25 files) is wrong because `354b8da` is inside it (see Issues). The `git diff` range for Phase 1 commits alone is consistent with the report's file list.

</details>

<details>
<summary>File map</summary>

Phase 1 app changes: `ApprovalRequestService`, `Admin/ApprovalRequestController`, `Api/Admin/WithdrawRequestController` (gate), `PermissionChangeListener`, `AuditServiceProvider`, `config/permission.php`, `config/fintech.php`, `SeverityClassifier` (new), `ReconciliationService`, `Fintech/ReconciliationCase`, `Admin/FinanceDashboardController`. Migration: the item-2 index only. Tests: seven new classes plus additions to `ApprovalRequestApiTest` and `MakerCheckerServiceTest`, and the `InvestigationEndpointsTest` setUp. Docs: Phase 1 report, roadmap, working notes. Out of scope but in range: `354b8da` (frontend, `ExchangeRequestController::index`, `ExchangeRequestIndexTest`). Full diff: `git diff ae55132 HEAD`.

</details>
