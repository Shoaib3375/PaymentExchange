# Sign-off A fix iteration 1

`review-signoff-a.json` does not exist, so this was iteration 1 (integration verification).

## Checks
- HEAD chain: bccde1a (report) -> 6da5fb6 (tests) -> 1ecf4c1 (controller). Base sha 9a27a79.
- Four edits (`EnsureUserIsAdmin.php`, `Order.php`, `docker-compose.yml`, `phpunit.xml`) are still uncommitted (` M`, nothing staged). Their `git diff` output matches each patch in `uncommitted-edits/` (compared with trailing whitespace normalized). Nothing changed.
- Untracked test files are unchanged and unstaged (`EnsureUserIsAdminTest.php`, `OrderBlockchainDepositsRelationTest.php`, `ReviewPackLogNotSentToSlackTest.php`).
- Tests run sequentially in `payment-exchange-app` (output in `signoff-a-iter-*.txt`):

| Test file | Result in this run | Report says |
|---|---|---|
| Governance/BulkWithdrawalApprovalTest | 13 passed, 122 assertions | 13 / 122 |
| Ledger/Concurrency/ConcurrencyTest | 3 passed, 18 assertions | 3 / 18 |
| Ledger/Concurrency/WithdrawalApprovalConcurrencyTest | 3 passed, 32 assertions | 3 / 32 |
| Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest | 3 passed, 33 assertions | 3 / 33 |

## Result
No discrepancies. No code or report edits made, no commits. Full suite and guest groups were not re-run in this iteration; the report figures for those come from its own earlier run.
