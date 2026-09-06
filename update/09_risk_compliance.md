# Risk and Compliance

## Important

This document is an engineering control framework, not legal advice.

The operating entity must obtain jurisdiction-specific legal advice
before accepting customers or funds.

## Jurisdiction engine

Maintain configuration:

``` text
country
customer_type
product
asset
network
transaction_type
allowed
kyc_level
daily_limit
monthly_limit
manual_review_required
```

Never hard-code jurisdiction rules in application logic.

## KYC levels

Example:

LEVEL_0: - basic account creation only

LEVEL_1: - required identity verification

LEVEL_2: - enhanced verification/source-of-funds where required

LEVEL_3: - institutional/enterprise due diligence

Actual levels must be determined by legal/compliance policy.

## AML controls

Potential controls: - sanctions screening; - PEP screening where
applicable; - adverse media; - transaction monitoring; - velocity
rules; - unusual transaction patterns; -
source-of-funds/source-of-wealth where required; - suspicious activity
case management.

## Transaction monitoring examples

Flag: - rapid repeated conversions; - unusual volume increase; -
multiple accounts using the same suspicious identifiers; - deposits from
high-risk sources; - unusual wallet behavior; - repeated failed KYC; -
transactions inconsistent with customer profile.

Flags do not automatically mean wrongdoing. They create a review case.

## Manual review

Case states: - OPEN - INVESTIGATING - CUSTOMER_CONTACTED - ESCALATED -
CLEARED - REJECTED

## Geo controls

The platform must block restricted jurisdictions before transaction
execution.

Use: - IP intelligence; - customer declared country; - verified
residence; - provider restrictions; - sanctions data; - legal policy.

## Bangladesh-specific constraint

If the business is managed/operated from Bangladesh, obtain local legal
advice before launch. The platform must not route around local
restrictions using foreign accounts, nominee structures, personal
accounts, or misleading transaction descriptions.

## Audit retention

Retention periods must be configurable based on applicable law and
provider contracts.
