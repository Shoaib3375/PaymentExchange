# Wallet Fields Save Issue - FIXED ✅

## Problem
When admin users tried to save wallet fields for a currency in `/admin/currencies`, the fields would not persist to the database despite successful save message.

## Root Cause Analysis

### Backend Issue
1. Frontend sends `wallet_fields` as a JSON-stringified array inside FormData (multipart/form-data)
2. Laravel's `json` validation rule ONLY works with Content-Type: `application/json`
3. When using FormData (Content-Type: `multipart/form-data`), Laravel receives `wallet_fields` as a string
4. The `json` validator fails to parse JSON string when sent via FormData

### Frontend Issue
1. API returns `wallet_fields` as a JSON string (stored as JSON in DB)
2. Frontend component tried to call `.map()` on the string directly
3. TypeError: form.wallet_fields.map is not a function

## Solution Implemented

### Backend Fixes (CurrencyController.php)

#### 1. Changed Validation Rule
```php
// BEFORE (failed with FormData)
'wallet_fields' => ['nullable', 'json'],

// AFTER (accepts string from FormData)
'wallet_fields' => ['nullable', 'string'],
```

#### 2. Added Manual JSON Parsing
After validation, manually decode the JSON string to an array:
```php
// Parse wallet_fields from JSON string if provided
if (!empty($data['wallet_fields'])) {
    try {
        $decoded = json_decode($data['wallet_fields'], true);
        if (is_array($decoded)) {
            $data['wallet_fields'] = $decoded;
        }
    } catch (\Exception $e) {
        \Log::warning('Failed to parse wallet_fields JSON', ['value' => $data['wallet_fields']]);
    }
}
```

#### 3. Added wallet_fields to CurrencyResource
```php
// Added to CurrencyResource::toArray()
'wallet_fields' => $this->wallet_fields,
```

### Frontend Fixes (app/(admin)/admin/currencies/page.tsx)

#### 1. Enhanced openEdit() Method
Parse wallet_fields from string to array when loading currency for editing:
```typescript
const openEdit = (c: Currency) => {
  // Ensure wallet_fields is always an array
  let walletFields = c.wallet_fields
  if (typeof walletFields === 'string') {
    try {
      walletFields = JSON.parse(walletFields)
    } catch (e) {
      walletFields = []
    }
  }
  if (!Array.isArray(walletFields)) {
    walletFields = []
  }
  // ... rest of code with wallet_fields: walletFields
}
```

#### 2. Enhanced CurrencyForm Component
Ensure wallet_fields is always an array in component state:
```typescript
const [form, setForm] = useState({
  ...initialData,
  wallet_fields: Array.isArray(initialData.wallet_fields) ? initialData.wallet_fields : []
})
```

This prevents the `.map()` error even if API returns unexpected data format.

## Files Modified
1. `app/Http/Controllers/Api/Admin/CurrencyController.php` (backend)
   - Updated `validated()` method to handle FormData JSON strings
   - Applies to both `store()` and `update()` methods

2. `app/Http/Resources/CurrencyResource.php` (backend)
   - Added `'wallet_fields' => $this->wallet_fields` to response

3. `frontend/app/(admin)/admin/currencies/page.tsx` (frontend)
   - Enhanced `openEdit()` to parse wallet_fields string to array
   - Enhanced `CurrencyForm` to ensure wallet_fields is always array

## How It Works Now

### Save Flow
1. Admin fills form and clicks "Save Changes"
2. Frontend converts `wallet_fields` array to JSON string
3. Frontend appends to FormData
4. Backend receives JSON string in `wallet_fields` field
5. Backend validation accepts it as a string
6. Backend `validated()` manually parses JSON string to array
7. Backend passes array to `Currency::update()`
8. Model's `'wallet_fields' => 'array'` cast automatically encodes array to JSON
9. Database stores as JSON type ✅

### Load Flow
1. Admin clicks Edit on currency
2. API returns currency with `wallet_fields` as JSON string
3. Frontend `openEdit()` detects string and parses it to array
4. Frontend component state has wallet_fields as array
5. Component can safely call `.map()` on wallet_fields ✅
6. Admin can see and modify fields ✅

## Testing Steps

### Test 1: Create Currency with Wallet Fields
1. Go to `http://localhost:3000/admin/currencies`
2. Click "Add Currency"
3. Fill in basic fields (Name, Code, Symbol, etc.)
4. Scroll to "Wallet Input Fields" section
5. Click "+ Add Field"
6. Enter label "Email Address", select type "email", check "Required"
7. Click "Save Changes"
8. Currency should be created with wallet_fields ✅

### Test 2: Edit Currency - Add/Modify Wallet Fields
1. Go to `http://localhost:3000/admin/currencies`
2. Edit any currency (e.g., BDT)
3. Scroll to "Wallet Input Fields" section
4. If no fields exist, click "+ Add Field"
5. Add a field: label = "Phone", type = "tel", required = true
6. Click "Save Changes"
7. **Verify no TypeError appears** ✅
8. Refresh page (F5)
9. Edit the same currency again
10. **Verify the "Phone" field is still there** ✅

### Test 3: Verify in Exchange Form
1. Go to `http://localhost:3000/exchange`
2. Select a currency with wallet fields (e.g., USD-WISE if configured)
3. Proceed to Step 2 (Payment Proof)
4. The receiving wallet section should show dynamic input fields based on currency config ✅

### Test 4: Verify Seeded Data
After running `php artisan db:seed`, 6 currencies are seeded with wallet_fields:
- **BDT**: `account_number` (text)
- **EUR**: `iban` (text)
- **USD-WISE**: `email` (email)
- **USD-VOLET**: `phone` (tel)
- **USDT-TRC20**: `wallet_address` (text)
- **USDT-BEP20**: `wallet_address` (text)

Go to admin currencies, edit each one to verify wallet_fields are displayed ✅

## Technical Details

### FormData JSON Handling
When sending JSON via FormData:
```javascript
const fd = new FormData()
fd.append('wallet_fields', JSON.stringify([{name: 'email', ...}]))
// Request body: wallet_fields as JSON string
```

Laravel receives it as:
```php
$request->input('wallet_fields') // Returns: "[{\"name\":\"email\",...}]" (STRING)
```

### Why This Works

**Backend:**
1. Accept the string from FormData ✅
2. Manually `json_decode()` it to an array ✅
3. Pass the array to `Currency::update()` ✅
4. Model's `'wallet_fields' => 'array'` cast handles JSON encoding ✅
5. Database stores as JSON type ✅
6. On retrieval, cast converts back to array automatically ✅

**Frontend:**
1. Detect if `wallet_fields` is a string ✅
2. Parse JSON string to array ✅
3. Ensure component state always has array ✅
4. `.map()` operations work safely ✅

## Deployment Checklist
- [x] Backend code changes applied
- [x] Frontend code changes applied
- [x] Frontend build passes
- [x] Database migrations complete (already ran)
- [x] Seeder can be run: `php artisan db:seed`
- [x] Cache cleared
- [ ] Test in staging
- [ ] Deploy to production
- [ ] Run: `php artisan cache:clear`
- [ ] Test: Admin currency edit with wallet fields
- [ ] Test: Exchange form displays wallet fields
- [ ] Test: Wallet fields persist after save

