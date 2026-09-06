# Configuration Matrix

All values below are examples/placeholders and must be reviewed before
production.

## Exchange

``` text
EXCHANGE_ENABLED=true
DEFAULT_QUOTE_TTL_SECONDS=30
```

## Provider

``` text
PROVIDER_A_ENABLED=false
PROVIDER_A_BASE_URL=
PROVIDER_A_API_KEY=
PROVIDER_A_API_SECRET=
PROVIDER_A_MAX_UNSETTLED_EXPOSURE=
```

Secrets must be supplied through a secret manager/environment mechanism,
never committed to source control.

## Assets

``` text
USDT_ENABLED=true
USDC_ENABLED=true
```

## Networks

Configure explicitly: - asset; - network; - contract address; -
decimals; - deposit enabled; - withdrawal enabled; - confirmation
requirement.

Never assume that an asset is available on every network.

## Fees

``` text
DEFAULT_PLATFORM_FEE_BPS=
MIN_PLATFORM_FEE=
MAX_PLATFORM_FEE=
```

Use basis points or fixed decimals to avoid floating-point ambiguity.

## Risk

``` text
MAX_ORDER_AMOUNT=
MAX_DAILY_VOLUME=
MAX_CUSTOMER_EXPOSURE=
```

Actual limits come from legal/compliance/provider policy.

## Webhooks

``` text
WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS=
WEBHOOK_REPLAY_WINDOW_SECONDS=
```

## Monitoring

``` text
PROVIDER_TIMEOUT_MS=
PROVIDER_FAILURE_THRESHOLD=
ALERT_RECONCILIATION_BREAK=true
```

## Feature flags

``` text
ENABLE_SECOND_PROVIDER=false
ENABLE_NEW_ASSET=false
ENABLE_NEW_NETWORK=false
ENABLE_AUTO_ROUTING=false
```
