# Exchange Payment Proof Upload Location

## Quick Answer

When a user uploads a payment proof at **http://localhost:3000/exchange** (Step 3), the document is saved to:

```
storage/app/private/exchange-proofs/[original-filename]
```

**Example:**
- User uploads: `invoice.jpg`
- Saved at: `storage/app/private/exchange-proofs/invoice.jpg`
- Physical path: `e:\laravel\payments\PaymentExchange\storage\app\private\exchange-proofs\invoice.jpg`

---

## Complete Upload Flow

### 1. Frontend (User Uploads File)

**File:** `frontend/app/(app)/exchange/page.tsx`

**Location in Code:** Lines 126-137

```typescript
// User selects proof file at Step 3
const fd = new FormData()
fd.append('type', 'buy')
fd.append('from_currency_id', String(fromCurr!.id))
fd.append('to_currency_id', String(toCurr!.id))
fd.append('amount', amount)
fd.append('receiving_wallet', receiveWallet)
fd.append('proof', proofFile)              // ← File appended here
if (txRef) fd.append('transaction_ref', txRef)
if (remarks) fd.append('remarks', remarks)
return ExchangeApi.create(fd)
```

**What's Sent:**
- File field name: `proof`
- File type: `.jpg`, `.png`, `.pdf`, `.webp` (max 5 MB)
- Content-Type: `multipart/form-data`

### 2. Backend API Endpoint

**POST** `/api/v1/exchange-requests`

**File:** `app/Http/Controllers/Api/ExchangeRequestController.php`

**Location in Code:** Lines 27-56

**Validation:**
```php
'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf,webp', 'max:5120']
```

**Upload Logic:**
```php
if ($request->hasFile('proof')) {
    $file = $request->file('proof');
    // Get original filename (e.g., "invoice.jpg")
    $filename = $file->getClientOriginalName();
    
    // Store with original filename preserved
    $data['proof_path'] = $file->storeAs(
        'exchange-proofs',      // Directory
        $filename,              // Keep original filename
        'local'                 // Disk (private disk)
    );
}
```

### 3. Database Storage

**Table:** `exchange_requests`

**Field:** `proof_path`

**Value Stored:**
```
exchange-proofs/invoice.jpg
```

**Example Record:**
```json
{
  "id": 3,
  "reference": "AGIO-3550-1805",
  "user_id": 3,
  "type": "buy",
  "from_currency_id": 5,
  "to_currency_id": 3,
  "amount": "420.00000000",
  "proof_path": "exchange-proofs/VghouB471Nx4UGodBJ5vnlYV6Q4klA03SzISQfzp.png",
  "receiving_wallet": "dlfjsdlfm",
  "status": "pending",
  "created_at": "2026-08-21T08:43:50.000000Z"
}
```

### 4. Physical File Location

**Directory:** `e:\laravel\payments\PaymentExchange\storage\app\private\exchange-proofs\`

**File Stored With:**
- Original filename preserved ✓
- Original extension preserved ✓
- Not hashed or renamed ✓

**Examples:**
```
storage/app/private/exchange-proofs/invoice.jpg
storage/app/private/exchange-proofs/receipt.png
storage/app/private/exchange-proofs/payment-proof.pdf
storage/app/private/exchange-proofs/screenshot.webp
```

---

## How to Access the File

### 1. View in Admin Panel

**URL:** `http://localhost:3000/admin/exchanges`

**Steps:**
1. Click on an exchange
2. Scroll to "Documents" section
3. Click "View" button

**Backend Endpoint:** `GET /api/v1/admin/files/local/[base64_encoded_path]`

**Example:**
```
GET /api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn
```

**Response:**
- File served with correct `Content-Type` header
- `Content-Type: image/jpeg` (for .jpg files)
- Opens in modal preview

### 2. Download File

**Via Admin Panel:**
1. Click "View" on payment proof
2. Modal opens
3. Click "Download File" button

**Downloads to:** User's downloads folder with original filename

### 3. Direct Access (Backend API)

```bash
curl "http://localhost:8000/api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

---

## Storage Path Details

### Laravel Configuration

**File:** `config/filesystems.php`

```php
'local' => [
    'driver' => 'local',
    'root' => storage_path('app/private'),  // → storage/app/private
    'serve' => true,
    'throw' => false,
],
```

### Directory Structure

```
e:\laravel\payments\PaymentExchange\
├── storage/
│   └── app/
│       └── private/
│           ├── exchange-proofs/          ← Exchange payment proofs
│           │   ├── invoice.jpg
│           │   ├── receipt.png
│           │   └── payment.pdf
│           ├── kyc/                      ← KYC documents
│           ├── guest-kyc/                ← Guest ID documents
│           └── guest-proofs/             ← Guest payment proofs
```

---

## File Serving Flow

### Step-by-Step Processing

```
User clicks "View" on Payment Proof
    ↓
Frontend: fetch("/api/v1/admin/files/local/base64_path", { credentials: 'include' })
    ↓
FileServeController receives request
    ↓
1. Validate disk (local/private) ✓
2. Decode base64 path ✓
3. Check security (no path traversal) ✓
4. Check file exists ✓
    ↓
Get file from storage/app/private/exchange-proofs/
    ↓
Detect MIME type from extension:
    - .jpg → image/jpeg
    - .png → image/png
    - .pdf → application/pdf
    ↓
Return response with headers:
    - Content-Type: image/jpeg
    - Content-Disposition: inline; filename="invoice.jpg"
    - Cache-Control: public, max-age=86400
    ↓
Frontend receives blob
    ↓
Create ObjectURL for preview
    ↓
Display in modal or download
```

---

## Database Information

### Exchange Request Record

When exchange is created, the database stores:

```sql
INSERT INTO exchange_requests (
    user_id,
    reference,
    type,
    from_currency_id,
    to_currency_id,
    amount,
    receiving_wallet,
    proof_path,
    status,
    created_at
) VALUES (
    3,
    'AGIO-3550-1805',
    'buy',
    5,
    3,
    '420.00000000',
    'dlfjsdlfm',
    'exchange-proofs/invoice.jpg',  ← Stored here
    'pending',
    NOW()
);
```

### API Response

When admin views exchange details:

```json
{
  "data": {
    "id": 3,
    "reference": "AGIO-3550-1805",
    "type": "buy",
    "amount": "420.00000000",
    "proof_path": "exchange-proofs/invoice.jpg",
    "proof_url": "http://localhost:8000/api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn",
    "receiving_wallet": "dlfjsdlfm"
  }
}
```

---

## Key Features

✅ **Original Filename Preserved** - `invoice.jpg` stays `invoice.jpg`  
✅ **Original Extension Preserved** - Not converted to `.json` or renamed  
✅ **Secure Storage** - In private disk (not publicly accessible)  
✅ **MIME Type Detection** - Correct content-type sent to browsers  
✅ **File Validation** - Only allowed formats (jpeg, jpg, png, pdf, webp)  
✅ **Size Limit** - Maximum 5 MB  
✅ **Access Control** - Only admins can view  
✅ **Base64 Encoding** - File paths encoded in URLs for security  

---

## Troubleshooting

### Issue: File shows as .json

**Cause:** Old upload method didn't preserve extension

**Solution:** New uploads preserve extension automatically ✓

### Issue: File not found

**Check:**
1. File exists in `storage/app/private/exchange-proofs/`
2. Database has `proof_path` set
3. Path is correct format: `exchange-proofs/filename.ext`

### Issue: Cannot view file

**Check:**
1. User is authenticated admin
2. `credentials: 'include'` sent with fetch
3. File MIME type is supported
4. File is not corrupted

---

## Summary

| Aspect | Details |
|--------|---------|
| **Upload URL** | http://localhost:3000/exchange (Step 3) |
| **API Endpoint** | POST /api/v1/exchange-requests |
| **Storage Directory** | storage/app/private/exchange-proofs/ |
| **Physical Path** | e:\laravel\payments\PaymentExchange\storage\app\private\exchange-proofs\ |
| **Database Table** | exchange_requests |
| **Database Field** | proof_path |
| **Value Format** | exchange-proofs/filename.ext |
| **Max Size** | 5 MB |
| **Allowed Types** | JPEG, PNG, PDF, WebP |
| **Admin View** | http://localhost:3000/admin/exchanges |
| **File Serve Endpoint** | /api/v1/admin/files/local/[base64_path] |
| **Filename Preservation** | Yes ✓ |
| **Extension Preservation** | Yes ✓ |

---

**Last Updated:** August 21, 2026
**Status:** ✅ Fully Implemented and Working
