# Legacy Guest Exchange retirement

Status: step 1 (consumer audit) complete. No code or behavior changed. Base commit: `e56d7b4c6f31cc122e27bba8f1458208abcb7ef6`.

Owner decision (written): the legacy `POST guest/exchange` flow may be retired because it requires `full_name`, `national_id_number`, `email` and an uploaded identity document. Conditions: audit consumers first, migrate consumers to `guest/orders`, deprecate before removal, break no integration without a migration plan, keep `guest/orders` as the canonical provider-backed guest API, and preserve the no-registration, no-KYC, no-document-upload-by-default requirement and the supported crypto and stablecoin pairs. `guest/orders` business logic, providers, pricing, quotes and limits are not to change.

Full evidence (file:line per consumer): `.agents/tasks/fintech-m00/legacy-guest-consumers.md`.

## Consumer audit

### Legacy routes (routes/api.php, unnamed, middleware `throttle:guest-exchange`, 20 per hour per IP, `AppServiceProvider.php:183`)
| Line | Route | Handler |
|---|---|---|
| 150 | POST `api/v1/guest/exchange` | `GuestExchangeController@store` |
| 151 | GET `api/v1/guest/exchange/{reference}` | `@show` |
| 152 | POST `api/v1/guest/exchange/{reference}/proof` | `@uploadProof` |

Related admin route: GET `admin/kyc/guest-documents` (routes/api.php:401, `Admin\KycController::guestDocuments`). The legacy routes have no `jurisdiction` middleware.

### Canonical path (routes/api.php:157-164)
`POST guest/orders` (`jurisdiction`, `throttle:guest-order-create`), `GET guest/orders/{order}` and `POST guest/orders/{order}/cancel` (`throttle:guest-order-read`, per-order `X-Guest-Token`).

### Classified consumers
| Class | Consumers |
|---|---|
| internal-frontend (active) | `ClassicGuestWizard` in `frontend/app/(marketing)/GuestExchangeWizard.tsx` (submit at L340-348 sends `national_id_number` and `id_document`, then `GuestExchangeApi.create`). Reachable from the landing page through the "Classic Exchange" tab (L143-153, L914). The default tab is `live` (L888) and uses `guest/orders` via `QuoteExchangeWizard`. |
| internal-frontend (dead code) | `GuestExchangeApi.show` and `.uploadProof` (`frontend/lib/api/index.ts:45-46`) have no callers. Type `GuestExchangePayload` (`frontend/lib/types.ts:407`). |
| internal-frontend (admin, read) | admin exchanges page (guest info and ID document, `app/(admin)/admin/exchanges/page.tsx:246-341`), admin KYC "Guest documents" tab (`app/(admin)/admin/kyc/page.tsx:284-435`). |
| internal-backend | `GuestExchangeController`, `GuestExchangeResource`, `GuestExchange` model, `ExchangeRequestResource` guest block, `Admin\ExchangeRequestController:38`, `Admin\KycController::guestDocuments`, `ExpireGuestAccount` job (hourly, `routes/console.php:32`), `Admin\CurrencyController:31-32`, `ReferenceGenerator:12`. No mail or notification class for guest exchanges. No reconciliation or financial-audit code references them. |
| test | GuestControlsBaselineTest:85-87, GuestGovernanceIsolationTest:86, GuestNoRegistrationNoKycTest:90-140, ApprovalRequestApiTest:311-318, model-level fixtures in ExchangeRequestIndexTest, ExchangeRequestStatusFilterGuestLinkedTest, BackendArchitectureJobsTest, GuestFilesDoNotReferenceGovernanceTest, k6 scripts `tests/stress/scenarios/guest_exchange.js` and `tests/stress/full-stress.js:285,303`. |
| doc | docs/frontend.md, AGIO-backend-architecture.md, fintech architecture/audit/gap/roadmap docs, docs/random/FILE_UPLOAD_STORAGE_PATHS.md, docs/security_issues.md. No OpenAPI or Postman file mentions the endpoint. |
| external-unknown | Any third party calling the public, unauthenticated `POST /api/v1/guest/exchange`. Cannot be excluded from the repository alone. |
| other repos | `agio-investigation` and `agio-sentinel`: 0 matches (read-only search). |

### Runtime usage (local dev only, no secrets)
- App container nginx `access.log`: 21,800 lines (27 Nov to 6 Dec 2026), 0 requests to `guest/exchange`, 0 to `guest/orders`. `docker logs` for app and frontend and `laravel.log`: 0 matches. These logs are mostly Prometheus scrapes. **Production usage: NEEDS_VERIFICATION.**
- Loki and promtail configs have no guest-specific rules.

### Data (local dev DB, read-only counts)
- `guest_exchanges`: 0 rows. `exchange_requests` with `guest_exchange_id`: 0.
- Storage: `guest-kyc/` has 3 files and `guest-proofs/` has 3 files, not opened. They are orphans in this database. **Retention and erasure of stored identity documents is a legal decision for the owner. Nothing was deleted or moved.**
- Production counts and files: NEEDS_VERIFICATION.

### Migration actions (proposed, not yet performed)
1. Backend: add `Deprecation` and `Sunset` response headers and a structured log line on the three legacy routes. No validation or business change.
2. Frontend: remove the "Classic Exchange" tab so the landing page uses only the Live (`guest/orders`) wizard, then delete `GuestExchangeApi` and `GuestExchangePayload`.
3. Tests and k6: repoint `guest_exchange.js` and `full-stress.js` to `guest/orders`; rewrite GuestNoRegistrationNoKycTest to assert the deprecation behavior.
4. Keep admin read paths, models and `ExpireGuestAccount` until historical rows and documents are handled by the owner's retention decision.
5. Removal of the routes only after the Sunset date passes with zero logged hits (production evidence needed).
6. Docs: mark the legacy flow in docs/frontend.md and architecture docs.

### Open items for the owner
- Production traffic evidence for the legacy endpoint.
- Sunset date.
- Retention or erasure policy for `guest-kyc/` documents and `national_id_number` (stored in plain text, docs/security_issues.md M-2).
- The legacy `wants_account` path creates users with `kyc_status = pending` (controller L94-102); decide whether it needs a replacement on `guest/orders`.
