# Business Model

## 1. Business proposition

Provide fast, transparent digital-asset conversion through a branded
platform while sourcing liquidity and settlement from vetted external
providers.

The platform's competitive advantages should be: 1. simple conversion
UX; 2. competitive executable pricing; 3. reliable settlement; 4.
transparent fees; 5. strong support; 6. multiple liquidity providers; 7.
auditable accounting.

Do not compete by promising unrestricted access, anonymous transactions,
or regulatory avoidance.

## 2. Revenue

### Spread

Provider executable result: - customer sends 1,000 USDT - provider
execution value = 998.70 USDC

Customer quote: - customer receives 996.70 USDC

Gross platform margin: - 2.00 USDC

### Explicit fee

Example only: - provider output = 998.70 USDC - platform fee = 2.00
USDC - customer output = 996.70 USDC

The final pricing model must be configured per jurisdiction, provider
agreement, asset and transaction type.

## 3. Unit economics

Track: - gross volume; - gross spread revenue; - explicit fee revenue; -
provider fees; - network fees; - payment fees; - refunds/losses; -
compliance costs; - support costs; - infrastructure; - chargebacks where
applicable; - net contribution margin.

Formula:

Net contribution = gross revenue - provider costs - network/settlement
costs - payment costs - transaction losses - variable compliance/support
costs

## 4. \$5,000 working-capital strategy

The \$5,000 is the initial operating reserve.

Illustrative allocation: - \$2,000 active settlement/working reserve -
\$2,000 protected reserve - \$1,000 contingency

Do not transfer the entire reserve to a new provider.

Initial provider exposure should be capped at a small percentage of
total capital and increased only after successful testing and
contractual due diligence.

## 5. Liquidity model

Use a liquidity abstraction layer:

Customer -\> Exchange -\> Quote Engine -\> Liquidity Router -\> Approved
Provider -\> Settlement

Long-term: Provider A + Provider B + Provider C

The router selects the best executable net result, not simply the best
displayed price.

## 6. Target customers

Start with a narrow, legally permitted segment: - verified
individuals; - small businesses; - freelancers; - digital businesses; -
crypto-native businesses where permitted.

Later: - institutional clients; - B2B API clients; - white-label
clients.

## 7. KPIs

Track daily: - quote requests; - quote acceptance rate; - completed
trades; - failed trades; - average trade size; - gross volume; - gross
margin; - net margin; - settlement time; - provider failure rate; -
reconciliation breaks; - support tickets; - suspicious transactions; -
customer acquisition cost; - repeat customer rate.

## 8. Business risks

### Counterparty risk

Provider disappears or fails to settle.

Mitigation: - KYB and legal verification; - contracts; - settlement
limits; - multiple providers; - small initial exposure; - protected
settlement mechanisms where available.

### Market risk

Quote changes before execution.

Mitigation: - short quote TTL; - firm quote/lock where available; -
re-quote on expiry.

### Blockchain risk

Wrong network, delayed confirmation, chain reorganization, token
contract confusion.

Mitigation: - whitelist networks/contracts; - confirmation policy; -
transaction monitoring; - manual exception workflow.

### Compliance risk

Unsupported country, sanctions exposure, inadequate KYC/AML.

Mitigation: - jurisdiction matrix; - customer screening; - transaction
monitoring; - manual review; - audit logs.

### Operational risk

Provider outage or webhook failure.

Mitigation: - retries; - idempotency; - circuit breakers; - provider
failover; - reconciliation.

## 9. Launch rule

No production customer funds until: - legal structure approved; -
provider contracts signed; - KYC/AML responsibilities documented; -
settlement flow tested; - ledger reconciles; - security review
completed; - disaster recovery tested; - support and incident procedures
exist.
