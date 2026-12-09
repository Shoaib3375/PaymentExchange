# Guest manual review: operator SOP

> **DRAFT: requires legal/compliance and operations approval.**
> Written by engineering. It is not approved, it is not legal advice, and it does not claim compliance with any law or regulation.
> Do not use it to operate until the owner has had it approved by qualified legal and compliance counsel and by operations leadership,
> and before `GUEST_MANUAL_REVIEW_ENABLED` is set to true. Items in [square brackets] are placeholders the owner must define.
> `php artisan fintech:guest-manual-review-readiness` only checks that this file exists; approval is a separate readiness item (`legal_review`, NEEDS_OWNER).

Scope: guest orders held in manual review because no deposit address is available or the provider requires verification, while the feature flag is on.
Guest Exchange is protected: this procedure never requests registration, KYC or documents from a guest.
Technical reference: `GUEST_MANUAL_REVIEW_OPERATIONS.md`.

## 1. Never do this

1. Never contact a guest to ask for documents, identity data, selfies or proof of funds. If a provider needs more verification for one transaction, the provider asks. Record the fact in the case.
2. Never promise or imply a refund to a guest. Refund is a recorded manual case that needs a recommendation, an independent approval and an independent execution record.
3. Never record personal data in a note or anywhere in the case: no names, emails, phone numbers, ID numbers, full wallet addresses or transaction hashes. Refer to the order reference (order UUID) and case id only. The system rejects obvious patterns but cannot catch everything.
4. Never tip off. Never tell a guest, or anyone outside the authorised roles, that a case is on compliance hold, escalated, or subject to any report. Never use the words "suspicious" or similar in any message to a guest. The guest sees only the neutral pending-verification message and their order reference.
5. Never give deposit instructions for an order that has no valid deposit address, and never type an address into a note.
6. Never act on a case where the system would refuse you for separation of duties; do not look for a workaround (a colleague's login, a second account).
7. Never move money outside the approved refund procedure, and never treat the system as having moved money. It records only.

## 2. Roles

| Role | Does | Cannot |
|---|---|---|
| Operations reviewer | Assign, start review, escalate, recommend refund, cancel, resolve (release) | Approve or record a refund; decide a compliance hold |
| Compliance officer | Decide an escalated case (clear, hold, external report pending) | Triage, cancel, approve refunds |
| Finance approver | Approve or reject a recommended refund; record the externally executed refund | Triage, escalate, decide compliance |
| Auditor | Read only | Any action |

Separation of duties: the recommender is not the approver; the approver is not the recorder; the escalator is not the compliance decider; a compliance decider is not a refund approver; in strict mode one person does not act in two duty groups on the same case. The system enforces these and records refused attempts.

## 3. Shift and on-call (placeholders, owner to define)

| Item | Value |
|---|---|
| Coverage hours for operations reviewers | [to be defined by owner] |
| Coverage hours for compliance officer | [to be defined by owner] |
| Coverage hours for finance approver | [to be defined by owner] |
| On-call rota and escalation contact | [to be defined by owner] |
| Notification channel for SLA breaches | [to be defined by owner; none exists today] |
| Handover time and method | [to be defined by owner] |
| Minimum staffing for strict separation of duties | at least 2 operations reviewers, 2 finance approvers, 1 compliance officer (readiness default; owner to confirm) |

## 4. Targets (PROPOSED, to be confirmed by the owner)

- Initial review within **60 minutes** of the case opening (PROPOSED).
- Resolution within **24 hours** (PROPOSED).
- The dashboard and `fintech:guest-manual-review-sla` show cases at 80 percent of a window and past it. A breach emits one notification event. Nothing happens automatically: no cancel, refund or escalation. These are human decisions.

## 5. Triage steps

1. Open the oldest case first (oldest-first list). Check the SLA indicator.
2. Assign yourself (`assign`) and start review (`review`). Only one person owns triage at a time.
3. Identify the reason code: `NO_DEPOSIT_ADDRESS`, `PROVIDER_VERIFICATION_REQUIRED` or `PROVIDER_UNAVAILABLE`.
4. Check the evidence (section 6). Decide: release, wait, cancel, escalate, or recommend refund.
5. Record the outcome through the action. Use a short note with codes only, no personal data.

## 6. Evidence to check

| Evidence | Where | Notes |
|---|---|---|
| Order status and reference | Admin order view, case `order_reference` | Must be an awaiting-deposit guest order to release |
| Provider execution status | Provider channel / existing provider status tooling | Never from the guest |
| Whether a valid deposit address now exists | Order view; `resolve` also checks this and refuses otherwise | |
| Whether a deposit was seen on chain or reported by the provider | Existing deposit tracking, reconciliation case `refund_required` | Do not copy hashes or addresses into notes |
| Linked reconciliation case | Case `reconciliation_case_id` | |
| Linked monitoring case | Case `monitoring_case_ref` | Read-only reference; the workflow does not write to monitoring |
| Case history | Case transitions | |

## 7. Procedures

### 7.1 Address now exists: release
`resolve`. The system refuses when there is no valid address. After release the guest sees normal deposit instructions.

### 7.2 Cancel
`cancel` uses the normal order cancel. No provider call is made: if a provider-side cancel is needed, an authorised person does it manually and the case note says "provider cancel done" (no details). If funds may have been received, the refund-review case is opened or linked automatically.

### 7.3 Escalation
Operations `escalate` with a reason code when the case needs compliance attention. Do not discuss the reason with the guest. A compliance officer, who did not escalate it, decides:
- `clear`: back to review or release.
- `hold`: stays in neutral pending verification; the guest may still cancel their own order.
- `report_escalate`: external report pending with a named owner. The external reporting procedure, who files, and deadlines are defined by counsel [owner to define]. The system files nothing and reaches no legal conclusion.

### 7.4 Refund
1. Operations recommends: asset, network, amount, destination, reason code (`LATE_DEPOSIT`, `PROVIDER_FAILURE`, `CANCELLED_WITH_FUNDS`, `COMPLIANCE_RELEASE`, `OTHER`). Only a keyed hash and the last four characters of the destination are stored, so the destination must be taken from the provider or deposit evidence at execution time [owner to define the destination verification and handling policy].
2. Finance (a different person) approves or rejects with a reason code.
3. An authorised person executes the refund outside the system [owner to define who, from which account, with what controls].
4. Finance (not the approver) records the external transaction reference and the executed amount. The amount must equal the approved amount to 8 decimal places. A mismatch is refused: revoke the approval and obtain a new one.

### 7.5 Refund evidence to retain
Case id, order reference, recommendation (asset, network, amount, reason code), approval record, external transaction reference, executed amount, reconciliation case closure. The destination itself is not stored by the system; whether and where it is retained is an owner and counsel decision.

## 8. Handoffs

- Shift change: list open cases by state and SLA status; hand over any case in `escalated_compliance`, `compliance_hold`, `external_report_pending` or refund states by case id only, through the channel [to be defined].
- Operations to compliance: escalate in the system; do not copy details into chat or email.
- Operations to finance: recommend in the system; finance reads the case, not a message.
- Finance to the person executing the refund: by case id and approved amount [procedure to be defined].

## 9. Training checklist (to complete before activation)

- [ ] Read this SOP and the operations guide; sign-off recorded [owner to define where].
- [ ] Understand what the guest sees and what must never be said to a guest.
- [ ] Understand no-documents, no-registration, no-KYC for guests.
- [ ] Practise every action on a non-production environment with test data.
- [ ] Practise a refused separation-of-duties attempt and understand the error codes.
- [ ] Practise refund recommend, approve, record, amount mismatch and revoke.
- [ ] Understand the note rules (codes only, no personal data).
- [ ] Understand the escalation and external-report ownership defined by counsel.
- [ ] Know the shift, handover and on-call arrangements.
- [ ] Know that the SLA targets are proposed and that breaches only notify.

## 10. Open items for the owner and counsel

- Approve or replace this SOP; define the external reporting procedure, retention periods, and the sanctions, AML and jurisdiction rules that apply.
- Define staffing, shift coverage, on-call and the notification channel.
- Define the refund policy: who may be refunded, to where, limits, how the destination is verified and whether it may be retained.
- Confirm or change the SLA targets (60 minutes and 24 hours are PROPOSED).

## Addendum A (DRAFT): screening pauses

DRAFT. Needs owner and counsel approval with the rest of this SOP. See `COMPLIANCE_INTEGRATIONS.md`.

When `fintech.compliance.fail_closed.enabled` is on and `guest_order` is in `fintech.compliance.sanctions.required_products` (both off and empty by default), the screening gate can pause a guest order before a deposit address is provisioned. The case opens with `reason_code` `SCREENING_UNAVAILABLE` (screening could not be completed) or `SCREENING_HIT` (the driver returned a match).

- The guest sees only the neutral pending-verification message. Do not tell the guest that screening is involved, and do not contact the guest about a hit without compliance instruction.
- `SCREENING_HIT`: escalate to the Compliance Officer (`escalate`). The compliance decision and any external reporting follow the procedure defined by counsel.
- `SCREENING_UNAVAILABLE`: confirm that the screening provider is available again and record the re-screen outcome in a note (codes only). Release only on a definitive clear result.
- Release: the existing `resolve` action (`resolved_release`). It clears the pause. Provisioning the deposit address afterwards is the same operator step as for any other manual-review order.
- Refund or cancel: use the existing actions. Nothing is cancelled or refunded automatically.
