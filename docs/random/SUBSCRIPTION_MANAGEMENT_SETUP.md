# Subscription Management Setup

## Overview
A complete subscription management system has been created in the admin panel where admins can control all subscription-related settings including payment methods and USD to BDT conversion rates.

## New Admin Page
**Location:** `/admin/subscription-management`

### Features

#### 1. Overview Tab
Shows a quick dashboard with:
- Summary of configured payment methods
- Current USD to BDT conversion rate
- Quick links to manage details

#### 2. Payment Methods Tab
Complete management interface for subscription payment methods:
- **List View**: Shows all payment methods with their status
- **Add/Edit**: Modal form to create or update payment methods
- **Delete**: Remove payment methods
- **Status Toggle**: Activate/deactivate methods without deleting

**Fields:**
- Method Type (bkash, nagad, bank) - unique, cannot change after creation
- Display Name (e.g., "bKash Merchant")
- Account Number/Details
- Account Label (optional)
- Active Status (checkbox)

#### 3. Conversion Rate Tab
Manage the USD to BDT conversion rate:
- Current rate display
- Input field to update rate
- Live preview of conversion (e.g., $10 = ৳1214)
- Save/Cancel buttons

## Backend Integration

### Admin API Endpoints
```
POST   /api/v1/admin/subscription-payment-methods       Create payment method
GET    /api/v1/admin/subscription-payment-methods       List all methods
PATCH  /api/v1/admin/subscription-payment-methods/{id}  Update method
DELETE /api/v1/admin/subscription-payment-methods/{id}  Delete method

PATCH  /api/v1/admin/settings                           Update settings (including usd_to_bdt_rate)
```

### Public API Endpoints
```
GET    /api/v1/subscription-payment-methods             Get active payment methods
GET    /api/v1/public-settings                          Get public settings (conversion rate)
```

## Frontend Integration

### New Files Created

1. **Admin Page**
   - `frontend/app/(admin)/admin/subscription-management/page.tsx`
   - Full subscription management interface

2. **API**
   - `AdminSubscriptionPaymentMethodApi` in `frontend/lib/api/admin/index.ts`
   - `PublicSettingApi` in `frontend/lib/api/index.ts`

3. **Hooks**
   - `usePublicSettings()` in `frontend/lib/hooks/index.ts`

### Frontend Changes

#### Subscription Payments Page
- Updated to use dynamic conversion rate from API
- Replaced hardcoded `USD_TO_BDT` constant
- Fetches rate from `usePublicSettings()` hook
- All BDT calculations use dynamic rate:
  - Plan previews
  - Amount displays
  - Order submission

#### Dynamic Rate Usage
```typescript
const { data: settingsRaw } = usePublicSettings()
const settings = settingsRaw as any || {}
const USD_TO_BDT = settings.usd_to_bdt_rate || 121.4 // Fallback to 121.4

// Use in calculations
const bdtAmount = Math.round(usdAmount * USD_TO_BDT)
```

## Admin Navigation

Added to admin sidebar navigation:
- Label: "Sub. Management"
- Icon: Settings icon with circle
- Position: After "Sub. Catalog" in Operations section
- Direct link: `/admin/subscription-management`

## Data Flow

### Payment Method Creation
1. Admin fills form in modal
2. Submission triggers `AdminSubscriptionPaymentMethodApi.create()`
3. Backend validates and saves
4. Activity log records creation
5. Frontend refreshes list via query invalidation
6. Public users immediately see active methods

### Conversion Rate Update
1. Admin enters new rate in Conversion Rate tab
2. Submission updates settings via `AdminSettingApi.update()`
3. Backend updates `usd_to_bdt_rate` setting
4. Activity log records change
5. Frontend caches bust via query invalidation
6. All users see new rate on next page visit

## Default Configuration

Initial payment methods are seeded:

**bKash**
- Name: bKash
- Account: 01890 000 214
- Label: (Merchant)

**Nagad**
- Name: Nagad
- Account: 01712 345 678
- Label: (Merchant)

**Bank Transfer**
- Name: First Ledger Bank
- Account: 0021 4487 902
- Label: (none)

Default USD to BDT rate: **121.4**

## Caching Strategy

- **Admin Endpoints**: No caching (always fresh)
- **Public Payment Methods**: 10-minute cache
- **Public Settings**: 30-minute cache
- **Subscription Services**: 5-minute cache

Cache is automatically invalidated when admin makes changes.

## Activity Logging

All admin actions are logged:
- Payment method creation: "Subscription payment method created"
- Payment method update: "Subscription payment method updated"
- Payment method deletion: "Subscription payment method deleted"
- Settings update: "Settings updated" (includes usd_to_bdt_rate)

Logs include:
- Admin user who performed action
- Timestamp
- Changes made
- Model affected

## UI/UX Features

### Payment Methods Interface
- Tabbed interface for different sections
- Card-based overview for quick info
- Modal forms for CRUD operations
- Status badges (Active/Inactive)
- Inline edit/delete actions
- Confirmation dialogs for destructive actions

### Conversion Rate Interface
- Large number display for current rate
- Real-time calculation preview
- Clean input with currency symbols
- Fallback to default rate (121.4)

### State Management
- React Query for data fetching and caching
- Automatic refetch on mutation success
- Loading states
- Error handling with toast notifications
- Optimistic updates

## Security

- Admin-only access (protected by middleware)
- PATCH method for partial updates (method_type cannot be changed)
- Validation on all inputs
- Activity logging for audit trail
- Proper error handling and messages

## Migration Notes

If upgrading from the hardcoded system:
1. Run migration: `php artisan migrate`
2. Seed initial data (done in migration or seeder)
3. Update frontend to use `usePublicSettings()`
4. Remove hardcoded `USD_TO_BDT` constant
5. Update any static payment method displays

## Testing Checklist

- [ ] Create new payment method
- [ ] Edit payment method (name, account)
- [ ] Deactivate/activate payment method
- [ ] Delete payment method
- [ ] Update conversion rate
- [ ] Verify subscription page uses dynamic rate
- [ ] Check payment methods appear in user payment flow
- [ ] Verify activity logs record changes
- [ ] Test caching behavior
- [ ] Test fallback rate (121.4)
- [ ] Test with invalid data (validation)
- [ ] Test navigation to management page

## API Response Examples

### Get Active Payment Methods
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

### Get Public Settings
```json
{
  "data": {
    "usd_to_bdt_rate": 121.4
  }
}
```

### Create Payment Method
```json
{
  "data": {
    "id": 1,
    "method_type": "bkash",
    "method_name": "bKash Merchant",
    "account_number": "01890 000 214",
    "account_label": "(Merchant)",
    "is_active": true,
    "created_at": "2026-08-18T10:00:00Z",
    "updated_at": "2026-08-18T10:00:00Z"
  }
}
```
