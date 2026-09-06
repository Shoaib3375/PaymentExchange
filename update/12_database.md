# Database Design

## Recommended tables

``` text
users
customer_profiles
roles
sessions

assets
networks
asset_networks

liquidity_providers
provider_accounts
provider_quotes
provider_executions

quotes
orders
order_events

deposit_addresses
deposits
blockchain_transactions
settlements

ledger_accounts
journal_entries
ledger_postings
balance_holds

kyc_profiles
screening_results
risk_scores
risk_cases

fees
fee_rules
limits
jurisdiction_rules

reconciliation_runs
reconciliation_items

webhook_events
api_idempotency_keys
audit_logs

notifications
support_tickets
```

## Database rules

-   UUID/ULID IDs where appropriate;
-   decimal/fixed precision for money;
-   never use floating point for financial amounts;
-   asset-specific decimal precision;
-   unique constraints for provider transaction IDs;
-   unique constraints for webhook event IDs;
-   unique idempotency keys per operation scope;
-   append-only ledger postings.

## Money representation

Use either: - fixed decimal numeric type; or - integer smallest-unit
representation.

Document the choice consistently.

Never store money in binary floating point.

## Indexes

Index: - customer_id; - order status; - provider ID; - provider
execution ID; - TXID; - quote expiry; - created_at; - reconciliation
status; - risk status.

## Data retention

Retention must follow applicable law and compliance policy.
