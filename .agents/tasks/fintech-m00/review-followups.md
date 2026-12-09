# Review: Phase 1B follow-ups (f50e925..e56d7b4)

Ownership policy, OpenAPI spec, medium-severity pinning, flake evidence and untracked classification, with the super_admin change held back.

Watch for: two untracked full-suite output files are cited by the report but not listed in untracked-classification.md (possible, minor). The policy's wallet lookup still keys on the withdrawal's own user/currency, so independence comes from the payload-user and ledger-history checks (confirmed, acceptable).

**Verdict**: APPROVED

## High-level view
The super_admin middleware change and its test are still unstaged and uncommitted, and the review file documents privileges and the owner commit commands. Ownership now goes through WithdrawalApprovalPolicy::bindWallet, called inside the lock in approve(). A mismatch returns 403 before any write. The commits touch no Guest Exchange, provider or HoldService files and add no Phase 2 work. config/fintech.php is unchanged. The OpenAPI spec, contract test, ten flake runs and the report's suite counts line up with the saved files.

<details>
<summary>Issues (1)</summary>

1. **Unclassified evidence files** (possible, non-blocking) — full-suite-followups.txt and full-suite-followups-run2.txt are untracked and not in untracked-classification.md. Add them to the classification (likely "ignore/local evidence").

</details>

<details>
<summary>Details</summary>

### Uncommitted super_admin change
git status shows only `M EnsureUserIsAdmin.php` and untracked EnsureUserIsAdminTest.php. Nothing is staged, and no commit in the range touches either path. super-admin-review.md records the diff, the 185-route exposure, and the `git add` / `git commit` commands for the owner.

### Ownership policy
The policy compares the withdrawal's user and currency with the locked wallet row, the matched governance payload user_id, and any wallet_transactions rows already linked to the withdrawal. approve() calls it after lockForUpdate and returns `ownership_denied` (403) with no writes. The lock, pending recheck and idempotent already_approved branches are unchanged, because the diff touches only the ownership block. The nullable actor fix (e059ea7) does not change any ownership condition, and the routes sit behind auth:sanctum and admin. Tests: six policy cases plus a controller 403 test that asserts no debit and no status change, and a controller happy path. Concurrency and H7 tests were re-run according to the report (3 + 3 passed; full suite 1316 passed).

### Medium case types
config/fintech.php has no diff in the range. The characterization test pins the six types. The checklist has all six sections with notes on which types the code actually produces.

### OpenAPI
The spec covers the nine statuses, the transition map with self-edges, the 200 `{unchanged:true}` idempotent body, 422, the severity enum, severity_normalization (asset_threshold, usd_equivalent, unnormalized), the sanctum bearer scheme and the permissions. Seven contract tests check it against real responses. RECONCILIATION.md and the roadmap link to it.

### Flake evidence
run-01..run-10 each end in EXIT_CODE: 0 with "5 passed (20 assertions)". The summary says 10/10 passed, does not claim the cause is proven, and the helper script is present.

### Counts
The full-suite files confirm run 1 (43 failed, 6 skipped, 1273 passed) and run 2 (1316 passed, 6 skipped, 10540 assertions). These match the report.

### Scope
Changed paths are limited to the policy, controller, provider registration, tests, docs, scripts and evidence. No Guest Exchange, provider or HoldService paths are touched. No review-*.md or review-*.json files were committed.

</details>

<details>
<summary>File map</summary>

Policy, controller and AppServiceProvider (ownership); three test files; openapi yaml; capture script; flake runs and summary; checklist; classification; report and roadmap docs. Diff: `git diff f50e925..HEAD`.

</details>
