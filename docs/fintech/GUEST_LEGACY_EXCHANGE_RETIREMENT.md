# Legacy Guest Exchange retirement

Status: Phase A (audit, consumer migration, deprecation) implemented. Default behavior of the legacy endpoint is unchanged. Audit base commit: `e56d7b4c6f31cc122e27bba8f1458208abcb7ef6`.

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

### Migration actions (items 1-3 and 6 done in Phase A, see below; 4-5 pending)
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

## Implemented in Phase A (deprecation, nothing removed)

### Consumer migration
- Frontend: the "Classic Exchange" tab and `ClassicGuestWizard` (the only caller of `POST guest/exchange`) were removed from `frontend/app/(marketing)/GuestExchangeWizard.tsx`. The landing page now renders only the existing Live wizard (`QuoteExchangeWizard` with `guest`, which uses `GuestOrderApi` -> `POST guest/orders`). No new guest order behavior was added. The unused `GuestExchangeApi` client and `GuestExchangePayload` type were deleted. Frontend `tsc --noEmit` and the full Jest run passed.
- Legacy read routes (`GET guest/exchange/{reference}`, `POST guest/exchange/{reference}/proof`) are unchanged and keep working for existing references, with the switch on or off.
- k6 scripts `tests/stress/scenarios/guest_exchange.js` and `tests/stress/full-stress.js` are marked LEGACY (they already send a body the endpoint does not accept). Rewrite against quotes + `guest/orders` before any further load testing.
- Backend tests: `GuestNoRegistrationNoKycTest` keeps the characterization test that pins the current 422 (`id_document` required). The skipped test `test_legacy_guest_exchange_works_without_identity_document` now states it is superseded by the retirement decision (`guest/orders` is the no-document path).

### Deprecation signalling (config-driven, middleware `guest.legacy.deprecated`)
Applied only to `POST api/v1/guest/exchange`. Class: `App\Http\Middleware\DeprecateLegacyGuestExchange`.

| Header | Value |
|---|---|
| `Deprecation` | `true` (simple form). RFC 9745 defines a date form, `Deprecation: @<unix-seconds>`; switch to it once the owner picks a deprecation date. |
| `Sunset` | HTTP-date from `fintech.guest.legacy_exchange.sunset_at`. Since sign-off C the default is the owner's PROPOSED date, 2027-03-08T00:00:00Z (`Mon, 08 Mar 2027 00:00:00 GMT`). Set `GUEST_LEGACY_EXCHANGE_SUNSET_AT=` (empty) to drop the header. An unparsable value is ignored. |
| `Link` | `</api/v1/guest/orders>; rel="successor-version"` |

Headers are added to every response of that route, including 422 and 410. `guest/orders` and the legacy read routes carry no deprecation headers. No `Warning` header is used (not a convention in this codebase).

### Usage logging (removal evidence)
Each call to the legacy create route writes the structured log line `guest.legacy_exchange.create` with: `route`, `status`, `switch_enabled`, `client_family` (coarse: k6, curl, python, postman, node, browser, other, none), `origin_host` (host of the `Origin` header, or null) and `request_id`, plus the standard log context. It never contains names, ids, emails, document names, IP addresses or the raw User-Agent. The log timestamp is the standard one.

Query examples:
- Log file: `grep '"message":"guest.legacy_exchange.create"' storage/logs/laravel.log`
- Loki: `{job=~".+"} |= "guest.legacy_exchange.create" | json | status != ""`
- Counter: cache key `metrics:guest_legacy_exchange:create_total` (total calls since the cache was last cleared, e.g. `php artisan tinker --execute="echo Cache::get('metrics:guest_legacy_exchange:create_total');"`). It is not exported to Prometheus. The log line is the durable evidence; the cache counter is a quick check only.

### Retirement switch
- `fintech.guest.legacy_exchange.enabled`, env `GUEST_LEGACY_EXCHANGE_ENABLED`, default `true` (nothing changes).
- When `false`, `POST guest/exchange` returns HTTP 410 with `{"message": ..., "code": "GUEST_LEGACY_EXCHANGE_RETIRED", "successor": "/api/v1/guest/orders"}`. The middleware runs before validation, so no document is stored and no `guest_exchanges`, `exchange_requests` or `users` row is created (covered by tests).
- Flipping to `false` is the retirement step. Do it only after the sunset window and with owner confirmation.
- The legacy status/read routes are unaffected by the switch.

## Migration plan and phases

| Phase | Scope | Status |
|---|---|---|
| A. Audit and deprecation | Consumer audit; UI migrated to `guest/orders`; deprecation headers, usage log, retirement switch (default on); docs and tests. | Done |
| B. Sunset window | Owner sets `GUEST_LEGACY_EXCHANGE_SUNSET_AT`; monitor the usage log; notify known consumers (the audit found none in this repository, third parties cannot be excluded). | Pending owner |
| C. Retire | Set `GUEST_LEGACY_EXCHANGE_ENABLED=false`. Create returns 410; reads keep working. | Pending owner approval |
| D. Remove | Delete the legacy create route and controller code. Decide retention or erasure of stored identity documents with legal counsel. Keep `guest/orders`. | Pending owner and legal |

### Exit criteria for Phase C
- Zero `guest.legacy_exchange.create` log lines for N consecutive days (owner picks N, for example 30), measured on production logs.
- No external consumer is known or unaccounted for, after the notification period.
- The Sunset date has passed and the owner confirmed in writing.

### Rollback
Set `GUEST_LEGACY_EXCHANGE_ENABLED=true` (or remove the variable) and reload config. The endpoint immediately validates and creates exactly as before. No data changes are involved. Before Phase D, rollback is always available; after Phase D it needs a code revert.

### What stays
- `guest/orders` (create, read, cancel) is the canonical guest API. The no-registration, no-KYC and no-document-upload-by-default requirement and the supported crypto and stablecoin pairs are unchanged.
- Existing legacy rows stay readable: `guest_exchanges`, linked `exchange_requests`, the admin exchanges page and the admin KYC "Guest documents" tab. `ExpireGuestAccount` keeps running.
- No stored document or row was deleted or moved.

### OpenAPI
No OpenAPI or Postman spec in the repository mentions the guest endpoints, so none was updated. If one is added, mark `POST /guest/exchange` as `deprecated: true` and document the `Deprecation`, `Sunset` and `Link` response headers and the 410 body.

### Decisions needed from the owner
1. Sunset date (`GUEST_LEGACY_EXCHANGE_SUNSET_AT`) and, optionally, a deprecation date for the RFC 9745 form.
2. Notification wording and channel for known consumers.
3. Production traffic evidence and the value of N for the exit criteria.
4. Retention or erasure policy for stored identity documents (`guest-kyc/`) and `national_id_number`, under applicable law (legal counsel).
5. Whether accounts created by the legacy `wants_account` path (status `pending_activation`, `kyc_status` pending) need handling or a replacement on `guest/orders`.
## Sign-off C: sunset date, readiness gate and retirement machinery

Owner decision (written): "Proposed sunset: 8 March 2027. Audit consumers and migrate them to guest/orders before disabling the legacy endpoint. Stop new legacy identity-document collection. Inventory existing documents, establish legally required retention, restrict access, encrypt and securely delete after retention expires. Keep wants_account as optional registration, never as a mandatory guest-exchange requirement."

### Conflict handled explicitly (not silently resolved)

"Stop new legacy identity-document collection" cannot be achieved without either (a) disabling the legacy create endpoint (`GUEST_LEGACY_EXCHANGE_ENABLED=false`, answers 410) or (b) changing the legacy controller's validation, which is a guest-behavior change. The same decision says not to disable the endpoint before consumers are audited and migrated, and production consumers cannot be verified from this repository.

Resolution implemented: the machinery and the readiness gate are built and the sunset date is set, but **the retirement switch stays ON** (`enabled` default true, new flag default false). Flipping either the existing switch or the new flag is the "stop new document collection" step. It is an owner decision to take after the readiness gate passes. The legacy controller is not edited.

### What was added

| Item | Detail |
|---|---|
| Sunset header | `sunset_at` defaults to `2027-03-08T00:00:00Z` (PROPOSED by the owner). It only adds the `Sunset` header. Behavior is otherwise unchanged. |
| Optional automatic retirement | `fintech.guest.legacy_exchange.retire_after_sunset`, env `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET`, **default false**. Implemented in `DeprecateLegacyGuestExchange` (middleware, not the controller). When true and now >= `sunset_at`, create answers 410 with the same body and code as the switch-off path, before validation, storing nothing. A missing or unparsable `sunset_at` never retires. |
| Readiness command | `php artisan fintech:guest-legacy-exchange-readiness` (read-only, exit 1 until every item is PASS). |
| Document tooling | See `GUEST_IDENTITY_DOCUMENTS_GOVERNANCE.md` (inventory, encrypt, purge, access restriction, append-only events). All dry-run or off by default. |

GET `guest/exchange/{reference}`, the proof upload route and `guest/orders` are unaffected in every configuration (tests).

### Readiness checks

| Item | PASS when | Otherwise |
|---|---|---|
| `sunset_date` | configured and in the future | FAIL |
| `usage_evidence` | production log export (config `readiness.production_log_path`, env `GUEST_LEGACY_EXCHANGE_PRODUCTION_LOG_PATH`) shows 0 `guest.legacy_exchange.create` lines in the last N days (`readiness.window_days`, default 30) | NEEDS_OWNER with no production source (local log hits and the cache counter are printed as facts only, they cannot prove production traffic); FAIL on hits |
| `internal_consumers` | audit doc `.agents/tasks/fintech-m00/legacy-guest-consumers.md` present and a re-grep of `frontend/` for `guest/exchange`, `national_id_number`, `id_document` finds (the bare `national_id` is not used: the logged-in user KYC page has a `national_id` document type) nothing outside comments, tests and admin read-side pages | FAIL on any non-admin consumer; NEEDS_OWNER if the doc or `frontend/` is missing |
| `external_consumer_notification` | `GUEST_LEGACY_EXCHANGE_CONSUMER_NOTIFICATION_REF` set by the owner after notifying | NEEDS_OWNER (never faked) |
| `document_inventory` | `fintech:guest-documents-inventory` has produced a report in this environment | NEEDS_OWNER |
| `retention_decision` | `retention_days` is not null | NEEDS_OWNER while null |
| `encryption_deletion_tooling` | commands and `guest_document_events` table exist | FAIL |
| `wants_account_decision` | `GUEST_LEGACY_EXCHANGE_WANTS_ACCOUNT_DECISION_REF` set | NEEDS_OWNER |

The output also prints both switch values, the sunset date and the current effective behavior (ACTIVE or RETIRED). The admin pages that display historical guest documents are counted as read-side references, not consumers; they stay until the retention decision.

### Phase timeline

| Phase | Scope | Gate |
|---|---|---|
| A | Audit, UI migration, deprecation headers, usage log, switch (done) | none |
| B | Sunset window. Proposed Sunset header date 2027-03-08. Monitor the usage log, notify known consumers. | owner confirms the date |
| B2 | Run the readiness command against production inputs | every item PASS |
| C | Stop new document collection: owner sets `GUEST_LEGACY_EXCHANGE_ENABLED=false`, or sets `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET=true` to retire automatically on/after the sunset date | readiness PASS and the owner's written approval |
| D | Remove legacy create code; execute the document retention, encryption and deletion decisions | owner, qualified counsel |

### Consumer notification checklist (owner)

1. Identify known external consumers (the repository shows none; third parties cannot be excluded).
2. Send the notice: endpoint, `Deprecation`/`Sunset` headers, successor `POST /api/v1/guest/orders` (no account, KYC or document upload), the sunset date.
3. Record the reference in `GUEST_LEGACY_EXCHANGE_CONSUMER_NOTIFICATION_REF`.
4. Export production logs for the window and set `GUEST_LEGACY_EXCHANGE_PRODUCTION_LOG_PATH`.
5. Record the `wants_account` decision (below) in `GUEST_LEGACY_EXCHANGE_WANTS_ACCOUNT_DECISION_REF`.

### wants_account

- On the legacy endpoint `wants_account` is optional (`sometimes|nullable`). Omitted or false creates no user. Covered by tests (`WantsAccountOptionalTest`).
- `guest/orders` has **no equivalent**: it never creates an account. Owner decision needed: does optional account creation need a replacement on `guest/orders`? If yes it must stay optional, never a requirement for a guest order.
- Accounts created through the legacy path have `kyc_status = pending` and status `pending_activation`.

### Exit criteria (before Phase C)

- Readiness command: READY.
- Zero hits for N consecutive days on production logs, no unaccounted external consumer after notification.
- Owner's written approval.

### Rollback

Set `GUEST_LEGACY_EXCHANGE_ENABLED=true` and `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET=false` (or remove them) and reload config. The endpoint validates and creates exactly as before. No data changes are involved. The `Sunset` header can be dropped with an empty `GUEST_LEGACY_EXCHANGE_SUNSET_AT`.