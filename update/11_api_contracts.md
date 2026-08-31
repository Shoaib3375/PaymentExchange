# API Contracts

## Customer APIs

### POST /quotes

Request:

``` json
{
  "sell_asset": "USDT",
  "buy_asset": "USDC",
  "amount": "1000",
  "network": "TRON"
}
```

Response:

``` json
{
  "quote_id": "Q123",
  "sell_asset": "USDT",
  "buy_asset": "USDC",
  "sell_amount": "1000",
  "receive_amount": "996.70",
  "fee": "2.00",
  "expires_at": "..."
}
```

### POST /orders

Request:

``` json
{
  "quote_id": "Q123",
  "idempotency_key": "..."
}
```

### GET /orders/{id}

Returns: - status; - amounts; - deposit instructions; - settlement
information when available.

## Provider adapter interface

``` text
getQuote()
lockQuote()
createExecution()
getExecutionStatus()
getDepositInstructions()
getSettlementStatus()
cancelExecution()
```

## Webhook endpoint

POST /webhooks/providers/{provider}

Requirements: - signature verification; - raw body verification; -
idempotency; - event persistence.

## Idempotency

All financial mutation endpoints require an idempotency key.

Duplicate request: - return the original result; - never create a second
financial transaction.

## API errors

Standard structure:

``` json
{
  "code": "QUOTE_EXPIRED",
  "message": "The quote has expired.",
  "request_id": "..."
}
```

Never expose internal provider credentials or sensitive risk rules.
