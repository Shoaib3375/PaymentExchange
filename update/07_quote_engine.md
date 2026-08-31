# Quote Engine

## Objective

Generate a customer quote from executable provider liquidity while
protecting the platform from stale pricing and unexpected costs.

## Inputs

-   input asset;
-   output asset;
-   amount;
-   network;
-   customer tier;
-   country;
-   risk status;
-   provider availability.

## Provider quote collection

Parallel RFQ:

``` text
Provider A -> quote
Provider B -> quote
Provider C -> quote
```

Normalize all responses into:

``` text
provider_id
input_amount
gross_output
provider_fee
network_cost
settlement_cost
quote_expiry
quote_reference
```

## Net executable result

``` text
net_output =
gross_output
- provider_fee
- network_cost
- settlement_cost
- risk_buffer
```

Then apply platform pricing.

## Customer quote

Store: - calculation version; - provider; - provider quote reference; -
all cost components; - platform fee; - final output; - expiry.

This makes the quote auditable.

## Quote locking

If the provider supports firm quotes: 1. request quote; 2. receive firm
quote; 3. customer accepts; 4. lock/execute immediately; 5. store
provider execution ID.

If quote cannot be locked: - use short TTL; - revalidate before
execution; - obtain customer approval for material price changes.

## Price protection

Never guarantee a quote after its expiry.

## Routing

Provider selection score can include: - net executable price; -
available liquidity; - settlement reliability; - provider exposure; -
supported network; - risk status; - latency.

Price must not be the only routing factor.
