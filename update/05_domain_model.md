# Domain Model

## Entities

### User

-   id
-   email
-   phone
-   status
-   country
-   created_at

### CustomerProfile

-   user_id
-   legal_name
-   verification_status
-   risk_level
-   limits

### Asset

-   id
-   symbol
-   name
-   decimals
-   active

### Network

-   id
-   name
-   chain_id where applicable
-   active

### AssetNetwork

-   asset_id
-   network_id
-   contract_address
-   deposit_enabled
-   withdrawal_enabled

### LiquidityProvider

-   id
-   legal_name
-   status
-   jurisdiction
-   risk_rating
-   contract_reference

### ProviderAccount

-   provider_id
-   credentials reference
-   status
-   limits

### Quote

-   id
-   customer_id
-   input_asset
-   output_asset
-   input_amount
-   output_amount
-   fee
-   provider_id
-   provider_quote_id
-   expires_at
-   status

### Order

-   id
-   customer_id
-   quote_id
-   status
-   input amount
-   output amount
-   provider execution reference

### Deposit

-   id
-   order_id
-   asset
-   network
-   address
-   txid
-   amount
-   confirmations
-   status

### Settlement

-   id
-   order_id
-   provider_execution_id
-   destination
-   txid
-   amount
-   status

### RiskCase

-   id
-   customer_id
-   order_id
-   reason
-   severity
-   status
-   reviewer

### LedgerAccount

-   id
-   owner_type
-   owner_id
-   asset
-   account_type

### JournalEntry

-   id
-   reference_type
-   reference_id
-   status
-   created_at

### Posting

-   journal_entry_id
-   ledger_account_id
-   debit
-   credit
-   asset

## Order status

``` text
QUOTE_PENDING
QUOTE_READY
QUOTE_EXPIRED
CUSTOMER_ACCEPTED
AWAITING_DEPOSIT
DEPOSIT_DETECTED
DEPOSIT_CONFIRMED
RISK_REVIEW
PROVIDER_EXECUTION_PENDING
PROVIDER_EXECUTED
SETTLEMENT_PENDING
COMPLETED
FAILED
CANCELLED
REFUND_PENDING
REFUNDED
```
