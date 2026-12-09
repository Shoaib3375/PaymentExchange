# Sign-off A: governed bulk withdrawal approval, review pack and hierarchy proposal

Bulk withdrawal approve now runs through the same governed core as single approve. Each id gets its own transaction, in ascending id order, with deduplication and a per-item result contract. Alongside it, the change adds the uncommitted-edits review pack and the authorization hierarchy proposal, both docs-only. The four uncommitted edits remain uncommitted and unmodified, and their patch snapshots match the working tree.

Watch for: (1) bulk reject was also moved onto the shared reject core (refund and outbox event now happen, `approved_by` no longer written for rejects), which goes beyond the "bulk approve" decision; it is disclosed and flagged for owner confirmation, confirmed. (2) Self-approval denial under `fintech.governance.enforce` also changes single approve, and single approve with a missing wallet changes from 404 to 422; both disclosed, confirmed. (3) No batch-size cap on `withdrawal_ids` beyond existing validation, likely a latency risk only.

**Verdict**: APPROVED

## High-level view

`bulkAction` approve delegates to `approveLocked`, the same function single `approve()` now uses. It locks the withdraw_requests row, then the wallets row, and only then rechecks pending status, applies the self-approval and large-withdrawal governance gates, binds the wallet through `WithdrawalApprovalPolicy::bindWallet`, validates the amount with bccomp, and debits. Failed checks return a result code and write nothing.

The bulk wrapper opens one transaction per id, sorted ascending and deduplicated, so one failure cannot roll back or block others. The response keeps the legacy fields (`success`, `message`, `processed_count`, `errors`) and adds `results`, `counts` and `partial_failure`, returning 422 only when every item fails.

The four uncommitted edits are intact and match the stored patches byte for byte after line-ending normalisation. The review pack covers all four with full diffs, purposes, tests run, recommendations and "AWAITING OWNER REVIEW - NOT COMMITTED" commit commands. The hierarchy proposal is documentation only. The only production file changed since the base SHA is `WithdrawRequestController.php`.

<details>
<summary>Issues (4)</summary>

1. **Bulk reject scope expansion (confirmed)**: bulk reject now refunds funds debited earlier, emits `withdrawal.rejected`, and sets `rejected_by`. The decision named only approve. Get explicit owner confirmation (report decision 2) or revert that branch.
2. **Behavior changes to single approve (confirmed)**: self-approval returns 403 under enforce, and a missing wallet returns 422 instead of 404. Owner should confirm (report decisions 1 and 4).
3. **No batch-size cap (likely)**: large batches run sequentially with one transaction per item. Consider a max on `withdrawal_ids`.
4. **Test group annotation (confirmed)**: new classes use docblock `@group bulk-approval`, which PHPUnit 12 ignores, so `--group=bulk-approval` runs nothing. Switch to `#[Group]` attributes.

</details>

<details>
<summary>Details</summary>

## Shared approval core and check order

`approve()` and `bulkAction()` both call `approveLocked` inside a transaction the caller owns. The order is lock withdrawal, recheck pending (already approved returns `already_approved` with no second debit, outbox or audit row), self-approval under enforce, governance gate under enforce (APPROVED LARGE_WITHDRAWAL bound to id, user and amount), wallet lock and lookup, `Gate::bindWallet`, numeric and positive amount, bccomp against locked balance, then ledger debit, status update (activity log is the audit entry) and `withdrawal.approved` outbox event. All requested elements are present. Failed paths return before any write, so committing the per-item transaction is safe. Unexpected exceptions roll back that item and are reported via `report()`, not echoed, except `ValidationException` messages.

Governance and self-approval are inert while `fintech.governance.enforce` is off (the default), so bulk approve in the default configuration gains the ownership policy, status recheck and outbox event but not the large-withdrawal gate. The report states this under remaining risks.

## Per-item independence and response contract

Ids are cast to int, deduplicated, sorted ascending (stable lock order) and processed in separate transactions. Repeated ids yield `skipped` / `DUPLICATE_ID` entries. `NOT_FOUND`, `NOT_PENDING`, `WALLET_NOT_FOUND`, `OWNERSHIP_DENIED`, `INSUFFICIENT_FUNDS` and others are reported per item. `success` is true unless every item failed, `partial_failure` is true when some failed and some succeeded, and HTTP 422 is returned only when all failed. The legacy `errors` array is kept as strings. Tests exist for mixed batches, all-fail 422, enforce on and off, non-numeric amount, self-approval, idempotent repeat, duplicates, audit rows, id ordering and the contract.

## Concurrency evidence

`BulkWithdrawalApprovalConcurrencyTest` spawns real OS processes (`proc_open`) running `tests/Support/withdrawal_governance_worker.php`, extended with a `bulk_approve` action. It commits real data and deletes wallets, withdrawals, outbox rows, activity rows, ledger postings, journal entries, accounts, users and currencies in `tearDown`. Scenarios: two bulk requests on the same ids debit once each, bulk against single approve on one withdrawal debits once, and overlapping bulk requests that would exceed the balance never go negative. The class is excluded from the default suite. Reported counts (3 passed, 33 assertions) match the iteration re-run in `fix-signoff-a-iter.md` (13/122, 3/18, 3/32, 3/33), so the evidence is real and reproducible. The full-suite and guest-group figures come from the report's own earlier runs; I did not re-run them, per instructions.

## Uncommitted edits, review pack and hierarchy proposal

`git status` shows `EnsureUserIsAdmin.php`, `Order.php`, `docker-compose.yml` and `phpunit.xml` as ` M` (unstaged), and `git diff` for each equals its stored patch. `git diff --stat <base>..HEAD` includes none of the four. The review pack states they are unrelated, includes each complete diff, purpose, risk, tests actually run (2, 1, 17 passed, and `docker compose config` exit 0), a per-file recommendation and commit commands labelled AWAITING OWNER REVIEW - NOT COMMITTED. It candidly discloses unproven claims (Slack leak not shown in the standard run, relation failure not executed against HEAD) and a prior interrupted-DB test incident. `super_admin` is marked REJECTED/HOLD with no commit command offered as active. The hierarchy proposal contains the role inventory, route grouping (167 alias-only, 23 gated), gaps, matrix, six-stage migration, named acceptance tests, and nine open decisions. The diff shows no middleware, route, seeder or permission change.

## Scope and honesty of the report

Only one production file changed. No HoldService or reservation code was added, and a test asserts the controller has no such references. Guest, provider and quote paths are untouched. The report explicitly states the four edits are not committed, `super_admin` is rejected, and Phase 2 is not started. It also discloses unverified items, such as the +3 test delta that it says it did not confirm against executed lists, and the pint style issue it left alone in pre-existing code.

</details>

<details>
<summary>File map</summary>

- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`: shared `approveLocked` and `applyReject` cores, per-item bulkAction.
- `tests/Feature/Governance/BulkWithdrawalApprovalTest.php`: 13 feature tests.
- `tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php`: 3 parallel-process tests.
- `tests/Support/withdrawal_governance_worker.php`: adds `bulk_approve` job.
- `docs/fintech/AUTHORIZATION_HIERARCHY_PROPOSAL.md`, `docs/fintech/milestone-reports/UNCOMMITTED-EDITS-REVIEW-PACK.md`, `docs/fintech/milestone-reports/SIGNOFF-A-BULK-APPROVAL-REPORT.md`, `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md`: docs.
- `.agents/tasks/fintech-m00/signoff-a-base-sha.txt` and `uncommitted-edits/*`: base SHA and patch snapshots.

Full diff: `git diff 9a27a7986ced940d83c804ceee5a0028351834a0..HEAD`.

</details>
