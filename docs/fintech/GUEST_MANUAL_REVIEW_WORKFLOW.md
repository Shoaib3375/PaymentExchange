# Guest manual review: operator case workflow (sign-off B, step 2)

Flag: `GUEST_MANUAL_REVIEW_ENABLED`, default **false**. Nothing in this workflow is active while it is false, and it is not enabled anywhere by this change.
Phase 2 (HoldService, fund reservation, withdrawal settlement, fund release) is not approved and not touched. Nothing here moves money.
Guest Exchange is protected: guest endpoints, quotes, pricing, limits, pairs, provider integrations and order-creation rules are unchanged.

## Pieces

| Piece | Where |
|---|---|
| Tables (step 1 + `2027_04_02_000001`) | `guest_review_cases`, `guest_review_transitions` (append-only), `guest_review_sla_markers`, `guest_review_audit_entries` (append-only, hash chain), `orders.manual_review_resolved_at` |
| Transition map (single place) | `App\Domain\GuestReview\GuestReviewTransitionMap` |
| Service | `App\Domain\GuestReview\GuestManualReviewWorkflowService` |
| Audit writer / verifier | `GuestReviewAuditWriter`, `GuestReviewAuditVerifier` |
| SLA | `GuestReviewSlaService`, `fintech:guest-manual-review-sla` (also summarised by `fintech:guest-manual-review-report`) |
| Readiness | `fintech:guest-manual-review-readiness`, `GuestReviewBootGuard` |
| Admin API | `routes/api.php` (additive hunk) under `/api/v1/admin/guest-manual-review`, controllers `Admin\GuestManualReview{Case,Action}Controller` |
| Hooks into existing code | `OrderManualReviewService::flag()` opens the case, `::onGuestCancelled()` keeps it in step and links a refund case, `::isInReview()` reads `manual_review_resolved_at`. All flag-gated. |

## States and transitions

```
pending_review -> in_review
in_review -> resolved_release | cancel_requested | escalated_compliance | refund_recommended
escalated_compliance -> cleared | compliance_hold | external_report_pending
compliance_hold <-> external_report_pending ; each -> cleared
cleared -> in_review | resolved_release
refund_recommended -> refund_approved | refund_rejected
refund_approved -> refund_recorded | refund_rejected (approval revoked)
refund_rejected -> in_review
cancel_requested -> cancelled
terminal: resolved_release, cancelled, refund_recorded
```

Every state has a self-edge. Repeating an action already in effect answers `200 {"unchanged": true}` and writes no transition, audit, outbox or order event.
An action that is not an edge answers `422 GUEST_REVIEW_INVALID_TRANSITION` with `current_state` and `allowed`.

Deviations from the sign-off wording, **OWNER DECISION**:
- `refund_approved -> refund_rejected` (revoke approval) is added. Without it an amount mismatch at record time ("requires a new approval") would be a dead end.
- `compliance_hold`, `external_report_pending` and `cleared` may be revisited by a compliance officer (hold <-> external_report_pending, each -> cleared).
- `cancelled` is terminal, as specified. A late deposit after cancel is handled by the existing `refund_required` reconciliation case, not by reopening the case.
- A guest cancelling their own order moves `pending_review`, `in_review`, `cancel_requested` and `cleared` cases to `cancelled` with the system actor. Cases in compliance or refund states stay open (audit entry only).

## Actions (admin API, flag off = 503)

| Endpoint | Permission | Result state |
|---|---|---|
| GET `/cases`, `/cases/{id}`, `/dashboard` | `view-guest-manual-review` | n/a |
| POST `/cases/{id}/assign` | `review-guest-manual-review` | unchanged state, sets reviewer |
| POST `/cases/{id}/review` | `review-guest-manual-review` | `in_review` |
| POST `/cases/{id}/escalate` (`reason_code`) | `escalate-guest-manual-review` | `escalated_compliance` |
| POST `/cases/{id}/compliance-decision` (`decision`: clear, hold, report_escalate; `reason_code`) | `decide-guest-compliance-hold` | `cleared`, `compliance_hold`, `external_report_pending` |
| POST `/cases/{id}/recommend-refund` (`asset`, `network`, `amount`, `destination`, `reason_code`) | `recommend-guest-refund` | `refund_recommended` |
| POST `/cases/{id}/approve-refund`, `/reject-refund` (`reason_code`) | `approve-guest-refund` | `refund_approved`, `refund_rejected` |
| POST `/cases/{id}/record-refund` (`tx_ref`, `executed_amount`) | `record-guest-refund` | `refund_recorded` |
| POST `/cases/{id}/cancel` | `cancel-guest-manual-review-order` | `cancelled` (via `cancel_requested`) |
| POST `/cases/{id}/resolve` | `resolve-guest-manual-review` | `resolved_release` |

All bodies accept an optional `note` (max 500 characters; control characters stripped; emails, phone/ID-like numbers and address/hash-like strings are rejected). Amounts are decimal strings (BCMath), never JSON numbers.

## Separation of duties

| Rule | Code (HTTP 403) | Always on? |
|---|---|---|
| Recommender cannot approve or reject | `GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER` | yes (also DB CHECK on the current recommendation) |
| Approver cannot record the execution | `GUEST_REVIEW_SOD_APPROVER_IS_RECORDER` | yes (DB CHECK) |
| Escalator cannot be the compliance decider | `GUEST_REVIEW_SOD_ESCALATOR_IS_COMPLIANCE_DECIDER` | yes |
| Compliance decider cannot approve or reject the refund, and a refund approver cannot decide compliance | `GUEST_REVIEW_SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER` | yes (DB CHECK) |
| One person cannot act in two of operations, compliance, finance on the same case | `GUEST_REVIEW_SOD_CONFLICTING_CASE_ROLES` | only when `fintech.guest.manual_review.sod.strict` is true (default) |

Rules read the **per-case actor history** from `guest_review_audit_entries`, not role names, so a user holding several roles is still caught. `strict=true` gives
operations / compliance / finance four-eyes plus a third touch where staffing allows. `strict=false` keeps the first four rules and lets a small team double up across groups on one case.
A refused attempt writes a `sod.violation_attempt` audit entry after the rollback and never changes state.

**Break-glass is not implemented (documented and deferred).** The existing `ApprovalRequestService::emergencyOverride` path is bound to `approval_requests` (fixed enum of operation types,
one maker and one checker, a unique pending index per maker, writes to `financial_audit_entries` and the outbox). It does not fit a multi-actor guest case and guest code must not reference it.
`super_admin` holds every permission but is subject to the same rules. If the owner wants an emergency override, it needs a design and approval of its own.

## Refund (record-only)

`recommend-refund` stores asset, network, amount (decimal string), reason code, and the destination only as an HMAC hash plus the last four characters.
**OWNER DECISION:** by default the full destination is not stored; the operator uses provider or deposit evidence. If the owner wants it stored (encrypted), that is a separate change.
`record-refund` stores the external transaction reference and the executed amount, verifies `bccomp(executed, approved, 8) === 0` (mismatch is `422 GUEST_REVIEW_REFUND_AMOUNT_MISMATCH`, audited, state unchanged)
and closes the linked `refund_required` reconciliation case through `ReconciliationCase::STATUS_TRANSITIONS`. It never edits balances, wallets, holds, ledger, payouts or outbox payout events.

## Cancellation

`cancel` calls the existing `OrderService::cancel` unchanged (actor type `admin`). No provider API call is made; a provider-side cancel is a manual step the operator records in a note.
If a provider execution exists or a deposit was seen, the existing `refund_required` case is opened or reused and linked to the workflow case. Guest-initiated cancel is unchanged.

## Escalation and what the guest sees

Escalation, compliance decisions and holds exist only in operator tables. The guest-facing order resource is unchanged: while a case is open (including `compliance_hold`) the guest sees the same neutral
pending-verification fields and the order reference. Compliance reasons are never exposed. Monitoring cases may be linked by reference (`monitoring_case_ref`) but the workflow does not write to monitoring.
External report pending is a human-run procedure defined by legal counsel. The system records that it is pending and who owns it; it files nothing and reaches no legal conclusion.

## Resolve (fixes "review state never clears")

`resolve` (permission `resolve-guest-manual-review`) is allowed only from `in_review` or `cleared`, only for an `awaiting_deposit` guest order, and only when the order already has a valid deposit address
(checked read-only; never created or changed). It sets `orders.manual_review_resolved_at`; `OrderManualReviewService::isInReview()` then treats the order as not in review and the guest sees the normal deposit instructions.
No `OrderResource` or guest-controller change was needed.

## SLA

`initial_review_due_at` and `resolution_due_at` are set from `fintech.guest.manual_review.sla.*` (60 and 1440 minutes, the owner's PROPOSED initial targets). At 80 percent of a window a case is "at risk", past it "breached".
`fintech:guest-manual-review-sla` lists them (read-only). With `--emit-breaches` and the flag on it writes one `guest_review.sla_breached` outbox event per case and SLA type (unique marker row) plus a log line.
It is scheduled every five minutes and does nothing while the flag is off. **A breach never cancels, refunds or escalates.**

## Audit

Every create, assign, transition, SoD attempt, amount-mismatch attempt, SLA breach and guest-cancel sync writes an append-only, hash-chained entry (no PII: order uuid, actor id and role, codes, hashes, note length).
`fintech:guest-review-audit-verify` exits 1 on a broken chain. The same verifier algorithm can be pointed at `monitoring_audit_entries` later. Same limitation as the other audit tables: a database owner can bypass triggers; external signed checkpoints are the production mitigation.

## Readiness and the boot guard

`fintech:guest-manual-review-readiness` prints PASS / FAIL / NEEDS_OWNER per item and exits 1 until all are PASS. Items that are the owner's (staffing, notification channel, tests attestation, refund policy, legal review) stay NEEDS_OWNER
until the owner records a reference in `fintech.guest.manual_review.readiness.*` (env `GUEST_MANUAL_REVIEW_TESTS_ATTESTATION`, `_NOTIFY_CHANNEL`, `_REFUND_POLICY_REF`, `_LEGAL_REVIEW_REF`). Engineering does not supply them.
If the flag is true while any item is not PASS, `GuestReviewBootGuard` logs one `critical` line (once per distinct set of gaps per 6 hours, web processes only). It **does not block**: whether to refuse to run is the owner's behavior decision.

## Owner decisions raised here

1. Whether to keep `refund_approved -> refund_rejected` (revoke approval) and the compliance revisit edges.
2. Whether to store the full refund destination (encrypted) instead of hash plus last four.
3. Whether the boot guard should block instead of only logging.
4. Whether step-up authentication should be required on approve and record routes (not added; guest code must not reference it, the admin routes could).
5. Break-glass design, if wanted.
6. SLA targets (60 minutes, 24 hours), `sod.strict` default, and minimum staffing per role.
7. Notification channel for SLA breaches (no channel is invented; the outbox event is the only signal).
