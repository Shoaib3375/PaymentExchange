# Complete Dynamic Wallet Fields Flow - FIXED ✅

## System Overview
The system now supports dynamic wallet input fields for each currency. When users create an exchange in Step 2, they see different wallet input fields based on the receiving currency configuration.

## How It Works - End-to-End

### 1. Currency Configuration (Admin Side)
Admin sets up wallet fields for each currency in `/admin/currencies`:
```
BDT Configuration:
  - Account Number (text, required)
  - Branch (text, required)

USD-WISE Configuration:
  - Email (email, required)

EUR Configuration:
  - IBAN (text, required)
```

These are stored in the `currencies` table as JSON:
```json
{
  "wallet_fields": [
    {"name": "account_number", "label": "Account Number", "type": "text", "required": true},
    {"name": "branch", "label": "Branch", "type": "text", "required": true}
  ]
}
```

### 2. API Response (CurrencyResource)
When users load the exchange page, they fetch currencies via `/api/v1/currencies`:

```json
{
  "id": 1,
  "code": "BDT",
  "name": "Bangladeshi Taka",
  "wallet_fields": [
    {
      "name": "account_number",
      "label": "Account Number",
      "type": "text",
      "required": true,
      "placeholder": "e.g., 1234567890"
    },
    {
      "name": "branch",
      "label": "Branch",
      "type": "text",
      "required": true,
      "placeholder": "e.g., Dhaka Main Branch"
    }
  ],
  ...
}
```

### 3. Frontend Display (Exchange Step 2)
When user proceeds to Step 2 after selecting receiving currency:

**If wallet_fields are defined:**
```
Your Bangladeshi Taka wallet to receive payment
  ⭕ Account Number *
  [input field for account_number]
  
  ⭕ Branch *
  [input field for branch]
```

**If NO wallet_fields defined (fallback):**
```
Your [Currency] wallet to receive payment
  [Generic wallet address input]
```

### 4. Form Submission (Step 3)
When user submits the exchange, frontend sends:
```javascript
{
  type: 'buy',
  from_currency_id: 2,
  to_currency_id: 1,
  amount: '456',
  receiving_wallet_data: {
    account_number: '1234567890',
    branch: 'Dhaka Main Branch'
  },
  proof: [File],
  transaction_ref: 'xyz123'
}
```

### 5. Backend Validation
Backend validates dynamically based on currency configuration:
```php
// For BDT, validates:
receiving_wallet_data.account_number => required
receiving_wallet_data.branch => required

// For USD-WISE, validates:
receiving_wallet_data.email => required, email format
```

If validation fails:
```json
{
  "errors": {
    "receiving_wallet_data.account_number": ["Account Number is required"],
    "receiving_wallet_data.branch": ["Branch is required"]
  },
  "message": "Account Number is required (and 1 more error)"
}
```

### 6. Database Storage
Exchange request stores receiving wallet data as JSON:
```sql
INSERT INTO exchange_requests (receiving_wallet_data, ...)
VALUES ('{"account_number": "1234567890", "branch": "Dhaka Main Branch"}', ...)
```

## Current Currency Configurations

| Currency | Fields | Type | Required |
|----------|--------|------|----------|
| **BDT** | Account Number | text | ✅ Yes |
| | Branch | text | ✅ Yes |
| **EUR** | IBAN | text | ✅ Yes |
| **USD-WISE** | Email | email | ✅ Yes |
| **USD-VOLET** | Phone | tel | ✅ Yes |
| **USDT-TRC20** | Wallet Address | text | ✅ Yes |
| **USDT-BEP20** | Wallet Address | text | ✅ Yes |

## Testing the Complete Flow

### Quick Test
```
1. Go to http://localhost:3000/exchange
2. Step 1: EUR → BDT, enter amount
3. Step 2: Should see two fields:
   - Account Number (required)
   - Branch (required)
4. Enter both fields
5. Upload proof
6. Step 3: Submit
7. Should succeed ✅
```

### Test All Currencies
Try each currency combination to verify wallet fields appear:
- EUR → BDT (Account Number + Branch)
- EUR → USD-WISE (Email)
- USD-WISE → BDT (Account Number + Branch)
- BDT → EUR (IBAN)

### Test Validation
Try submitting without filling required fields:
- Step 2: Leave fields empty
- Step 3: Click submit
- Should get error: "Account Number is required"

## What Was Fixed

### Issue 1: wallet_fields not persisting in admin
**Fixed in:** `CurrencyController.php`
- Changed validation from `json` to `string`
- Added manual JSON parsing for FormData
- ✅ Now wallet_fields save correctly

### Issue 2: TypeError when loading currency for edit
**Fixed in:** `app/(admin)/admin/currencies/page.tsx`
- Parse wallet_fields string to array when loading
- Ensure wallet_fields always initialized as array
- ✅ No more `.map()` errors

### Issue 3: wallet_fields not returned in API
**Fixed in:** `CurrencyResource.php`
- Added `'wallet_fields' => $this->wallet_fields` to response
- ✅ Frontend now receives wallet_fields data

### Issue 4: Continue button disabled for valid data
**Fixed in:** `app/(app)/exchange/page.tsx`
- Fixed button logic to check array length, not truthiness
- ✅ Button now enables when fields filled

### Issue 5: Old generic wallet data sent to API
**Fixed in:** `app/(app)/exchange/page.tsx`
- Set cache staleTime to 0 (always fresh)
- Added useEffect to reset receiveWallet when changing currencies
- ✅ Frontend now uses correct field names

## Key Files

### Backend
- `app/Http/Controllers/Api/Admin/CurrencyController.php` - Admin currency CRUD with wallet_fields JSON parsing
- `app/Http/Controllers/Api/ExchangeRequestController.php` - Dynamic validation for wallet_fields
- `app/Http/Resources/CurrencyResource.php` - API response includes wallet_fields
- `app/Models/Currency.php` - Model with wallet_fields casting
- `database/seeders/DatabaseSeeder.php` - Seed data with wallet_fields configs

### Frontend
- `frontend/app/(app)/exchange/page.tsx` - Exchange form Step 2 with dynamic wallet fields
- `frontend/app/(admin)/admin/currencies/page.tsx` - Admin currency editor
- `frontend/lib/types.ts` - TypeScript interfaces (WalletField, Currency)
- `frontend/lib/api/admin/index.ts` - API client

## Common Issues & Solutions

### Wallet fields not showing in Step 2?
1. Ensure currency has wallet_fields configured (admin → currencies → edit)
2. Clear browser cache (Ctrl+Shift+Delete)
3. Hard refresh (Ctrl+Shift+R)
4. Check browser console for errors

### "Field is required" validation fails?
1. Verify field is marked as required in admin
2. Check field name matches between frontend and backend
3. Ensure receiveWallet object has correct keys
4. Clear query cache: Navigate away and back

### Changes not appearing after admin edit?
1. Run: `php artisan cache:clear`
2. Wait 5 seconds for cache to be flushed
3. Hard refresh frontend (Ctrl+Shift+R)
4. Try incognito/private window

## Deployment Checklist

- [x] Backend code: CurrencyController, ExchangeRequestController
- [x] Frontend code: exchange/page.tsx, admin/currencies/page.tsx
- [x] Resources: CurrencyResource
- [x] Models: Currency with wallet_fields cast
- [x] Seeder: BDT with branch field added
- [x] Build: npm run build ✅
- [ ] Test in staging
- [ ] Deploy to production
- [ ] Run: `php artisan cache:clear`
- [ ] Test all currency combinations
- [ ] Verify validation errors show correctly

## Database Schema

```sql
-- Currencies table
ALTER TABLE currencies ADD COLUMN wallet_fields JSON NULL;

-- Example value:
[
  {"name":"account_number","label":"Account Number","type":"text","required":true,"placeholder":"e.g., 1234567890"},
  {"name":"branch","label":"Branch","type":"text","required":true,"placeholder":"e.g., Dhaka Main Branch"}
]

-- Exchange requests table (already uses JSON for receiving_wallet_data)
ALTER TABLE exchange_requests MODIFY receiving_wallet_data JSON NULL;

-- Example value:
{"account_number":"1234567890","branch":"Dhaka Main Branch"}
```

## Performance Notes

- Currency query cache now has `staleTime: 0` for fresh data
- Each currency load triggers API call (5 seconds/page load)
- Consider adjusting staleTime if performance is needed: `staleTime: 60_000` (1 minute)
- CacheService::flushCurrencies() called on currency create/update

## API Endpoints Reference

**GET /api/v1/currencies** - List all active currencies with wallet_fields
**POST /api/v1/exchange-requests** - Create exchange (validates receiving_wallet_data against currency wallet_fields)
**GET /api/v1/admin/currencies** - Admin: List all currencies
**PUT /api/v1/admin/currencies/{id}** - Admin: Update currency including wallet_fields
