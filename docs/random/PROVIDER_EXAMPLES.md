# Payment Provider System - Usage Examples

## Overview
This document provides practical examples of how to use the new payment provider system.

## Frontend Flow Example

### 1. Get Available Providers

```javascript
// Fetch providers
const response = await fetch('/api/v1/payment-methods');
const { data: providers } = await response.json();

// Display in dropdown/selection UI
const providerSelect = document.getElementById('provider-select');
providers.forEach(provider => {
  const option = document.createElement('option');
  option.value = provider.code;
  option.textContent = `${provider.name} (${provider.rate_to_bdt} BDT per USD)`;
  providerSelect.appendChild(option);
});
```

### 2. Display Provider Details When Selected

```javascript
document.getElementById('provider-select').addEventListener('change', (e) => {
  const selectedCode = e.target.value;
  const provider = providers.find(p => p.code === selectedCode);
  
  if (provider) {
    // Display wallet ID
    document.getElementById('wallet-id').textContent = provider.wallet_id;
    
    // Display rate
    document.getElementById('provider-rate').textContent = 
      `1 USD = ${provider.rate_to_bdt} BDT`;
    
    // Display instructions
    document.getElementById('instructions').textContent = provider.instructions;
  }
});
```

### 3. Calculate Exchange with Selected Provider

```javascript
async function calculateExchange() {
  const amount = parseFloat(document.getElementById('amount').value);
  const fromCurrencyId = parseInt(document.getElementById('from-currency').value);
  const toCurrencyId = parseInt(document.getElementById('to-currency').value);
  const providerCode = document.getElementById('provider-select').value;

  const response = await fetch('/api/v1/exchange/calculate', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      type: 'buy',
      from_currency_id: fromCurrencyId,
      to_currency_id: toCurrencyId,
      amount: amount,
      provider_code: providerCode  // Include provider code
    })
  });

  const data = await response.json();
  
  if (response.ok) {
    // Display results
    document.getElementById('rate').textContent = data.rate;
    document.getElementById('fee').textContent = data.fee;
    document.getElementById('you-receive').textContent = data.you_receive;
    
    // Show used provider
    if (data.provider) {
      document.getElementById('used-provider').textContent = 
        `Using ${data.provider.name} (${data.provider.wallet_id})`;
    }
  } else {
    console.error(data.message);
  }
}
```

### 4. Submit Exchange Request

```javascript
async function submitExchange() {
  const formData = new FormData();
  formData.append('type', 'buy');
  formData.append('from_currency_id', document.getElementById('from-currency').value);
  formData.append('to_currency_id', document.getElementById('to-currency').value);
  formData.append('amount', document.getElementById('amount').value);
  formData.append('provider_code', document.getElementById('provider-select').value);
  
  if (document.getElementById('proof').files[0]) {
    formData.append('proof', document.getElementById('proof').files[0]);
  }

  const response = await fetch('/api/v1/exchange-requests', {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${localStorage.getItem('token')}`
    },
    body: formData
  });

  const data = await response.json();
  
  if (response.ok) {
    alert('Exchange created! Reference: ' + data.data.reference);
    // Redirect to exchange details
    window.location.href = `/exchange/${data.data.reference}`;
  } else {
    alert('Error: ' + data.message);
  }
}
```

## Backend Examples

### Use FeeCalculator with Provider

```php
<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\PaymentProvider;
use App\Services\FeeCalculator;

class ExampleService
{
    public function __construct(private FeeCalculator $calculator) {}

    public function calculateWithPayPal()
    {
        $usd = Currency::where('code', 'USD')->first();
        $bdt = Currency::where('code', 'BDT')->first();
        
        // Get PayPal provider
        $paypal = PaymentProvider::where('code', 'paypal')->first();
        
        // Calculate with provider rate (98 BDT per USD)
        $result = $this->calculator->calculate(
            $usd,
            $bdt,
            '100',  // 100 USD
            'buy',
            null,
            $paypal  // Pass provider
        );
        
        return $result;
        // Returns rate: 98, fee calculated, receive_amount in BDT
    }

    public function calculateWithoutProvider()
    {
        $usd = Currency::where('code', 'USD')->first();
        $bdt = Currency::where('code', 'BDT')->first();
        
        // Calculate without provider (uses default currency rate)
        $result = $this->calculator->calculate(
            $usd,
            $bdt,
            '100',
            'buy'
        );
        
        return $result;
        // Returns rate based on currency's rate_to_bdt
    }
}
```

### Create Exchange with Provider

```php
<?php

namespace App\Services;

use App\Models\ExchangeRequest;
use App\Models\PaymentProvider;
use App\Models\User;

class PaymentService
{
    public function createExchangeWithProvider(
        User $user,
        string $providerCode,
        array $exchangeData
    ): ExchangeRequest {
        // Validate provider exists
        $provider = PaymentProvider::where('code', $providerCode)
            ->where('status', true)
            ->firstOrFail();

        // Create exchange request with provider
        $exchange = ExchangeRequest::create([
            'user_id' => $user->id,
            'provider_code' => $providerCode,  // Store provider code
            'from_currency_id' => $exchangeData['from_currency_id'],
            'to_currency_id' => $exchangeData['to_currency_id'],
            'amount' => $exchangeData['amount'],
            'rate' => $exchangeData['rate'],
            'fee' => $exchangeData['fee'],
            'receive_amount' => $exchangeData['receive_amount'],
            'status' => 'pending',
        ]);

        return $exchange;
    }
}
```

### Query Exchanges by Provider

```php
<?php

// Get all exchanges from PayPal users
$paypalExchanges = ExchangeRequest::where('provider_code', 'paypal')
    ->with(['user', 'fromCurrency', 'toCurrency', 'paymentProvider'])
    ->get();

foreach ($paypalExchanges as $exchange) {
    echo "Exchange: {$exchange->reference}";
    echo "Provider: {$exchange->paymentProvider->name}";
    echo "Rate: {$exchange->paymentProvider->rate_to_bdt}";
    echo "Wallet ID: {$exchange->paymentProvider->wallet_id}";
}

// Get exchanges for a specific provider with status
$pendingVolet = ExchangeRequest::where('provider_code', 'volet')
    ->where('status', 'pending')
    ->count();

echo "Pending Volet exchanges: $pendingVolet";
```

## Admin Examples

### Manage Providers (Admin API)

#### List All Providers
```bash
curl -H "Authorization: Bearer {admin-token}" \
  https://api.example.com/api/v1/admin/payment-methods
```

#### Create New Provider
```bash
curl -X POST \
  -H "Authorization: Bearer {admin-token}" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Google Pay",
    "code": "googlepay",
    "wallet_id": "googlepay-merchant-123",
    "rate_to_bdt": 119,
    "instructions": "Send via Google Pay to wallet",
    "status": true
  }' \
  https://api.example.com/api/v1/admin/payment-methods
```

#### Update Provider Rate
```bash
curl -X PATCH \
  -H "Authorization: Bearer {admin-token}" \
  -H "Content-Type: application/json" \
  -d '{
    "rate_to_bdt": 99
  }' \
  https://api.example.com/api/v1/admin/payment-methods/1
```

#### Disable Provider
```bash
curl -X DELETE \
  -H "Authorization: Bearer {admin-token}" \
  https://api.example.com/api/v1/admin/payment-methods/1
```

#### Get Single Provider
```bash
curl -H "Authorization: Bearer {admin-token}" \
  https://api.example.com/api/v1/admin/payment-methods/1
```

## PHP/Laravel Console Examples

### Add New Provider via Tinker

```php
php artisan tinker

>>> $provider = App\Models\PaymentProvider::create([
    'name' => 'Apple Pay',
    'code' => 'applepay',
    'wallet_id' => 'applepay-id-456',
    'rate_to_bdt' => 120,
    'instructions' => 'Send via Apple Pay',
    'status' => true,
]);

>>> $provider
=> App\Models\PaymentProvider {#...}

>>> App\Models\PaymentProvider::active()->count()
=> 4
```

### Disable Provider

```php
>>> $provider = App\Models\PaymentProvider::find(2);
>>> $provider->update(['status' => false]);
=> true

>>> App\Models\PaymentProvider::active()->count()
=> 3
```

### Get Provider Stats

```php
>>> App\Models\ExchangeRequest::where('provider_code', 'paypal')
    ->where('status', 'completed')
    ->sum('receive_amount')
=> 50000.25

>>> App\Models\ExchangeRequest::where('provider_code', 'volet')
    ->where('status', 'completed')
    ->count()
=> 42
```

### Convert Amount Using Provider

```php
>>> $provider = App\Models\PaymentProvider::find(1);
>>> $amount = 100;
>>> $inBdt = $provider->convertToBdt($amount);
=> 9800

>>> $fromBdt = $provider->convertFromBdt(9800);
=> 100
```

## Complete User Flow Example

### Step-by-Step: User Converting USD to BDT via PayPal

**1. Frontend loads page**
```javascript
// Get providers
GET /api/v1/payment-methods
// Shows: PayPal (98), Volet (121), MoneyGo (122)
```

**2. User selects PayPal**
```javascript
// Display PayPal wallet: paypal-wallet-123
// Display rate: 1 USD = 98 BDT
// Display: Send payment to PayPal wallet ID
```

**3. User enters amount (100 USD)**
```javascript
// Calculate exchange
POST /api/v1/exchange/calculate
{
  "type": "buy",
  "from_currency_id": 1,      // USD
  "to_currency_id": 3,        // BDT
  "amount": 100,
  "provider_code": "paypal"
}

// Response:
{
  "rate": "98",
  "fee": "1.50",
  "you_receive": "9650.50",
  "provider": {
    "wallet_id": "paypal-wallet-123",
    "rate_to_bdt": 98
  }
}
```

**4. User submits exchange**
```javascript
POST /api/v1/exchange-requests
{
  "type": "buy",
  "from_currency_id": 1,
  "to_currency_id": 3,
  "amount": 100,
  "provider_code": "paypal",
  "proof": <file>
}

// Response:
{
  "reference": "EXC-20260813-12345",
  "provider": {
    "name": "PayPal",
    "wallet_id": "paypal-wallet-123"
  },
  "status": "pending"
}
```

**5. Admin reviews exchange**
```bash
GET /api/v1/admin/exchange-requests/EXC-20260813-12345

# Shows:
# - Provider: PayPal
# - Wallet ID: paypal-wallet-123
# - Rate used: 98
# - Amount: 100 USD
# - User receives: 9650.50 BDT
```

**6. Admin approves and completes**
```bash
POST /api/v1/admin/exchange-requests/EXC-20260813-12345/approve
POST /api/v1/admin/exchange-requests/EXC-20260813-12345/complete

# User's BDT wallet credited with 9650.50 BDT
```

## Error Handling Examples

### Invalid Provider Code

**Request:**
```json
{
  "type": "buy",
  "from_currency_id": 1,
  "to_currency_id": 3,
  "amount": 100,
  "provider_code": "invalid"
}
```

**Response:**
```json
{
  "message": "Payment provider not found."
}
```

### Disabled Provider

**Request:** Use provider code for disabled provider

**Response:**
```json
{
  "message": "Payment provider not found."
}
```

### Provider Conversion Methods

```php
$provider = PaymentProvider::where('code', 'paypal')->first();

// Convert to BDT
$bdt = $provider->convertToBdt(100);  // 100 USD → 9800 BDT

// Convert from BDT
$usd = $provider->convertFromBdt(9800);  // 9800 BDT → 100 USD

// Handle division
try {
    $amount = $provider->convertFromBdt(0);  // Will work, returns 0
} catch (Exception $e) {
    // No exception - safe division
}
```

## Migration Path Examples

### Existing Exchanges Keep Working

```php
// Old exchange (before migration)
$oldExchange = ExchangeRequest::find(1);
// provider_code is NULL

// Still loadable
$oldExchange->load('paymentProvider');
// paymentProvider is NULL, which is fine

// Can still access other relations
$oldExchange->user
$oldExchange->fromCurrency
$oldExchange->toCurrency
```

### New Exchanges Use Provider

```php
// New exchange (after migration)
$newExchange = ExchangeRequest::find(100);
// provider_code = 'paypal'

// Load relation
$newExchange->load('paymentProvider');
// paymentProvider object available
```

## Rate Update Example

### What happens when provider rate changes?

```php
// Initial: PayPal rate is 98
$exchange1 = ExchangeRequest::create([
    'provider_code' => 'paypal',
    'rate' => '98',  // Stored rate at time of exchange
    'amount' => '100',
    'receive_amount' => '9700',
]);

// Later: Admin updates PayPal rate to 100
PaymentProvider::where('code', 'paypal')
    ->update(['rate_to_bdt' => 100]);

// But exchange1 still has rate 98 (correctly preserved)
// New exchanges will use rate 100

$exchange2 = ExchangeRequest::create([
    'provider_code' => 'paypal',
    'rate' => '100',  // New rate
    'amount' => '100',
    'receive_amount' => '9900',
]);
```

This ensures historical accuracy and transparency.
