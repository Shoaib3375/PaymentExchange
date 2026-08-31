# System Architecture

## Logical architecture

``` text
Web / Mobile
    |
API Gateway
    |
Auth + Customer
    |
+---+-------------------------------+
|                                   |
Exchange Core                    Compliance
|                                   |
+-- Quote Engine                    +-- KYC
+-- Order Engine                    +-- sanctions
+-- Fee Engine                      +-- transaction monitoring
+-- Liquidity Router                +-- risk rules
+-- Settlement Engine
+-- Ledger
+-- Reconciliation
|
+-------------------+
| Provider Adapters |
+---+-------+-------+
    |       |
 Provider A Provider B
    |
Blockchain / Settlement rails
```

## Core principles

### Financial state is immutable

Never mutate historical ledger entries.

### Every external operation is idempotent

Use idempotency keys for: - quote acceptance; - provider execution; -
withdrawals; - refunds; - webhook processing.

### Provider abstraction

Define an internal interface:

``` text
getQuote(request)
lockQuote(quote)
createExecution(order)
getExecutionStatus(execution)
getDepositInstructions(order)
getSettlementStatus(execution)
cancelExecution(execution)
```

Provider-specific adapters implement the interface.

## Services/modules

### Identity

-   users
-   authentication
-   sessions
-   MFA
-   roles

### Compliance

-   KYC status
-   sanctions screening
-   country eligibility
-   risk scoring
-   cases

### Exchange

-   quote
-   order
-   fee
-   pricing

### Liquidity

-   provider accounts
-   RFQ
-   routing
-   execution

### Wallet/settlement

-   addresses
-   deposits
-   confirmations
-   withdrawals
-   transaction IDs

### Ledger

-   accounts
-   journal entries
-   postings
-   balances
-   holds

### Reconciliation

-   provider statements
-   blockchain data
-   ledger comparison
-   breaks

### Admin

-   provider management
-   limits
-   fees
-   asset/network configuration
-   manual cases
-   reports
