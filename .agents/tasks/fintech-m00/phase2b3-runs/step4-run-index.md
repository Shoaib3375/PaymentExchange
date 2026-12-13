# Phase 2B-3 step 4 (final-verify-report): recorded runs

Every run file starts with the UTC start time, git HEAD, container image id and `php -v`, and ends with the exit code and finish time (helper `run.ps1`, scripts in `step4-scripts/`). All runs used image `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf` (PHP 8.4.28), built from the working-tree `Dockerfile` with the uncommitted owner change. The runs were strictly sequential: one `docker exec` at a time. Before the first run, the test DB had no other session (`pg_stat_activity`). The app container was not restarted during the step. Release-candidate evidence must be regenerated from a single committed image on staging or CI.

HEAD was `4685698` for the runs up to and including `step4-guest-groups.txt`. The owner commits `fe081a7` (frontend) and `03e905c` (`docker-compose.yml`) landed at 13:36Z, and the later runs record HEAD `03e905c`. Neither commit changes PHP code.

| File | What | Result |
|---|---|---|
| `step4-new-groups.txt` | groups `phase2b3-audit`, `phase2b3-governance`, `phase2b3-followups`, `phase2b3-gates` | 91 passed (655 assertions) |
| `step4-audit-on-groups.txt` | `FINTECH_AUDIT_ENABLED=true` env override: phase2b3 groups + `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` | 325 passed (2963 assertions) |
| `step4-audit-on-dirs.txt` | audit-on: `tests/Feature/{Governance,Audit,Fintech,Hotfix}` | 364 passed (2818 assertions) |
| `step4-audit-on-env-proof.txt` | the override reaches config (no config cache) | true with the override, false without |
| `step4-governance-characterization-and-enforce-on.txt` | `GovernanceGapsTest` testdox (enforce-off characterization and enforce-on) | OK, 34 tests (135 assertions) |
| `step4-phase2-groups.txt` | `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` (audit off) | 234 passed (2308 assertions) |
| `step4-governance-audit-hotfix-fintech-admin-unit-dirs.txt` | `tests/Feature/{Governance,Audit,Hotfix,Fintech,Admin}`, `tests/Unit` | 898 passed (5906 assertions) |
| `step4-concurrency-dir.txt` | `tests/Feature/Ledger/Concurrency` by path | 51 passed (1051 assertions) |
| `step4-guest-groups.txt` | `guest-exchange-regression`, `guest-reconciliation`, `guest-manual-review-ops` | 182 passed, 1 skipped (1870 assertions) |
| `step4-guards.txt` | the 10 guard paths of the 2B-2 guards run | 93 passed, 1 skipped (572 assertions) |
| `step4-recon-commands-dev-db.txt`, `step4-recon-commands-test-db.txt` | reconciliation and readiness commands, all flags off | see the final report section 6 (SKIPPED stated as SKIPPED) |
| `step4-migrations-dev-db.txt`, `step4-migrations-test-db.txt` | `migrate:status`, `--pending`, `migrate --pretend` | all Phase 2 migrations Ran; nothing pending |
| `step4-pint-new-files.txt` | `pint --test` on the 14 PHP files added in 2B-3 | PASS |
| `step4-full-suite-attempt1.txt` | full backend suite, attempt 1 of max 2 | OK: 1921 tests, 1915 passed, 6 skipped, 0 failed, 16787 assertions, 129 PHPUnit notices, 48:10 |
| `step4-grafana-check.txt` | Grafana live check | not running (no monitoring container); not verified live |
| `step4-flag-sources.txt` | `.env*` files and process env for activation/audit keys | none set |
| `step4-violation-scan.txt` | `git diff --name-only` vs phase2b3 base and Phase 2 base, protected-path and enabled-flag scan, staged-file check of the step 4 commit | no Phase 2 violation; `docker-compose.yml` only via owner commit `03e905c` |
| `phase2-final-complete.diff`, `phase2-final-diffstat.txt` | complete Phase 2 diff `d70e4e7..03e905c` without the owner commits' paths, and its stat by kind | 500 files, +85703 / -437 |

PHPStan is not configured (no config file, no binary, no composer dependency) and was not run. No test DB reset was needed in this step.
