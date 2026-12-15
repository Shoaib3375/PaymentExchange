# Review: SSE no-transform and relative admin file URLs

The commit sets `Cache-Control: no-cache, no-transform` on the order SSE stream. It also drops the `url()` wrapper on five admin file fields, so they now return `/api/v1/admin/files/local/<base64>`. No frontend edits. **Watch for:** the live SSE header and the admin previews were never exercised (possible, low risk). **Verdict**: APPROVED

## High-level view

The SSE change is a single header string. The other headers (`Content-Type`, `X-Accel-Buffering`, `Connection`, CORS) are unchanged. `compress:false` was not added. That is justified: it would disable gzip for every Next response, there is no evidence of batching, and `no-transform` already tells Next to skip compression for this response.

Five sites changed: `proof_url`, `guest_exchange.id_document_url` and `guest_exchange.payment_proof_url` in `ExchangeRequestResource`, plus `id_document_url` and `payment_proof_url` in `KycController::guestDocuments`. I confirmed in the diff that only the `url(...)` wrapper was removed and the path and `base64_encode` are intact. The plan's audit table leaves the legitimately absolute URLs alone: Tatum webhook, signed email verification, password reset and referral links, `otpauth://`, and third-party CDN and provider URLs.

The frontend consumers still work. `frontend/app/api/admin-file/route.ts` extracts the path with the unanchored regex `/\/api\/v1\/(.+)$/`, so a relative value matches the same way an absolute one did. It still enforces the `admin/files/` prefix. The kyc and exchanges pages go through that proxy, per the report.

<details>
<summary>Issues (1)</summary>

1. **Live verification missing (possible, non-blocking)**: The final `Cache-Control` header (Symfony may append `private`) and the admin kyc and exchanges previews were not checked live because the DB was unavailable. Run `curl -sI -N` on the stream and open `/admin/kyc` and `/admin/exchanges` when the environment is up.

</details>

<details>
<summary>Details</summary>

## Environment-limited verification

The PHP tests failed with `could not translate host name "db"` and made zero assertions, so they say nothing about this change. The report states this openly. No existing test asserts the converted fields. `php -l` passed on the changed files, and `tsc` showed only the known unrelated `qrcode.react` error. The change is a mechanical string edit and the proxy regex was checked by reading it, so the missing live check does not block approval.

## Compatibility

The JSON values change from absolute to relative, but the only consumer is the admin proxy, which accepts both forms. The report notes that `subscriptions/page.tsx` reads `order.proof_url`, and no Laravel producer for it was found. The commit is a single commit. It also includes the plan and report files under `.agents/`.

</details>

<details>
<summary>File map</summary>

- `app/Http/Controllers/Api/OrderStreamController.php`: Cache-Control gains `no-transform`.
- `app/Http/Resources/ExchangeRequestResource.php`: three file URLs made relative.
- `app/Http/Controllers/Api/Admin/KycController.php`: two file URLs made relative.
- `.agents/tasks/hide-backend-url-followup/{plan,report}.md`: task docs.

Full diff: `git show 6fe69d2`.

</details>
