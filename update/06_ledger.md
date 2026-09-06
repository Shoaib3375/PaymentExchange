# Ledger and Accounting

## Principle

Use double-entry accounting for every financial movement.

Never calculate customer balances from business tables such as orders
alone.

## Ledger account types

-   customer asset account;
-   customer liability account;
-   platform treasury account;
-   provider receivable/payable;
-   fee revenue;
-   network expense;
-   provider expense;
-   refund liability;
-   suspense/exception account.

## Example

Customer deposits 1,000 USDT.

The ledger must represent the corresponding asset and customer
obligation using balanced postings.

After conversion: - 1,000 USDT leaves/settles; - customer receives the
agreed USDC; - platform fee/spread is recognized; - provider costs are
recorded separately.

## Invariants

For every journal entry:

``` text
sum(debits) == sum(credits)
```

For each asset: - all balances must be derivable from immutable
postings; - negative balances are prohibited unless an explicitly
approved account type supports them.

## Holds

Use holds for: - pending withdrawal; - pending settlement; - provider
execution; - compliance review.

A hold must not destroy the underlying ledger history.

## Corrections

Never edit a completed journal entry.

Create a compensating/reversal entry with: - reason; - operator; -
timestamp; - approval; - reference to original entry.

## Audit

Every financial operation must have: - actor; - source; - request ID; -
timestamp; - before/after state where appropriate; - related
order/provider/transaction ID.
