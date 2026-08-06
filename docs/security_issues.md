# Security Issues — PaymentExchange (AGIO)

Reviewed: API (Laravel) + Frontend (Next.js)  
Total findings: **20** — 2 Critical · 9 High · 6 Medium · 1 Low · 2 Informational

---

## Critical

---

### C-1 · Real Database Password Committed in `.env`

**File:** `.env` line 14  
**Risk:** Anyone with repository access can connect directly to the production database.

```dotenv
DB_PASSWORD=shoaibmesta2002   # ← real credential in VCS
```

**Fix:**
1. Rotate the database password immediately.
2. Add `.env` to `.gitignore` (use `.env.example` with placeholder values only).
3. In production, inject secrets via environment variables from a secrets manager (AWS Secrets Manager, Doppler, etc.) — never commit a real `.env`.

---

### C-2 · Path Traversal in `FileServeController`

**File:** `app/Http/Controllers/Api/Admin/FileServeController.php` lines 14–18  
**Risk:** An authenticated admin can base64-encode any path (e.g. `../../.env`, `../../../etc/passwd`) and read arbitrary files from the server filesystem.

```php
$filePath = base64_decode($path);                          // no sanitisation
abort_unless(Storage::disk($disk)->exists($filePath), 404);
return Storage::disk($disk)->response($filePath);          // serves the file
```

**Fix:** Validate the decoded path is within the expected storage root before serving.

```php
$filePath = base64_decode($path);

// Reject traversal sequences before hitting the filesystem
if (str_contains($filePath, '..') || str_starts_with($filePath, '/')) {
    abort(404);
}

abort_unless(Storage::disk($disk)->exists($filePath), 404);
return Storage::disk($disk)->response($filePath);
```

---

## High

---

### H-1 · `is_admin` is Mass-Assignable

**File:** `app/Models/User.php` lines 22–36  
**Risk:** `is_admin` is in `$fillable`. Any code path that passes raw request data to `User::create()` or `$user->update()` without explicitly filtering fields allows a user to escalate their own privileges.

```php
protected $fillable = [
    ...
    'is_admin',   // ← should not be here
    ...
];
```

**Fix:** Remove `is_admin` from `$fillable`. Set it only via direct assignment in trusted code.

```php
// In seeders / admin-only controllers only:
$user->is_admin = true;
$user->save();
```

---

### H-2 · Forgot Password Does Not Send Any Email

**File:** `app/Http/Controllers/Api/AuthController.php` lines 78–82  
**Risk:** The endpoint validates the email and returns a success message, but no reset email is ever sent. Users believe they received a link; they have not.

```php
public function forgotPassword(Request $request): JsonResponse
{
    $request->validate(['email' => ['required', 'email']]);
    return response()->json(['message' => 'If that email exists, a reset link has been sent.']);
    // nothing is actually sent
}
```

**Fix:** Implement using Laravel's built-in Password broker.

```php
use Illuminate\Support\Facades\Password;

Password::sendResetLink($request->only('email'));
return response()->json(['message' => 'If that email exists, a reset link has been sent.']);
```

---

### H-3 · Password Reset Silently Does Nothing (Returns 200)

**File:** `app/Http/Controllers/Api/AuthController.php` lines 88–96  
**Risk:** The reset endpoint validates input and returns HTTP 200 with a success-looking message, but no password is ever changed. A user who follows the reset flow believes their password was updated when it was not.

**Fix:** Implement the reset or return `501 Not Implemented` until it is ready.

```php
return response()->json(['message' => 'Password reset is not yet configured.'], 501);
```

---

### H-4 · 2FA Enable Does Not Confirm the Secret Works

**File:** `app/Http/Controllers/Api/ProfileController.php` lines 86–97  
**Risk:** Calling `POST /me/2fa/enable` immediately marks 2FA as active without the user proving they can generate a valid TOTP code. If the user loses the secret before setting up their authenticator app, they are locked into a broken 2FA state.

**Fix:** Split into two steps — generate & store a *pending* secret, then confirm with a valid TOTP code before activating.

```php
// Step 1 — POST /me/2fa/setup  → return secret, do NOT set two_factor_enabled_at
// Step 2 — POST /me/2fa/confirm { code: "123456" } → verify TOTP, then set two_factor_enabled_at
```

---

### H-5 · 2FA Disable Has No Verification

**File:** `app/Http/Controllers/Api/ProfileController.php` lines 99–107  
**Risk:** Any authenticated session can call `POST /me/2fa/disable` with no password or TOTP confirmation. A stolen token is enough to silently strip 2FA from an account.

**Fix:** Require the current password (or a valid TOTP code) before disabling.

```php
$request->validate(['password' => ['required', 'string']]);
if (!Hash::check($request->password, $request->user()->password)) {
    return response()->json(['message' => 'Incorrect password.'], 403);
}
```

---

### H-6 · Temporary Password Returned in Plain Text in API Response

**File:** `app/Http/Controllers/Api/Guest/GuestExchangeController.php` lines 97–107  
**Risk:** When `wants_account=true`, the generated temporary password is included in the JSON response body. It will appear in browser devtools, proxy logs, and any API gateway access logs.

```php
$response['temporary_password'] = $result['temp_password'];  // ← in response body
```

**Fix:** Send the temporary password via email only. Remove it from the response entirely.

---

### H-7 · No MIME Type Validation on File Uploads (4 endpoints)

**Files:**
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php` lines 43–44 (`id_document`, `payment_proof`)
- `app/Http/Controllers/Api/KycController.php` line 27 (`document`)
- `app/Http/Controllers/Api/SupportTicketController.php` line 60 (`attachment`)

**Risk:** All file upload fields are validated only with `'file'` and a size limit. An attacker can upload PHP scripts, HTML files, or other executable content.

**Fix:** Add a `mimes` rule to every file upload field.

```php
// KYC / identity documents
'document'       => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],
'id_document'    => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],
'payment_proof'  => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],

// Support ticket attachments
'attachment'     => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,gif,webp', 'max:5120'],
```

---

### H-8 · Auth Token Stored in `localStorage` (XSS Vulnerable)

**File:** `frontend/lib/api/http.ts` lines 9–12  
**Risk:** `localStorage` is readable by any JavaScript on the page. A single XSS vulnerability anywhere in the frontend is enough to exfiltrate the token and fully impersonate the user.

```ts
const token = localStorage.getItem('auth_token')
```

**Fix:** Store the token in an `HttpOnly` cookie set by the backend on login. The browser will send it automatically and JavaScript cannot read it.

```php
// In AuthController::login() / register()
return response()->json(['user' => new UserResource($user)])
    ->cookie('auth_token', $token, 120, '/', null, true, true); // HttpOnly, Secure
```

Remove all `localStorage.getItem/setItem/removeItem('auth_token')` calls from the frontend.

---

### H-9 · Client-Side Only Admin Guard (Bypassable)

**File:** `frontend/app/(admin)/layout.tsx` lines 47–52  
**Risk:** Admin route protection runs inside a `useEffect`, which fires *after* the page renders. There is a window where the admin UI is visible before the redirect fires. A user can also manipulate the Zustand store in browser devtools to bypass the check entirely.

```ts
useEffect(() => {
    if (isError) router.replace('/auth')
    if (!isLoading && !isError && !isAdmin) router.replace('/dashboard')
}, [isError, isLoading, isAdmin, router])
```

**Fix:** Add a Next.js `middleware.ts` that checks the token server-side before the page is served.

```ts
// middleware.ts (project root)
import { NextRequest, NextResponse } from 'next/server'

export function middleware(req: NextRequest) {
    const token = req.cookies.get('auth_token')?.value
    if (!token && req.nextUrl.pathname.startsWith('/admin')) {
        return NextResponse.redirect(new URL('/auth', req.url))
    }
    return NextResponse.next()
}

export const config = { matcher: ['/admin/:path*'] }
```

---

## Medium

---

### M-1 · Admin Middleware Checks `is_admin` Flag Only — No Role Verification

**File:** `app/Http/Middleware/EnsureUserIsAdmin.php` lines 13–17  
**Risk:** The middleware relies solely on the `is_admin` boolean column, which is also mass-assignable (see H-1). Spatie roles are installed but not enforced at the gate.

**Fix:** Add a Spatie role check alongside the boolean flag.

```php
if (!$user || (!$user->is_admin && !$user->hasAnyRole(['admin', 'super-admin']))) {
    return response()->json(['message' => 'Forbidden.'], 403);
}
```

---

### M-2 · `national_id_number` Stored in Plain Text

**File:** `app/Http/Controllers/Api/Guest/GuestExchangeController.php` lines 30–44  
**Risk:** National ID numbers are sensitive PII. Storing them unencrypted means a database breach exposes identity data directly. The architecture doc explicitly notes this field should be encrypted at rest.

**Fix:** Add an `encrypted` cast to the `GuestExchange` model.

```php
protected function casts(): array
{
    return [
        'national_id_number' => 'encrypted',
    ];
}
```

---

### M-3 · `uploadProof` Has No Status Guard or Rate Limit

**File:** `app/Http/Controllers/Api/Guest/GuestExchangeController.php` lines 55–57  
**Risk:** Any caller who knows a reference string can upload files against it regardless of the exchange's current status (e.g. already completed or rejected). There is also no rate limit on this unauthenticated endpoint beyond the global `throttle:api`.

**Fix:**

```php
// Status guard
if (!in_array($guest->status, ['pending_payment', 'under_review'])) {
    return response()->json(['message' => 'Exchange is not accepting proof uploads.'], 422);
}
```

Apply a dedicated throttle in `routes/api.php`:

```php
Route::post('exchange/{reference}/proof', [GuestExchangeController::class, 'uploadProof'])
    ->middleware('throttle:5,1');  // 5 uploads per minute per IP
```

---

### M-4 · `isAdmin` Derived from Client-Side User Object

**File:** `frontend/lib/stores/authStore.ts` line 12  
**Risk:** The `isAdmin` flag is computed from the API response and held in Zustand memory. It can be overwritten via browser devtools (`useAuthStore.setState({ isAdmin: true })`). While the API enforces real authorization, the frontend should not trust client-side state for routing decisions.

**Fix:** Verify admin status server-side in Next.js middleware (see H-9 fix) rather than relying on the in-memory store.

---

### M-5 · CORS Wildcard Methods and Headers with Credentials

**File:** `config/cors.php` lines 3–5  
**Risk:** `allowed_methods: ['*']` and `allowed_headers: ['*']` combined with `supports_credentials: true` is overly permissive. While the origin is restricted to `FRONTEND_URL`, wildcard headers with credentials can expose the API to unexpected cross-origin request patterns.

**Fix:**

```php
'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
'allowed_headers' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With'],
```

---

### M-6 · `APP_DEBUG=true` in Committed `.env`

**File:** `.env` line 7  
**Risk:** If this file is used in production (or if `APP_DEBUG` is not overridden), full stack traces including environment variable values will be returned in API error responses.

**Fix:** Set `APP_DEBUG=false` in any production environment. Never commit a `.env` with real values (see C-1).

---

## Low

---

### L-1 · Unvalidated `days` Parameter in Report Endpoint

**File:** `app/Http/Controllers/Api/Admin/ReportController.php` line 16  
**Risk:** `$request->integer('days', 30)` is used without validation. Passing `days=99999999` generates a date range spanning centuries, causing a slow full-table scan and potential denial of service.

**Fix:**

```php
$days = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:365']])['days'] ?? 30;
```

---

## Informational

---

### I-1 · Files Stored on Local Disk in Production

**Files:** All controllers using `->store('...', 'local')`  
**Note:** The architecture document explicitly states KYC documents and payment proofs must not live on local disk in production (use S3-compatible storage with private ACL and signed URLs). This is not a code bug but a deployment concern.

**Action:** Configure `FILESYSTEM_DISK=s3` in production and ensure all private buckets use restricted ACLs with short-lived signed URLs for admin viewing.

---

### I-2 · 2FA Implementation is Incomplete (No TOTP Verification at Login)

**File:** `app/Http/Controllers/Api/AuthController.php`  
**Note:** The 2FA secret is generated and stored, but the login flow does not check `two_factor_enabled_at` or prompt for a TOTP code. 2FA is effectively decorative until the login flow enforces it.

**Action:** After validating credentials in `login()`, check if `$user->two_factor_enabled_at` is set and require a TOTP code before issuing the token. Consider `pragmarx/google2fa-laravel` as noted in the architecture doc.

---

## Summary Table

| ID  | Severity     | Location                              | Title                                              |
|-----|--------------|---------------------------------------|----------------------------------------------------|
| C-1 | Critical     | `.env`                                | Real database password committed                   |
| C-2 | Critical     | `FileServeController`                 | Path traversal via base64-decoded path             |
| H-1 | High         | `User` model                          | `is_admin` is mass-assignable                      |
| H-2 | High         | `AuthController`                      | Forgot password sends no email                     |
| H-3 | High         | `AuthController`                      | Password reset silently does nothing               |
| H-4 | High         | `ProfileController`                   | 2FA enable has no confirmation step                |
| H-5 | High         | `ProfileController`                   | 2FA disable has no verification                    |
| H-6 | High         | `GuestExchangeController`             | Temporary password in API response body            |
| H-7 | High         | KYC / Guest / Support controllers     | No MIME type validation on file uploads            |
| H-8 | High         | `frontend/lib/api/http.ts`            | Auth token in `localStorage`                       |
| H-9 | High         | `frontend/app/(admin)/layout.tsx`     | Client-side only admin guard                       |
| M-1 | Medium       | `EnsureUserIsAdmin` middleware         | Admin check uses `is_admin` flag only              |
| M-2 | Medium       | `GuestExchangeController`             | `national_id_number` stored in plain text          |
| M-3 | Medium       | `GuestExchangeController`             | `uploadProof` has no status guard or rate limit    |
| M-4 | Medium       | `frontend/lib/stores/authStore.ts`    | `isAdmin` derived from client-side object          |
| M-5 | Medium       | `config/cors.php`                     | CORS wildcard methods/headers with credentials     |
| M-6 | Medium       | `.env`                                | `APP_DEBUG=true` in committed env file             |
| L-1 | Low          | `ReportController`                    | Unvalidated `days` parameter                       |
| I-1 | Info         | All file upload controllers           | Files stored on local disk (not S3)                |
| I-2 | Info         | `AuthController`                      | 2FA not enforced at login                          |
