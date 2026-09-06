# Instructions for Coding Agents

## Mission

Extend the existing exchange software into a safe, auditable,
provider-agnostic digital-asset conversion platform.

## Non-negotiable rules

1.  Do not rewrite the existing application unless explicitly requested.
2.  Inspect the repository before changing architecture.
3.  Preserve existing conventions where reasonable.
4.  Never implement financial amounts using floating point.
5.  Never store secrets in source control.
6.  Never bypass KYC/AML/sanctions controls.
7.  Never hard-code country restrictions.
8.  Never hard-code provider wallet addresses.
9.  All financial mutations must be idempotent.
10. All ledger entries must balance.
11. All provider webhooks must be authenticated and idempotent.
12. Never mark an order completed based solely on an unverified webhook.
13. Never silently re-price an accepted customer order.
14. Never automatically retry a non-idempotent financial operation.
15. Never expose private keys in application code/logs.
16. Add tests for every financial state transition.

## Agent workflow

Before coding: - inspect repository; - identify framework; - identify
database; - identify existing exchange/order/wallet modules; - identify
existing auth; - identify existing payment/blockchain integrations; -
identify current ledger behavior; - produce a gap analysis.

Then: 1. propose smallest change; 2. define affected files; 3.
implement; 4. add tests; 5. run tests; 6. inspect migrations; 7. inspect
security implications; 8. document changes.

## Financial code review checklist

Ask: - Can this operation execute twice? - Can it execute after quote
expiry? - Can two workers process the same event? - Can the ledger
become unbalanced? - Can an order be completed twice? - Can a provider
callback be spoofed? - What happens when provider times out after
execution? - What happens when the blockchain confirms after application
timeout? - What happens if the database commits but the external API
call fails? - Is reconciliation able to repair/identify the state?

## Output expectations

Every implementation task should return: - summary; - files changed; -
migrations; - tests; - security considerations; - rollback notes; -
unresolved assumptions.
