# Guest manual review: operator SOP (DRAFT for owner and counsel review)

Status: DRAFT written by engineering. It is not approved, it is not legal advice, and it does not claim compliance with any law.
The owner must have it reviewed and approved by qualified legal and compliance counsel before `GUEST_MANUAL_REVIEW_ENABLED` is set to true.
`php artisan fintech:guest-manual-review-readiness` reports this file as present only. Approval is a separate readiness item (`legal_review`, NEEDS_OWNER).

Scope: guest orders that have no usable deposit address, or whose provider requires verification, while the feature flag is on.
Guest Exchange stays protected: no registration, KYC or document upload is ever requested from the guest by this workflow.

## 1. Rules for every operator

1. Refer to a case only by the order reference (the order UUID) and the case id. Never copy names, emails, phone numbers, ID numbers,
   wallet addresses or transaction hashes into notes. The system rejects obvious patterns, but it cannot catch everything.
2. Never tell a guest why a case is on compliance hold, and never use the word "suspicious" or any similar wording in any message to a guest.
   The guest only ever sees the neutral pending-verification message and their order reference.
3. Never ask the guest for documents. If a provider requires more verification for one transaction, the provider asks; record the fact in the case.
4. You cannot approve your own work. The system refuses it (HTTP 403, stable `GUEST_REVIEW_SOD_*` codes) and records the attempt.
5. Refund is a recorded manual case. The system never moves money. A refund is executed outside the system by an authorised person and recorded afterwards.

## 2. Roles

| Role | Does | Cannot |
|---|---|---|
| Operations reviewer (`operations_reviewer`) | Assign, start review, escalate to compliance, recommend a refund, cancel an order in review, resolve (release) | Approve or reject a refund, record a refund, decide a compliance hold |
| Compliance officer (`compliance_officer`) | Decide an escalated case (clear, hold, external report pending) | Approve refunds, triage, cancel |
| Finance approver (`finance_approver`) | Approve or reject a refund recommendation, record the externally executed refund | Triage, escalate, decide compliance |
| Auditor | Read cases and the dashboard | Any action |

Separation of duties (see `GUEST_MANUAL_REVIEW_WORKFLOW.md`): recommender is not approver; approver is not recorder; the escalator is not the compliance decider;
the compliance decider is not a refund approver; in strict mode one person cannot act in two of the three duty groups on the same case.

## 3. Targets (PROPOSED by the owner, to be confirmed)

- Initial review within 60 minutes of the case opening.
- Resolution within 24 hours.
- `php artisan fintech:guest-manual-review-sla` lists cases at 80 percent of a window and past it. A breach emits one notification event. Nothing acts automatically:
  escalation is a human decision.

## 4. Procedures (outline; counsel to complete)

1. **Triage.** Open the case, start review (`review`). Check provider status for the order reference through the provider channel.
2. **Address now exists.** If a valid deposit address has been provisioned, `resolve` releases the guest to the normal deposit screen.
   The system refuses `resolve` when there is no valid address. Never type an address into a note.
3. **Cancel.** `cancel` uses the normal order cancel. If funds may have been received, the refund-review case is opened or linked automatically.
   Any provider-side cancel is a manual step you perform and note (without personal data).
4. **Refund.** Operations recommends (asset, network, amount, destination, reason). Only a keyed hash and the last four characters of the destination are stored.
   Finance approves or rejects with a reason. Finance (a different person) executes the refund outside the system, then records the external transaction reference and the executed amount.
   The executed amount must equal the approved amount (8 decimal places). A mismatch is refused and needs a new approval. Recording closes the linked refund-review reconciliation case.
5. **Escalation.** Operations escalates with a reason code. A compliance officer decides: clear, hold, or external report pending.
   External reporting, if any, is a human-run procedure defined by legal counsel. The system records only that it is pending and who owns it; it files nothing and concludes nothing.
6. **On hold.** The order stays in the neutral pending-verification state. The guest can still cancel their own order.

## 5. Open items for the owner and counsel

- Approve or replace this SOP; define the external reporting procedure, retention periods and the sanctions, AML and jurisdiction rules that apply.
- Staffing: at least the readiness minimums per role (2 operations, 2 finance, 1 compliance).
- Notification and on-call channel for SLA breaches.
- Refund policy (who may be refunded, to where, limits, how the destination is verified).
