# Exchange Flows

## A. USDT -\> USDC

``` text
Customer
  |
  | Request quote
  v
Quote Engine
  |
  | RFQ
  v
Liquidity Router
  |
  +--> Provider A
  +--> Provider B
  +--> Provider C
  |
  | Best executable net quote
  v
Customer quote
  |
  | Accept
  v
Order created
  |
  | Deposit instructions
  v
Customer sends USDT
  |
  v
Blockchain detection
  |
  v
Confirmation + screening
  |
  v
Provider execution/settlement
  |
  v
USDC delivered
  |
  v
Order completed
```

## B. USDC -\> USDT

Same flow in reverse.

## Deposit-address rule

The address shown to a customer must come from the contracted
custody/settlement design.

Possible models: 1. provider-controlled deposit address; 2.
platform-controlled wallet; 3. qualified custody provider; 4. other
contractually defined settlement mechanism.

The system must store: - address; - network; - asset; - provider; -
creation timestamp; - order/customer association; - expiration if
applicable.

Never hard-code a provider address.

## Quote expiry

Example: - quote TTL = 30 seconds.

After expiry: - customer cannot accept old quote; - order must request a
new quote.

## Wrong network

If a customer sends an unsupported network: - mark deposit as
EXCEPTION; - do not credit automatically; - create support/risk case; -
follow documented recovery policy.

## Underpayment

Expected: 1,000 USDT. Received: 950 USDT.

Result: - UNDER_REVIEW; - do not silently complete; - recalculate
according to policy; - obtain customer confirmation if necessary.

## Overpayment

Expected: 1,000 USDT. Received: 1,050 USDT.

Result: - UNDER_REVIEW; - never assume excess amount is a new order; -
follow documented overpayment/refund policy.

## Provider failure

If provider fails before settlement: - freeze automatic completion; -
determine whether quote can be re-priced; - retry only if idempotent; -
route to another provider only when safe; - otherwise refund/resolve
according to policy.

## Webhook failure

Provider webhooks must be: - authenticated; - idempotent; - persisted; -
retried; - reconciled independently.

Never make a financial decision solely from an unverified webhook.
