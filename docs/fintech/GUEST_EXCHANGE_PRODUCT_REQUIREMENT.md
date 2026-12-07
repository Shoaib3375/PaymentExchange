# Guest Exchange: protected product requirement

Recorded: owner instruction, written in chat during Phase 1b (late 2026).
Status: BINDING for all fintech, wallet, governance, reconciliation and investigation work.

## Requirement

Guest Exchange must allow users to exchange supported stablecoins and cryptocurrencies
without mandatory account registration, KYC onboarding, or identity-document uploads by default.

It is an existing, implemented, protected feature. Do not redesign, remove, restrict, or modify
its functionality. Any change to Guest Exchange behavior requires the owner's explicit written approval.

## Rules for engineering work

1. Preserve the existing Guest Exchange experience.
2. Do not introduce mandatory registration or KYC for every guest.
3. Preserve supported stablecoin and cryptocurrency exchange pairs.
4. Respect provider-specific requirements and availability.
5. Maintain applicable AML, sanctions, fraud, and transaction-monitoring controls.
   Which controls apply, and how, is a legal and compliance decision for the owner (see FE-M14 scope).
6. If a provider requires additional verification for a particular transaction, handle that
   explicitly for that transaction. Do not silently change the global Guest Exchange policy.
7. Wallet hardening and governance changes must not break Guest Exchange. Regression tests
   must prove this and must keep passing.

## What this means for the fintech programme

- Governance gates (maker-checker, step-up auth, approval requests) apply to admin financial
  operations. They must not be applied to guest order creation or guest deposits.
- The ledger posting service, hold service, audit observers and investigation API already
  reject or exclude guest records. Those guards are protected behavior and must not be removed.
- Guest records stay out of the investigation API unless the owner authorizes otherwise in writing.
- Any new rule that could block, delay, or add steps to a guest exchange needs written owner approval
  before implementation, even if it is described as AML or fraud hardening.

## Open items for the owner (not decided by engineering)

- Which AML, sanctions, fraud, and transaction-monitoring controls apply to guest transactions, and
  at what thresholds or triggers (legal and compliance decision).
- How provider-required verification for a single transaction should be presented to the guest.
- Whether and when to reinstate the `?status=` filter on `ExchangeRequestController::index`
  (reverted pending Guest Exchange verification; see COMMIT-354b8da-INVESTIGATION.md).

## Legacy create endpoint (owner-approved retirement)

The owner approved retiring the legacy POST guest/exchange flow (it requires full name, national id number, email and an identity document). guest/orders is the canonical guest API and keeps the no-registration, no-KYC, no-document-upload-by-default behavior. The legacy endpoint is deprecated (headers, usage log, off-by-default retirement switch) and is not removed yet. Plan, switch, rollback and owner decisions: [GUEST_LEGACY_EXCHANGE_RETIREMENT.md](GUEST_LEGACY_EXCHANGE_RETIREMENT.md). This is the only approved change to Guest Exchange behavior.
