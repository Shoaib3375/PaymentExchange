# Phase 2B-3 step 3 (followups-and-gates): recorded runs

Every run file starts with the UTC start time, git HEAD, container image id and `php -v`. All runs used image `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf` (PHP 8.4.28), which was built from the working-tree `Dockerfile` with the uncommitted owner change. The suites ran strictly one at a time, and every suite ran on the final step-3 code. Release-candidate evidence must be regenerated from a single committed image on staging or CI.

| File | What | Result |
|---|---|---|
| `step3-new-groups.txt` | groups `phase2b3-followups`, `phase2b3-gates`, `phase2b3-audit`, `phase2b3-governance` | 91 passed (655 assertions) |
| `step3-new-groups-attempt1-2-failed-test-bug.txt` | same, first attempt | 2 failed, 89 passed: a test bug in my new test (`expectsOutputToContain` matched once per line); fixed in the test, no production change |
| `step3-phase2-groups.txt` | groups `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` | 234 passed (2308 assertions) |
| `step3-governance-audit-hotfix-fintech-admin-unit-dirs.txt` | `tests/Feature/{Governance,Audit,Hotfix,Fintech,Admin}` and `tests/Unit` | 898 passed (5906 assertions) |
| `step3-concurrency-dir.txt` | `tests/Feature/Ledger/Concurrency` by path (real parallel processes, crash tests) | 51 passed (1053 assertions) |
| `step3-guest-groups.txt` | `guest-exchange-regression`, `guest-reconciliation`, `guest-manual-review-ops` | 182 passed, 1 skipped (1870 assertions) |
| `step3-pint-new-files.txt` | `pint --test` on the new PHP files and the touched files that were pint-clean at HEAD | PASS (10 files). Pint was applied only to new files (`ActivationGatesTest.php`, `drill.php`). The other touched files (`HoldService.php`, both `WalletController.php`, `WithdrawRequestController.php`, `WalletWithdrawalController.php`, `config/fintech.php`) already failed pint at HEAD and were not reformatted. |
| `step3-pint-new-files-before-fix.txt` | first pint run | 1 issue in the new `drill.php`, fixed |
| `step3-monitoring-validation.txt` | JSON/YAML parse of the dashboard and alert rules | parsed; 14 panels, all Loki; 7 rules. Not verified live: Grafana is not running (localhost:3001 refused) |
| `canary-candidates-dev.txt` | read-only canary query on the dev DB | 0 rows (the dev DB has 0 wallets) |
| `drill-emergency-stop.txt` | D.3 staging-equivalent drill | as described in `drill-summary.md` |
| `drill-emergency-stop-INVALID-partial.txt` | interrupted first attempt | not evidence |
| `drill-rollback-staging-equivalent.txt`, `drill-rollback-schema-compare.txt` | D.4 staging-equivalent drill | as described in `drill-summary.md` |
| `drill-test-db-restores.txt` | test DB restores from the pre-drill dump | restored after each drill |

Not run in this step: the full backend suite (left to step 4 per the brief), and an audit-on (`FINTECH_AUDIT_ENABLED=true`) run of the new groups. The `phase2b3-gates` tests that need audit set it through `config()`, and the drills ran with audit on. PHPStan is not configured.
