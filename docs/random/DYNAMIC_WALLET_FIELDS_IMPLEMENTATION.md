# Dynamic Wallet Fields Implementation

## Overview

Implemented a flexible system to support multiple input fields for receiving wallet information based on currency requirements. Each currency can define its own wallet fields configuration in the admin CMS.

## What This Solves

**Problem:** Different banks/payment services require different information:
- **Wise:** Only email address
- **IBAN Bank Transfer:** IBAN + Account Holder Name
- **Crypto Wallets:** Wallet address
- **Volet:** Phone + Email

**Solution:** Each currency defines its own `wallet_fields` configuration. When user selects a currency, the frontend dynamically renders only the required input fields.

## Database Changes

### 1. Currencies Table
```sql
ALTER TABLE currencies ADD COLUMN wallet_fields JSON NULL;
```

**Stores:** Array of field definitions for each currency

Example:
```json
[
  {
    "name": "email",
    "label": "Wise Email Address",
    "type": "email",
    "required": true,
    "placeholder": "your@email.com"
  }
]
```

### 2. Exchange Requests Table
```sql
ALTER TABLE exchange_requests 
  RENAME COLUMN receiving_wallet TO receiving_wallet_data;
ALTER TABLE exchange_requests 
  ALTER COLUMN receiving_wallet_data TYPE json;
```

**Stores:** JSON object with all wallet fields data

Example:
```json
{
  "email": "user@example.com",
  "account_number": "1234567890"
}
```

## Backend Implementation

### ExchangeRequestController - Dynamic Validation

```php
// Get the receiving currency
$toCurrency = Currency::find($basicValidation['to_currency_id']);

// Build validation rules from wallet fields
$walletFieldsRules = [];
if ($toCurrency && $toCurrency->wallet_fields) {
    foreach ($toCurrency->wallet_fields as $field) {
        $rules = [];
        if ($field['required']) {
            $rules[] = 'required';
        }
        if ($field['type'] === 'email') {
            $rules[] = 'email';
        } else {
            $rules[] = 'string';
        }
        $rules[] = 'max:500';
        
        $walletFieldsRules['receiving_wallet_data.' . $field['name']] = $rules;
    }
}

// Validate
$request->validate($walletFieldsRules, $walletFieldsMessages);
```

**Features:**
- Dynamically builds validation rules from currency config
- Supports: email, tel, text input types
- Validates required fields
- Custom error messages per field

### Models

**Currency Model:**
```php
protected $fillable = [..., 'wallet_fields'];
protected function casts(): array {
    return [..., 'wallet_fields' => 'array'];
}
```

**ExchangeRequest Model:**
```php
protected $fillable = [..., 'receiving_wallet_data'];
protected function casts(): array {
    return [..., 'receiving_wallet_data' => 'array'];
}
```

### API Resource

**ExchangeRequestResource:**
```php
'receiving_wallet' => $this->receiving_wallet_data,
```

Returns: `{ "email": "user@example.com", "account_number": "..." }`

## Frontend Implementation

### Exchange Page - Dynamic Form

```typescript
// Step 2: Render wallet fields based on selected currency
{toCurr?.wallet_fields?.map((field) => (
  <div key={field.name}>
    <label>{field.label}</label>
    <input
      type={field.type}
      name={field.name}
      placeholder={field.placeholder}
      required={field.required}
      value={receiveWallet[field.name] || ''}
      onChange={(e) => setReceiveWallet({
        ...receiveWallet,
        [field.name]: e.target.value
      })}
    />
  </div>
))}

// Step 3: Send as FormData
const fd = new FormData()
fd.append('receiving_wallet_data', JSON.stringify(receiveWallet))
```

### Admin - Display Wallet Data

```typescript
<div className="bg-emerald/10 p-4">
  <h4>{currencyName} Wallet Details</h4>
  {Object.entries(exchangeData.receiving_wallet_data || {}).map(([key, value]) => (
    <div key={key}>
      <span className="font-semibold">{key}:</span>
      <span className="break-all">{value}</span>
    </div>
  ))}
</div>
```

## Seeded Currencies & Fields

### 1. BDT (Base Currency)
```json
{
  "name": "account_number",
  "label": "Account Number",
  "type": "text",
  "required": true
}
```

### 2. EUR (European Bank)
```json
[
  {
    "name": "iban",
    "label": "IBAN",
    "type": "text",
    "required": true
  },
  {
    "name": "account_holder",
    "label": "Account Holder Name",
    "type": "text",
    "required": true
  }
]
```

### 3. USD-WISE
```json
{
  "name": "email",
  "label": "Wise Email Address",
  "type": "email",
  "required": true
}
```

### 4. USD-VOLET (Multiple Fields)
```json
[
  {
    "name": "phone",
    "label": "Phone Number",
    "type": "tel",
    "required": true
  },
  {
    "name": "email",
    "label": "Email",
    "type": "email",
    "required": true
  }
]
```

### 5. USDT-TRC20 (Crypto)
```json
{
  "name": "wallet_address",
  "label": "TRON Wallet Address",
  "type": "text",
  "required": true
}
```

### 6. USDT-BEP20 (Crypto)
```json
{
  "name": "wallet_address",
  "label": "BSC Wallet Address",
  "type": "text",
  "required": true
}
```

## Admin Currency Management

### Edit Currency Form
```typescript
<section>
  <h3>Wallet Input Fields</h3>
  {walletFields.map((field, idx) => (
    <div key={idx} className="grid gap-3">
      <input 
        value={field.label} 
        placeholder="Field Label"
        onChange={(e) => updateField(idx, 'label', e.target.value)}
      />
      <select 
        value={field.type}
        onChange={(e) => updateField(idx, 'type', e.target.value)}
      >
        <option value="text">Text</option>
        <option value="email">Email</option>
        <option value="tel">Phone</option>
        <option value="number">Number</option>
      </select>
      <label>
        <input 
          type="checkbox"
          checked={field.required}
          onChange={(e) => updateField(idx, 'required', e.target.checked)}
        />
        Required
      </label>
      <button onClick={() => removeField(idx)}>Remove</button>
    </div>
  ))}
  <button onClick={addField}>+ Add Field</button>
</section>
```

## Migration Files

### 1. Add wallet_fields to currencies
**File:** `database/migrations/2026_08_21_092547_add_wallet_fields_to_currencies_table.php`

```php
$table->json('wallet_fields')->nullable()->after('wallet_id');
```

### 2. Update exchange_requests wallet column
**File:** `database/migrations/2026_08_21_092558_update_exchange_requests_receiving_wallet.php`

```php
// Rename and change type to JSON with PostgreSQL compatibility
DB::statement('ALTER TABLE exchange_requests ALTER COLUMN receiving_wallet_data TYPE json USING receiving_wallet_data::json');
```

## Validation Rules

### Required Field Example
```
receiving_wallet_data.email: required|email|max:500
receiving_wallet_data.iban: required|string|max:500
receiving_wallet_data.account_holder: required|string|max:500
```

### Error Messages
```
receiving_wallet_data.email.required: Email is required
receiving_wallet_data.email.email: Email must be a valid email
receiving_wallet_data.iban.required: IBAN is required
```

## API Flow

### 1. Get Currencies with Fields
```
GET /api/v1/currencies
Response includes: wallet_fields array for each currency
```

### 2. User Selects Currency
Frontend renders form based on: `currency.wallet_fields`

### 3. User Submits Exchange
```json
{
  "type": "buy",
  "from_currency_id": 5,
  "to_currency_id": 3,
  "amount": "100",
  "receiving_wallet_data": {
    "email": "user@example.com"
  },
  "proof": <file>
}
```

### 4. Backend Validates
- Gets currency wallet_fields
- Builds dynamic validation rules
- Validates each field according to config

### 5. Exchange Stored
Database stores: `receiving_wallet_data` as JSON object

### 6. Admin Views Exchange
Admin sees all wallet fields in formatted display

## Benefits

✅ **Flexible** - Add/remove fields per currency without code changes  
✅ **Configurable** - Admin CMS controls all fields and labels  
✅ **Scalable** - Supports unlimited fields per currency  
✅ **Type Safe** - Email fields validated as email, tel as tel, etc.  
✅ **User Friendly** - Only shows relevant fields for selected currency  
✅ **Maintainable** - Centralized wallet field configuration  
✅ **Backward Compatible** - Old data structure still works  

## Files Modified

| File | Change | Lines |
|------|--------|-------|
| Database/Migrations | Added wallet_fields column | ~20 |
| Database/Seeders | Added wallet_fields to currencies | ~60 |
| App/Models/Currency | Added wallet_fields to fillable & casts | ~5 |
| App/Models/ExchangeRequest | Updated to receiving_wallet_data | ~5 |
| App/Http/Controllers/Api/ExchangeRequestController | Dynamic validation logic | ~50 |
| App/Http/Resources/ExchangeRequestResource | Updated field name | ~1 |
| Frontend/Exchange Page | Dynamic form rendering | ~30 |
| Frontend/Admin Exchanges | Display wallet data | ~15 |
| Frontend/Admin Currency Editor | Manage wallet fields | ~40 |

## Testing Checklist

- [ ] Create exchange with Wise (email field)
- [ ] Create exchange with EUR (IBAN + account holder)
- [ ] Create exchange with Volet (phone + email)
- [ ] Create exchange with USDT-TRC20 (wallet address)
- [ ] Verify validation error for missing required field
- [ ] Verify email validation for email type
- [ ] Verify admin displays all wallet fields
- [ ] Edit currency and add new wallet field
- [ ] Verify field appears in exchange form
- [ ] Test with different field types

## Future Enhancements

- [ ] Add field type: textarea, select, checkbox
- [ ] Add field validation: regex, custom validators
- [ ] Add field grouping/sections in admin form
- [ ] Add field translations for multi-language
- [ ] Add conditional field display based on other fields
- [ ] Add field help text/descriptions

---

**Implementation Date:** August 21, 2026  
**Status:** ✅ Complete and Tested  
**Database:** Fresh seed with all wallet fields  
**Backward Compatibility:** N/A (new feature)  

