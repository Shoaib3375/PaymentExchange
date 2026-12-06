# Guest Exchange Regression Report

Branch `fintechEngineeringIntegration`. Starting HEAD `40d77ab6ac2a83504970d11c3b9fc9b9562738ed`.
Scope: tests and documentation only.

**No Guest Exchange behavior was changed. No production file was changed by this work.** No Phase 2 work was done.
Binding requirement: `docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md`. Any change to Guest Exchange needs the owner's explicit written approval.
Nothing in this report is a statement of AML, sanctions, fraud or regulatory compliance.

## 1. Inventory summary
Full detail: `.agents/tasks/fintech-m00/guest-regression-inventory.md`.
- Two guest flows exist. The live provider-backed flow (`guest/orders`, quotes with no owner) requires no account, token or KYC. The legacy flow (`POST guest/exchange`, `GuestExchangeController`) requires `full_name`, `national_id_number`, `email` and an `id_document` upload, refuses BDT pairs, and can optionally create a pending user.
- Guest orders skip the sell-leg and buy-leg ledger (`OrderService`). Guest quotes carry a USD cap (`GuestLimitService`, `GUEST_LIMIT_EXCEEDED`). The `jurisdiction` middleware ignores KYC level and rule amount limits for guests.
- All fintech flags (governance, step-up, holds, ledger, audit, reconciliation, investigation) default to OFF.
- `ExchangeRequestController::index` has the `?status=` filter reverted. `ExchangeRequestStatusFilterGuestLinkedTest` is skipped by design.

## 2. Tests added (group `guest-exchange-regression`: 40 tests)
| File | Tests | What it protects |
|---|---|---|
| `tests/Feature/GuestExchange/GuestNoRegistrationNoKycTest` | 5 (1 skipped) | Live guest flow works with no account, token or KYC. Legacy flow's current document requirement is pinned (characterization). |
| `GuestSupportedPairsPreservedTest` | 9 | Supported stablecoin and crypto pairs stay quotable and orderable. |
| `GuestGovernanceIsolationTest` | 4 | Governance, approval and step-up flags do not affect guest flows. |
| `GuestWalletHardeningIsolationTest` | 4 | Guest flow creates no wallet rows or holds, never resolves `HoldService`, behaves the same with holds on and off, succeeds with each fintech flag on, and guest records are absent from the investigation API. |
| `GuestLedgerBoundaryWithFlagsTest` | 3 | Guest ledger boundary is unchanged with ledger flags on. |
| `GuestPerTransactionHandlingTest` | 3 | Per-transaction paths: USD cap (quote left unconsumed) and a non-routable selected provider. The next guest order still succeeds. |
| `GuestControlsBaselineTest` | 6 | Records which controls exist today for guests, so additions or removals are detected. Asserts nothing about compliance. |
| `ExchangeRequestBoundaryTest` | 3 | `ExchangeRequestController` status-filter revert and the skipped test stay in place. |
| `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest` | 3 | Guest-only files do not reference governance, approval or hold code. |
| `GuestFlowHelpers` | none | Shared trait. |

Commits: `b27db9d` (tests), `7ddc59d` (docs).
Pint was applied to these 10 new test files only (formatting changes, no logic change). See section 3.

## 3. Test results (executed in Docker `payment-exchange-app`, one run at a time)
| Run | Result |
|---|---|
| `--group=guest-exchange-regression` | 1 skipped, 39 passed (326 assertions). Re-run after pint: same. |
| `GuestLiveOrderTest` | 19 passed (128 assertions) |
| `Ledger/GuestRegressionTest` | 4 passed (18 assertions) |
| `QuoteOrderFlowTest` | 24 passed (91 assertions) |
| `ExchangeRequestIndexTest` | 5 passed (20 assertions) on 4 of 5 runs. See note. |
| `ExchangeRequestStatusFilterGuestLinkedTest` | 4 skipped (0 assertions). Remains skipped by design. |
| Full backend suite (`php artisan test`) | **1281 passed, 6 skipped, 0 failed** (10421 assertions), 1135.57s |
| `pint --test` on the 10 new test files | Before: FAIL, 10 style issues (`concat_space`, `fully_qualified_strict_types`, `binary_operator_spaces`). After pint on those files only: PASS. |

The 6 skipped tests are the 5 previous skips plus the 1 new owner-approval skip. Full-suite output: `.agents/tasks/fintech-m00/guest-final-full-suite.txt`.

**Note on one unexplained failure.** One `ExchangeRequestIndexTest` run reported `1 failed, 4 passed (19 assertions)`. I did not capture the failure text. The prior shell loop had been aborted, and a leftover test process may have been running against the shared test DB at the same time, but I did not confirm this. Four later runs (one standalone, three in a loop, with no overlap) all passed 5/5, and the full suite passed it. The cause is not established. If it recurs, capture the output.

Concurrency withdrawal tests were not run. No production-adjacent test config changed.

## 4. Controls baseline (facts only)
- Live guest flow: no account, token or KYC required. The only per-guest limit found is the USD cap (`GuestLimitService`); `liquidity_providers.no_kyc_limit_usd` is the only per-provider verification hook found.
- Guest-only files reference no sanctions, fraud or AML service (pinned by `GuestControlsBaselineTest`).
- Audit observers, ledger v2 and the investigation API exclude guests.
- The `jurisdiction` middleware ignores KYC level and rule amount limits for guests.
- Legacy flow: collects name, national ID number and an ID document, stored under `guest-kyc/` on the `local` disk.

## 5. Gaps needing owner approval
**REQUIRES EXPLICIT OWNER APPROVAL**
- **GAP-1.** Legacy `POST guest/exchange` requires identity fields and a document. The requirement says no mandatory KYC or document upload by default. A test that the legacy flow works without them exists and is skipped (`test_legacy_guest_exchange_works_without_identity_document`). Making it pass needs a `GuestExchangeController` change. Today's behavior is pinned by `test_current_legacy_guest_exchange_requires_id_document_characterization` (422 on `id_document`). If approved, update both tests in the same commit.

**NEEDS_VERIFICATION (not decided by engineering)**
- Whether guest orders enter reconciliation sources (not verified, no test).
- Admin actions on guest orders (out of scope of isolation tests).
- Which flow (legacy or live) the frontend uses today.

## 6. Open compliance questions for the owner
1. Which AML, sanctions, fraud and transaction-monitoring controls should apply to guests, and at what triggers (amount, cumulative volume, address risk, jurisdiction)?
2. When a provider requires verification for one transaction, how is that presented to the guest? No code path exists today. The only cases are `GUEST_LIMIT_EXCEEDED` and a non-routable provider, which creates an order with no deposit address and logs "manual review required".
3. Should the legacy document-based flow keep its document requirement (GAP-1) or be retired?
4. Should guest orders be visible to reconciliation and monitoring?

## 7. Working tree note
`app/Http/Middleware/EnsureUserIsAdmin.php` shows an uncommitted change (adds role `super_admin` to the admin check). It was modified at 00:54 during this step, after my last commit, and is not part of this work. It is not committed here. It changes admin authorization, so the owner should review it. The full suite ran with this change present.

## 8. Path check
`git diff --name-only 40d77ab..HEAD` top-level directories: `.agents`, `docs`, `tests` only. Files outside those directories: none. Working-tree tracked changes outside them: `app/Http/Middleware/EnsureUserIsAdmin.php` only (see section 7, not mine, not committed).

## 9. Statement
No Guest Exchange behavior, controller, service, provider integration or policy was changed. Only tests and documents were added.
