# Dynamic Subscription Payment Methods

## Overview
Subscription payment methods are now managed dynamically through the database instead of being hardcoded. This allows admins to update payment account numbers and method names without code changes.

## Database Structure

### Table: `subscription_payment_methods`
- `id` - Primary key
- `method_type` - Enum: 'bkash' | 'nagad' | 'bank' (unique)
- `method_name` - Display name (e.g., "bKash", "Nagad", "First Ledger Bank")
- `account_number` - Account/number to display (e.g., "01890 000 214")
- `account_label` - Optional label (e.g., "(Merchant)")
- `is_active` - Boolean flag to enable/disable methods
- `created_at`, `updated_at` - Timestamps

### Full Account Display
The `full_account` attribute combines account_number and account_label:
```
"01890 000 214 (Merchant)"
```

## Backend API

### Model: `SubscriptionPaymentMethod`
Location: `app/Models/SubscriptionPaymentMethod.php`

**Attributes:**
- `fillable`: ['method_type', 'method_name', 'account_number', 'account_label', 'is_active']
- `casts`: ['is_active' => 'boolean']
- `full_account`: Computed attribute combining account details

### Admin Controller: `SubscriptionPaymentMethodController`
Location: `app/Http/Controllers/Api/Admin/SubscriptionPaymentMethodController.php`

**Endpoints:**
- `GET /api/v1/admin/subscription-payment-methods` - List all methods (with audit logs)
- `POST /api/v1/admin/subscription-payment-methods` - Create new method
- `PATCH /api/v1/admin/subscription-payment-methods/{id}` - Update method
- `DELETE /api/v1/admin/subscription-payment-methods/{id}` - Delete method

**Validation (Create):**
- `method_type` - Required, unique, one of: bkash, nagad, bank
- `method_name` - Required string, max 255 chars
- `account_number` - Required string, max 255 chars
- `account_label` - Optional string, max 255 chars
- `is_active` - Boolean (defaults to true)

### Public API Endpoint
Location: `app/Http/Controllers/Api/SubscriptionPaymentMethodController.php`

**Endpoint:**
- `GET /api/v1/subscription-payment-methods` - List active methods only

**Response Format:**
```json
{
  "data": [
    {
      "type": "bkash",
      "name": "bKash",
      "account": "01890 000 214 (Merchant)"
    },
    {
      "type": "nagad",
      "name": "Nagad",
      "account": "01712 345 678 (Merchant)"
    },
    {
      "type": "bank",
      "name": "First Ledger Bank",
      "account": "0021 4487 902"
    }
  ]
}
```

## Frontend Integration

### Hook: `useSubscriptionPaymentMethods()`
Location: `frontend/lib/hooks/index.ts`

Returns a React Query hook that fetches active payment methods with 10-minute cache.

### API Integration
Location: `frontend/lib/api/index.ts`

```typescript
SubscriptionApi.paymentMethods() // Calls GET /api/v1/subscription-payment-methods
```

### Types
Location: `frontend/lib/types.ts`

```typescript
interface SubscriptionPaymentMethodData {
  type: 'bkash' | 'nagad' | 'bank'
  name: string
  account: string
}
```

### Component Usage
The subscription payment modal now fetches methods dynamically:

```typescript
const { data: paymentMethodsRaw } = useSubscriptionPaymentMethods()
const paymentMethods = Array.isArray(paymentMethodsRaw) ? paymentMethodsRaw : []

// Find selected method
const selectedPaymentMethod = paymentMethods.find(m => m.type === method)
```

## Admin Management

### Create New Payment Method
```
POST /api/v1/admin/subscription-payment-methods
{
  "method_type": "bkash",
  "method_name": "bKash Merchant",
  "account_number": "01890 000 214",
  "account_label": "(Merchant)",
  "is_active": true
}
```

### Update Payment Method
```
PATCH /api/v1/admin/subscription-payment-methods/1
{
  "account_number": "01890 000 215",
  "account_label": "(New Account)"
}
```

### Deactivate Payment Method
```
PATCH /api/v1/admin/subscription-payment-methods/1
{
  "is_active": false
}
```

### Delete Payment Method
```
DELETE /api/v1/admin/subscription-payment-methods/1
```

## Activity Logging
All admin operations are logged via Laravel Activity Log:
- Payment method creation
- Payment method updates
- Payment method deletion

Logs include:
- Admin user who performed the action
- Timestamp
- Model and changes

## Default Data
On initial deployment, the following payment methods are seeded:

1. **bKash**
   - Account: 01890 000 214
   - Label: (Merchant)

2. **Nagad**
   - Account: 01712 345 678
   - Label: (Merchant)

3. **Bank Transfer (First Ledger Bank)**
   - Account: 0021 4487 902
   - Label: (none)

## Migration
Table: `2026_08_17_231932_create_subscription_payment_methods_table.php`

## Caching
- Public endpoint: 10-minute cache via React Query
- Admin endpoint: No caching (always fresh)

## Notes
- Only active methods (is_active = true) are shown to users
- Admin can see all methods regardless of status
- Account labels are optional
- method_type is unique per database entry
