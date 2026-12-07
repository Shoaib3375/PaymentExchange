# Phase 1B follow-ups report

Branch `fintechEngineeringIntegration`, local only, nothing pushed. Starting HEAD for this work: `f50e925`.

**Phase 2 has NOT been started.** There is no HoldService integration, fund reservation, withdrawal settlement or fund release. Phase 2 needs the owner's explicit written approval.

## 1. Per item

### Item 1: super_admin middleware review (left uncommitted)
- The working-tree change in `app/Http/Middleware/EnsureUserIsAdmin.php` adds `super_admin` (underscore) as a role that passes the `admin` middleware.
- I wrote `tests/Feature/Admin/EnsureUserIsAdminTest.php`. It covers admin, super_admin, ordinary users, unauthenticated users and every governance role: 17 passed, 31 assertions.
- `.agents/tasks/fintech-m00/super-admin-review.md` holds the privilege analysis and the exact commit commands.
- All three files are uncommitted and unstaged, pending owner approval.

### Item 2: centralized wallet-ownership policy
- Commit `84e21df` adds `App\Policies\WithdrawalApprovalPolicy::bindWallet`, registered in `AppServiceProvider` with `Gate::policy`. `WithdrawRequestController::approve()` calls it under the lock. A denial returns 403 and writes nothing.
- The policy compares four sources against the withdrawal's `user_id` and `currency_id`:
  - the locked wallet's user and currency;
  - the matched governance approval's payload `user_id`;
  - any `wallet_transactions` rows already linked to this withdrawal, which must be on the same wallet.
- **Regression found and fixed in this step (commit `e059ea7`).** The policy's actor parameter was a non-nullable `User`. With a non-nullable actor, Laravel's Gate denies without calling the policy whenever no user is resolved. `HotfixGroupCTest` calls the controller with a bare `Request`, so 3 H7 tests got 403 on approve. I made the actor nullable. The policy never used the actor, and the old inline check did not depend on it either. Every ownership condition is unchanged. In production the routes are behind `auth:sanctum` and `admin`, so this does not widen access.
- Files: `app/Policies/WithdrawalApprovalPolicy.php`, `app/Providers/AppServiceProvider.php`, `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`, `tests/Feature/Governance/WithdrawalApprovalPolicyTest.php`.

### Item 3: six explicit medium case types
- Commit `d682716` adds `tests/Unit/Reconciliation/SeverityMediumCaseTypesCharacterizationTest.php` and `.agents/tasks/fintech-m00/severity-medium-review-checklist.md`.
- The test pins MISSING_INTERNAL, MISSING_EXTERNAL, AMOUNT_MISMATCH, STATUS_MISMATCH, UNMATCHED_DEPOSIT and FEE_DISCREPANCY at `medium`. It also pins the 1,000 and 10,000 USD bumps and the unnormalizable-amount floor. No config value changed.

### Item 4: OpenAPI
- Commit `7e20e99` adds `docs/fintech/openapi/admin-reconciliation-v1.yaml` and `AdminReconciliationOpenApiContractTest`, plus doc links. It is docs only and changes no behavior.

### Item 5: ExchangeRequestIndexTest
- Commit `620ce4d` adds `scripts/capture-test-output.ps1` and 10 captured runs. The test passed in all 10 (5 passed each). It also passed in both full runs below.

### Item 6: untracked files
- Commit `d34e4f8` adds `.agents/tasks/fintech-m00/untracked-classification.md`, which classifies every untracked path and proposes `.gitignore` rules (not applied).
- No `review-*.md` or `review-*.json` file is cited as evidence by any committed doc. The only mentions say those files did not exist. So no review file was committed. The commit message is the one requested; the commit body says this.

### Formatting
- Commit `04c8270` applies `pint` to the two item 2 and item 4 tests that failed `pint --test`.
- `pint` was also applied to the two new item 1 and item 3 tests. The item 3 result is committed. The item 1 test is still uncommitted.
- PHPStan is not configured in this project, so no static analysis was run.

## 2. Tests (all executed in this step, in `payment-exchange-app`, sequentially)

| Run | Result |
|---|---|
| Full suite, run 1 (before the fix) | 43 failed, 6 skipped, 1273 passed |
| Failing classes re-run in isolation | 3 failed, 160 passed. The 3 are the H7 tests above; the other 40 passed |
| `HotfixGroupCTest` + `WithdrawalApprovalPolicyTest` after fix | 25 passed (98 assertions) |
| `EnsureUserIsAdminTest` | 17 passed (31) |
| `tests/Unit/Reconciliation` | 20 passed (106) |
| `tests/Feature/Governance` | 78 passed (346) |
| `AdminReconciliationOpenApiContractTest` | 7 passed (39) |
| `ExchangeRequestIndexTest` | 5 passed (20) |
| `Ledger/Concurrency/ConcurrencyTest` | 3 passed (18) |
| `Ledger/Concurrency/WithdrawalApprovalConcurrencyTest` | 3 passed (32) |
| **Full suite, run 2 (final)** | **1316 passed, 6 skipped, 0 failed (10540 assertions), exit 0** |

- **Baseline:** 1281 passed, 6 skipped, 0 failed. The extra 35 are the new tests: 17 + 3 + 8 + 7.
- **Run 1, the other 40 failures:** `relation "users" does not exist`, unique violations and deadlocks, all on `paymentexchange_test`, during roughly 20:29 to 20:33 UTC. They passed in isolation and in run 2. I believe something else touched the shared test database during that window, but I did not identify the process.
- **Outputs (not committed):** `.agents/tasks/fintech-m00/full-suite-followups.txt` (run 1) and `full-suite-followups-run2.txt` (run 2).

## 3. Migrations
None were added or changed in this step, so there is no new rollback path.

## 4. Security implications
- **Ownership policy:** this is stricter than before. The old check compared the wallet against the same values it was looked up by, so it could never fail. The policy adds payload-user and ledger-history checks. The nullable-actor fix does not loosen it: the actor was never an input, and authentication is enforced by route middleware.
- **super_admin, uncommitted:** if approved, a `super_admin` user with `is_admin=false` reaches 185 `api/v1/admin/*` routes. About 180 of those are gated only by the `admin` alias. Governance roles still get 403.
- **Unchanged follow-ups:** `bulkAction` approve still skips both the governance gate and the ownership policy.

## 5. Git state
- **Commits since `f50e925`:**
  - `84e21df`: ownership policy
  - `7e20e99`: OpenAPI spec
  - `620ce4d`: flake capture
  - `e059ea7`: policy fix
  - `04c8270`: pint
  - `d682716`: medium pinning
  - `d34e4f8`: classification
  - this report and the roadmap status block are committed after these.
- **Checked with `git diff --name-only f50e925..HEAD`:** no Guest Exchange file, no `ExchangeRequestController`, no provider integration, no HoldService reference and no `EnsureUserIsAdmin.php`. `AppServiceProvider.php` is the Laravel service provider, not a provider integration, and its only change is the `Gate::policy` line.
- **Left uncommitted and unstaged on purpose:**
  - ` M app/Http/Middleware/EnsureUserIsAdmin.php`
  - `?? tests/Feature/Admin/EnsureUserIsAdminTest.php`
  - `?? .agents/tasks/fintech-m00/super-admin-review.md`
  - the review files, the user-dashboard files, `untracked-raw.txt` and the two full-suite logs
- No `.gitignore` change. Nothing is staged.

## 6. Remaining risks
- `bulkAction` approve has no governance gate and no ownership check.
- The full suite can fail when something else uses `paymentexchange_test` at the same time. Run it with no other test process against that database.
- Four of the six medium case types are reserved: nothing creates them yet.
- The `super_admin` change opens about 180 admin routes that are gated by role alone.

## 7. Owner decisions needed
1. Approve or reject the `super_admin` change. If approved, commit it on its own using the commands in `super-admin-review.md`.
2. Whether `bulkAction` approve should use the governance gate and the ownership policy. This changes behavior.
3. Review the six medium case types, using the checklist.
4. Whether to track or ignore the review files. Proposed `.gitignore` rules are in the classification doc.
5. Phase 2 approval. Phase 2 has not been started.
