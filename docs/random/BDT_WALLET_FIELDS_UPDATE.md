# BDT Wallet Fields Configuration - UPDATED ✅

## What Changed
Added a second wallet field to the BDT currency configuration so users see both "Account Number" and "Branch" when exchanging to BDT.

## Updated BDT Configuration

**Before:**
```php
'wallet_fields' => [
    [
        'name' => 'account_number',
        'label' => 'Account Number',
        'type' => 'text',
        'required' => true,
        'placeholder' => 'e.g., 1234567890'
    ]
]
```

**After:**
```php
'wallet_fields' => [
    [
        'name' => 'account_number',
        'label' => 'Account Number',
        'type' => 'text',
        'required' => true,
        'placeholder' => 'e.g., 1234567890'
    ],
    [
        'name' => 'branch',
        'label' => 'Branch',
        'type' => 'text',
        'required' => true,
        'placeholder' => 'e.g., Dhaka Main Branch'
    ]
]
```

## Files Modified
- `database/seeders/DatabaseSeeder.php` - Added `branch` field to BDT currency wallet_fields

## Changes Applied
✅ Seeder ran: `php artisan db:seed --class=DatabaseSeeder`
✅ Cache cleared: `php artisan cache:clear`

## Testing the Changes

### Test in Exchange Form
1. Go to `http://localhost:3000/exchange`
2. Step 1: Select any currency → **BDT**, enter amount
3. Step 2: Should now show **TWO** wallet fields:
   - ⭕ Account Number (required) *
   - ⭕ Branch (required) *
4. Fill in both fields
5. Continue button should enable once both are filled ✅

### Current BDT Wallet Fields Configuration
```json
{
  "account_number": {
    "label": "Account Number",
    "type": "text",
    "required": true,
    "placeholder": "e.g., 1234567890"
  },
  "branch": {
    "label": "Branch",
    "type": "text",
    "required": true,
    "placeholder": "e.g., Dhaka Main Branch"
  }
}
```

## Other Currency Field Configurations (for reference)

| Currency | Fields | Type |
|----------|--------|------|
| BDT | Account Number, Branch | Text, Text |
| EUR | IBAN | Text |
| USD-WISE | Email | Email |
| USD-VOLET | Phone | Tel |
| USDT-TRC20 | Wallet Address | Text |
| USDT-BEP20 | Wallet Address | Text |

## How to Add More Fields to Any Currency

You can configure different wallet fields for each currency in the seeder or admin panel:

1. **Via Admin Panel** (recommended for easy updates):
   - Go to `http://localhost:3000/admin/currencies`
   - Edit the currency
   - Scroll to "Wallet Input Fields"
   - Click "+ Add Field"
   - Configure: Label, Type (text/email/tel/number), Required (yes/no)
   - Save

2. **Via Seeder** (for seeding multiple fields):
   - Edit `database/seeders/DatabaseSeeder.php`
   - Add wallet field config to currency array
   - Run: `php artisan db:seed`

## Field Types Supported
- `text` - Generic text input (Account Number, IBAN, Branch, etc.)
- `email` - Email validation
- `tel` - Phone number with tel: protocol
- `number` - Numeric input only

## Next Steps
- ✅ Database updated with new BDT field
- ✅ Cache cleared
- 🔄 Test in exchange form with BDT
- 🔄 Verify both fields appear and are required
- 🔄 Test that submitted data is correctly saved

## Database Storage
The wallet_fields are stored in the `currencies` table as JSON:

```sql
UPDATE currencies 
SET wallet_fields = '[
  {"name":"account_number","label":"Account Number","type":"text","required":true,"placeholder":"e.g., 1234567890"},
  {"name":"branch","label":"Branch","type":"text","required":true,"placeholder":"e.g., Dhaka Main Branch"}
]'
WHERE code = 'BDT';
```

On retrieval, the JSON is automatically cast to an array by the Currency model.
