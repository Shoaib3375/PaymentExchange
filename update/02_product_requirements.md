# Product Requirements Document

## Product

A quote-based digital-asset conversion platform backed by external
liquidity providers.

## Initial supported transaction

USDT -\> USDC USDC -\> USDT

Only explicitly configured blockchain networks are supported.

## Customer flow

1.  Register/login.
2.  Verify required identity/contact information.
3.  Country eligibility check.
4.  Risk screening.
5.  Select sell asset.
6.  Select buy asset.
7.  Enter amount.
8.  Request quote.
9.  Receive quote with expiry.
10. Accept quote.
11. Receive transaction-specific deposit instructions.
12. Deposit detected.
13. Deposit confirmed and screened.
14. Provider settlement executed.
15. Destination asset delivered.
16. Order completed.
17. Customer receives receipt.

## Quote requirements

A quote must contain: - quote_id; - base asset; - quote asset; - input
amount; - output amount; - fee; - provider; - provider quote
reference; - expiry timestamp; - price source; - network where
relevant; - terms/version.

## Order requirements

Every order must have: - immutable order ID; - customer ID; - quote
ID; - provider execution ID; - asset/network details; - input/output
amounts; - fee; - timestamps; - status history; - deposit TXID if
applicable; - settlement TXID if applicable; - risk/compliance
decision; - reconciliation status.

## Non-functional requirements

-   idempotent financial operations;
-   auditable state transitions;
-   encrypted secrets;
-   strong authentication;
-   role-based access control;
-   rate limiting;
-   structured logging;
-   monitoring/alerting;
-   database backups;
-   disaster recovery;
-   provider timeout/circuit-breaker logic.

## Out of scope for Phase 1

-   anonymous trading;
-   leverage;
-   derivatives;
-   lending;
-   staking;
-   unrestricted fiat banking;
-   hundreds of assets;
-   uncontrolled user-to-user marketplace.
