# Phase 1 Wallet Hardening, fix-b (items 5-7, reconciliation / dashboard)

Branch `fintechEngineeringIntegration`. Baseline `6eac609`. Not pushed. No new migrations, no Guest Exchange / provider / withdrawal-reservation changes, no `.env.docker` or agio-investigation changes.

| Item | Status | Commit |
|---|---|---|
| 6. Duplicate `ReconciliationCase` model | Fixed (no data change needed) | `57e1c5b` |
| 5. Hardcoded matcher severity | Fixed | `7e6dd6a` |
| 7. Custody `network` always null | Fixed (derivation rules below) | `301785f` |

## Item 6: findings and resolution
Full investigation: `phase1-item6-investigation.md`.
- Root cause: `App\Models\Fintech\ReconciliationCase` was an independent second model on `reconciliation_cases` with UPPERCASE severity/status constants. The DB CHECK constraints (`reconciliation_cases_severity_check`, `_status_check`) allow lowercase only, so those constants could never be stored. All real code uses the base model. The Fintech class is referenced once (`Fintech\ReconciliationRun::cases()`).
- Both databases hold 0 rows, so no stored data needs normalising. No accessors/mutators added.
- Fix: the Fintech class now `extends App\Models\ReconciliationCase` (`@deprecated`). Severity/status constants are inherited (lowercase). M08 `TYPE_*` constants kept (they match the case_type CHECK). Helpers (`run()`, `isPastSla()`, `isHighOrAbove()`, scopes) kept. The four Fintech-only status constants are kept as deprecated, non-storable.
- Reported, not fixed (changes visible behaviour): `Admin\ReconciliationController::updateCaseStatus()` accepts `AWAITING_PROVIDER/AWAITING_APPROVAL/REJECTED/ESCALATED`, lowercases them, and those values violate the status CHECK, so those four transitions would return 500. Needs an owner decision (CHECK migration or mapping change). Related to review-m08 issue 4.

## Item 5: severity classifier
- Root cause: `ReconciliationService::run()` set `$severity = 'medium'`, so `if ($severity === 'critical')` could never emit `reconciliation.case.critical` for matcher-driven runs.
- New `app/Services/Reconciliation/SeverityClassifier.php`. Result = highest of: case-type rule, run-type floor, amount-threshold escalation. Thresholds are decimal strings compared with `bccomp` on the absolute difference (scale 8), per-asset overrides supported. Invalid config falls back to `medium`. Lowercase values (matches schema).
- New config `fintech.reconciliation.severity` (defaults: `medium`; DUPLICATE_DETECTED / ASSET_MISMATCH high; DELAYED_SETTLEMENT low, medium after 60 min; run-type floor high for WALLET_BALANCE and LEDGER_INTEGRITY; amount >= 1000 high, >= 10000 critical).
- `run()` now computes the absolute difference and asset (both sides: |left - right|; one side: that amount), classifies, and stores `asset_code` and `difference_amount` on the case (columns existed). The critical branch now compares to `ReconciliationCase::SEVERITY_CRITICAL`.
- Behaviour change to note: WALLET_BALANCE and LEDGER_INTEGRITY runs now yield `high` instead of `medium`, and large amounts escalate. These are config values the owner can change. No auto-correction path exists or was added.
- Wallet-balance cross-check (`reconcileWalletBalances`) untouched (already critical).

## Item 7: custody network
- Root cause: controller hardcoded `'network' => null`. The ledger has no network dimension and no `CUSTODY` subtype exists; custody accounts are `account_type = platform_treasury` (`ledger_accounts` has `purpose`, no `asset_network_id`).
- Read-only derivation in `FinanceDashboardController::custodyAssets()` using `asset_networks` joined to `networks` (one batched query):
  1. account `purpose` (optionally prefixed `custody_`) matches one of the asset's network identifiers/codes (case/punctuation-insensitive) -> that network. Accounts for the same asset on different networks stay separate rows with their own balance.
  2. else, asset registered on exactly one network -> that network.
  3. else `null` (unknown). A balance is never split or combined across networks.
- Response keys unchanged (`asset_code`, `network` string|null, `total`). Frontend untouched (type is already `string | null`); no tsc needed.
- Limitation: until custody accounts carry a network in `purpose`, multi-network assets (e.g. USDT) show `null`.

## Tests executed (all in Docker, real results)
| Command | Result |
|---|---|
| `php artisan test tests/Feature/Fintech/Reconciliation tests/Unit/Reconciliation` (before item 7) | 28 passed (113 assertions): 13 existing M08 tests unchanged, 3 consolidation, 7 classifier unit, 5 matcher-severity feature |
| `php artisan test tests/Feature/Admin/FinanceCustodyNetworkTest.php tests/Feature/Admin/FinanceSummaryTest.php` | 12 passed (53 assertions): 5 new, 7 existing |
| `npx jest __tests__/AdminM10Pages.test.tsx` (frontend container) | 16 passed |
| Baseline before changes: Reconciliation + SwapFailure + ProviderExecutionGuard + Investigation | 104 passed, 1 skipped |
| Full suite `php artisan test --compact` after all three commits | **1074 passed, 1 skipped (9414 assertions), 0 failed**, 1048 s |

New tests: `ReconciliationCaseModelConsolidationTest` (3), `SeverityClassifierTest` (7), `ReconciliationSeverityTest` (5, includes critical outbox emission from a matcher run and no wallet change), `FinanceCustodyNetworkTest` (5, includes USDT on two networks as two rows). No existing test was modified.
Static analysis: no phpstan configured in the repo. `php -l` was not captured cleanly, but the full suite loads every changed file.

## Remaining risks
- Status-transition 500s for four statuses (above).
- Default severity floors change run results for WALLET_BALANCE / LEDGER_INTEGRITY; confirm values with the owner.
- `run()` still stores `evidence` via `json_encode` into an array-cast column (pre-existing double encoding) and uses PostgreSQL-only snapshot SQL (review-m08 issue 2); untouched.
- Custody network stays null for multi-network assets until accounts are tagged by purpose.

## Recommended next
Owner decision on the status CHECK / transition whitelist (review-m08 issue 4), then confirm severity config values. Phase 2 not started.
