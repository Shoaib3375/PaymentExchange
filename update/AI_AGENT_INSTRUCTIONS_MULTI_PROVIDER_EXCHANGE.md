# AI Agent Instructions — Multi-Provider Digital Asset Exchange

## Mission

You are an AI coding agent working on an existing digital-asset exchange application.

Extend the existing exchange by adding **Changelly** and **SimpleSwap**, while preserving the **already-implemented ChangeNOW integration**.

Target architecture:

```text
Customer
   |
Exchange API
   |
Quote / Order Engine
   |
Liquidity Router
   +---- ChangeNOW   [EXISTING]
   +---- Changelly   [NEW]
   +---- SimpleSwap  [NEW]
   |
Order + Ledger + Reconciliation
```

## 1. Non-negotiable rules

### Inspect before modifying

Before writing code, inspect the repository and identify:

- existing ChangeNOW integration
- quote/order lifecycle
- deposit and transaction handling
- ledger/accounting
- fees
- webhooks and background jobs
- authentication/authorization
- admin/operations
- tests
- configuration and secrets handling

Do not assume any framework, language, database, or architecture until the repository proves it.

### Preserve ChangeNOW

ChangeNOW is already implemented and is the baseline provider.

Do not rewrite it, replace it, or create a second ChangeNOW implementation.

If a common provider interface is needed, wrap/adapt the existing implementation with the smallest safe change.

### Financial correctness

Never use binary floating point for monetary values, rates, fees, balances, or ledger amounts.

Use the project's existing precise decimal/money implementation. If none exists, introduce one appropriate to the existing stack.

### Idempotency

All financial mutations must be idempotent:

- order creation
- provider transaction creation
- deposits
- webhooks
- status transitions
- settlement
- refunds
- ledger postings
- reconciliation

Duplicate or out-of-order provider events must never create duplicate financial effects.

### No silent repricing

Once a customer accepts a quote:

- persist the quote
- persist the selected provider
- persist provider references
- persist the accepted terms
- enforce quote expiry

Never silently change the provider or customer output after funds have been deposited.

### Compliance

Do not implement KYC, AML, sanctions, geographic, or transaction-monitoring bypasses.

Compliance decisions must be explicit and auditable.

---

## 2. Provider abstraction

Create or adapt a provider abstraction without unnecessary refactoring.

Conceptual capabilities:

```text
getCurrencies()
getNetworks()
getPairs()
getQuote()
getLimits()
createTransaction()
getTransactionStatus()
getTransactionDetails()
handleWebhook()       // only where supported
cancelTransaction()   // only where actually supported
```

Do not fake unsupported capabilities. Represent them explicitly.

Provider-specific API structures must stay inside provider adapters.

---

## 3. Normalized provider models

Use normalized internal representations.

### Quote

```text
ProviderQuote
- provider
- providerQuoteId
- fromAsset
- fromNetwork
- toAsset
- toNetwork
- inputAmount
- expectedOutputAmount
- rate
- providerFee
- networkFee
- platformFee
- totalCost
- minimumInput
- maximumInput
- quoteType
- expiresAt
- rawReference
- createdAt
```

### Transaction

```text
ProviderTransaction
- internalOrderId
- provider
- providerTransactionId
- status
- depositAddress
- depositMemo/tag
- expectedDepositAmount
- expectedOutputAmount
- refundAddress
- refundMemo/tag
- expiresAt
- rawProviderStatus
- createdAt
- updatedAt
```

Adapt field names to the existing codebase.

---

## 4. ChangeNOW

Treat ChangeNOW as:

```text
STATUS = EXISTING / PRODUCTION
```

First understand its current implementation.

Document:

- quote flow
- transaction creation
- deposit handling
- status handling
- webhooks/polling
- refunds
- errors
- ledger integration

Only make the minimum changes required to integrate it with the common provider/router layer.

Do not duplicate its API calls or credentials.

---

## 5. Changelly

Implement a dedicated Changelly adapter.

Encapsulate:

- authentication/signing
- currency discovery
- pair discovery
- quote/amount calculation
- limits
- fixed-rate transaction creation
- floating-rate transaction creation
- transaction status
- status mapping
- provider errors
- KYC/AML hold states
- refund/expired states

Never expose Changelly-specific response structures to controllers or frontend code.

Credentials and signing keys remain server-side.

Use the current official API documentation rather than guessed endpoints.

Official docs:

https://docs.changelly.com/

---

## 6. SimpleSwap

Implement a dedicated SimpleSwap adapter.

Encapsulate:

- API authentication
- currencies
- pairs
- estimates
- ranges/limits
- fixed-rate exchange creation
- floating-rate exchange creation
- exchange status
- provider-specific errors
- refund handling
- provider metadata

Do not leak SimpleSwap API structures into domain models, controllers, frontend code, or ledger code.

Use current official documentation:

https://simpleswap.io/affiliate-program/help-center/article/public-api-guide

---

## 7. Quote routing

For a request such as:

```text
1000 USDT -> USDC
```

the router must:

1. Validate asset and network.
2. Determine eligible providers.
3. Query eligible providers concurrently where appropriate.
4. Normalize responses.
5. Reject invalid/stale/out-of-range quotes.
6. Calculate executable customer output.
7. Include provider/network/platform costs.
8. Apply risk and exposure rules.
9. Rank providers.
10. Return the best valid quote.

Do not choose based only on raw displayed rate.

The routing decision must be persisted.

Conceptually:

```text
provider output
- provider costs
- network costs
- platform economics
- risk adjustments
= executable result
```

Start with deterministic routing. Do not introduce ML unnecessarily.

---

## 8. Provider eligibility

A provider quote is eligible only when:

- provider is enabled
- asset is supported
- network is supported
- direction is supported
- amount is within limits
- quote is valid
- provider health is acceptable
- customer/jurisdiction rules permit use
- exposure limits permit use

Make eligibility explicit and testable.

---

## 9. Quote lifecycle

Use a clear quote lifecycle, adapted to the existing application:

```text
CREATED -> VALID -> ACCEPTED
             |
             +-> EXPIRED
```

Persist:

- quote ID
- provider
- provider quote/reference
- source asset/network
- destination asset/network
- input amount
- output amount
- fees
- quote type
- creation time
- expiry time

Accepted quotes must be immutable.

---

## 10. Order lifecycle

Use an explicit state machine. Suggested states:

```text
CREATED
QUOTED
ACCEPTED
AWAITING_DEPOSIT
DEPOSIT_DETECTED
CONFIRMING
COMPLIANCE_REVIEW
PROVIDER_PENDING
PROVIDER_PROCESSING
SETTLING
COMPLETED
REFUND_PENDING
REFUNDED
FAILED
EXPIRED
MANUAL_REVIEW
```

Adapt these to existing order states.

Every transition must record:

- previous state
- new state
- reason
- timestamp
- actor/system
- provider reference where applicable

Reject invalid transitions.

---

## 11. Status mapping

Provider-specific statuses must be translated at the adapter boundary:

```text
Provider status
      |
Provider adapter
      |
Normalized internal status
```

Do not scatter code such as:

```text
if provider == changelly ...
if provider == simpleswap ...
```

throughout controllers and business logic.

Store original provider status for diagnostics and reconciliation.

---

## 12. Webhooks and polling

For webhooks:

- authenticate/verify signatures where supported
- validate payloads
- store raw event metadata
- assign unique event/idempotency keys
- tolerate duplicate delivery
- tolerate out-of-order events
- prevent duplicate financial effects

Where webhooks are unavailable, use controlled polling with rate-limit awareness.

Webhook handlers must not blindly mutate balances. Route events through the order/domain/ledger workflow.

---

## 13. Provider transaction creation

Preferred flow:

```text
Validate quote
    |
Validate destination
    |
Re-check quote expiry
    |
Re-check provider eligibility
    |
Create provider transaction
    |
Persist provider reference/instructions
    |
Transition order atomically
```

If the provider transaction succeeds but the local persistence operation fails, recovery must be possible through idempotency and reconciliation.

---

## 14. Deposits

Separate blockchain/payment detection from provider status.

```text
Deposit detection
      |
Deposit record
      |
Confirmations / screening
      |
Order processing
```

Handle:

- wrong network
- wrong asset
- underpayment
- overpayment
- duplicate transaction
- insufficient confirmations
- suspicious transaction
- expired order
- provider mismatch

Do not equate "deposit detected" with "safe to settle."

---

## 15. Ledger

The ledger is the accounting source of truth.

Use double-entry accounting.

Never implement financial balance changes as unexplained direct mutations.

Every movement must produce balanced postings.

Corrections must use compensating entries.

Historical financial entries must not be deleted.

Invariant:

```text
sum(debits) == sum(credits)
```

for every balanced journal.

---

## 16. Fees and margin

Keep separate:

```text
provider fee
network fee
platform fee
platform spread/margin
customer input
provider output
customer output
```

Every completed order must be explainable:

```text
What did the customer send?
Which provider was selected?
What did the provider charge?
What network costs occurred?
What did the customer receive?
What was platform revenue?
What was net contribution?
```

---

## 17. Exposure limits and circuit breakers

Support configurable provider controls where compatible with the existing system:

```text
provider_transaction_limit
provider_daily_limit
provider_unsettled_exposure_limit
provider_failure_threshold
provider_timeout_threshold
```

Do not route unlimited volume to one provider.

Provider health can move through:

```text
HEALTHY -> DEGRADED -> DISABLED
                    |
                    v
                 HALF_OPEN
                    |
                    v
                 HEALTHY
```

Automatic and manual disablement must be auditable.

---

## 18. Database

Inspect the existing schema before creating anything.

Possible provider entities:

```text
liquidity_providers
provider_credentials
provider_quotes
provider_transactions
provider_events
provider_health
provider_limits
```

Reuse equivalent existing structures.

Migrations must follow repository conventions and be reversible where supported.

Never store plaintext secrets unnecessarily.

---

## 19. Admin and operations

Authorized admins should be able to:

- enable/disable providers
- inspect provider health
- inspect provider transactions
- inspect provider errors
- configure limits
- inspect routing decisions
- inspect failed orders
- inspect reconciliation breaks
- send orders to manual review
- perform approved recovery actions

All privileged financial actions require audit logs.

---

## 20. Observability

Use structured logs/metrics for:

```text
provider.quote.request
provider.quote.success
provider.quote.failure
provider.transaction.create
provider.transaction.failure
provider.status.update
provider.webhook.received
provider.webhook.rejected
provider.timeout
provider.rate_limit
order.manual_review
order.completed
order.refunded
reconciliation.break
```

Never log API keys, private keys, authentication tokens, or unnecessary sensitive customer data.

Use correlation IDs:

```text
request_id
quote_id
order_id
provider_transaction_id
```

---

## 21. Error normalization

Normalize provider failures into internal categories such as:

```text
VALIDATION_ERROR
UNSUPPORTED_ASSET
UNSUPPORTED_NETWORK
AMOUNT_OUT_OF_RANGE
QUOTE_EXPIRED
PROVIDER_UNAVAILABLE
PROVIDER_TIMEOUT
PROVIDER_RATE_LIMIT
PROVIDER_REJECTED
AML_HOLD
KYC_REQUIRED
INVALID_ADDRESS
DUPLICATE_TRANSACTION
SETTLEMENT_FAILURE
UNKNOWN_PROVIDER_ERROR
```

Keep provider-specific diagnostic details internally.

Do not expose raw provider errors to customers when they reveal sensitive implementation details.

---

## 22. Security

Provider credentials must be:

- server-side only
- securely stored
- excluded from source control
- excluded from logs
- rotated when supported

For signed APIs:

- implement the exact official signing algorithm
- use canonical payloads
- validate timestamps/nonces where required
- prevent replay
- test official examples

Never expose provider credentials to the frontend.

---

## 23. Testing

Every provider must have:

### Unit tests

- authentication/signing
- quote normalization
- pair normalization
- amount conversion
- fee calculation
- limits
- status mapping
- error mapping
- idempotency

### Integration tests

- quote retrieval
- transaction creation
- status retrieval
- webhook processing
- timeout
- provider error
- duplicate webhook
- out-of-order webhook

Use mocks/fixtures for tests that would otherwise move real funds.

### Routing tests

Given quotes from:

```text
ChangeNOW
Changelly
SimpleSwap
```

verify normalization and deterministic ranking.

### Financial tests

Verify ledger balance invariants and retry safety.

---

## 24. Mandatory failure tests

Explicitly test:

1. ChangeNOW works while others fail.
2. Changelly works while others fail.
3. SimpleSwap works while others fail.
4. All providers fail.
5. Quote expires before acceptance.
6. Provider transaction creation fails.
7. Provider transaction succeeds but response is lost.
8. Duplicate webhook arrives.
9. Webhook arrives before polling.
10. Polling sees a newer state than webhook.
11. Wrong network deposit.
12. Wrong asset deposit.
13. Underpayment.
14. Overpayment.
15. Provider AML/KYC hold.
16. Provider refund.
17. Provider transaction expiry.
18. Provider becomes unavailable after quote acceptance.
19. Local database failure during provider transaction creation.
20. Ledger posting retry.
21. Reconciliation mismatch.

---

## 25. No blind provider switching

This is critical.

If an order was routed to ChangeNOW and the customer has already deposited, do not blindly move the customer's funds to Changelly or SimpleSwap after failure.

Use an explicit recovery flow:

```text
Provider failure
      |
Recovery decision
      +-> provider retry
      +-> refund
      +-> approved alternate-provider recovery
      +-> manual review
```

Any alternate-provider recovery must be explicitly supported by the financial, compliance, and reconciliation design.

---

## 26. Configuration

Use the project's existing configuration conventions.

Conceptually:

```text
CHANGENOW_ENABLED
CHANGENOW_API_KEY

CHANGELLY_ENABLED
CHANGELLY_API_KEY
CHANGELLY_PRIVATE_KEY

SIMPLESWAP_ENABLED
SIMPLESWAP_API_KEY
```

Never commit real credentials.

Update `.env.example` or equivalent configuration documentation when appropriate.

---

## 27. Development workflow

### Phase 1 — Discovery

Map:

```text
Existing ChangeNOW adapter:
Existing quote service:
Existing order service:
Existing ledger:
Existing webhook system:
Existing queues/jobs:
Existing provider configuration:
Existing tests:
```

### Phase 2 — Common provider layer

Introduce/adapt the provider interface with minimal change.

Make existing ChangeNOW conform to it.

Run existing tests.

### Phase 3 — Changelly

Implement:

1. configuration
2. authentication
3. currencies
4. pairs
5. quotes
6. limits
7. transaction creation
8. status
9. webhook/polling if supported
10. errors/status mapping
11. tests

### Phase 4 — SimpleSwap

Implement the same sequence.

### Phase 5 — Router

Implement:

```text
query
-> normalize
-> validate
-> rank
-> select
-> persist decision
```

### Phase 6 — Reconciliation

Ensure provider transactions remain recoverable even if webhooks fail.

### Phase 7 — Security review

Check secrets, signatures, authorization, idempotency, replay protection, audit logs, and sensitive-data handling.

### Phase 8 — Production readiness

Verify migrations, rollback, monitoring, alerts, limits, circuit breakers, and operational recovery.

---

## 28. Agent behavior

Do not make large architectural changes merely because they look cleaner.

Prefer:

```text
small change
-> test
-> inspect
-> next change
```

If a major refactor is necessary, first document:

- why it is necessary
- affected modules
- possible breakage
- test plan
- rollback strategy

Preserve existing public contracts unless a migration is explicitly required.

---

## 29. Definition of done

The implementation is complete only when:

- ChangeNOW continues working.
- Changelly provides normalized quotes.
- Changelly can create and track supported transactions.
- SimpleSwap provides normalized quotes.
- SimpleSwap can create and track supported transactions.
- Provider statuses are normalized.
- Provider errors are normalized.
- Routing works across all enabled providers.
- Quote expiry is enforced.
- Provider selection is persisted.
- Financial mutations are idempotent.
- Webhooks/polling are idempotent.
- Ledger postings remain balanced.
- Provider exposure limits work.
- Circuit breakers work.
- Failed transactions have explicit recovery paths.
- Reconciliation can detect mismatches.
- Secrets are protected.
- Important actions are audited.
- Automated tests cover normal and failure paths.
- Existing tests pass.
- No real credentials are committed.
- No compliance bypass is introduced.

---

## 30. Final implementation report

After implementation, report:

### Changed
Files/modules changed.

### Added
Provider adapters, services, migrations, tests, configuration.

### ChangeNOW
What was preserved and what compatibility changes, if any, were required.

### Changelly
Implemented capabilities and unsupported capabilities.

### SimpleSwap
Implemented capabilities and unsupported capabilities.

### Routing
How provider selection works.

### Database
Schema/migrations added.

### Tests
Report unit, integration, routing, ledger, and failure-scenario coverage.

### Security
Credential, signing, webhook, authorization, and audit protections.

### Known limitations
Anything not production-ready.

### Manual configuration
Provider credentials, account verification, webhooks, limits, and deployment configuration.

Never claim production readiness if a critical financial or security path remains untested.
