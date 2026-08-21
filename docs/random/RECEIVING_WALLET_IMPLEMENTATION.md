# Receiving Wallet Implementation

## Summary

Added the ability for users to specify their wallet address where they want to receive the exchanged currency.

## Changes Made

### 1. Database Migration

**File:** `database/migrations/2026_08_21_084008_add_receiving_wallet_to_exchange_requests_table.php`

```php
Schema::table('exchange_requests', function (Blueprint $table) {
    $table->string('receiving_wallet', 500)->nullable()->after('proof_path');
});
```

**Field Details:**
- **Name:** `receiving_wallet`
- **Type:** `string(500)`
- **Nullable:** Yes
- **Purpose:** Store user's wallet address for receiving exchanged currency

### 2. Backend Changes

#### A. Model Update

**File:** `app/Models/ExchangeRequest.php`

Added `'receiving_wallet'` to `$fillable` array:
```php
protected $fillable = [
    'reference', 'user_id', 'guest_exchange_id', 'type',
    'from_currency_id', 'to_currency_id', 'amount', 'rate', 'fee', 'receive_amount',
    'proof_path', 'receiving_wallet', 'status', 'admin_notes', 'transaction_ref', 'remarks',
    'reviewed_by', 'reviewed_at', 'completed_at', 'idempotency_key',
];
```

#### B. Controller Validation

**File:** `app/Http/Controllers/Api/ExchangeRequestController.php`

Added validation rule:
```php
$data = $request->validate([
    'type' => ['required', 'in:buy,sell'],
    'from_currency_id' => ['required', 'exists:currencies,id'],
    'to_currency_id' => ['required', 'exists:currencies,id', 'different:from_currency_id'],
    'amount' => ['required', 'numeric', 'gt:0'],
    'receiving_wallet' => ['required', 'string', 'max:500'], // ← NEW
    'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf,webp', 'max:5120'],
    // ... other fields
]);
```

**Validation Rules:**
- ✅ **Required:** User must provide wallet address
- ✅ **String:** Must be text
- ✅ **Max 500 characters:** Allows for long addresses (crypto, email, etc.)

#### C. Service Update

**File:** `app/Services/ExchangeService.php`

Added field to exchange creation:
```php
$exchange = ExchangeRequest::create([
    'reference'         => ReferenceGenerator::exchange(),
    'user_id'           => $user->id,
    'type'              => $type,
    'from_currency_id'  => $from->id,
    'to_currency_id'    => $to->id,
    'amount'            => $amount,
    'rate'              => $calc['rate'],
    'fee'               => $calc['fee'],
    'receive_amount'    => $calc['receive_amount'],
    'proof_path'        => $data['proof_path'] ?? null,
    'receiving_wallet'  => $data['receiving_wallet'] ?? null, // ← NEW
    'transaction_reference' => $data['transaction_reference'] ?? null,
    'remarks'           => $data['remarks'] ?? null,
    'status'            => 'pending',
    'idempotency_key'   => $data['idempotency_key'] ?? null,
]);
```

#### D. API Resource

**File:** `app/Http/Resources/ExchangeRequestResource.php`

Added field to API response:
```php
return [
    'id' => $this->id,
    'reference' => $this->reference,
    // ... other fields
    'receive_amount' => $this->receive_amount,
    'receiving_wallet' => $this->receiving_wallet, // ← NEW
    'proof_path' => $this->proof_path,
    // ... other fields
];
```

### 3. Frontend Changes

#### A. State Management

**File:** `frontend/app/(app)/exchange/page.tsx`

Added state variable:
```typescript
const [receiveWallet, setReceiveWallet] = useState('')
```

#### B. Step 2 UI

Added wallet input section in Step 2:
```tsx
{/* Receive Payment Wallet Input */}
<div className="mb-6">
    <p className="text-paper text-sm font-medium mb-3">
        Your {toCurr?.name} wallet to receive payment
    </p>
    <div className="bg-ink2/60 border border-paper/10 rounded-md p-4">
        <div className="flex items-center gap-2 mb-2">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-gold">
                <rect x="2" y="5" width="20" height="14" rx="2" />
                <path d="M2 10h20" />
            </svg>
            <p className="text-xs text-paper/50 uppercase tracking-wide font-semibold">
                {toCurr?.name} Wallet Address
            </p>
        </div>
        <input
            type="text"
            value={receiveWallet}
            onChange={(e) => setReceiveWallet(e.target.value)}
            placeholder={`Enter your ${toCurr?.code} wallet address`}
            className="w-full bg-ink rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 placeholder:font-sans"
        />
        <p className="text-[10px] text-paper/40 mt-2 leading-relaxed">
            ⓘ Enter the wallet address where you want to receive your {toCurr?.code}. 
            Double-check this address carefully.
        </p>
    </div>
</div>
```

#### C. Button Validation

Continue button disabled until wallet address is entered:
```tsx
<button
    onClick={() => setStep(3)}
    disabled={!receiveWallet.trim()}
    className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
>
    Continue
</button>
```

#### D. Form Submission

Added receiving_wallet to FormData:
```typescript
const fd = new FormData()
fd.append('type', 'buy')
fd.append('from_currency_id', String(fromCurr!.id))
fd.append('to_currency_id', String(toCurr!.id))
fd.append('amount', amount)
fd.append('receiving_wallet', receiveWallet) // ← NEW
fd.append('proof', proofFile)
if (txRef) fd.append('transaction_ref', txRef)
if (remarks) fd.append('remarks', remarks)
return ExchangeApi.create(fd)
```

#### E. Reset Function

Added to reset function:
```typescript
const resetAll = () => {
    setStep(1)
    setFromCode(null)
    setToCode(null)
    setAmount('')
    setReceiveWallet('') // ← NEW
    setProofFile(null)
    setTxRef('')
    setRemarks('')
    setFileError(null)
    setSubmittedSummary(null)
}
```

## Data Flow

### Request Flow:
```
User Input (Step 2)
    ↓
receiveWallet state: "TRC20:TYourWalletAddress..."
    ↓
FormData: receiving_wallet = "TRC20:TYourWalletAddress..."
    ↓
POST /api/v1/exchange-requests
    ↓
Controller Validation: required|string|max:500
    ↓
Service: createForUser()
    ↓
Database: exchange_requests.receiving_wallet
```

### Response Flow:
```
Database: exchange_requests.receiving_wallet
    ↓
ExchangeRequest Model
    ↓
ExchangeRequestResource
    ↓
API Response JSON
    ↓
Frontend (Exchange history, admin panel)
```

## Example Usage

### User Flow:

**Step 1:** Select currencies and amount
- Send: 100 USD-VOLET
- Receive: ~122 BDT

**Step 2:** Enter wallet information
- Send payment to: `volet-usd-wallet@example.com` (admin wallet)
- Your BDT wallet: `User enters: bkash:01712345678` ← **NEW FIELD**
- Click Continue

**Step 3:** Upload proof
- Upload payment screenshot
- Add transaction reference
- Submit

### Database Record:

```json
{
    "id": 123,
    "reference": "EXC-2026-001234",
    "user_id": 45,
    "type": "buy",
    "from_currency_id": 4,
    "to_currency_id": 1,
    "amount": "100.00000000",
    "rate": "122.00000000",
    "fee": "1.50000000",
    "receive_amount": "12078.00000000",
    "receiving_wallet": "bkash:01712345678",
    "proof_path": "exchange-proofs/abc123.jpg",
    "transaction_reference": "TX987654",
    "status": "pending",
    "created_at": "2026-08-21T08:40:00.000000Z"
}
```

## Admin Usage

When an admin reviews an exchange request, they can now see:

1. **From Currency:** USD-VOLET (amount: 100)
2. **To Currency:** BDT (amount: 12,078)
3. **User's Wallet:** bkash:01712345678 ← **Where to send payment**
4. **Payment Proof:** Screenshot uploaded
5. **Status:** Pending

Admin can use the `receiving_wallet` to know where to send the exchanged currency when completing the exchange.

## Validation Summary

| Layer | Check | Error Message |
|-------|-------|---------------|
| Frontend | Required (Step 2 button) | Button disabled |
| Backend | Required | "The receiving wallet field is required." |
| Backend | String | "The receiving wallet must be a string." |
| Backend | Max 500 chars | "The receiving wallet must not be greater than 500 characters." |

## Supported Wallet Formats

The field accepts any string up to 500 characters, allowing for:

- ✅ **Crypto addresses:** `TRC20:TYourWalletAddress123456...`
- ✅ **Email:** `user@example.com`
- ✅ **Mobile wallets:** `bkash:01712345678`
- ✅ **Bank accounts:** `Bank of XYZ - 1234567890`
- ✅ **Other services:** Any wallet identifier

**No format validation** - This is intentional as different currencies have different wallet formats.

## Security Considerations

1. **No format validation:** Field accepts any string to support various wallet types
2. **Max length:** 500 characters prevents abuse
3. **Required field:** Ensures admin knows where to send funds
4. **Stored in database:** Persistent record for audit trail
5. **Returned in API:** Admin can see wallet in exchange details

## Testing

### Test Cases:

#### 1. Valid Wallet ✅
```bash
POST /api/v1/exchange-requests
{
    "receiving_wallet": "TRC20:TYourWalletAddress"
    // ... other fields
}

Expected: 201 Created
```

#### 2. Missing Wallet ❌
```bash
POST /api/v1/exchange-requests
{
    // receiving_wallet not provided
}

Expected: 422 Unprocessable Entity
Message: "The receiving wallet field is required."
```

#### 3. Too Long ❌
```bash
POST /api/v1/exchange-requests
{
    "receiving_wallet": "[string longer than 500 chars]"
}

Expected: 422 Unprocessable Entity
Message: "The receiving wallet must not be greater than 500 characters."
```

#### 4. Empty String ❌
```bash
POST /api/v1/exchange-requests
{
    "receiving_wallet": ""
}

Expected: 422 Unprocessable Entity
Message: "The receiving wallet field is required."
```

## Migration Commands

```bash
# Run migration
php artisan migrate

# Rollback if needed
php artisan migrate:rollback

# Check migration status
php artisan migrate:status
```

## Future Enhancements

Possible improvements:

1. **Format validation per currency type:**
   - Crypto: Validate address format (TRC20, BEP20, etc.)
   - Email: Validate email format
   - Mobile: Validate phone number format

2. **Wallet verification:**
   - Send test transaction
   - Require user confirmation

3. **Saved wallets:**
   - Allow users to save frequently used wallets
   - Quick selection from saved list

4. **QR code support:**
   - Display QR code for crypto addresses
   - Scan QR to populate field

---

**Status:** ✅ Complete  
**Migration Run:** Yes  
**Database Column:** `exchange_requests.receiving_wallet`  
**Frontend:** Step 2 input field added  
**Backend:** Validation and storage implemented  
**Date:** August 21, 2026
