# File Upload & Storage Paths - Complete Guide

## File Storage Locations

### Where Documents Are Saved:

```
Laravel Storage Root: storage/app/private/
│
├── exchange-proofs/
│   └── [User uploaded payment proof for authenticated exchanges]
│   └── Path: storage/app/private/exchange-proofs/
│   └── Access: /api/v1/admin/files/local/[base64_encoded_path]
│
├── kyc/
│   └── [User uploaded KYC documents]
│   └── Path: storage/app/private/kyc/
│   └── Access: /api/v1/admin/files/local/[base64_encoded_path]
│
├── guest-kyc/
│   └── [Guest exchange ID documents]
│   └── Path: storage/app/private/guest-kyc/
│   └── Access: /api/v1/admin/files/local/[base64_encoded_path]
│
└── guest-proofs/
    └── [Guest exchange payment proofs]
    └── Path: storage/app/private/guest-proofs/
    └── Access: /api/v1/admin/files/local/[base64_encoded_path]
```

---

## File Upload Logic - By Feature

### 1. Authenticated User Exchange (Recommended)

**Location:** `app/Http/Controllers/Api/ExchangeRequestController.php`

**Process:**
```php
// User creates exchange at /exchange (Step 3)
$file = $request->file('proof');
$filename = $file->getClientOriginalName();  // Preserves: invoice.jpg, receipt.png
$data['proof_path'] = $file->storeAs('exchange-proofs', $filename, 'local');
```

**Storage Path:** `storage/app/private/exchange-proofs/invoice.jpg`

**Database:** `exchange_requests.proof_path = "exchange-proofs/invoice.jpg"`

**API Access:**
```
GET /api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn
```

**Admin View:**
1. Go to `/admin/exchanges`
2. Click "Details" on exchange
3. Scroll to "Documents" → "Payment Proof"
4. Click "View" or "Download"

---

### 2. KYC Document Upload

**Location:** `app/Http/Controllers/Api/KycController.php`

**Process:**
```php
// User uploads KYC at /kyc
$file = $request->file('document');
$filename = $file->getClientOriginalName();
$path = $file->storeAs('kyc', $filename, 'local');
```

**Storage Path:** `storage/app/private/kyc/passport.jpg`

**Database:** `kyc_documents.file_path = "kyc/passport.jpg"`

**Types Accepted:**
- national_id
- passport
- driving_license
- selfie
- address_proof

---

### 3. Guest Exchange (No Account)

**Location:** `app/Http/Controllers/Api/Guest/GuestExchangeController.php`

#### A. Initial Upload (ID Document + Optional Payment Proof)

**Process:**
```php
// Initial guest exchange creation
$idDocFile = $request->file('id_document');
$idDocPath = $idDocFile->storeAs('guest-kyc', $idDocFile->getClientOriginalName(), 'local');

$proofFile = $request->file('payment_proof');  // Optional
$proofPath = $proofFile->storeAs('guest-proofs', $proofFile->getClientOriginalName(), 'local');
```

**Storage Paths:**
- ID Document: `storage/app/private/guest-kyc/id_card.jpg`
- Payment Proof: `storage/app/private/guest-proofs/payment.png`

**Database:**
- `guest_exchanges.id_document_path = "guest-kyc/id_card.jpg"`
- `guest_exchanges.payment_proof_path = "guest-proofs/payment.png"`

#### B. Upload Payment Proof Later

**Process:**
```php
// Guest uploads proof after creating exchange
$file = $request->file('payment_proof');
$path = $file->storeAs('guest-proofs', $file->getClientOriginalName(), 'local');
```

**Storage Path:** `storage/app/private/guest-proofs/screenshot.jpg`

---

## File Serving (Viewing & Downloading)

### FileServeController

**Location:** `app/Http/Controllers/Api/Admin/FileServeController.php`

**Process:**
```
Frontend sends: /api/v1/admin/files/local/[base64_path]
    ↓
Controller decodes: exchange-proofs/invoice.jpg
    ↓
Security checks:
  - Valid disk? ✓
  - No path traversal? ✓
  - File exists? ✓
    ↓
Get file from storage
    ↓
Detect MIME type from extension:
  - .jpg, .jpeg → image/jpeg
  - .png → image/png
  - .gif → image/gif
  - .webp → image/webp
  - .pdf → application/pdf
    ↓
Return with headers:
  - Content-Type: image/jpeg
  - Content-Disposition: inline; filename="invoice.jpg"
  - Cache-Control: public, max-age=86400
    ↓
Frontend displays in modal or downloads
```

### MIME Type Mapping

```php
$mimeTypes = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
    'pdf' => 'application/pdf',
    'txt' => 'text/plain',
    'zip' => 'application/zip',
];
```

---

## Frontend - View & Download

### FilePreview Component

**Location:** `frontend/app/(admin)/admin/exchanges/page.tsx`

**Features:**

1. **View Button** - Opens modal with full-size image
   ```tsx
   fetch(url, { credentials: 'include' })
     .then(r => r.blob())
     .then(blob => {
       // Display in modal
     })
   ```

2. **Download Button** - Downloads file to computer
   ```tsx
   fetch(url, { credentials: 'include' })
     .then(r => r.blob())
     .then(blob => {
       // Trigger browser download
     })
   ```

---

## File Details - What Gets Stored

### Original Filename Preservation

**Before (Wrong):**
```
User uploads: invoice.jpg
Stored as: VghouB471Nx4UGodBJ5vnlYV6Q4klA03SzISQfzp (no extension!)
Problem: MIME type detection fails → HTTP 500 error
```

**After (Correct):**
```
User uploads: invoice.jpg
Stored as: invoice.jpg (filename preserved!)
Problem: MIME type detects from .jpg → Works perfectly ✓
```

### Database Storage

```sql
-- exchange_requests
id: 3
proof_path: "exchange-proofs/invoice.jpg"  ← Relative path
proof_url: "http://localhost:8000/api/v1/admin/files/local/[base64]"  ← API URL

-- kyc_documents
id: 5
file_path: "kyc/passport.jpg"

-- guest_exchanges
id: 10
id_document_path: "guest-kyc/id_card.jpg"
payment_proof_path: "guest-proofs/payment.png"
```

---

## Disk Configuration

### filesystems.php

```php
'local' => [
    'driver' => 'local',
    'root' => storage_path('app/private'),  ← Files stored here
    'serve' => true,
    'throw' => false,
],
```

**Physical Path:** `e:\laravel\payments\PaymentExchange\storage\app\private\`

---

## Validation Rules

### Exchange Proof Upload

```php
'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf,webp', 'max:5120']
```

- **Required:** Yes
- **Accepted Types:** JPEG, PNG, PDF, WebP
- **Max Size:** 5120 KB (5 MB)

### KYC Document Upload

```php
'document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240']
```

- **Required:** Yes
- **Accepted Types:** JPEG, PNG, PDF, WebP
- **Max Size:** 10240 KB (10 MB)

### Guest Exchange ID Document

```php
'id_document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240']
```

---

## Troubleshooting

### Issue: "Failed to load file: HTTP 500"

**Causes:**
1. File doesn't have extension (old uploads)
2. MIME type detection failed
3. File doesn't exist in storage

**Solution:**
- New uploads preserve filename ✓
- FileServeController maps extension → MIME type ✓
- Check file exists in storage directory

### Issue: "Unable to preview file"

**Causes:**
1. Auth credentials not sent
2. CORS blocked
3. File encoding issue

**Solution:**
- Added `credentials: 'include'` to fetch ✓
- FileServeController handles responses ✓

### Issue: File shows as .json

**Causes:**
- Old upload method didn't preserve filename
- No extension stored
- MIME detection failed

**Solution:**
- All controllers now use `storeAs()` ✓
- New uploads preserve extensions ✓

---

## API Endpoints Reference

### Upload Exchange Proof
```
POST /api/v1/exchange-requests
Content-Type: multipart/form-data

{
    "type": "buy",
    "from_currency_id": 5,
    "to_currency_id": 3,
    "amount": "420",
    "receiving_wallet": "dlfjsdlfm",
    "proof": <file>,
    "remarks": "fdsf"
}

Response: 201 Created
{
    "data": {
        "proof_path": "exchange-proofs/invoice.jpg",
        "proof_url": "http://localhost:8000/api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn"
    }
}
```

### View File
```
GET /api/v1/admin/files/local/ZXhjaGFuZ2UtcHJvb2ZzL2ludm9pY2UuanBn

Response: 200 OK
Content-Type: image/jpeg
[Binary image data]
```

---

## Security Features

✅ **Path Validation:** No directory traversal allowed
✅ **File Type Validation:** Only allowed MIME types
✅ **Size Limits:** Max 5-10 MB depending on type
✅ **Disk Isolation:** Private disk, not publicly accessible
✅ **Base64 Encoding:** File paths encoded in URLs
✅ **Auth Required:** Only authenticated admins can view
✅ **MIME Type Detection:** Correct content type returned

---

## Summary

| Feature | Location | Storage Path | Size Limit |
|---------|----------|--------------|-----------|
| Exchange Proof | ExchangeRequestController | exchange-proofs/ | 5 MB |
| KYC Document | KycController | kyc/ | 10 MB |
| Guest ID | GuestExchangeController | guest-kyc/ | 10 MB |
| Guest Proof | GuestExchangeController | guest-proofs/ | 10 MB |

**Status:** ✅ All uploads preserve filename  
**Status:** ✅ MIME types detected correctly  
**Status:** ✅ File serving working properly  
**Status:** ✅ Admin can view and download  

---

**Date:** August 21, 2026
**All File Upload Issues:** Fixed ✓
