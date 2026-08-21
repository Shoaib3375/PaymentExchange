# Exchange Request Backend Validation

## Overview

Yes, **exchange creation is fully validated on the backend** with multiple layers of validation including request validation, business logic validation, and database constraints.

## Validation Layers

### 1. Request Validation (Laravel Form Validation)

**Location:** `ExchangeRequestController::store()`

```php
$data = $request->validate([
    'type' => ['required', 'in:buy,sell'],
    'from_currency_id' => ['required', 'exists:currencies,id'],
    'to_currency_id' => ['required', 'exists:currencies,id', 'different:from_currency_id'],
    'amount' => ['required', 'numeric', 'gt:0'],
    'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf,webp', 'max:5120'],
    'transaction_ref' => ['nullable', 'string', 'max:255'],
    'transaction_reference' => ['nullable', 'string', 'max:255'],
    'remarks' => ['nullable', 'string', 'max:1000'],
    'idempotency_key' => ['nullable', 'string', 'max:64'],
]);
```

#### Validation Rules:

| Field | Rules | Description |
|-------|-------|-------------|
| `type` | required, in:buy,sell | Exchange type must be 'buy' or 'sell' |
| `from_currency_id` | required, exists:currencies | Must exist in currencies table |
| `to_currency_id` | required, exists:currencies, different:from_currency_id | Must exist and be different from source currency |
| `amount` | required, numeric, gt:0 | Must be positive number |
| `proof` | required, file, mimes:jpeg,jpg,png,pdf,webp, max:5120 | Payment proof (max 5MB) |
| `transaction_ref` | nullable, string, max:255 | Optional reference number |
| `remarks` | nullable, string, max:1000 | Optional user notes |
| `idempotency_key` | nullable, string, max:64 | Prevent duplicate submissions |

**HTTP Status:** Returns `422 Unprocessable Entity` if validation fails

---

### 2. Business Logic Validation (ExchangeService)

**Location:** `ExchangeService::createForUser()`

#### A. User Account Validation

```php
if (! $user->isActive()) {
    throw new InvalidArgumentException('Account is not active.');
}
```

**Checks:**
- ✅ User account must be active
- ✅ User must not be suspended/banned

#### B. KYC Validation

```php
if (SettingService::get('kyc_required_before_exchange', false) && 
    $user->kyc_status !== 'approved') {
    throw new InvalidArgumentException('KYC approval required before exchanging.');
}
```

**Checks:**
- ✅ If KYC is required globally, user must have approved KYC
- ✅ Admin can enable/disable this in settings

#### C. Currency Status Validation

```php
$from = Currency::active()->findOrFail($data['from_currency_id']);
$to = Currency::active()->findOrFail($data['to_currency_id']);
```

**Checks:**
- ✅ Both currencies must have `status = 'active'`
- ✅ Returns 404 if currency is inactive/disabled

#### D. Amount Limits Validation

**Location:** `ExchangeService::validateLimits()`

```php
public function validateLimits(Currency $from, string $amount, string $type): void
{
    $min = $type === 'buy' ? $from->min_buy : $from->min_sell;
    $max = $type === 'buy' ? $from->max_buy : $from->max_sell;

    if (bccomp($amount, (string) $min, 8) < 0) {
        throw new InvalidArgumentException("Amount is below minimum ({$min}).");
    }

    if (bccomp($amount, (string) $max, 8) > 0) {
        throw new InvalidArgumentException("Amount exceeds maximum ({$max}).");
    }
}
```

**Checks:**
- ✅ Amount must be >= `min_buy` or `min_sell`
- ✅ Amount must be <= `max_buy` or `max_sell`
- ✅ Uses high-precision decimal comparison (bccomp)

**Example:**
```
Currency: USD-WISE
min_buy: 10.00 USD
max_buy: 5000.00 USD

Valid: 100 USD ✓
Invalid: 5 USD ✗ (below minimum)
Invalid: 6000 USD ✗ (exceeds maximum)
```

#### E. Currency-Specific KYC Validation

```php
if ($from->requires_kyc && $user->kyc_status !== 'approved') {
    throw new InvalidArgumentException('KYC required for this currency.');
}
```

**Checks:**
- ✅ If source currency has `requires_kyc = true`, user must have approved KYC
- ✅ Allows different KYC requirements per currency

#### F. Rate & Fee Calculation

```php
$calc = $this->feeCalculator->calculate($from, $to, $amount, $type, null, null);
```

**Calculates:**
- Exchange rate
- Buy/sell fees (fixed + percentage)
- Final receive amount
- Fee breakdown

**Returns:**
```php
[
    'rate' => '0.92307692',
    'fee' => '1.50',
    'receive_amount' => '91.57',
    'fee_pct' => '1.50',
    // ... more details
]
```

#### G. Idempotency Check

```php
if (! empty($data['idempotency_key'])) {
    $redisKey = CacheService::idempotencyKey($data['idempotency_key']);
    $existing = Cache::get($redisKey);
    if ($existing) {
        return ExchangeRequest::findOrFail($existing);
    }
}
```

**Prevents:**
- ✅ Duplicate submissions (e.g., user clicks "Submit" twice)
- ✅ Returns existing exchange if idempotency key matches
- ✅ Cached for configurable TTL period

---

### 3. Database Transaction Safety

```php
return DB::transaction(function () use ($user, $data, $from, $to, $amount, $type, $calc) {
    // All database operations here
});
```

**Guarantees:**
- ✅ Atomic operations (all succeed or all fail)
- ✅ Rollback on error
- ✅ Data consistency

---

### 4. Wallet Operations (for Sell Type)

```php
if ($type === 'sell') {
    $wallet = $this->ledger->getOrCreateWallet($user, $from);
    $this->ledger->debit($wallet, $amount, 'exchange_debit', 'exchange_request', null, 'Pending exchange hold');
}
```

**For Sell Exchanges:**
- ✅ Checks if user has sufficient balance
- ✅ Holds funds by debiting wallet immediately
- ✅ Prevents double-spending

**For Buy Exchanges:**
- ✅ No immediate wallet debit (payment proof required first)
- ✅ Funds credited after admin approval

---

## Complete Validation Flow

```
User submits exchange
    ↓
1. Request Validation
   - Valid fields?
   - Valid file upload?
   - Valid amounts?
    ↓
2. User Validation
   - Account active?
   - KYC approved (if required)?
    ↓
3. Currency Validation
   - Currencies active?
   - Currencies different?
    ↓
4. Amount Validation
   - Above minimum?
   - Below maximum?
    ↓
5. Currency KYC Check
   - Currency requires KYC?
   - User KYC approved?
    ↓
6. Rate Calculation
   - Calculate exchange rate
   - Calculate fees
    ↓
7. Idempotency Check
   - Duplicate request?
   - Return existing if yes
    ↓
8. Database Transaction
   - Create exchange record
   - Debit wallet (if sell)
   - Store proof file
    ↓
SUCCESS: Exchange Created
Status: pending (awaiting admin review)
```

---

## Error Responses

### Validation Errors (422)

```json
{
    "message": "The given data was invalid.",
    "errors": {
        "amount": ["The amount must be greater than 0."],
        "proof": ["The proof must be a file of type: jpeg, png, pdf."]
    }
}
```

### Business Logic Errors (422)

```json
{
    "message": "Amount is below minimum (10.00)."
}
```

```json
{
    "message": "KYC approval required before exchanging."
}
```

```json
{
    "message": "Account is not active."
}
```

### Not Found Errors (404)

```json
{
    "message": "Currency not found or inactive."
}
```

---

## Validation Summary Table

| Check | Type | Location | Can Bypass? |
|-------|------|----------|-------------|
| Request fields | Validation | Controller | ❌ No |
| File upload | Validation | Controller | ❌ No |
| Amount > 0 | Validation | Controller | ❌ No |
| Account active | Business | Service | ❌ No |
| KYC required | Business | Service | ⚙️ Admin setting |
| Currency active | Business | Service | ❌ No |
| Amount limits | Business | Service | ❌ No |
| Currency KYC | Business | Service | ⚙️ Per currency |
| Sufficient balance | Business | Ledger | ❌ No (sell only) |
| Idempotency | Safety | Service | ✅ Optional |

---

## Security Features

### 1. **File Upload Security**
- ✅ File type whitelist (jpeg, jpg, png, pdf, webp)
- ✅ Size limit (5MB max)
- ✅ Stored outside public directory (`local` disk)
- ✅ No direct access without authentication

### 2. **SQL Injection Prevention**
- ✅ All queries use Eloquent ORM
- ✅ Parameter binding
- ✅ No raw queries with user input

### 3. **Precision Arithmetic**
- ✅ Uses `bccomp()` for decimal comparison
- ✅ 8 decimal places precision
- ✅ Prevents floating-point errors

### 4. **Authorization**
- ✅ User must be authenticated
- ✅ User can only create exchanges for themselves
- ✅ Admin approval required before completion

### 5. **Idempotency**
- ✅ Prevents duplicate submissions
- ✅ Safe retry mechanism
- ✅ Cached in Redis/Memory

---

## Testing Validation

### Test Cases:

#### 1. Valid Exchange ✅
```bash
POST /api/v1/exchange-requests
{
    "type": "buy",
    "from_currency_id": 3,
    "to_currency_id": 1,
    "amount": "100",
    "proof": <file>,
    "transaction_ref": "TX123456"
}

Expected: 201 Created
```

#### 2. Amount Below Minimum ❌
```bash
POST /api/v1/exchange-requests
{
    "amount": "5"  // min_buy = 10
}

Expected: 422 Unprocessable Entity
Message: "Amount is below minimum (10.00)."
```

#### 3. Inactive Currency ❌
```bash
POST /api/v1/exchange-requests
{
    "from_currency_id": 99  // inactive currency
}

Expected: 404 Not Found
```

#### 4. Same Currency ❌
```bash
POST /api/v1/exchange-requests
{
    "from_currency_id": 1,
    "to_currency_id": 1  // same as from
}

Expected: 422 Unprocessable Entity
Message: "The to currency id and from currency id must be different."
```

#### 5. No KYC ❌
```bash
POST /api/v1/exchange-requests
// User has kyc_status = 'pending'
// Setting: kyc_required_before_exchange = true

Expected: 422 Unprocessable Entity
Message: "KYC approval required before exchanging."
```

---

## Admin Override

Admins can:
- ✅ Enable/disable KYC requirement globally
- ✅ Set per-currency KYC requirements
- ✅ Adjust min/max limits per currency
- ✅ Activate/deactivate currencies
- ✅ Approve/reject/complete exchanges

Admins cannot:
- ❌ Bypass request validation (fields, types)
- ❌ Create exchanges without proof file
- ❌ Override database constraints

---

## Conclusion

**Yes, exchange creation is fully validated on the backend** with:

✅ **Request validation** - Field types, formats, file uploads  
✅ **Business validation** - Account status, KYC, limits, balances  
✅ **Database validation** - Foreign keys, constraints, transactions  
✅ **Security** - File whitelisting, SQL injection prevention, precision math  
✅ **Idempotency** - Duplicate prevention  
✅ **Error handling** - Clear error messages with HTTP status codes  

The frontend should still validate for **better UX**, but the backend **cannot be bypassed** even if the user manipulates the frontend code.

---

**Date:** August 21, 2026  
**Status:** ✅ Comprehensive validation in place
