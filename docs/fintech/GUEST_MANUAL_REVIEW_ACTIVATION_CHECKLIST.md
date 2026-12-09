# Guest manual review: activation checklist

Status: the flag `GUEST_MANUAL_REVIEW_ENABLED` is **false** and must stay false until every step below is signed by the named owner.
Engineering does not enable it. Nothing here authorises Phase 2. This checklist does not claim legal compliance.
`php artisan fintech:guest-manual-review-readiness` reports the machine-checkable items and exits 1 until all are PASS.

## Ordered steps

| # | Step | Owner sign-off | What to verify |
|---|---|---|---|
| 1 | Approve the draft SOP (`GUEST_MANUAL_REVIEW_SOP.md`) | Legal/compliance counsel and operations lead | Signed approval reference. Record it as `GUEST_MANUAL_REVIEW_LEGAL_REVIEW_REF` |
| 2 | Decide the owner decisions: refund policy and destination handling, who files external reports and the procedure by counsel, notification channel, SoD strict vs relaxed, SLA targets (60 min / 24 h are PROPOSED), bulk reject scope | Owner | Written decision recorded. Refund policy reference in `GUEST_MANUAL_REVIEW_REFUND_POLICY_REF` |
| 3 | Define staffing and shift coverage | Operations lead | At least 2 operations reviewers, 2 finance approvers, 1 compliance officer with the three roles assigned (readiness minimums). If fewer, decide `sod.strict` consciously |
| 4 | Define the notification channel for SLA breaches and the on-call rota | Operations lead | Reference in `GUEST_MANUAL_REVIEW_NOTIFY_CHANNEL`; a test notification received |
| 5 | Deploy code and migrations to the target environment | Engineering | `migrate:status` shows the four `2027_04_*` guest review migrations Ran; take a database backup first |
| 6 | Run `RolesAndPermissionsSeeder` in the target environment | Engineering | New permissions and the `operations_reviewer` and `finance_approver` roles exist; `super_admin` has the new permissions |
| 7 | Assign users to roles | Operations lead | Named users hold the roles; no single user holds all three duty groups unless the owner accepted it |
| 8 | Train staff with the SOP checklist on a non-production environment | Operations lead | Training checklist signed per person |
| 9 | Run the verification suites on the target build | Engineering | `--group=guest-manual-review-ops`, guest regression groups, reconciliation, governance, full suite. Record the attestation reference in `GUEST_MANUAL_REVIEW_TESTS_ATTESTATION` |
| 10 | Confirm Guest Exchange is untouched | Engineering and owner | `--group=guest-exchange-regression`, `GuestNoRegistrationNoKycTest`, `GuestWalletHardeningIsolationTest`, `GuestFilesDoNotReferenceGovernanceTest` pass |
| 11 | Run `fintech:guest-manual-review-readiness` | Engineering | All items PASS, exit 0 |
| 12 | Run `fintech:guest-review-audit-verify` | Engineering | Exit 0 |
| 13 | Rehearse on staging with the flag on: no-address order, resolve, cancel, refund recommend, approve, record, amount mismatch, SoD refusal, SLA at-risk | Operations lead and engineering | Behaviour matches the operations guide; guest view shows only the neutral notice and order reference |
| 14 | Final written go decision | Owner | Recorded. Only then set `GUEST_MANUAL_REVIEW_ENABLED=true` in the target environment (an owner action, not engineering) |
| 15 | Watch after enabling | Operations and engineering | Dashboard, SLA command, audit verify, error logs, `GuestReviewBootGuard` critical log line must be absent |

## Rollback

Set `GUEST_MANUAL_REVIEW_ENABLED=false` and clear the config cache. No migration rollback is needed or advised: the new `down()` methods refuse while rows exist, by design, to protect the audit trail.

## In-flight cases on disable

- All admin endpoints answer 503 `GUEST_MANUAL_REVIEW_DISABLED`. Case rows, transitions and audit entries remain intact and unchanged.
- `OrderManualReviewService::isInReview()` is flag-gated, so guest orders stop showing the pending-verification notice and revert to the pre-existing guest behaviour of the order resource. An order that still has no valid deposit address must be checked by operations through existing admin tooling before the flag is turned off, otherwise the guest could be shown an empty deposit state. (Owner decision: drain or resolve open cases before disabling.)
- The SLA command and its schedule do nothing while the flag is off; no breach events are emitted for the stalled cases.
- Cases in refund or compliance states are not closed by disabling. They resume exactly where they were when the flag is turned on again. Refunds already executed outside the system remain executed; record them after re-enabling.
- The guest can still cancel their own order. A guest cancel while disabled does not open or sync cases; reconcile any divergence with `fintech:guest-manual-review-report --all` after re-enabling.
- Existing `refund_required` reconciliation cases are not affected. Note that `OrderManualReviewService::recordLateDeposit()` is also flag-gated, so while the flag is off a late deposit to a cancelled guest order does not open a new `refund_required` case through this path (the general guest reconciliation still covers guest orders). Owner to confirm this is acceptable before relying on disable as a rollback.

## Evidence to keep for the owner

Readiness command output, test run outputs, migration evidence (`.agents/tasks/fintech-m00/signoff-b-migration-*.txt`), the sign-off report `milestone-reports/SIGNOFF-B-GUEST-MANUAL-REVIEW-REPORT.md`.
