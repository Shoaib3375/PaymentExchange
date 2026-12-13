# Phase 2B-3 review loop: fix notes

## Iteration 1 (integration check)

`review-phase2b3.json` did not exist, so this was iteration 1: an integration check of the whole Phase 2B-3 work. HEAD at the start was `4af36c0`; the base is `8ada553` (`phase2b3-base-sha.txt`).

Evidence: `phase2b3-runs/iter1-integration-check.txt`. It records the image `sha256:e55e6f7e...a6ebf` and PHP 8.4.28, the effective flag values and row counts on the dev and test DBs, and the host-side git checks. No test suite was re-run, because no production or test file changed in this iteration.

### Checks and results

| Check | Result |
|---|---|
| Diff `8ada553..HEAD` | 135 files. Production changes are under `app/`, `config/`, `routes/` and `bootstrap/`, and tests under `tests/Feature/Phase2b3` plus 5 touched test files. The rest is docs and evidence. Two commits are not Phase 2: `fe081a7` (frontend guest `/me` refetch, 3 `frontend/` files) and `03e905c` (`docker-compose.yml` NODE_OPTIONS). Both came from the separate owner-requested task `.agents/tasks/guest-me-refetch/` and are already disclosed in the final report (sections 0, 1.1, 7.1 risk 28, 7.2, 8). I left them alone. Reverting them would change behavior the owner asked for. |
| Protected-file scan | The only hits are guest test-run evidence logs, `app/Providers/AuditServiceProvider.php` (an audit provider, not a provider integration) and `docker-compose.yml` via `03e905c`. `Dockerfile`, `phpunit.xml` and `.env*` appear in no commit. The step 4 commit `4af36c0` has 29 files, all under `.agents/` or `docs/`. The working-tree `Dockerfile` change is still uncommitted and was not touched. |
| Enabled-flag scan | One added non-test line defaults to true: `audit.required_for_activation`, a refusal guard. Effective values on dev and test are false for `holds_enabled`, `withdrawal_holds.enabled`, `repair_enabled`, `governance.enforce`, `audit.enabled`, `ledger.enabled`, `ledger.authoritative` and `reconciliation.enabled`. The canary list is `[]`. The app process has 0 `FINTECH_*` env vars. |
| Reported step 4 results vs run files | All match: 91/655, 325/2963, 364/2818, 34/135, 234/2308, 898/5906, 51/1051, 182+1 skipped/1870, 93+1 skipped/572, and the full suite at 1921 tests (1915 passed, 6 skipped, 16787 assertions, 129 tests / 132 notices, exit 0). Recon outcomes match too (SKIPPED exit 3, PASSED exit 0 as stated). |
| Step 2/3 results vs run indexes and the audit framework doc | Match: 302/2751, 9-failed first run (all `ReconciliationCaseStatusTransitionTest`), 364/2818, step 3 91/655 and the other figures. |
| Report section 1.3 production file list | All 69 production files and both monitoring files are listed. |
| Complete diff | Regenerated with the documented command: byte-identical, SHA-256 `EA44077F...0A10D5`. |
| Monitoring signals | Every alert and dashboard string is emitted by app code (`fintech.check.outcome`, `fintech.wallet_ledger_drift`, `fintech.audit.unavailable`, `fintech.available_balance_guard.refused`, `fintech:withdrawal-holds-expiry-monitor: expired_on_pending_withdrawal`, `fintech.holds.active_while_disabled`). The datasource uid `loki` exists, and the provisioning folders are mounted by `docker-compose.monitoring.yml`. Grafana is still not running and no grafana, loki or prometheus image is pulled locally, so the dashboard and alerts remain "not verified live". |
| Governed routes | `governed.can` sits on 7 routes (freeze, unfreeze, adjust, approve, mark-processing, complete, reject), as reported. Release and repair use `can:` permissions. |
| Test and dev DB state | 0 wallets, holds, withdrawals, cases and approval requests on both. |

### Fixes (docs only, no behavior change)

1. `PHASE2-FINAL-REPORT.md` section 1.1 said "`git apply --check --reverse` against the working tree passed". Today that check fails on `PHASE2-ACTIVATION-GATES.md`, because `4af36c0` edited that file after the diff was cut at `03e905c`. I replaced the claim with the byte-identity check and explained the expected reverse-apply failure.
2. `PHASE2-FINAL-REPORT.md` section 0 said every `phase2b3-runs/*` file came from the app image with PHP 8.4.28. That was inaccurate in three ways:
   - The database-only files (schema compare, test-DB restores, canary query) ran in `postgres:16-alpine` and record that image.
   - The host-side checks ran no PHP.
   - The 2B-2 full suite and the 2B-2 review-iteration runs report PHP 8.4.28 but never recorded an image id, so "same image" was an inference.

   I split the table to say which image each evidence item came from, labelled the inference, and corrected the "each step 4 file has an image header" sentence.

Nothing required a product decision. No flag was enabled, and no production, test, guest, `Dockerfile`, `docker-compose.yml`, `phpunit.xml` or `.env*` file was touched.
