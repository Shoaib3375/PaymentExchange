# Reconciliation and Treasury

## Objective

Prove that: - internal ledger; - provider balances; - blockchain
balances; - payment balances where applicable

are consistent.

## Daily reconciliation

``` text
Internal Ledger
      |
      +---- Provider statement
      |
      +---- Blockchain records
      |
      +---- Payment processor
```

Compare by: - asset; - network; - account; - transaction; - settlement
status.

## Break types

-   missing transaction;
-   duplicate transaction;
-   amount mismatch;
-   wrong asset;
-   wrong network;
-   fee mismatch;
-   provider timing difference;
-   ledger posting missing;
-   settlement missing.

## Reconciliation states

``` text
MATCHED
TIMING_DIFFERENCE
INVESTIGATION
ADJUSTMENT_REQUIRED
RESOLVED
```

## Treasury

Track: - available balance; - reserved balance; - unsettled balance; -
provider exposure; - customer liabilities; - operational reserve.

## Liquidity concentration

Report: - provider share of volume; - provider share of unsettled
exposure; - provider failure impact.

## No blind top-ups

Do not automatically send additional funds to a provider because a
balance is low. Treasury movements require authorization and must have a
recorded reason.
