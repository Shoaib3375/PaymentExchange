# Next Steps - Dynamic Wallet Fields Frontend

## What's Done ✅

**Backend:** 
- ✅ Database migrations for `wallet_fields` and `receiving_wallet_data`
- ✅ Currency model with wallet_fields array
- ✅ ExchangeRequest model updated to use receiving_wallet_data
- ✅ ExchangeRequestController with dynamic validation
- ✅ All 6 currencies seeded with wallet_fields config
- ✅ API returns wallet_fields in currency response

## What's NOT Done Yet 🚧

You need to implement the **Frontend** components:

### 1. Exchange Page - Dynamic Wallet Form (Step 2)

**File:** `frontend/app/(app)/exchange/page.tsx`

**Current Code:**
```typescript
{toCurr && (
  <div>
    <label>Receiving Wallet</label>
    <input 
      value={receiveWallet}
      onChange={(e) => setReceiveWallet(e.target.value)}
      placeholder="Enter wallet address"
    />
  </div>
)}
```

**New Code Needed:**
```typescript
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
      className="w-full px-3 py-2 border rounded-md"
    />
  </div>
))}
```

**State Update:**
```typescript
// Change from:
const [receiveWallet, setReceiveWallet] = useState('')

// To:
const [receiveWallet, setReceiveWallet] = useState<Record<string, string>>({})
```

**Form Submission Update:**
```typescript
// Change from:
fd.append('receiving_wallet', receiveWallet)

// To:
fd.append('receiving_wallet_data', JSON.stringify(receiveWallet))
```

### 2. Admin Currency Editor - Manage Wallet Fields

**File:** `frontend/app/(admin)/admin/currencies/page.tsx`

**Add Section:**
```typescript
<section className="space-y-4">
  <h3 className="font-semibold">Wallet Input Fields</h3>
  {walletFields.map((field, idx) => (
    <div key={idx} className="grid grid-cols-3 gap-2 p-3 bg-paper rounded">
      <input 
        value={field.label} 
        placeholder="Field Label (e.g., 'Email')"
        onChange={(e) => {
          const newFields = [...walletFields]
          newFields[idx].label = e.target.value
          setWalletFields(newFields)
        }}
      />
      <select 
        value={field.type}
        onChange={(e) => {
          const newFields = [...walletFields]
          newFields[idx].type = e.target.value
          setWalletFields(newFields)
        }}
      >
        <option value="text">Text</option>
        <option value="email">Email</option>
        <option value="tel">Phone</option>
        <option value="number">Number</option>
      </select>
      <div className="flex gap-2">
        <label className="flex items-center gap-2">
          <input 
            type="checkbox"
            checked={field.required}
            onChange={(e) => {
              const newFields = [...walletFields]
              newFields[idx].required = e.target.checked
              setWalletFields(newFields)
            }}
          />
          Required
        </label>
        <button 
          onClick={() => setWalletFields(walletFields.filter((_, i) => i !== idx))}
          className="text-brick hover:bg-brick/10 px-2 py-1 rounded"
        >
          Remove
        </button>
      </div>
    </div>
  ))}
  <button 
    onClick={() => setWalletFields([...walletFields, { name: '', label: '', type: 'text', required: true }])}
    className="text-emerald hover:bg-emerald/10 px-3 py-2 rounded"
  >
    + Add Field
  </button>
</section>
```

### 3. Admin Exchange Details - Display Wallet Data

**File:** `frontend/app/(admin)/admin/exchanges/page.tsx`

**Update Section:**
```typescript
{/* Receiving Wallet - Highlighted */}
{ex.receiving_wallet_data && (
  <div className="bg-emerald/10 border border-emerald/30 rounded-lg p-4">
    <div className="flex items-center gap-2 mb-3">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-emerald">
        <rect x="2" y="5" width="20" height="14" rx="2" />
        <path d="M2 10h20" />
      </svg>
      <span className="text-xs font-semibold uppercase tracking-wide text-emerald">
        {currCode(ex.to_currency)} Wallet Details
      </span>
    </div>
    <div className="bg-white/80 rounded-md p-3 space-y-2">
      {Object.entries(ex.receiving_wallet_data).map(([key, value]) => (
        <div key={key}>
          <span className="text-xs text-muted capitalize">{key}:</span>
          <p className="text-sm font-mono text-ink break-all">{value}</p>
        </div>
      ))}
    </div>
  </div>
)}
```

## Testing Instructions

### 1. Test Exchange Creation
1. Go to `/exchange`
2. Select different currencies in Step 2
3. Verify that wallet form fields change based on currency
4. For **Wise USD**: See only "Email" field
5. For **EUR**: See "IBAN" + "Account Holder Name"
6. For **Volet**: See "Phone" + "Email"
7. For **USDT-TRC20/BEP20**: See "Wallet Address"

### 2. Test Form Validation
1. Try to submit without filling required fields
2. Verify error messages are clear
3. Try to enter invalid email in email field
4. Verify email validation error

### 3. Test Admin View
1. Go to `/admin/exchanges`
2. Open exchange details
3. Verify all wallet fields are displayed
4. Check formatting looks good

### 4. Test Admin Currency Editor
1. Go to `/admin/currencies`
2. Edit a currency
3. Scroll to "Wallet Input Fields" section
4. Try adding a new field
5. Try removing a field
6. Save and verify in exchange form

## API Examples

### Get Currencies with Wallet Fields
```
GET /api/v1/currencies

Response:
{
  "data": [
    {
      "code": "USD-WISE",
      "name": "Wise USD",
      "wallet_fields": [
        {
          "name": "email",
          "label": "Wise Email Address",
          "type": "email",
          "required": true,
          "placeholder": "your@email.com"
        }
      ]
    }
  ]
}
```

### Create Exchange with Wallet Fields
```
POST /api/v1/exchange-requests

Body:
{
  "type": "buy",
  "from_currency_id": 5,
  "to_currency_id": 3,
  "amount": "420",
  "receiving_wallet_data": {
    "email": "user@example.com"
  },
  "proof": <file>
}

Response:
{
  "data": {
    "id": 5,
    "receiving_wallet": {
      "email": "user@example.com"
    }
  }
}
```

## Database State

### Currencies Table
```
BDT         → wallet_fields: [{ name: "account_number", ... }]
EUR         → wallet_fields: [{ name: "iban", ... }, { name: "account_holder", ... }]
USD-WISE    → wallet_fields: [{ name: "email", ... }]
USD-VOLET   → wallet_fields: [{ name: "phone", ... }, { name: "email", ... }]
USDT-TRC20  → wallet_fields: [{ name: "wallet_address", ... }]
USDT-BEP20  → wallet_fields: [{ name: "wallet_address", ... }]
```

### Exchange Requests Table
```
receiving_wallet_data: { "email": "user@email.com" }
receiving_wallet_data: { "iban": "...", "account_holder": "..." }
```

## Development Checklist

### Exchange Form
- [ ] State changed from string to object
- [ ] Form renders dynamic fields from `toCurr.wallet_fields`
- [ ] Input values stored in state object
- [ ] Submit sends `receiving_wallet_data` as JSON
- [ ] Validation error messages shown
- [ ] Form clears after successful submission

### Admin Currency Editor
- [ ] Wallet fields section visible
- [ ] Can add new field
- [ ] Can remove field
- [ ] Field type dropdown works
- [ ] Required checkbox works
- [ ] Changes saved to database
- [ ] Field name auto-generated from label

### Admin Exchange Details
- [ ] Wallet data displayed in highlighted box
- [ ] All fields shown (not just first one)
- [ ] Formatting readable and pretty
- [ ] Long wallet addresses wrap correctly

## Notes

- All backend validation is **automatic** based on currency config
- Frontend just needs to **display the form** dynamically
- **No validation needed** on frontend - backend handles it
- State management: Use object instead of string
- Admin currency editor: **Optional** for first release (can edit manually in DB)

## Quick Start

1. Update exchange form state to object
2. Add dynamic field rendering in exchange Step 2
3. Update form submission to send JSON
4. Update admin details to display object fields
5. Test with different currencies
6. (Optional) Add admin currency editor

---

**Ready to code!** Start with the exchange form, it's the most important part.

