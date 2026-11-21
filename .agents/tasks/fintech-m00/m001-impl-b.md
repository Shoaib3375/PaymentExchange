# FE-M00.1 group B implementation notes (H3, H5, H6)

Grouping: the task text said "H4, H5, H6", but the baseline (section 5) defines Group B as H3, H5, H6 and group A (m001-impl-a.md) already did H4. Per the instruction "take the second group listed", Group B = H3, H5, H6. H4 skipped (done in group A).
Nothing staged or committed. No migration. Guest Exchange files untouched.

## Status

| Hotfix | Status |
|---|---|
| H3 | FIXED |
| H5 | FIXED (both places) |
| H6 | NOT PERFORMED BY AGENT. Owner action (rotation, history purge, attestation). No code change possible. The only agent part, scrubbing `docs/security_issues.md`, is a doc edit outside the allowed doc edits (roadmap note only), so it is left for owner approval. |

## Files changed

- `app/Http/Middleware/VerifyProviderWebhook.php`
  - H3: `ltrim($c,'sha256=')` replaced by `str_starts_with` + `substr` (literal prefix only).
  - H5: the unsigned `sandbox` bypass now also requires `app()->environment('local','testing')`.
- `app/Http/Controllers/Webhooks/TatumWebhookController.php`
  - H5: with no `TATUM_WEBHOOK_SECRET`, unsigned is accepted only in `local`/`testing`; every other environment returns 401 (was: only `production` rejected).
- New: `tests/Feature/Hotfix/HotfixGroupBTest.php`.
- Docs: status note appended under FE-M00.1 in the roadmap.

## Defect confirmation

- H3: baseline reproduced 25% of valid HMAC digests altered (`ltrim` char set); the failure is a false 401 of valid signatures, not a bypass.
- H5: baseline showed Tatum accepting unsigned in any non-production env, and the provider middleware allowing unsigned only for the `sandbox` provider when `PROVIDER_SANDBOX_ENABLED=true` (non-sandbox providers already rejected).

## Tests (local test DB `paymentexchange_test`, rolled back)

New `HotfixGroupBTest`: 19 test cases (all pass).
- AT-H3-01: 400 generated bodies x 3 header forms (bare, `sha256=`, upper-case) accepted, incl. digests starting with a, 2, 5, 6; altered, truncated, double-prefix, `sha`-prefixed, empty signatures give 401.
- AT-H5-01: per environment (local, testing accepted; staging, production, qa, `Local2` give 401) for Tatum route and for the sandbox provider; non-sandbox provider with no secret is 401 in local, testing and production.

Regression run: `tests/Feature/Hotfix` (group A and B), `TatumWebhookControllerTest`, `GuestLiveOrderTest`, `OutboxEventTest`: 73 passed, 0 failed. `WebhookTest` + new tests: 21 passed, 1 failed; the failure is the baseline pre-existing `test_duplicate_webhook_returns_200_without_creating_second_record` (SQLSTATE 25P02, listed in `m001-failed-names.txt`). Full suite not rerun.

Roadmap acceptance: AT-H3-01 and AT-H5-01 covered. AT-H6-01/02 not applicable to the agent (CI scan arrives with FE-QA AT-QA-02; attestation is the owner's).

## Behaviour changes a user will notice

- H3: valid provider webhooks that were wrongly rejected (about 1 in 4) are now accepted.
- H5: Tatum webhooks without a configured secret now return 401 in staging/qa/any env other than local/testing. Staging must set `TATUM_WEBHOOK_SECRET`. Announce before deploy. Sandbox provider unsigned webhooks stop working outside local/testing.

## H6 findings for the owner (names only, no values)

Tracked files with literal secret-like values (from baseline): `.env.docker`, `docker-compose.yml`, `docs/security_issues.md`, `.env.testing`, `.env.example` (the last two are not in the roadmap list). Which are real: NEEDS_VERIFICATION. Owner must rotate, purge history, scrub `docs/security_issues.md`, and file attestation in `docs/fintech/reviews/`.

## Risks

- H3: previously dropped valid webhooks now processed, possibly a burst of late events; idempotency is by event id unique constraint.
- H5: staging without secret stops receiving Tatum webhooks. `APP_ENV` values other than exactly `local`/`testing` are treated as non-dev.
- Guest Exchange: guest live orders use these shared webhooks (H3, H5 effect on them is the intended fix); no guest file changed. Nothing REQUIRES EXPLICIT OWNER AUTHORIZATION in this group beyond noting the shared-infrastructure effect.

## Rollback

`git checkout -- app/Http/Middleware/VerifyProviderWebhook.php app/Http/Controllers/Webhooks/TatumWebhookController.php`, delete `tests/Feature/Hotfix/HotfixGroupBTest.php`. No schema or data change.

## Approvals needed

Owner written approval per item (H3, H5), security reviewer (G3) reads the diff, reviewer other than the author. H6: owner performs and attests; security lead (G3).
