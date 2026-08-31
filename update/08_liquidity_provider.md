# Liquidity Provider and Counterparty Management

## Provider onboarding

Before production: - verify legal entity; - verify ownership/UBO; -
verify regulatory authorization where applicable; - verify operating
jurisdictions; - verify supported assets/networks; - verify KYC/KYB
requirements; - verify custody model; - verify settlement model; -
review contract; - review fees; - review withdrawal/deposit policies; -
review insolvency/default terms; - review security controls; - review
incident history; - establish support contacts; - establish exposure
limits.

## Provider tiers

### Candidate

Research only.

### Approved

Contracted and tested.

### Production

Approved + successful settlement tests + risk signoff.

### Suspended

No new orders; existing orders handled by incident procedure.

## Exposure management

Track: - unsettled amount; - daily volume; - cumulative exposure; -
provider balance; - provider concentration.

Example initial policy: - no single provider gets uncontrolled
exposure; - default limits must be configurable; - any limit increase
requires approval.

## Settlement preference

Prefer mechanisms that reduce unilateral counterparty exposure,
including synchronized/delivery-versus-payment structures where
available and legally/operationally appropriate.

## Provider outage

Circuit breaker: - detect timeout/error threshold; - stop new orders; -
mark provider unavailable; - optionally route to approved alternative; -
notify operations.

## API credential security

-   secrets in a secret manager;
-   no secrets in source control;
-   separate sandbox/production credentials;
-   key rotation;
-   least privilege;
-   IP restrictions where supported.

## Provider scorecard

Monthly: - uptime; - quote latency; - execution success; - settlement
success; - average spread; - failed transactions; - reconciliation
breaks; - support response; - compliance incidents.
