# Testing and Acceptance Criteria

## Unit tests

Test: - quote calculations; - fees; - rounding; - limits; - jurisdiction
rules; - risk rules; - ledger balancing; - state transitions.

## Integration tests

Test: - provider quote; - provider execution; - provider webhook; -
blockchain confirmation; - settlement; - reconciliation.

## Failure tests

-   provider timeout;
-   provider returns invalid quote;
-   quote expires;
-   customer double-submits;
-   webhook duplicated;
-   webhook arrives out of order;
-   blockchain confirmation delayed;
-   wrong network;
-   underpayment;
-   overpayment;
-   provider settlement failure;
-   database transaction failure.

## Security tests

-   authentication;
-   authorization;
-   privilege escalation;
-   webhook spoofing;
-   replay attack;
-   rate limits;
-   injection;
-   secret exposure;
-   sensitive log leakage.

## Financial invariants

Acceptance requires:

``` text
Every journal entry balances.
No duplicate provider execution.
No duplicate webhook financial effect.
No order can complete twice.
Expired quote cannot execute.
Unsupported network cannot be auto-credited.
Suspended provider cannot receive new orders.
```

## End-to-end acceptance

### Scenario: USDT -\> USDC

Given: - verified customer; - permitted country; - approved provider; -
valid quote.

When: - customer accepts quote; - customer deposits correct
asset/network; - deposit confirms; - provider settles.

Then: - exactly one order completes; - customer receives exact quoted
output subject to documented settlement conditions; - ledger balances; -
provider execution is recorded; - settlement TXID is recorded; - audit
trail exists; - reconciliation can match the transaction.

## Load tests

Measure: - quote latency; - concurrent quote requests; - order creation
throughput; - webhook throughput; - database performance.

Financial operations must remain correct under concurrency.
