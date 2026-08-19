# Quick Start: Subscription Management

## For Admins

### Access the Subscription Management Panel
1. Go to Admin Dashboard
2. Click "Sub. Management" in the left sidebar (under Operations)
3. You'll see three tabs: Overview, Payment Methods, Conversion Rate

### Managing Payment Methods

#### Add a New Payment Method
1. Go to "Payment Methods" tab
2. Click "Add Payment Method" button
3. Fill in the form:
   - **Type**: Select bKash, Nagad, or Bank Transfer
   - **Display Name**: e.g., "bKash Merchant"
   - **Account Number**: e.g., "01890 000 214"
   - **Account Label** (optional): e.g., "(Merchant)"
   - **Active**: Check to make it visible to users
4. Click "Create"

#### Edit a Payment Method
1. Find the method in the table
2. Click "Edit" button
3. Update any field except Type (cannot be changed)
4. Click "Update"

#### Deactivate a Payment Method
1. Find the method in the table
2. Click on the "Active" or "Inactive" badge
3. Status toggles immediately

#### Delete a Payment Method
1. Find the method in the table
2. Click "Delete" button
3. Confirm deletion

### Update USD to BDT Conversion Rate

1. Go to "Conversion Rate" tab
2. Enter the new rate next to "1 USD ="
3. See the example calculation update in real-time
4. Click "Save Rate"
5. Rate is immediately available to users

**Example:**
- If you set the rate to 130 BDT per USD
- A $10 subscription will show as ৳1,300 to users

## For Developers

### How It Works

#### Payment Methods Flow
```
Admin creates payment method
    ↓
Saved to database
    ↓
Activity logged
    ↓
User visits subscription page
    ↓
Fetches active payment methods from /api/v1/subscription-payment-methods
    ↓
Shows methods and account details to user
```

#### Conversion Rate Flow
```
Admin updates rate in /admin/subscription-management
    ↓
Saved to settings table
    ↓
Activity logged
    ↓
User visits subscription page or reloads
    ↓
Fetches rate from /api/v1/public-settings
    ↓
All BDT prices calculated with new rate
```

### API Usage

#### Get Payment Methods
```bash
curl http://localhost:8000/api/v1/subscription-payment-methods
```

Response:
```json
{
  "data": [
    {
      "type": "bkash",
      "name": "bKash",
      "account": "01890 000 214 (Merchant)"
    }
  ]
}
```

#### Get Conversion Rate
```bash
curl http://localhost:8000/api/v1/public-settings
```

Response:
```json
{
  "data": {
    "usd_to_bdt_rate": 121.4
  }
}
```

#### Create Payment Method (Admin)
```bash
curl -X POST http://localhost:8000/api/v1/admin/subscription-payment-methods \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "method_type": "bkash",
    "method_name": "bKash Merchant",
    "account_number": "01890 000 214",
    "account_label": "(Merchant)",
    "is_active": true
  }'
```

### Frontend Integration

#### Get Payment Methods in Component
```typescript
import { useSubscriptionPaymentMethods } from '@/lib/hooks'

function MyComponent() {
  const { data } = useSubscriptionPaymentMethods()
  const methods = Array.isArray(data) ? data : []
  
  return (
    <div>
      {methods.map(m => (
        <div key={m.type}>
          <strong>{m.name}</strong>: {m.account}
        </div>
      ))}
    </div>
  )
}
```

#### Get Conversion Rate in Component
```typescript
import { usePublicSettings } from '@/lib/hooks'

function MyComponent() {
  const { data: settings } = usePublicSettings()
  const rate = settings?.usd_to_bdt_rate || 121.4
  
  const bdtAmount = Math.round(100 * rate) // $100 * rate
  
  return <div>৳{bdtAmount.toLocaleString()}</div>
}
```

### Database Queries

#### Get All Payment Methods
```sql
SELECT * FROM subscription_payment_methods;
```

#### Get Active Methods Only
```sql
SELECT * FROM subscription_payment_methods WHERE is_active = 1;
```

#### Get Conversion Rate
```sql
SELECT value FROM settings WHERE key = 'usd_to_bdt_rate';
```

#### Update Conversion Rate
```sql
UPDATE settings SET value = 130, updated_at = NOW() 
WHERE key = 'usd_to_bdt_rate';
```

## Common Tasks

### Change Your Main Payment Account
1. Admin Panel → Sub. Management → Payment Methods
2. Find the method (e.g., bKash)
3. Click "Edit"
4. Change the account number
5. Click "Update"
6. Users immediately see the new account

### Update Exchange Rate Based on Market
1. Admin Panel → Sub. Management → Conversion Rate
2. Enter the new rate
3. See the price change in preview
4. Click "Save Rate"
5. All users see updated prices on next page load

### Add a New Payment Channel
1. Admin Panel → Sub. Management → Payment Methods
2. Click "Add Payment Method"
3. Select the type (must be one of: bKash, Nagad, Bank)
4. Fill in details
5. Make sure "Active" is checked
6. Click "Create"
7. New method appears in user payment flow

### Temporarily Disable a Payment Method
1. Admin Panel → Sub. Management → Payment Methods
2. Find the method in the table
3. Click on the "Active" badge to toggle to "Inactive"
4. Method immediately hidden from users
5. Can re-enable anytime

## FAQ

**Q: Can users see all payment methods?**
A: Only active ones (is_active = true). Inactive methods are hidden from users.

**Q: Can I change the payment method type after creating it?**
A: No, the type is locked after creation. Delete and recreate if needed.

**Q: How often is the conversion rate updated?**
A: As often as you update it. There's no automatic update - you control it.

**Q: What if I forget to set the rate?**
A: It defaults to 121.4 BDT per USD. You can change it anytime.

**Q: Can users see pending/inactive methods?**
A: No, only active methods appear in their payment flow.

**Q: Are changes logged?**
A: Yes, all changes are logged in the Activity Logs section.

**Q: What's the rate cache duration?**
A: 30 minutes. New rates available to users within 30 minutes or on page refresh.

**Q: Can I have multiple accounts for the same method?**
A: No, only one account per method type. You can update it instead.

## Keyboard Shortcuts (Admin)

- Navigate to Sub. Management: Alt + M
- Open Add Payment Method: Alt + N (when on Payment Methods tab)

## Tips & Tricks

1. **Bulk Account Updates**: If you have multiple accounts, create them separately. Each method type can only have one active account.

2. **Rate Management**: Update the rate during market hours when rates are stable. Set it once a day or when rates change significantly.

3. **Testing**: You can deactivate a method to test how the UI looks with fewer options.

4. **Activity Log**: Check the Activity Logs to see all changes made to payment methods and rates.

5. **Backup**: The system automatically logs all changes. You can refer to activity logs for historical data.

## Troubleshooting

**Problem**: Users don't see the new payment method
- **Solution**: Make sure "Active" checkbox is checked. Wait up to 10 minutes for cache to refresh.

**Problem**: Prices still show old rate
- **Solution**: Try refreshing the page. Browser may be caching old data.

**Problem**: Cannot edit payment method
- **Solution**: Try editing in a different browser or incognito window. Clear cache.

**Problem**: "Delete failed" error
- **Solution**: Payment method might be in use. Try deactivating instead of deleting.

## Support

For detailed documentation:
- API Reference: See `DYNAMIC_PAYMENT_METHODS.md`
- Full Setup Guide: See `SUBSCRIPTION_MANAGEMENT_SETUP.md`
- Implementation Details: See `IMPLEMENTATION_SUMMARY.md`
