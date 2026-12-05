
## Decision 1 + Decision 4 test results

Commits: 3eb06d2 (fix(governance): D1), 2454706 (test(governance): D4 tests + docs).

| Run (docker exec payment-exchange-app php artisan test ...) | Result |
|---|---|
| tests/Feature/Governance/LargeWithdrawalApprovalSubmitTest.php (new) | 11 passed (43 assertions) |
| tests/Feature/Governance/PermissionChangeListenerTest.php | 7 passed (22 assertions) |
| tests/Feature/Governance + tests/Unit/Governance + tests/Unit/LedgerFlagsGovernanceTest.php + tests/Feature/Admin (after both commits) | 108 passed (433 assertions), 0 failed |
| tests/Feature/Investigation | 81 passed (2665 assertions), 0 failed |

Notes:
- `php artisan event:list --event=Spatie` shows PermissionChangeListener once per event; RoleChangeAuditListener additionally listens on the two role events (the test counts only PermissionChangeListener).
- One transient run failed with SQLSTATE 42P01 (drop table "cache" does not exist) across the board, an artefact of the shared test DB being reset while another run overlapped; a clean sequential rerun passed.
- Static analysis (phpstan) and the full regression suite were not run in this step; php -l is clean on changed service.
