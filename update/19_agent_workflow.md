# Agentic Development Workflow

## Stage 1 --- Repository discovery

Agent must inspect: - directory structure; - package manager; -
application entrypoints; - environment configuration; - database
migrations; - existing models; - controllers/services; - queues; -
tests; - Docker/deployment; - authentication; - wallet/exchange code.

Do not assume Laravel, Node, Python, Java, or any other framework.

## Stage 2 --- Architecture map

Produce: - current architecture; - existing exchange flow; - data
flow; - external integrations; - gaps against these documents.

## Stage 3 --- Vertical slice

Implement one complete flow:

``` text
Quote
 -> Accept
 -> Deposit
 -> Confirm
 -> Provider Execute
 -> Settlement
 -> Ledger
 -> Reconciliation
```

Use sandbox/test environments where available.

## Stage 4 --- Hardening

Add: - idempotency; - concurrency control; - retries; - circuit
breakers; - audit; - monitoring; - error handling.

## Stage 5 --- Provider abstraction

Implement one provider adapter first.

Then add the second provider using the same interface.

## Stage 6 --- Financial verification

Run: - unit tests; - integration tests; - failure injection; -
reconciliation tests; - ledger invariant tests.

## Stage 7 --- Security review

Review: - authentication; - authorization; - secrets; - webhook
validation; - wallet/custody; - PII; - logging; - admin actions.

## Stage 8 --- Release

Production release requires: - legal/compliance gate; - provider
production approval; - backup test; - monitoring; - rollback plan; -
incident runbook.

## Suggested agent roles

### Architect Agent

Maps current codebase and proposes minimal architecture changes.

### Exchange Agent

Implements quote/order logic.

### Liquidity Agent

Implements provider adapters and routing.

### Ledger Agent

Implements/reviews double-entry accounting.

### Compliance Agent

Implements configurable KYC/AML/risk workflows.

### Security Agent

Performs security review.

### QA Agent

Creates failure and financial-invariant tests.

### DevOps Agent

Handles deployment, monitoring and recovery.

Agents must not independently change legal policy or production
financial limits.
