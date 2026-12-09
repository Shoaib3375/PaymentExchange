# Legacy guest/exchange deprecation (Phase A)

The change adds a deprecation middleware on `POST api/v1/guest/exchange`, moves the only frontend caller to `guest/orders`, and adds docs, a consumer audit and 16 tests. The endpoint is not removed and its default behavior is unchanged. The 410 response exists only behind `GUEST_LEGACY_EXCHANGE_ENABLED=false` (default true).

Watch for: production traffic for the legacy endpoint is unverified (confirmed, correctly marked NEEDS_VERIFICATION in the report); a small `GuestExchangeWizard.tsx` rewrite removes the Classic tab (confirmed, owner-approved migration).

**Verdict**: APPROVED

## High-level view

The middleware wraps the route. With the switch on it calls the controller unchanged and only appends `Deprecation`, `Link` and optional `Sunset` headers plus a PII-free log line. With the switch off it returns 410 before the controller, so before validation. Only the create route carries it, so GET and proof routes for existing references are unaffected.

The production diff touches only `DeprecateLegacyGuestExchange.php`, one alias line in `bootstrap/app.php`, the legacy route registration in `routes/api.php`, and `config/fintech.php`. The controller, guest/orders, quotes, limits, pairs and providers are not in the diff. The frontend drops the Classic tab, and the Live wizard (guest/orders) is the sole path.

<details>
<summary>Issues (3)</summary>

1. **Unverified production traffic** (confirmed, informational, owner decision) — keep the switch on until sunset logs show zero hits. The report already says this.
2. **bootstrap/app.php alias line is outside the allowed list** (confirmed, minor) — it is the unavoidable one-line alias registration for the middleware. Accepted.
3. **Counter is cache-only** (confirmed, non-blocking) — the log line is the durable evidence. Export to Prometheus if wanted later.

</details>

<details>
<summary>Details</summary>

## Behavior preserved with the switch on

The middleware calls `$next($request)` when enabled and only decorates the response, so validation (422 without `id_document`) and creation are unchanged. Tests cover default 422, default 201 with rows created, and headers on both 201 and 422 responses. The usage-logging and header code sits in try/catch, so a bad `sunset_at` or cache failure cannot change the response (tested for the unparsable Sunset).

## 410 gate

The 410 is returned inside the middleware before the controller runs. Tests show an invalid body also returns 410 (not 422), with no rows or stored files. GET `guest/exchange/{ref}` and `/proof` keep working with the switch off, and guest/orders works in both switch states. A route-introspection test asserts only `POST api/v1/guest/exchange` carries the middleware.

## Logging and PII

The log context holds route, status, switch state, coarse client family, Origin host (host only, 100 chars) and request id. The test sends probe values for name, email and ID number and asserts they are absent. The test also asserts the exact key set. No IP or raw User-Agent is logged.

## Audit evidence and consumer migration

The report separates verified facts (local nginx logs, empty `guest_exchanges`, repo grep including the two sibling repos) from NEEDS_VERIFICATION items (production traffic, third-party callers, whether the temp password is emailed). A grep of the frontend at HEAD finds `guest/exchange` only in a comment in the wizard, and there are no references to `GuestExchangeApi` or `ClassicGuest`. That matches the claim that the sole caller was migrated. The wizard now renders only `LiveGuestWizard`.

## Compliance and scope

A route test asserts no auth/kyc/verified/permission/role middleware on any `guest/` route. No migration, KYC or registration requirement was added. `GuestNoRegistrationNoKycTest` keeps the 422 characterization test, and the superseded test is skipped with a retirement-plan reason that points to the retirement doc. `EnsureUserIsAdmin.php` and its test are not in any of the three commits and remain uncommitted. Staging was by path. The only "HoldService" hits in the diff are guardrail notes in the audit docs, and there is no Phase 2 code.

## Evidence

The report lists the test runs: the new file (16 passed), the guest regression group (55 passed, 1 skipped), and the full suite (1332 passed, 0 failed). These were not re-run, as instructed. The evidence is specific and consistent with the diff, and no doubt remained that called for a spot-check.

</details>

<details>
<summary>File map</summary>

Production: `app/Http/Middleware/DeprecateLegacyGuestExchange.php` (new), `bootstrap/app.php` (alias), `routes/api.php` (route hook), `config/fintech.php` (switch and sunset). Frontend: wizard (Classic tab removed), `lib/api/index.ts` and `lib/types.ts` (unused client and type removed). Tests: new deprecation test, skip reason updated, k6 legacy comments. Docs: retirement doc, consumer audit, report, roadmap and product requirement notes. Full diff: `git diff e56d7b4c6f31cc122e27bba8f1458208abcb7ef6 HEAD`.

</details>
