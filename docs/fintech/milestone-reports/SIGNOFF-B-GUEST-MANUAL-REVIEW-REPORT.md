# Sign-off B: guest manual review operator workflow report

**Flag `GUEST_MANUAL_REVIEW_ENABLED` is NOT enabled (default false, no `.env` touched). There is no automatic refund, cancel or escalation. Phase 2 is not approved and not started. Guest Exchange behavior is unchanged.**
This report does not claim legal compliance. Base SHA `bccde1abf6d4f80d6a800468c77d683cfa738686`.

## 1. What was built

| Commit | Content |
|---|---|
| `dcbfaa9` | Tests only: docblock `@group` converted to `#[Group]` (PHPUnit 12 ignores docblocks) so 25 files' groups run |
| `1aa48f0` | Case storage, roles and permissions, SLA config, audit chain, migrations |
| `130bded` | Workflow service, transition map, SoD, SLA service, audit verifier, readiness gate, commands |
| `e6896a4` | Admin API (flag off answers 503, per-action permissions) |
| `e85b280` | Tests (ops group, concurrency) |
| `5d7815e` | Workflow doc, draft SOP, step 2 evidence |
| step 3 commit(s) | Operations guide, SOP (expanded), activation checklist, OpenAPI, roadmap, this report, migration and run evidence |

Design detail: `GUEST_MANUAL_REVIEW_WORKFLOW.md`. Operations: `GUEST_MANUAL_REVIEW_OPERATIONS.md`. SOP (DRAFT): `GUEST_MANUAL_REVIEW_SOP.md`. Activation: `GUEST_MANUAL_REVIEW_ACTIVATION_CHECKLIST.md`. API: `openapi/admin-guest-manual-review-v1.yaml` (13 paths; parsed successfully).

## 2. Role and permission matrix

| Permission | operations_reviewer | compliance_officer | finance_approver | auditor | super_admin |
|---|---|---|---|---|---|
| view-guest-manual-review | yes | yes | yes | yes | yes |
| review-guest-manual-review | yes | | | | yes |
| escalate-guest-manual-review | yes | | | | yes |
| recommend-guest-refund | yes | | | | yes |
| cancel-guest-manual-review-order | yes | | | | yes |
| resolve-guest-manual-review | yes | | | | yes |
| decide-guest-compliance-hold | | yes | | | yes |
| approve-guest-refund | | | yes | | yes |
| record-guest-refund | | | yes | | yes |

`super_admin` gets permissions only after the seeder runs. On the dev DB the seeder has not been run in this work, so the readiness command reports the two new roles missing.

## 3. Separation of duties and staffing

Always on (app plus DB CHECK where noted): recommender is not approver (DB); approver is not recorder (DB); escalator is not compliance decider; compliance decider is not refund approver (DB). Checked against per-case actor history, so multi-role users are caught.
Strict mode (`sod.strict`, default true) adds: one person cannot act in two of operations, compliance, finance on the same case.

**Staffing implication.** The readiness minimums for strict mode are 2 operations reviewers, 2 finance approvers and 1 compliance officer. Finance needs two people because the approver and the recorder must differ. A compliance officer cannot also act as operations or finance on the same case. A team smaller than that cannot satisfy strict mode (the minimums are configuration, an engineering proposal for the owner to confirm). The toggle `sod.strict=false` drops only the cross-group rule; the four always-on rules remain, so refunds still need three different people (recommender, approver, recorder). Turning strict off is an owner decision, not a default.

## 4. SLA targets (PROPOSED)

Initial review 60 minutes, resolution 24 hours (1440 minutes), both PROPOSED by the owner and configurable. At-risk from 80 percent. A breach writes one outbox event and a log line per case and type. It never cancels, refunds or escalates. No notification channel exists.

## 5. State machine, flows, audit, API, commands

State machine (Mermaid), flows, audit, API table and commands are in `GUEST_MANUAL_REVIEW_OPERATIONS.md` sections 3 to 9. States: pending_review, in_review, resolved_release, cancel_requested, cancelled, escalated_compliance, cleared, compliance_hold, external_report_pending, refund_recommended, refund_approved, refund_rejected, refund_recorded. Audit is append-only and hash-chained (no PII). Commands: `fintech:guest-manual-review-readiness`, `-sla`, `-report`, `fintech:guest-review-audit-verify`.

## 6. Flags

| Flag | Default | State now |
|---|---|---|
| `GUEST_MANUAL_REVIEW_ENABLED` | false | false, not enabled anywhere |
| `GUEST_MANUAL_REVIEW_SOD_STRICT` | true | true |
| SLA minutes | 60 / 1440 (PROPOSED) | defaults |

## 7. Readiness command (actual output, this run, exit 1)

`php artisan fintech:guest-manual-review-readiness` => **NOT READY**, 8 items not PASS:

| Item | Status |
|---|---|
| flag | PASS (false) |
| schema | PASS |
| roles | FAIL (operations_reviewer, finance_approver missing: seeder not run on dev DB) |
| staffing_operations_reviewer | FAIL (role missing) |
| staffing_finance_approver | FAIL (role missing) |
| staffing_compliance_officer | NEEDS_OWNER (0 users, minimum 1) |
| sop | PASS (presence only) |
| sla | PASS (60 / 1440, PROPOSED) |
| audit_chain | PASS (0 entries) |
| sod_strict | PASS |
| notification_channel | NEEDS_OWNER |
| tests_passed | NEEDS_OWNER |
| refund_policy | NEEDS_OWNER |
| legal_review | NEEDS_OWNER |

Raw: `.agents/tasks/fintech-m00/signoff-b-step3-runs/readiness.txt`.

## 8. Tests (executed in this run, sequential, Docker, test DB)

Raw output: `.agents/tasks/fintech-m00/signoff-b-step3-runs/*.txt` (the runner process was interrupted once after `bulk-approval`; `guestreview-dir` and the full suite were re-run from the start, see `_summary.txt`).

| Run | Result |
|---|---|
| `--group=guest-manual-review-ops` | 59 passed, 1020 assertions |
| `tests/Feature/GuestReview` | 72 passed, 1091 assertions |
| Concurrency by path: `GuestManualReviewConcurrencyTest.php` | 4 passed, 45 assertions |
| Concurrency by path: `tests/Feature/Ledger/Concurrency` (all) | 13 passed, 128 assertions |
| `--group=guest-exchange-regression` | 96 passed, 1 skipped, 809 assertions |
| `--group=guest-reconciliation` | 44 passed, 180 assertions |
| Guest suites (`tests/Feature/GuestExchange`, GuestLiveOrderTest, ExchangeRequestStatusFilterGuestLinkedTest, MonitoringGuestFlowIdenticalTest) | 102 passed, 5 skipped, 744 assertions |
| GuestManualReviewTest + GuestOrderReconciliationTest | 52 passed, 243 assertions |
| `tests/Feature/Fintech/Reconciliation` | 170 passed, 668 assertions |
| `tests/Feature/Governance` | 91 passed, 481 assertions |
| Guards (GuestWalletHardeningIsolationTest, GuestFilesDoNotReferenceGovernanceTest, GuestNoRegistrationNoKycTest, Ledger/GuestRegressionTest) | 15 passed, 1 skipped, 136 assertions |
| `--group=bulk-approval` | 13 passed, 122 assertions |
| **Full backend suite (once, sequential)** | **1539 passed, 6 skipped, 0 failed, 13594 assertions** (1873 s) |

Baseline 1467 passed, 6 skipped, 0 failed, 12465 assertions. Delta +72 passed (the 72 `tests/Feature/GuestReview` tests), +1129 assertions, skipped unchanged, 0 failed. The working tree included the uncommitted owner-held edits and untracked tests. Skipped tests are pre-existing (guest GAP skip and others), not introduced here.
`pint --test` on all 36 PHP files added since the base: PASS. PHPStan is not configured in this repository, so no static analysis was run. This step added no PHP files.

## 9. Migrations and rollback evidence

New migrations: `2027_04_01_000001`, `000002`, `000003`, `2027_04_02_000001`. Executed on the dev DB: status before (4 Ran), `migrate:rollback --step=4` (all four `down()` succeeded because the tables were empty; the refuse-while-rows-exist path was not exercised here and was not weakened), `migrate --pretend` (final SQL), `migrate`, status after (4 Ran).
Evidence: `.agents/tasks/fintech-m00/signoff-b-migration-{status-before,rollback,pretend,apply,status-after,README}.txt`. Note: the first `--pretend` after apply printed "Nothing to migrate"; the saved pretend file was regenerated after rollback and contains the SQL.
Once rows exist, `down()` refuses by design. Production rollback is by setting the flag false (activation checklist), not by migration rollback.

## 10. Git review against the base SHA

86 files changed (5664 insertions, 43 deletions) before this step's docs. Production files changed: 4 commands (3 new, `GuestManualReviewReportCommand` modified), `app/Domain/GuestReview/*` (new), 2 admin controllers, `EnsureGuestManualReviewEnabled` middleware, `AppServiceProvider` (boot-guard call only, flag-off no-op), `OrderManualReviewService` (flag-gated hooks), `config/fintech.php`, `RolesAndPermissionsSeeder`, `routes/api.php`, `routes/console.php`, 4 migrations. Test-only: the `#[Group]` conversions (attribute swaps only, including provider and hold test files).
Checked and clean: `app/Http/Middleware/EnsureUserIsAdmin.php`, `app/Models/Order.php`, `phpunit.xml`, `docker-compose.yml`, and the untracked owner-held tests are not in any commit and not staged. No provider, quote, limit, `OrderResource`, guest controller or HoldService file changed. **Violations found: none.**

## 11. Security and privacy

No PII columns; notes are scanned and refused if they look like personal data; refund destination stored only as keyed HMAC plus last four characters; compliance reasons never reach the guest; guests are never asked for documents. Guest files do not reference governance (guard test passes). Admin API is behind admin middleware, flag middleware and one permission per route.

## 12. Remaining risks

- Notes screening is pattern-based and cannot catch all personal data.
- A DB owner can bypass append-only triggers; external signed checkpoints are not implemented.
- Boot guard logs but does not block if the flag is enabled while items are open.
- No break-glass; no step-up auth on approve/record routes.
- Flag-off disable hides the pending-verification notice and stops late-deposit case creation through this path (see activation checklist); drain cases before disabling.
- SLA breach has no notification channel.
- The destination is not stored, so refund execution depends on provider or deposit evidence.
- No legal policy is encoded: sanctions lists, thresholds, jurisdiction rules, retention and reporting need qualified approval.
- Step 3 ran only on the dev DB: the seeder has not been run there, so roles are absent.

## 13. Owner decisions required

1. Staffing per role and whether strict SoD is required or relaxed (section 3).
2. Shift coverage and on-call.
3. Refund policy, including destination-address handling (store encrypted or not).
4. Who files external reports, and the procedure defined by counsel.
5. Notification channel for SLA breaches.
6. Whether the bulk reject scope is accepted (carried over from sign-off A).
7. Approval of the SOP (currently DRAFT) by legal/compliance and operations.
8. Keep or drop revoke-approval and compliance revisit edges; boot guard block vs log; step-up auth; break-glass.
9. Confirm SLA targets (60 minutes and 24 hours are PROPOSED).

## 14. Statement

The flag is NOT enabled. There is no automatic refund, cancel or escalation. Phase 2 (HoldService, fund reservation, withdrawal settlement, fund release) is not approved and was not started. Waiting for explicit written approval.
