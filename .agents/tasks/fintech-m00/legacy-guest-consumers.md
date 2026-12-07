# Legacy guest/exchange consumer findings

Base HEAD: e56d7b4c6f31cc122e27bba8f1458208abcb7ef6 (branch fintechEngineeringIntegration). Audit is read-only; no code changed.
Classes: internal-frontend / internal-backend / test / doc / external-unknown.

## Route registrations (routes/api.php, group `v1`, unnamed routes, middleware `throttle:guest-exchange`)
- L149 `Route::prefix('guest')->middleware('throttle:guest-exchange')` (limiter `AppServiceProvider.php:183`: 20/hour per IP)
- L150 POST `api/v1/guest/exchange` -> `GuestExchangeController@store`
- L151 GET `api/v1/guest/exchange/{reference}` -> `@show` (reference is the only credential; no token)
- L152 POST `api/v1/guest/exchange/{reference}/proof` -> `@uploadProof`
- No `jurisdiction` middleware on these; `guest/orders` has it.
- Canonical: L157-164 `guest/orders` -> `GuestOrderController` store (`jurisdiction`, `throttle:guest-order-create`), show and cancel (`throttle:guest-order-read`, `X-Guest-Token`).
- Controller `store` (GuestExchangeController.php:31-43) requires full_name, national_id_number, email, id_document (file, stored to `guest-kyc/` on the `local` disk, L60).

## Frontend
| Consumer | Evidence | Class | Reachable today | Migration action |
|---|---|---|---|---|
| API client `GuestExchangeApi.create/show/uploadProof` | frontend/lib/api/index.ts:43-46 | internal-frontend | via wizard only; `show` and `uploadProof` have no callers | remove client after Classic tab is retired |
| `ClassicGuestWizard` submit builds FormData with full_name, national_id_number, id_document and calls `GuestExchangeApi.create` | frontend/app/(marketing)/GuestExchangeWizard.tsx:183 (component), 340-348 (national id, id_document, create), 323-328 (`canProceedStep4` blocks without id file) | internal-frontend | YES. Landing page `app/(marketing)/page.tsx:101` -> `GuestExchangeWizard`; default tab is `live` (L888), "Classic Exchange" tab (L143-153) renders the legacy wizard (L914) | hide/deprecate Classic tab, keep Live tab; do after backend deprecation headers ship |
| `LiveGuestWizard` -> `QuoteExchangeWizard` guest mode -> `/guest/orders` | GuestExchangeWizard.tsx:161, 913; components/shared/QuoteExchangeWizard.tsx:29, 841, 942; lib/api/index.ts:206-212; lib/hooks/useGuestOrder.ts | internal-frontend | YES (default) | none; this is the canonical flow |
| Type `GuestExchangePayload` | frontend/lib/types.ts:407 | internal-frontend | unused type | remove with client |
| Admin exchange detail shows `guest_exchange` (full_name, email, id_document_url) | frontend/app/(admin)/admin/exchanges/page.tsx:246-341 | internal-frontend | yes, admin | keep; historical data display |
| Admin KYC "Guest documents" tab | frontend/app/(admin)/admin/kyc/page.tsx:284-287, 435; lib/api/admin/index.ts:63 | internal-frontend | yes, admin | keep until retention decision |
| Admin settings toggle `guest_exchange_enabled` | frontend/app/(admin)/admin/settings/page.tsx:9 | internal-frontend | yes | none; the same flag gates guest/orders (GuestOrderController.php:46) |
| Static HTML prototypes | resources/views/static/landing-page.html:78,753 (mock wizard, no API call to guest/exchange found) | doc | n/a | none |
| Frontend tests/mocks/Jest fixtures | git grep in frontend/ (excluding .next): no test, mock or fixture references guest/exchange | - | - | none |

## Backend
| Consumer | Evidence | Class | Migration action |
|---|---|---|---|
| GuestExchangeController (store/show/uploadProof) | app/Http/Controllers/Api/Guest/GuestExchangeController.php:25,145,154 | internal-backend | add Deprecation/Sunset headers (no behavior change), later remove |
| GuestExchangeResource | app/Http/Resources/GuestExchangeResource.php; used at controller L129,151 | internal-backend | remove with controller |
| Model GuestExchange | app/Models/GuestExchange.php; ExchangeRequest::guestExchange app/Models/ExchangeRequest.php:35 | internal-backend | keep (historical rows) |
| ExchangeRequestResource guest_exchange block | app/Http/Resources/ExchangeRequestResource.php:35-47 | internal-backend | keep |
| Admin ExchangeRequestController loads guestExchange | app/Http/Controllers/Api/Admin/ExchangeRequestController.php:38 | internal-backend | keep; admin approval of guest-linked requests runs through ExchangeService (protected, unchanged) |
| Admin KycController::guestDocuments | app/Http/Controllers/Api/Admin/KycController.php:35-39; routes/api.php:401 | internal-backend | keep until retention decision |
| ExpireGuestAccount job, scheduled hourly | app/Jobs/ExpireGuestAccount.php:13,27; routes/console.php:32 | internal-backend | keep while any pending_payment rows could exist |
| Admin CurrencyController in-use check on guest_exchanges | app/Http/Controllers/Api/Admin/CurrencyController.php:31-32 | internal-backend | keep |
| ReferenceGenerator uniqueness check | app/Services/ReferenceGenerator.php:12 | internal-backend | keep |
| SettingService / SettingController `guest_exchange_enabled` | app/Services/SettingService.php:16; Admin/SettingController.php:22 | internal-backend | keep |
| Guardrails (HoldService, WorkflowEngine, WorkflowTypeRegistry, Investigation GuestExclusion) | app/Services/Fintech/HoldService.php:100,440; WorkflowEngine.php:64; app/Domain/Investigation/GuestExclusion.php | internal-backend | keep |
| Mail templates / Notifications / Mail classes | git grep -i guest in resources, app/Mail, app/Notifications: only static HTML prototypes; no mail or notification for guest exchanges (controller comment L139 says the temp password is emailed, but no code in the controller sends it) | - | NEEDS_VERIFICATION of the temp-password email path (wants_account) |
| Reconciliation / audit | no references to `guest_exchange_id` outside the files above (git grep app). Guest/exchange rows are NOT in reconciliation or financial audit | internal-backend | gap for the reconciliation workstream; guest/orders are the ones to be covered |

## Tests
| Test | Evidence | Class | Action |
|---|---|---|---|
| Route middleware baseline | tests/Feature/GuestExchange/GuestControlsBaselineTest.php:85-87 | test | update when routes are deprecated |
| Governance isolation (route list) | tests/Feature/GuestExchange/GuestGovernanceIsolationTest.php:86 | test | update on removal |
| Characterization of document requirement | tests/Feature/GuestExchange/GuestNoRegistrationNoKycTest.php:90-140 (POST /api/v1/guest/exchange at L140) | test | rewrite to assert the deprecation/retirement behavior |
| Empty-body reachability | tests/Feature/Governance/ApprovalRequestApiTest.php:311-318 | test | update on removal |
| Guest-linked ExchangeRequest fixtures | tests/Feature/ExchangeRequestIndexTest.php:73-92; ExchangeRequestStatusFilterGuestLinkedTest.php:49-79; BackendArchitectureJobsTest.php:130; GuestFlowHelpers.php:107-108 | test | keep (model-level, not HTTP) |
| Architecture guards | tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php:89 (lists GuestExchangeController.php, ExpireGuestAccount.php); Investigation tests | test | update file list if controller deleted |
| k6 stress | tests/stress/scenarios/guest_exchange.js:6-8,35,70; tests/stress/full-stress.js:285,303; tests/stress/run.ps1:37 | test | repoint to guest/orders |

## Docs / OpenAPI / Postman
- No OpenAPI or Postman file mentions guest/exchange (git grep outside docs/tests/app/frontend returned only .agents notes).
- Docs: docs/frontend.md:185-189,288; docs/AGIO-backend-architecture.md:223,271; docs/fintech/FINTECH_ARCHITECTURE.md:70; FINTECH_ENGINEERING_AUDIT.md:46,722,1025; FINTECH_GAP_ANALYSIS.md:90,698; FINTECH_IMPLEMENTATION_ROADMAP.md:167,180; docs/random/FILE_UPLOAD_STORAGE_PATHS.md:91,383; docs/security_issues.md:152-386. Action: mark legacy in docs/frontend.md and architecture docs when retired.

## agio-investigation / agio-sentinel (read-only)
- Recursive file search for `guest/exchange` in e:/laravel/payments/agio-investigation and e:/laravel/payments/agio-sentinel (excluding .git, node_modules, venvs): 0 matches in each. In PaymentExchange, tests/Feature/Investigation/* only assert guest records are excluded from responses.

## Runtime usage evidence
- App container nginx access log `/var/log/nginx/access.log` (inside payment-exchange-app): 21,800 lines, 27 Nov 2026 to 6 Dec 2026 (observed first/last timestamps); POST guest/exchange hits: 0; guest/orders hits: 0. The content is almost all Prometheus scrapes, so this is a local dev environment and says nothing about production.
- `docker logs payment-exchange-app`: 0 matches for guest/exchange. `docker logs payment-exchange-frontend`: 0 matches for guest. `storage/logs/laravel.log` (last write Nov 30): 0 matches.
- There is no separate nginx container. Loki/promtail config (.docker/monitoring/promtail/promtail-config.yml, loki-config.yml) has no guest-specific rules. Production traffic: NEEDS_VERIFICATION (external-unknown consumers cannot be ruled out; the route is public and unauthenticated).

## Data (read-only counts, local dev DB `paymentexchange`, pgsql)
- guest_exchanges rows: 0; exchange_requests with guest_exchange_id: 0 (exchange_requests total 0).
- Files on the `local` disk: guest-kyc/ = 3 files, guest-proofs/ = 3 files (COUNT ONLY; not opened or moved). With 0 DB rows these are orphans, most likely left by test runs. Retention/erasure of stored identity documents is a LEGAL decision for the owner. Nothing deleted.
- Production counts: NEEDS_VERIFICATION.

## External-unknown
- Any third party posting to the public `POST /api/v1/guest/exchange`: cannot be excluded. Only the k6 scripts and the Classic tab are known callers. Mitigation: Deprecation + Sunset headers and a logged hit counter before removal.

## Summary
- Only one frontend consumer of the legacy create endpoint: ClassicGuestWizard (GuestExchangeWizard.tsx:348), reachable via the "Classic Exchange" tab on the landing page. The default tab uses guest/orders.
