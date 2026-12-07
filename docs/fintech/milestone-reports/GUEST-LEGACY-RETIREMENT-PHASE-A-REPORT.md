# Guest legacy exchange retirement, Phase A report

Branch: `fintechEngineeringIntegration` (local, not pushed). Base commit: `e56d7b4c6f31cc122e27bba8f1458208abcb7ef6` (recorded in `.agents/tasks/fintech-m00/legacy-guest-base-sha.txt`).
Commits: `ba1411a` (consumer audit, docs), `2cc2d23` (consumer migration and deprecation), plus the commit that adds this report.

**The legacy endpoint `POST api/v1/guest/exchange` is NOT removed. Its default behavior is unchanged. Phase 2 (HoldService, fund reservation, withdrawal settlement, fund release) is NOT started.** Guest Exchange business logic, provider integrations and `guest/orders` are untouched.

## 1. Consumer audit summary

Full file:line evidence: `.agents/tasks/fintech-m00/legacy-guest-consumers.md`. Narrative: `docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md`.

- Legacy routes (`routes/api.php`, throttle `guest-exchange`, 20 per hour per IP, no `jurisdiction` middleware): `POST guest/exchange` (needs `full_name`, `national_id_number`, `email`, `id_document`), `GET guest/exchange/{reference}`, `POST guest/exchange/{reference}/proof`.
- Canonical API: `POST guest/orders`, `GET guest/orders/{order}`, `POST guest/orders/{order}/cancel` (per-order `X-Guest-Token`).
- Frontend: one active caller of the legacy create endpoint, the "Classic Exchange" tab (`ClassicGuestWizard`). The default "Live" tab already used `guest/orders`. `GuestExchangeApi.show` and `.uploadProof` had no callers. Admin pages only display historical data.
- Backend internal consumers: controller, resource, model, admin exchange and KYC controllers, `ExpireGuestAccount` (hourly). No reconciliation or financial-audit code references guest-linked rows. No mail or notification class exists for guest exchanges.
- Other repositories: `agio-investigation` and `agio-sentinel` have 0 matches.
- Runtime evidence (local dev only): nginx `access.log` (21,800 lines, 27 Nov to 6 Dec) has 0 requests to `guest/exchange` or `guest/orders`. App and frontend container logs and `laravel.log` have 0 matches. `guest_exchanges` has 0 rows. `guest-kyc/` and `guest-proofs/` each hold 3 files with no matching rows (counted only, never opened or moved).
- Third-party callers and production traffic cannot be determined from the repository: NEEDS_VERIFICATION.

## 2. What was migrated

- Removed the "Classic Exchange" tab and `ClassicGuestWizard` from `frontend/app/(marketing)/GuestExchangeWizard.tsx`. The landing page now shows only the existing Live wizard (`guest/orders`). No new guest order behavior was added.
- Deleted the unused `GuestExchangeApi` client and `GuestExchangePayload` type.
- Legacy `GET` and `proof` routes are unchanged, so existing references still resolve.
- The two k6 scripts (`tests/stress/full-stress.js`, `tests/stress/scenarios/guest_exchange.js`) are marked as legacy with a comment. They were not rewritten.
- `GuestNoRegistrationNoKycTest`: the 422 characterization test is kept. The skipped test now states it is superseded by the retirement decision, with `guest/orders` as the no-document path.

## 3. Deprecation mechanics

- Middleware `App\Http\Middleware\DeprecateLegacyGuestExchange`, alias `guest.legacy.deprecated` (registered in `bootstrap/app.php`), applied only to `POST guest/exchange`. The controller is untouched.
- Headers on every response from that route: `Deprecation: true` and `Link: </api/v1/guest/orders>; rel="successor-version"`. `Sunset` is added only when `fintech.guest.legacy_exchange.sunset_at` is set. An unparsable value is ignored.
- Usage log `guest.legacy_exchange.create`: route, status, switch state, coarse client family, Origin host, request id. Cache counter `metrics:guest_legacy_exchange:create_total` is incremented. The counter is not exported to Prometheus, so the log line is the durable evidence.
- Retirement switch: `fintech.guest.legacy_exchange.enabled` (env `GUEST_LEGACY_EXCHANGE_ENABLED`, default `true`). When false the endpoint returns 410 `GUEST_LEGACY_EXCHANGE_RETIRED` before validation, so no row or document is stored. Not flipped.

## 4. Tests (executed in this run, sequentially, Docker `payment-exchange-app`)

| Check | Result |
|---|---|
| `--filter=GuestLegacyExchangeDeprecationTest` (new) | 16 passed, 85 assertions (re-run after pint) |
| `--group=guest-exchange-regression` | 55 passed, 1 skipped, 411 assertions (re-run after pint) |
| `--filter=GuestLiveOrderTest` | 19 passed, 128 assertions |
| `--filter=GuestRegressionTest` (Ledger) | 4 passed, 18 assertions |
| `--filter=QuoteOrderFlowTest` | 24 passed, 91 assertions |
| `--filter=ExchangeRequestIndexTest` | 5 passed, 20 assertions (no failure, so no failure output to capture) |
| Full backend suite (once) | **1332 passed, 6 skipped, 0 failed, 10625 assertions**, 1065 s |
| Frontend `npx tsc --noEmit` | exit 0 |
| Frontend `npx jest` | 12 suites, 116 tests passed |
| `pint --test` on the 2 new PHP files | the middleware had 1 style issue (`class_attributes_separation`). Pint was applied to that new file only. The re-run passes on both files |
| PHPStan | not configured (no `phpstan.neon` or `phpstan.neon.dist`), so not run |

`ExchangeRequestStatusFilterGuestLinkedTest` stays skipped by design.

Versus baseline (1316 passed, 6 skipped, 0 failed, 10540 assertions): +16 passed (the new test file), +85 assertions, skipped unchanged at 6, failed 0. The working tree included the uncommitted `super_admin` change.

An earlier full-suite attempt in this step ended without a summary line (output piped through PowerShell was cut short), so I discarded it and re-ran the suite once inside the container. Only the complete run is reported.

Observation, not changed: test logs repeatedly show `DbReplicaLogger: accumulatePrometheusCounter failed — Class "App\Http\Middleware\CacheService" not found`. `DbReplicaLogger.php` references `CacheService` without importing it. This file was not changed in this work and is outside the guest scope. The failure is caught and logged at debug level, so it does not fail tests. It means DB read counters for Prometheus are not accumulated. It needs an owner decision to fix.

## 5. Diff-scope review (`git diff --stat e56d7b4 HEAD`)

15 files changed. Guest-related production files: `app/Http/Middleware/DeprecateLegacyGuestExchange.php` (new), `routes/api.php` (the one legacy `POST exchange` registration), `config/fintech.php` (new `guest.legacy_exchange` keys), and `bootstrap/app.php` (one line registering the middleware alias; unavoidable for the alias, no behavior change). `GuestExchangeController` and every provider, quote, pricing and `guest/orders` file are not in the diff.
Other paths: frontend wizard, `lib/api/index.ts`, `lib/types.ts` (owner-approved consumer migration), tests, k6 scripts, docs, audit evidence under `.agents/`. Violations found: none, so nothing was reverted.

## 6. Security and privacy implications

- Stored identity documents: the legacy flow stores `guest-kyc/` files and plain-text `national_id_number` (already recorded in `docs/security_issues.md` M-2). Deprecation does not delete them. Retention or erasure is a legal decision for the owner. Nothing was deleted, moved or opened.
- Logging: the usage log has no name, email, ID number, document, IP address, full User-Agent or reference. It holds a coarse client family and the Origin host only.
- The 410 switch answers before validation, so a retired endpoint stores no document.
- The legacy routes still lack the `jurisdiction` middleware and still collect identity documents while enabled. The recommended path is to use the switch once the sunset window shows zero hits.
- No universal KYC, registration or document upload was introduced. The no-registration, no-KYC, no-document-upload-by-default requirement is preserved on `guest/orders`.

## 7. Rollback

- Set `GUEST_LEGACY_EXCHANGE_ENABLED=true` (default) to restore normal behavior, or `git revert 2cc2d23` to remove the middleware, route hook, config keys, frontend change and test changes. No migration was added, so no database rollback is needed.
- Reverting the frontend part restores the Classic tab. The deleted `GuestExchangeApi` client comes back with it.

## 8. Remaining risks

- Production traffic for the legacy endpoint is unverified. Third-party callers cannot be excluded. Do not flip the switch until the sunset window shows zero logged hits.
- No Sunset date is set, so clients get `Deprecation` and `Link` only.
- Stored identity documents and plain-text ID numbers remain.
- The `wants_account` legacy path (creates users with `kyc_status = pending`) has no replacement on `guest/orders`. Whether the temp password is emailed is NEEDS_VERIFICATION.
- The usage counter is a cache key and is not exported to Prometheus.
- The k6 scripts still target the legacy body shape and were already failing validation before this work.
- The `DbReplicaLogger` missing import described in section 4.

## 9. Owner decisions needed

1. Sunset date and notification wording.
2. Production traffic evidence and who confirms it.
3. Retention or erasure policy for `guest-kyc/`, `guest-proofs/` and `national_id_number`.
4. Whether `wants_account` needs a replacement on `guest/orders`.
5. Whether to rewrite the k6 scripts to `guest/orders`.
6. Whether to fix the `DbReplicaLogger` import (out of guest scope).
7. Written approval before Phase 2. Phase 2 is NOT approved and NOT started.

## 10. Isolation of the `super_admin` change

`app/Http/Middleware/EnsureUserIsAdmin.php` (modified), `tests/Feature/Admin/EnsureUserIsAdminTest.php` and `.agents/tasks/fintech-m00/super-admin-review.md` remain uncommitted and untouched by this work.

