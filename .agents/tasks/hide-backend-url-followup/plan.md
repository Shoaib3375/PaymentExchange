# Plan: hide-backend-url follow-up (SSE headers, absolute URLs in Laravel JSON)

Context read: `.agents/tasks/hide-backend-url/{review,verification,plan}.md`. Frontend already uses relative `/api/v1` and `/storage` via the Next rewrite (commit 3c75232). Do not touch `agio-investigation` or `agio-sentinel`.

## Part 1. SSE buffering

Decision: set `Cache-Control: no-cache, no-transform` in `app/Http/Controllers/Api/OrderStreamController.php` (line 59, currently `'no-cache'`). Keep `Content-Type: text/event-stream`, `X-Accel-Buffering: no`, `Connection: keep-alive` and the two Access-Control headers unchanged. Symfony may append `private` to the header; that is fine because `no-transform` stays present, and Next's compression skips responses with `no-transform`.

Decision: do NOT set `compress: false` in `frontend/next.config.mjs`. It would disable gzip for every Next-served response. No evidence of batching exists (the live proxy was never exercised), and `no-transform` already stops Next compressing this one response. Revisit only if the live check below shows bursts, and report it then.

## Part 2. Absolute backend URLs in Laravel JSON: audit

Searched `app/` and `routes/` for `APP_URL`, `url(`, `asset(`, `Storage::url`, `->url(`, `route(`, `config('app.url')`, `getSchemeAndHttpHost`, `temporaryUrl`, `/storage/`.

| Site | What it emits | Decision | Reason |
|---|---|---|---|
| `app/Http/Resources/ExchangeRequestResource.php` line 25-28: `proof_url` = `url('/api/v1/admin/files/local/'.base64_encode(...))` | Absolute backend URL in admin JSON | CONVERT to `'/api/v1/admin/files/local/'.base64_encode(...)` | Browser receives it; relative path resolves via the Next rewrite |
| Same file, lines 46-48: `guest_exchange.id_document_url` | same | CONVERT | same |
| Same file, lines 49-52: `guest_exchange.payment_proof_url` | same | CONVERT | same |
| `app/Http/Controllers/Api/Admin/KycController.php` lines 65-68: `id_document_url` | same | CONVERT | same |
| Same file, lines 68-71: `payment_proof_url` | same | CONVERT | same |
| `app/Http/Controllers/Api/Admin/LiquidityProviderController.php` lines 59, 108: `logo_url = '/storage/'.$path` | Already relative | KEEP | Already correct |
| `CurrencyResource`, `CurrencyController`, `ExchangePairController`, `WalletWithdrawalController`: `image_path` | Raw DB value (relative path or external CDN URL) | KEEP | Not built from APP_URL; frontend `getCurrencyImage` handles both |
| `CurrencyController::getImage` line 137: `redirect($path)` for external CDN | Third-party URL | KEEP | Third-party host, not the backend |
| `UserResource` `avatar_path`, `WalletAddress.qr_code`, `LiquidityProviderResource`/`MarketController`/`QuoteResource` `logo_url`, `website_url` | Raw DB values | KEEP | No backend host generated; `website_url` is a provider's site |
| `app/Services/Blockchain/BlockchainScannerManager.php` `webhookUrl()` (`config('app.url')` + `/api/v1/webhooks/tatum/...`) | Callback URL sent to Tatum | KEEP | External provider must reach the real backend host |
| `app/Models/User.php` `sendEmailVerificationNotification` (`URL::temporarySignedRoute`) | Signed email link | KEEP | Email link, must point to the API for signature verification |
| `app/Models/User.php` `getReferralLinkAttribute`; `ResetPasswordNotification`; `app/Mail/*` (`config('app.frontend_url', config('app.url'))`) | Frontend URLs in emails/links | KEEP | Point at the frontend, used in emails |
| `AuthController::verifyEmail` redirect to `frontend_url` | Redirect | KEEP | Frontend URL, not a JSON field |
| `TotpService::getOtpauthUri` | `otpauth://` URI | KEEP | Not a backend URL |
| `routes/console.php` healthcheck URLs, `ChangeNowPrivateSendAdapter` base URL, `ProviderApiLogger`/`ProviderHttpClient` | Outbound third-party URLs | KEEP | External providers; not browser-facing backend URLs |
| `BackfillSimpleSwap/ChangeNowImagesCommand`, `SyncSimpleSwapCurrencies` (`Storage::disk('public')`, `parse_url`) | Store paths only | KEEP | No URL emitted |
| `Investigation/Fmt.php` `parse_url` | Redaction helper | KEEP | Internal investigation API, not browser-facing |
| `app/Http/Controllers/Api/Admin/FileServeController.php` | Serves file bytes | KEEP | Returns no URL |

No `Storage::url`, `asset(`, `route(` or `getSchemeAndHttpHost` calls exist in resources, controllers or models that feed browser JSON.

## Frontend consumers

- `frontend/app/api/admin-file/route.ts`: matches `rawUrl` with `/\/api\/v1\/(.+)$/` (not anchored to the start), so a relative `/api/v1/admin/files/local/...` still works. No change.
- `frontend/app/(admin)/admin/kyc/page.tsx`: `FileThumb` passes `id_document_url` and `payment_proof_url` to `fetchViaProxy` (the `/api/admin-file?url=` route). Works with relative values. No change.
- `frontend/app/(admin)/admin/exchanges/page.tsx`: `FilePreview` proxies `ex.proof_url`, `guest_exchange.payment_proof_url` and `id_document_url` the same way. Works. No change.
- `frontend/app/(admin)/admin/deposit-requests/page.tsx` and kyc `file_path`: already build `${API_BASE}/admin/files/local/...` from raw paths, not from these fields. No change.
- `frontend/app/(admin)/admin/subscriptions/page.tsx`: reads `order.proof_url` as an `<a href>`. No Laravel producer for `proof_url` on subscription orders was found in `app/`, so no change. Mention it in the report.
- `frontend/lib/utils.ts` (`getCurrencyImage`, `getStorageUrl`, `getCurrencyImageUrl`): already relative and still pass through external `http(s)` URLs. No change.
- No `startsWith('http')` check depends on the five converted fields.

## Steps

- [ ] 1. SSE header. Change `'Cache-Control' => 'no-cache'` to `'no-cache, no-transform'` in `app/Http/Controllers/Api/OrderStreamController.php`.
      Files: `app/Http/Controllers/Api/OrderStreamController.php`
      Verify: `php artisan test --filter=Stream` (or the whole suite if no stream test exists) passes. If a live backend is available: `curl -sI -N "http://localhost:3000/api/v1/orders/<id>/stream?stream_token=<t>"` shows `Cache-Control` containing `no-transform` and `Content-Type: text/event-stream`, and `curl -N` prints events one by one.

- [ ] 2. Make file URLs relative. Remove the `url(...)` wrapper (keep the path string and `base64_encode` call) at the five sites: `ExchangeRequestResource.php` (`proof_url`, `id_document_url`, `payment_proof_url`) and `Admin/KycController.php` (`id_document_url`, `payment_proof_url`). Result format: `/api/v1/admin/files/local/<base64>`.
      Files: `app/Http/Resources/ExchangeRequestResource.php`, `app/Http/Controllers/Api/Admin/KycController.php`
      Verify: `php artisan test` passes (no existing test asserts these fields; the only grep hit in tests is a frontend-scan fixture string in `tests/Feature/GuestLegacySunset/LegacySunsetRetirementTest.php`). Optionally `php artisan tinker --execute="echo json_encode((new App\Http\Resources\ExchangeRequestResource(App\Models\ExchangeRequest::first()))->toArray(request()));"` and confirm `proof_url` starts with `/api/v1/`.

- [ ] 3. Frontend check (no edits expected). From `frontend/`: `npx tsc --noEmit` (known unrelated `qrcode.react` error only) and `npm test`. With the backend and Next running, open `/admin/kyc` and `/admin/exchanges`, confirm ID document and payment proof previews load and the Network tab shows `/api/admin-file?url=%2Fapi%2Fv1%2Fadmin%2Ffiles%2F...`.
      Files: none
      Verify: commands above pass; previews render.

- [ ] 4. Report. State the `compress: false` decision (not set, reason above, and that it disables gzip for all Next responses), list every site with its decision, and note the subscriptions `proof_url` finding.

## Verification commands

- `php artisan test` (repo root)
- `cd frontend; npx tsc --noEmit; npm test`
- `curl -N` on the stream through `http://localhost:3000` (live check; skip and say so if the backend is not running)
