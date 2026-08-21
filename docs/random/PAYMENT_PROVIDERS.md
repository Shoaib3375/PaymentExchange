# Payment Providers System

## Overview

The payment system has been refactored to use **Payment Providers** instead of Payment Methods. This new system simplifies currency conversion by establishing provider-specific conversion rates to BDT (the base currency).

## Key Concepts

### Base Currency: BDT
All currency conversions are now based on **Bangladeshi Taka (BDT)**. Each payment provider has its own conversion rate to BDT.

### Payment Providers
A payment provider is a service (PayPal, Volet, MoneyGo, etc.) that:
- Has a unique code (e.g., `paypal`, `volet`)
- Maintains its own wallet ID
- Has a specific conversion rate to BDT
- Can be enabled/disabled

### Example Provider Rates
- **PayPal**: 1 USD = 98 BDT
- **Volet**: 1 USD = 121 BDT
- **MoneyGo**: 1 USD = 122 BDT

## Database Schema

### Payment Providers Table

```sql
CREATE TABLE payment_providers (
    id BIGINT PRIMARY KEY,
    name VARCHAR(255),              -- "PayPal", "Volet", etc.
    code VARCHAR(50) UNIQUE,        -- "paypal", "volet", etc.
    wallet_id VARCHAR(255),         -- Provider's wallet ID
    rate_to_bdt DECIMAL(10,2),      -- Conversion rate to BDT
    instructions TEXT,              -- Payment instructions
    status BOOLEAN DEFAULT true,    -- Active/Inactive
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);
```

### Exchange Requests Updated

```sql
ALTER TABLE exchange_requests
    DROP FOREIGN KEY payment_method_id;    -- Remove old column
ADD COLUMN provider_code VARCHAR(50);      -- Add new provider reference
ADD FOREIGN KEY (provider_code) 
    REFERENCES payment_providers(code);
```

### Currencies Updated

```sql
ALTER TABLE currencies
    RENAME COLUMN rate_to_base TO rate_to_bdt;  -- Renamed for clarity
    DROP COLUMN gateway;                        -- Removed
    DROP COLUMN wallet_id;                      -- Removed
```

## API Endpoints

### Get Available Providers

```http
GET /api/v1/payment-methods
```

Response:
```json
{
  "data": [
    {
      "id": 1,
      "name": "PayPal",
      "code": "paypal",
      "wallet_id": "paypal-wallet-123",
      "rate_to_bdt": 98,
      "instructions": "Send payment to PayPal wallet",
      "status": true
    },
    {
      "id": 2,
      "name": "Volet",
      "code": "volet",
      "wallet_id": "volet-wallet-456",
      "rate_to_bdt": 121,
      "instructions": "Send payment to Volet wallet",
      "status": true
    }
  ]
}
```

### Calculate Exchange with Provider

```http
POST /api/v1/exchange/calculate
```

Request:
```json
{
  "type": "buy",
  "from_currency_id": 1,
  "to_currency_id": 3,
  "amount": 100,
  "provider_code": "paypal"
}
```

Response:
```json
{
  "from_currency": "USD",
  "to_currency": "BDT",
  "amount": "100",
  "rate": "98.00000000",
  "fee": "1.50",
  "fee_pct": "1.50",
  "you_receive": "9650.50",
  "provider": {
    "name": "PayPal",
    "code": "paypal",
    "wallet_id": "paypal-wallet-123",
    "rate_to_bdt": 98
  }
}
```

### Create Exchange Request with Provider

```http
POST /api/v1/exchange-requests
```

Request:
```json
{
  "type": "buy",
  "from_currency_id": 1,
  "to_currency_id": 3,
  "amount": 100,
  "provider_code": "paypal",
  "proof": "file"
}
```

Response:
```json
{
  "data": {
    "id": 1,
    "reference": "EXC-123456",
    "type": "buy",
    "from_currency": {
      "code": "USD",
      "name": "US Dollar",
      "symbol": "$"
    },
    "to_currency": {
      "code": "BDT",
      "name": "Bangladeshi Taka",
      "symbol": "৳"
    },
    "amount": "100",
    "rate": "98",
    "fee": "1.50",
    "receive_amount": "9650.50",
    "provider": {
      "code": "paypal",
      "name": "PayPal",
      "wallet_id": "paypal-wallet-123",
      "rate_to_bdt": 98
    },
    "status": "pending",
    "created_at": "2026-08-13T10:00:00Z"
  }
}
```

## Admin Endpoints

### List All Providers

```http
GET /api/v1/admin/payment-methods
```

### Create Provider

```http
POST /api/v1/admin/payment-methods
```

Request:
```json
{
  "name": "PayPal",
  "code": "paypal",
  "wallet_id": "paypal-wallet-id",
  "rate_to_bdt": 98,
  "instructions": "Send payment to wallet",
  "status": true
}
```

### Update Provider

```http
PATCH /api/v1/admin/payment-methods/{paymentProvider}
```

### Disable Provider

```http
DELETE /api/v1/admin/payment-methods/{paymentProvider}
```

Sets `status` to `false` instead of hard delete.

## Models

### PaymentProvider Model

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentProvider extends Model
{
    protected $fillable = [
        'name', 'code', 'wallet_id', 'rate_to_bdt', 'instructions', 'status',
    ];

    protected function casts(): array
    {
        return [
            'rate_to_bdt' => 'decimal:8',
            'status' => 'boolean',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    public function convertToBdt(float $amount): float
    {
        return $amount * (float) $this->rate_to_bdt;
    }

    public function convertFromBdt(float $bdtAmount): float
    {
        return $bdtAmount / (float) $this->rate_to_bdt;
    }
}
```

### ExchangeRequest Relationship

```php
public function paymentProvider(): BelongsTo
{
    return $this->belongsTo(PaymentProvider::class, 'provider_code', 'code');
}
```

## Services

### FeeCalculator

Updated to accept an optional `PaymentProvider` parameter:

```php
public function calculate(
    Currency $from,
    Currency $to,
    string $amount,
    string $type,
    ?float $volumeUsd = null,
    ?PaymentProvider $provider = null
): array
```

When a provider is specified, the calculator uses the provider's rate instead of the currency's default rate.

### ExchangeService

Updated to handle provider-based conversions:

```php
$provider = PaymentProvider::where('code', $data['provider_code'])->first();
$calc = $this->feeCalculator->calculate(
    $from, $to, $amount, $type, null, $provider
);
```

## Conversion Flow

1. **User selects provider** (e.g., PayPal)
2. **Frontend fetches provider details** via `/api/v1/payment-methods`
3. **Frontend displays provider's wallet ID** to user
4. **Frontend calculates exchange** with `provider_code` in request
5. **Backend uses provider's rate** (98 for PayPal, 121 for Volet, etc.)
6. **User submits exchange request** with provider code
7. **System saves provider_code** instead of payment_method_id
8. **Exchange is processed** with provider-specific rate

## Migration

To apply the changes:

```bash
php artisan migrate
php artisan db:seed --class=PaymentProviderSeeder
```

## Rollback

```bash
php artisan migrate:rollback --step=1
```

## Currency Model Changes

### New Methods

```php
// Convert currency amount to BDT
public function convertToBdt(float $amount, string $providerCode = null): float

// Convert BDT to currency amount
public function convertFromBdt(float $bdtAmount, string $providerCode = null): float
```

### Property Renamed

- `rate_to_base` → `rate_to_bdt` (for clarity and consistency)

## Seeding

Default providers are seeded:

```php
PaymentProvider::updateOrCreate(['code' => 'paypal'], [
    'name' => 'PayPal',
    'code' => 'paypal',
    'wallet_id' => 'your-paypal-wallet-id',
    'rate_to_bdt' => 98,
    'instructions' => 'Send payment to PayPal wallet',
    'status' => true,
]);
```

Run seed:
```bash
php artisan db:seed
```

## Benefits

✓ **Simplified System** - No more complex payment method types  
✓ **Clear Rates** - Each provider has one clear conversion rate to BDT  
✓ **Easy to Manage** - Add/update providers via admin API  
✓ **No Extra Hassle** - Automatic conversion based on selected provider  
✓ **Wallet ID Display** - Users see exact wallet ID when they select provider  
✓ **Flexible** - Easy to add new providers or change rates anytime
