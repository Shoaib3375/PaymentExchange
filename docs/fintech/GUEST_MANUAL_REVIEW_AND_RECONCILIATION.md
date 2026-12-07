# Guest orders: provider verification, manual review and reconciliation

Status: investigation notes (Part A). Owner decisions 3 and 4 of Phase 1B. Guest Exchange stays protected: no mandatory
registration, no mandatory KYC, no document upload by default. Full evidence: `.agents/tasks/fintech-m00/guest-manual-review-findings.md`.

## Current behaviour (base commit 8be691d)

- A guest order is created in `awaiting_deposit`. `ProvisionDepositAddress` then asks the selected provider for a deposit address.
- If the provider is not routable, returns no execution id, or returns an empty address, the job returns silently. The order stays
  `awaiting_deposit` with `deposit_address = null`. Only a log line records it. There is no retry in these cases.
- The API omits `deposit_instructions` in that case. The wizard then shows `Send your funds`, a spinner with
  `Generating your deposit address…`, and `Waiting for your deposit.` indefinitely. No fabricated address is shown, but the text is
  misleading. This is a safety finding.
- Guest cancel is allowed only from `awaiting_deposit` and does not cancel the provider-side execution. A deposit that arrives
  after cancel is stored in `unmatched_deposits`. Refunds are state changes done by an admin; the provider handles refunds to `refund_address`.

## Reconciliation gaps for guest orders

- `ReconciliationService::reconcileOrderLedger` requires two journal entries for every completed order. Guest orders never post to
  the ledger (INV-GUEST-1), so each completed guest order raises a false `ledger_posting_missing` break.
- Deposit scanning and reconciliation require a deposit address, so orders without one are not tracked beyond the 180-minute stuck-order alert.
- `financial_audit_entries` observers cover deposit and withdraw requests only. Guest order history lives in `order_events`.

## Planned controls (not yet implemented)

- Feature flag `fintech.guest.manual_review.enabled`, default off. It does not exist yet.
- Explicit order states for provider verification and manual review, with a pending-verification message, the order reference,
  and cancel and refund handling. No deposit instructions are shown until a real address exists.
- Guest orders included in reconciliation without a `user_id`, using guest-specific checks instead of ledger entries.
