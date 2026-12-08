

# Guest manual review: operations guide

Status: engineering documentation of what is built. The flag `GUEST_MANUAL_REVIEW_ENABLED` is **false** (default) and is not enabled anywhere by this work.
Phase 2 (HoldService, fund reservation, withdrawal settlement, fund release) is not approved and not touched. Nothing here moves money.
Guest Exchange is protected: no registration, KYC or document upload is requested from the guest, and guest endpoints, quotes, limits, pairs and provider integrations are unchanged.
Companion documents: `GUEST_MANUAL_REVIEW_WORKFLOW.md` (design detail), `GUEST_MANUAL_REVIEW_SOP.md` (DRAFT SOP), `GUEST_MANUAL_REVIEW_ACTIVATION_CHECKLIST.md`, `openapi/admin-guest-manual-review-v1.yaml`.

## 1. Architecture

```
guest order (no deposit address / provider verification)
        |  OrderManualReviewService::flag()   (flag-gated, first reason wins, idempotent)
        v
orders.manual_review_reason  --->  guest sees neutral "pending verification" notice + order reference
        |
        v  opens
guest_review_cases  (one per order, 13-state CHECK, SoD CHECKs, SLA due times)
   |-- guest_review_transitions   (append-only)
   |-- guest_review_sla_markers   (one row per case + SLA type, so a breach is emitted once)
   |-- guest_review_audit_entries (append-only, hash chain, no PII)
        ^
        |  GuestManualReviewWorkflowService::perform(action, case, actor, input)
        |  one DB transaction, row lock on the case, permission check, SoD check, transition map check
        |
Admin API /api/v1/admin/guest-manual-review/*   (admin middleware + flag middleware + per-route permission)
Commands: readiness, sla, report, audit-verify
```

What the workflow touches outside its own tables: `orders.manual_review_resolved_at` (set by `resolve`), `OrderService::cancel` (called unchanged by `cancel`), and the existing `refund_required` reconciliation case (opened, linked and closed through its own transition map).
What it never touches: balances, wallets, holds, ledger, payouts, outbox payout events, provider APIs, `ApprovalRequest*`, `financial_audit_entries`, monitoring tables, guest controllers or `OrderResource`.

## 2. Roles and responsibilities

| Capability (permission) | operations_reviewer | compliance_officer | finance_approver | auditor | super_admin |
|---|---|---|---|---|---|
| View cases and dashboard (`view-guest-manual-review`) | yes | yes | yes | yes | yes |
| Assign, start review (`review-guest-manual-review`) | yes | no | no | no | yes |
| Escalate to compliance (`escalate-guest-manual-review`) | yes | no | no | no | yes |
| Recommend refund (`recommend-guest-refund`) | yes | no | no | no | yes |
| Cancel the order (`cancel-guest-manual-review-order`) | yes | no | no | no | yes |
| Resolve / release (`resolve-guest-manual-review`) | yes | no | no | no | yes |
| Compliance decision (`decide-guest-compliance-hold`) | no | yes | no | no | yes |
| Approve or reject refund (`approve-guest-refund`) | no | no | yes | no | yes |
| Record executed refund (`record-guest-refund`) | no | no | yes | no | yes |

`super_admin` receives every permission when the seeder runs, but the separation-of-duties rules apply to it as to anyone else. There is no break-glass path (deferred, owner decision).
Permissions reach a role only after `RolesAndPermissionsSeeder` is run in that environment (see the activation checklist).

## 3. State machine

```mermaid
stateDiagram-v2
    [*] --> pending_review: flag() opens case
    pending_review --> in_review: review
    in_review --> resolved_release: resolve
    in_review --> cancel_requested: cancel
    in_review --> escalated_compliance: escalate
    in_review --> refund_recommended: recommend-refund
    escalated_compliance --> cleared: compliance-decision clear
    escalated_compliance --> compliance_hold: compliance-decision hold
    escalated_compliance --> external_report_pending: compliance-decision report_escalate
    compliance_hold --> cleared
    compliance_hold --> external_report_pending
    external_report_pending --> cleared
    external_report_pending --> compliance_hold
    cleared --> in_review: review
    cleared --> resolved_release: resolve
    refund_recommended --> refund_approved: approve-refund
    refund_recommended --> refund_rejected: reject-refund
    refund_approved --> refund_recorded: record-refund
    refund_approved --> refund_rejected: reject-refund (revoke)
    refund_rejected --> in_review: review
    cancel_requested --> cancelled: cancel completes
    resolved_release --> [*]
    cancelled --> [*]
    refund_recorded --> [*]
```

Every state also has a self-edge: repeating an action already in effect answers `200 {"unchanged": true}` and writes nothing. A non-edge answers `422 GUEST_REVIEW_INVALID_TRANSITION` with `current_state` and `allowed`.
The single source of truth is `GuestReviewTransitionMap`. Items marked as deviations from the sign-off wording (revoke approval, compliance revisit edges) are OWNER DECISIONS listed in `GUEST_MANUAL_REVIEW_WORKFLOW.md`.

## 4. Separation of duties

| Rule | Refusal code (HTTP 403) | Enforced |
|---|---|---|
| Recommender cannot approve or reject | `GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER` | app and DB CHECK |
| Approver cannot record | `GUEST_REVIEW_SOD_APPROVER_IS_RECORDER` | app and DB CHECK |
| Escalator cannot make the compliance decision | `GUEST_REVIEW_SOD_ESCALATOR_IS_COMPLIANCE_DECIDER` | app |
| Compliance decider and refund approver must differ | `GUEST_REVIEW_SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER` | app and DB CHECK |
| One person cannot act in two of operations, compliance, finance on one case | `GUEST_REVIEW_SOD_CONFLICTING_CASE_ROLES` | app, only when `sod.strict` is true |

Rules use the per-case actor history in the audit table, not role names, so a user holding several roles is still caught. A refused attempt writes a `sod.violation_attempt` audit entry and does not change state.
`sod.strict` (env `GUEST_MANUAL_REVIEW_SOD_STRICT`, default true) only controls the last rule. Turning it off is a staffing accommodation and must be an explicit owner decision.

## 5. SLA targets (PROPOSED, not confirmed)

| Target | Value | Config |
|---|---|---|
| Initial review | 60 minutes (PROPOSED) | `GUEST_MANUAL_REVIEW_INITIAL_REVIEW_MINUTES` |
| Resolution | 24 hours = 1440 minutes (PROPOSED) | `GUEST_MANUAL_REVIEW_RESOLUTION_MINUTES` |

A case is "at risk" from 80 percent of a window and "breached" past it. `fintech:guest-manual-review-sla --emit-breaches` (scheduled every five minutes, inert while the flag is off) writes one `guest_review.sla_breached` outbox event and one log line per case and SLA type.
**A breach never cancels, refunds or escalates.** Escalation is a human decision. No notification channel exists yet (owner decision).

## 6. Flows

### 6.1 Triage and release
1. `flag()` opens the case (`pending_review`) when a guest order has no deposit address or the provider requires verification. The guest sees the neutral notice and the order reference, never a fabricated deposit instruction.
2. Operations `assign` and `review` (`in_review`).
3. When a valid deposit address exists, `resolve` (`resolved_release`) sets `orders.manual_review_resolved_at`; the guest sees normal deposit instructions. `resolve` refuses when there is no valid address or the order is not an awaiting-deposit guest order.

### 6.2 Cancellation
`cancel` (operations) goes `in_review -> cancel_requested -> cancelled` and calls the existing `OrderService::cancel`. No provider call is made. If the provider executed or a deposit was seen, the `refund_required` reconciliation case is opened or reused and linked.
A guest cancelling their own order moves `pending_review`, `in_review`, `cancel_requested` and `cleared` cases to `cancelled` with the system actor. Cases in compliance or refund states stay open (audit entry only).

### 6.3 Refund (record-only)
1. Operations `recommend-refund` (asset, network, amount as decimal string, destination, reason code). The destination is stored only as a keyed HMAC and its last four characters.
2. Finance (not the recommender) `approve-refund` or `reject-refund`.
3. The refund is executed **outside the system** by an authorised person.
4. Finance (not the approver) `record-refund` with the external transaction reference and the executed amount. The amount must equal the approved amount to 8 decimal places, otherwise `422 GUEST_REVIEW_REFUND_AMOUNT_MISMATCH` (audited, state unchanged; revoke and re-approve). A transaction reference already used on another case is refused. Recording closes the linked `refund_required` reconciliation case.
The system never promises, initiates or auto-executes a refund.

### 6.4 Escalation and compliance
Operations `escalate` with a reason code (manual only). A compliance officer (not the escalator) decides: `clear`, `hold` or `report_escalate` (external report pending, with an owner). The system files no external report and reaches no legal conclusion; reporting is a human procedure defined by counsel.
The guest-facing view is unchanged during hold: the same neutral message and order reference, no reason.

### 6.5 What happens when the flag is turned off
See the activation checklist section "In-flight cases on disable".

## 7. Audit

Every case creation, assignment, transition, SoD attempt, amount-mismatch attempt, SLA breach and guest-cancel sync writes an append-only, hash-chained row to `guest_review_audit_entries` (order uuid, actor id and role, codes, hashes, note length; no PII). `guest_review_transitions` is also append-only (triggers).
`fintech:guest-review-audit-verify` exits 1 on a broken chain. A database owner can still bypass triggers; external signed checkpoints are the production mitigation (not implemented).

## 8. API

Base path `/api/v1/admin/guest-manual-review`; middleware `admin` + flag (503 `GUEST_MANUAL_REVIEW_DISABLED` while off) + one permission per route. Full contract: `openapi/admin-guest-manual-review-v1.yaml`.

| Method and path | Permission |
|---|---|
| GET `/cases`, GET `/cases/{id}`, GET `/dashboard` | `view-guest-manual-review` |
| POST `/cases/{id}/assign`, `/review` | `review-guest-manual-review` |
| POST `/cases/{id}/escalate` | `escalate-guest-manual-review` |
| POST `/cases/{id}/compliance-decision` | `decide-guest-compliance-hold` |
| POST `/cases/{id}/recommend-refund` | `recommend-guest-refund` |
| POST `/cases/{id}/approve-refund`, `/reject-refund` | `approve-guest-refund` |
| POST `/cases/{id}/record-refund` | `record-guest-refund` |
| POST `/cases/{id}/cancel` | `cancel-guest-manual-review-order` |
| POST `/cases/{id}/resolve` | `resolve-guest-manual-review` |

Notes (max 500 characters) are scanned and refused if they look like personal data (`GUEST_REVIEW_NOTE_CONTAINS_PERSONAL_DATA`). Responses never contain the refund destination, guest data or compliance reasons exposed to guests.

## 9. Commands

| Command | Purpose | Notes |
|---|---|---|
| `php artisan fintech:guest-manual-review-readiness` | Checklist PASS / FAIL / NEEDS_OWNER | read-only, exit 1 until all PASS |
| `php artisan fintech:guest-manual-review-sla [--emit-breaches]` | At-risk and breached cases | scheduled every 5 min; inert while flag off |
| `php artisan fintech:guest-manual-review-report [--all]` | Guest orders in review | read-only |
| `php artisan fintech:guest-review-audit-verify` | Verify audit hash chain | read-only, exit 1 if broken |

## 10. Configuration

| Key (env) | Default |
|---|---|
| `fintech.guest.manual_review.enabled` (`GUEST_MANUAL_REVIEW_ENABLED`) | **false** |
| `...sla.initial_review_minutes` (`GUEST_MANUAL_REVIEW_INITIAL_REVIEW_MINUTES`) | 60 (PROPOSED) |
| `...sla.resolution_minutes` (`GUEST_MANUAL_REVIEW_RESOLUTION_MINUTES`) | 1440 (PROPOSED) |
| `...sod.strict` (`GUEST_MANUAL_REVIEW_SOD_STRICT`) | true |
| `...readiness.min_per_role` | operations_reviewer 2, finance_approver 2, compliance_officer 1 |
| `...readiness.*` owner references (`GUEST_MANUAL_REVIEW_TESTS_ATTESTATION`, `_NOTIFY_CHANNEL`, `_REFUND_POLICY_REF`, `_LEGAL_REVIEW_REF`) | empty (NEEDS_OWNER) |

## 11. Limits of this design

No legal policy is encoded and no compliance is claimed. Sanctions lists, thresholds, jurisdiction rules, retention periods and external-reporting procedure need qualified legal and compliance approval.
