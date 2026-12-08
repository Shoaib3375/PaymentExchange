# Sign-off A: bulk withdrawal approval report

Branch: `fintechEngineeringIntegration` (not pushed). Starting HEAD: `9a27a79` (recorded in `.agents/tasks/fintech-m00/signoff-a-base-sha.txt`).
Commits in this sign-off: `88c930e` (review pack and hierarchy proposal), `1ecf4c1` (controller), `6da5fb6` (tests), plus the commit that adds this report and the roadmap status.

## Explicit status statements

- The four uncommitted edits (`app/Http/Middleware/EnsureUserIsAdmin.php`, `app/Models/Order.php`, `phpunit.xml`, `docker-compose.yml`) are **NOT committed**, not staged, and were not modified in this step. They are still in the working tree for owner review.
- The `super_admin` change to `EnsureUserIsAdmin.php` is **rejected and still uncommitted**. It stays isolated until the authorization hierarchy and dedicated tests are accepted.
- No HoldService, fund reservation, withdrawal settlement or fund release code was added. A test (`controller has no hold or reservation references`) asserts this for the controller.
- **Phase 2 is NOT started and NOT approved.**
- Guest Exchange, provider, quote and exchange code was not touched.

## Part 1 to 3 summary

- **Part 1, uncommitted edits review pack** (`UNCOMMITTED-EDITS-REVIEW-PACK.md`): the four edits are unrelated to each other. Recommendations: `EnsureUserIsAdmin.php` reject/hold (owner already rejected); `Order.php`, `phpunit.xml` and `docker-compose.yml` each commit separately after owner approval. Patch copies of all four are stored under `.agents/tasks/fintech-m00/uncommitted-edits/`.
- **Part 2, authorization hierarchy** (`AUTHORIZATION_HIERARCHY_PROPOSAL.md`): proposal only. It inventories roles, shows that 167 admin routes are guarded by the `admin` alias alone and 23 also by `can:` gates, and proposes a staged, backward-compatible migration. It lists nine open owner decisions (see below).
- **Part 3, bulk approval hardening** (this report): `WithdrawRequestController::bulkAction` approve now uses the same governed approval core as the single `approve()` endpoint.

## Per-item behavior of bulk approve

Each id is processed in ascending id order in its own DB transaction. No lock is held across items and one item's failure never affects another.

| Condition | Item status | Code | Writes |
|---|---|---|---|
| Id does not exist | failed | NOT_FOUND | none |
| Already approved (repeat or concurrent) | already_approved | ALREADY_APPROVED | none (no second debit, outbox event or audit) |
| Status not pending | failed | NOT_PENDING | none |
| Enforce on, actor is the withdrawal's own user | failed | SELF_APPROVAL_DENIED | none |
| Enforce on, amount above threshold, no APPROVED LARGE_WITHDRAWAL request bound to id, user and amount | failed | GOVERNANCE_DENIED | none |
| Wallet missing | failed | WALLET_NOT_FOUND | none |
| Ownership policy `bindWallet` denies | failed | OWNERSHIP_DENIED | none |
| Amount not numeric or not above zero | failed | INVALID_AMOUNT | none |
| Amount above locked wallet balance | failed | INSUFFICIENT_FUNDS | none |
| Unexpected exception | failed | ITEM_ERROR | item transaction rolled back, exception reported |
| Same id repeated in the request | skipped | DUPLICATE_ID | none (first occurrence is processed once) |
| All checks pass | approved | APPROVED | ledger debit, status update (activity log), `withdrawal.approved` outbox event |

Lock order: withdraw_requests row, then wallets row. The status re-check, governance gate, self-approval check, ownership policy and amount check all run after the locks.

## Response contract, before and after

Before: one outer transaction. If any id was missing or not pending, the whole request failed with a 422 before any work. Otherwise 200 with `success`, `message`, `processed_count` and `errors` (strings). The old bulk approve skipped governance, ownership policy and the outbox event, and recorded `approved_by` / `approved_at` for rejects.

After (legacy fields kept, new fields added):

```
{
  "success": bool,            // true unless every item failed
  "message": "Successfully approved N withdrawals",
  "processed_count": N,       // freshly approved + freshly rejected
  "errors": ["Withdrawal <ref>: <message>", ...],
  "results": [{"id": 1, "status": "approved|already_approved|rejected|failed|skipped", "code": "...", "message": "..."}],
  "counts": {"requested","approved","already_approved","rejected","failed","skipped"},
  "partial_failure": bool     // some failed and some succeeded
}
```

HTTP status: 200 when at least one item succeeded or nothing failed; 422 when every item failed (the body still contains `results`).

## Behavior deltas (review these)

1. **Partial success replaces all-or-nothing validation.** A non-pending or missing id no longer blocks the batch. It is reported per item.
2. **Self-approval under enforce.** With `fintech.governance.enforce` on, an admin cannot approve a withdrawal whose `user_id` is their own. This applies to bulk **and to single approve** (403 `SELF_APPROVAL_DENIED`). It is a new restriction; with enforce off (the default) behavior is unchanged.
3. **Governance gate and ownership policy now apply to bulk.** Previously bulk bypassed both. Under enforce, large withdrawals need a bound APPROVED maker-checker request.
4. **Outbox event now emitted for bulk approve** (`withdrawal.approved`). Previously bulk approve emitted none.
5. **Single approve: missing wallet** now returns 422 (validation error) instead of a 404 from `firstOrFail`. This is a side effect of the shared core.
6. **Bulk reject was also moved onto the shared reject core** (same as single reject): refund when funds were debited, `rejected_by` / `rejected_at`, `withdrawal.rejected` outbox event. Previously bulk reject set `approved_by` / `approved_at` and did not refund or emit an event. This goes beyond the "approve" wording of the decision, so it needs owner confirmation (see decisions).
7. **Ordering and de-duplication:** ids are sorted ascending (stable lock order) and duplicates are ignored, so the same request cannot debit twice.
8. **Single approve** keeps its response shapes (200, 403 messages, 422 fields) apart from delta 2 and 5.

## Tests executed in this run

All run inside `payment-exchange-app`, one command at a time.

| Run | Result |
|---|---|
| `tests/Feature/Governance/BulkWithdrawalApprovalTest.php` (new, 13 tests) | 13 passed, 122 assertions |
| `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` | 3 passed, 18 assertions |
| `tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php` | 3 passed, 32 assertions |
| `tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php` (new, 3 tests) | 3 passed, 33 assertions |
| `tests/Feature/Governance` (whole directory, includes the 13 new) | 91 passed, 471 assertions |
| `tests/Feature/Hotfix` | 44 passed, 1331 assertions |
| `--group=guest-exchange-regression` | 89 passed, 1 skipped, 736 assertions |
| `--group=guest-reconciliation` | 44 passed, 180 assertions |
| **Full backend suite (`php artisan test`, run once)** | **1467 passed, 6 skipped, 0 failed, 12465 assertions** (1210 s) |

Notes on counts:

- `--group=bulk-approval` finds **no tests** (exit 1, "No tests found"). The new test classes use docblock `@group bulk-approval`, and PHPUnit 12.5 ignores docblock annotations (the guest tests use `#[Group(...)]` attributes). The pre-existing `ConcurrencyTest` has the same limitation. I ran the new tests by path instead. Switching to `#[Group]` attributes is a small follow-up I did not make.
- The default suite excludes `tests/Feature/Ledger/Concurrency` (see `phpunit.xml`), so the 9 concurrency tests above are not in the full-suite count.
- Baseline was 1451 passed, 6 skipped, 0 failed, 12335 assertions. This run is +16 passed and +130 assertions, 0 failures, same 6 skips. 13 of the 16 are the new bulk tests. The other 3 are consistent with the two untracked unit test files (2 + 1 tests) in the working tree, but I did not diff the executed test lists to confirm.
- The guest group counts are identical to the earlier runs of the same groups (guest tests unchanged and passing).
- The full run included the four uncommitted edits, since they are in the working tree.

Static checks:

- `pint --test` on the three new/changed test files passes. It reports one style issue in `WithdrawRequestController.php` (trailing comma and chained-call indentation in the existing `index()` method, code that predates this work). I did not apply pint to that existing file, per instructions. Pint was not applied anywhere.
- PHPStan is not configured in this repository (no config and no binary in `vendor/bin`), so no static analysis was run.

## Scope check against the starting HEAD

`git diff --name-only 9a27a79 HEAD` (before this report):

Production: `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` (only production file).
Tests: `tests/Feature/Governance/BulkWithdrawalApprovalTest.php`, `tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php`, `tests/Support/withdrawal_governance_worker.php`.
Docs/other: `docs/fintech/AUTHORIZATION_HIERARCHY_PROPOSAL.md`, `docs/fintech/milestone-reports/UNCOMMITTED-EDITS-REVIEW-PACK.md`, `.agents/tasks/fintech-m00/signoff-a-base-sha.txt`, and five files under `.agents/tasks/fintech-m00/uncommitted-edits/` (patch snapshots and a route-gating summary).

No guest, provider, quote, HoldService, `Order.php`, `phpunit.xml`, `docker-compose.yml` or `EnsureUserIsAdmin.php` path was committed. The path filter matched only the `.patch` snapshot files, which are copies of the diffs kept for review, not the protected files themselves. `git status` shows the four edits still modified and unstaged.

## Security implications

- Positive: bulk approve can no longer bypass the large-withdrawal governance gate or the wallet-ownership policy. Debits are idempotent and happen once per withdrawal under row locks (verified by the concurrency tests, including bulk versus single and overlapping bulk requests that would exceed the balance).
- Each approved item produces an audit/activity entry and an outbox event. Failed items write nothing.
- Self-approval is blocked only under enforce.
- Per-item errors return fixed messages; unexpected exceptions are reported to logs, not echoed to the client (ValidationException messages excepted).

## Remaining risks

- **Approval is admin-only.** The route is behind the `admin` alias, which includes every `is_admin` user. There is no per-permission gate for withdrawal approval. See the hierarchy proposal.
- **Enforce flag is off by default.** Until `fintech.governance.enforce` is turned on, bulk approve has no large-withdrawal gate and no self-approval block. Only the ownership policy, status re-check and balance check apply.
- **Bulk reject path** now refunds and emits events (delta 6). It has one regression test; a wider review has not been done. A completed withdrawal returns NOT_REJECTABLE.
- Large batches run sequentially with one transaction each, so a very large request can be slow. No batch size limit was added by this step beyond existing request validation.
- The `@group` annotation issue means a `--group` selector will not pick up the new tests.

## Owner decisions needed

1. Confirm the self-approval block under enforce, including for single approve (delta 2).
2. Confirm that bulk reject should use the shared reject core with refund and outbox event (delta 6), or restore the old bulk reject behavior.
3. Confirm partial-success semantics and the 422-only-when-all-fail rule (delta 1).
4. Confirm the single-approve 422 for a missing wallet (delta 5).
5. Decide whether to turn on `fintech.governance.enforce` and when.
6. Decide on the four uncommitted edits: `Order.php`, `phpunit.xml`, `docker-compose.yml` (each recommended to commit separately once approved) and `EnsureUserIsAdmin.php` (rejected; reconsider after the hierarchy and its dedicated tests).
7. The nine open decisions in `AUTHORIZATION_HIERARCHY_PROPOSAL.md` section 7.
8. Whether to switch the new tests to `#[Group]` attributes and add a bulk batch-size limit.
9. Phase 2: not approved. Written approval is required before any HoldService, reservation, settlement or release work.
