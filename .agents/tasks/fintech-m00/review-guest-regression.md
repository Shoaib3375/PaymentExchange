# Guest Exchange regression tests and report

Adds 40 regression tests (group `guest-exchange-regression`) plus requirement, inventory and report documents. The three commits since `40d77ab` (`b27db9d`, `7ddc59d`, `f50e925`) touch only `tests/`, `docs/` and `.agents/`. The report numbers match the recorded evidence. One uncommitted production edit sits in the working tree and is not part of this work.

Watch for: (1) uncommitted `app/Http/Middleware/EnsureUserIsAdmin.php` widens admin authorization to `super_admin` and must not ride along in a guest-regression commit (confirmed, non-blocking for this change); (2) one unexplained `ExchangeRequestIndexTest` failure was disclosed but never diagnosed (confirmed in report, non-blocking); (3) the legacy guest flow still requires an ID document, pinned by a characterization test with the opposing test skipped pending owner approval (confirmed, owner decision).

**Verdict**: APPROVED

## High-level view

The tests assert the owner requirement at the behavior level. The live guest flow is exercised end to end with no account, token or KYC. Supported stablecoin and crypto pairs are checked through quote and order creation. Governance, step-up, hold, ledger, audit and investigation flags are turned on and the guest flow is shown to behave the same, create no wallet rows or holds and stay out of the investigation API.

A plain-PHPUnit static guard scans a fixed list of guest-only files against a documented regex list. Both lists are public constants with a note on how to change them after owner approval. A self-test covers the scanner, including comment stripping.

The report matches the evidence. The full-suite file shows `6 skipped, 1281 passed (10421 assertions)`, `1135.57s`. The 40-test count reconciles with 36 test methods plus 5 data-provider methods expanding to 9 cases. The report makes no AML or compliance claim and says so explicitly.

The `?status=` revert is protected by `ExchangeRequestBoundaryTest`. It asserts that the skipped test keeps its `markTestSkipped` in `setUp()` and that no guest regression test calls `exchange-requests` with `status`.

<details>
<summary>Issues (3)</summary>

1. **Uncommitted admin-authorization edit** — `EnsureUserIsAdmin.php` adds `super_admin` to the allowed roles. It is not in the guest commits and the report discloses it. Keep it out of this branch's guest commits, and have the owner review it separately.
2. **Undiagnosed flaky run** — one `ExchangeRequestIndexTest` run failed with the output not captured. Four later runs and the full suite passed. Capture the output if it recurs.
3. **Legacy flow requires an ID document (GAP-1)** — an owner decision. The pair of characterization and skipped tests is in place. Do not change `GuestExchangeController` without written approval.

</details>

<details>
<summary>Details</summary>

### Production-file boundary

`git diff 40d77ab --name-only` lists `.agents/`, `docs/` and `tests/` paths plus one file under `app/`, `EnsureUserIsAdmin.php`. The edit is absent from `git diff 40d77ab..HEAD` and present only in the working tree (confirmed). It adds `'super_admin'` to `hasAnyRole([...])`. The file mtime is 00:54, and the report says it predates the final commit and is not this work's. This does not violate the guest-regression scope, since no commit touches it. It is an authorization-widening change with no test in this diff, so it should be reviewed on its own and excluded from any merge of this work.

### Requirement coverage

Each requirement has a matching test file. The no-registration/no-KYC/no-document requirement is in `GuestNoRegistrationNoKycTest`. Pair preservation is in `GuestSupportedPairsPreservedTest`. Governance isolation is in `GuestGovernanceIsolationTest`. Hold, wallet, audit and investigation exclusion is in `GuestWalletHardeningIsolationTest`. The ledger boundary with flags on is in `GuestLedgerBoundaryWithFlagsTest`. Per-transaction handling (USD cap, non-routable provider, next order still succeeds) is in `GuestPerTransactionHandlingTest`, which addresses the "handle explicitly" requirement without changing policy. `GuestControlsBaselineTest` records which controls exist and states it asserts nothing about compliance. Reconciliation exclusion is correctly left as NEEDS_VERIFICATION rather than asserted.

Two characterization tests pin current behavior, namely the legacy document requirement and the absence of sanction/fraud/AML class references in guest files. Both are labeled as such, so a future change is flagged for the owner instead of passing silently.

### Static guard

The scan is limited to `GUEST_FILE_GLOBS` (guest controllers, `GuestExchangeResource`, `GuestLimitService`, `GuestExchange`, `ExpireGuestAccount`). Shared code (`QuoteController`, `OrderService`, `QuoteService`) is deliberately excluded and the docblock says so. Patterns cover approval/maker-checker, step-up, governance, holds, workflow, ledger v2 and KYC classes. It runs on comment-stripped tokens, and a coverage test fails if a known guest file stops being scanned. Audit and investigation are covered by the behavioral tests rather than by static patterns, which is acceptable because those domains hook guests through observers and API filters, not through guest-file imports.

### Money and floats

No float casts or `floatval`/`round` calls were found in the new feature tests. Amounts are passed as strings or integers.

### Skipped test and status filter

`ExchangeRequestStatusFilterGuestLinkedTest` stays skipped, and the boundary test guards both the skip and the absence of `?status=` calls. The one new skip, `test_legacy_guest_exchange_works_without_identity_document`, is documented as needing owner approval.

### Evidence gaps

The reviewer did not re-run the suites, per instructions. Concurrency withdrawal tests were not run, and the report says so. This is outside guest-regression scope.

</details>

<details>
<summary>File map</summary>

New `tests/Feature/GuestExchange/*` (8 test files plus `GuestFlowHelpers`), new `tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php`, new `docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md`, new `GUEST-EXCHANGE-REGRESSION-REPORT.md`, a roadmap status edit, and `.agents/tasks/fintech-m00/` inventory, gaps and full-suite output. Full diff: `git diff 40d77ab`.

</details>
