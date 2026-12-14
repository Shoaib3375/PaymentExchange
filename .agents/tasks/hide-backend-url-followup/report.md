# Report: hide-backend-url follow-up

## Files changed
- `app/Http/Controllers/Api/OrderStreamController.php`: `Cache-Control: no-cache, no-transform`. Other SSE headers unchanged.
- `app/Http/Resources/ExchangeRequestResource.php`: `proof_url`, `guest_exchange.id_document_url`, `guest_exchange.payment_proof_url` now `/api/v1/admin/files/local/<base64>` (no `url()`).
- `app/Http/Controllers/Api/Admin/KycController.php`: `id_document_url`, `payment_proof_url` made relative the same way.
- No frontend edits. `frontend/app/api/admin-file/route.ts` matches `/\/api\/v1\/(.+)$/` unanchored, so relative values work. kyc/exchanges pages proxy these fields via `/api/admin-file`. `lib/utils.ts` helpers already relative and pass external http(s) through.

## Intentionally left absolute / unchanged (see plan.md audit table)
- Tatum webhook callback (`BlockchainScannerManager::webhookUrl`): external provider must reach the real host.
- Signed email-verification link, password-reset/referral/mail links, `verifyEmail` redirect: emails or frontend URLs.
- `otpauth://` URI, outbound provider/healthcheck URLs, CDN `image_path` redirects, provider `website_url`: third-party, not backend host.
- `logo_url`, `image_path`, `avatar_path`, `qr_code`: already relative or raw DB values.
- `subscriptions/page.tsx` reads `order.proof_url`; no Laravel producer found in `app/`, so no change.

## compress:false decision
Not added. No evidence of Next batching SSE (live proxy not exercised, see below). `no-transform` makes Next skip compression for this response, and `compress:false` would disable gzip for all Next responses.

## Commands run
- `php -l` on the 3 changed PHP files: no syntax errors.
- `npx tsc --noEmit` (frontend): only the known unrelated error `components/private-send/PayInInstructions.tsx: Cannot find module 'qrcode.react'`.
- `php artisan test --filter="ExchangeRequestIndexTest|ExchangeRequestStatusFilterGuestLinkedTest|GuestLiveOrderTest"`: 28 failed, 0 assertions. Cause is environmental: `SQLSTATE[08006] could not translate host name "db"` (Docker DB not running). Not caused by this change.
- Full `php artisan test`: hung and timed out (15 min) for the same DB reason.

## Not verified
- PHP tests did not pass or fail on merit; the DB is unavailable. No existing test asserts the converted fields (per plan).
- Live check not done: no DB, so `php artisan serve` could not serve JSON endpoints. No JSON curl, no `curl -N` of the SSE stream through the Next rewrite, no check of the final `Cache-Control` header (Symfony may append `private`).
- `npm test` and admin UI previews (kyc, exchanges) not run.
