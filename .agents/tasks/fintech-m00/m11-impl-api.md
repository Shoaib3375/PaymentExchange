# FE-M11.1 and FE-M11.2 implementation notes

Branch `fintechEngineeringIntegration`. Scope: internal read-only API and data contracts. FE-M11.3 to FE-M11.5 (events, Sentinel verification, Python integration test) are not part of this step. `agio-investigation` was not touched. Guest Exchange code was not touched.

Reference doc: `docs/fintech/investigation/README.md`.

## What was built

FE-M11.1
- Config `fintech.investigation.*` (flag `FINTECH_INVESTIGATION_ENABLED`, default false).
- Migration `2027_01_20_000001_create_investigation_api_requests_table` (append-only triggers, down() tested).
- Middleware: `AuditInvestigationRequest` (global, every request under the prefix, fail closed), `EnsureInvestigationEnabled`, `EnsureInvestigationServiceIdentity`, `RestrictInvestigationTokenScope`. Aliases `abilities`, `ability`, `investigation.enabled`, `investigation.identity` in `bootstrap/app.php`. Rate limiter `investigation`.
- 12 endpoint families, 24 GET routes (list and detail) behind `investigation.enabled`, `throttle:investigation`, `auth:sanctum`, `abilities:service:investigation:read`, `investigation.identity`.
- `InvestigationServiceIdentity`, `InvestigationServiceAccountSeeder`, commands `fintech:investigation-issue-token` (`--expires-days`, `--rotate`, `--name`) and `fintech:investigation-revoke-tokens` (`--token-id`).
- `OpaqueId`, `GuestExclusion`.

FE-M11.2
- 12 API Resource classes plus `JournalEntryResource`, base `InvestigationResource`, `Fmt`.
- 14 JSON schemas in `docs/fintech/investigation/schemas/v1/` (including `investigation-reference`).
- Contract tests with a small in-repo validator (`MiniJsonSchema`, no new dependency).

## Decisions made inside the locked constraints

- Request audit uses the new `investigation_api_requests` table, not `FinancialAuditWriter`, because the writer is off while `fintech.audit.enabled=false` and takes a per-stream advisory lock.
- The ability middleware alone passes wildcard tokens and cookie sessions, so `investigation.identity` additionally requires exactly one ability, a future expiry, and a non-admin user whose only role is `service_account`.
- Sanctum does not enforce abilities on ordinary routes. `RestrictInvestigationTokenScope` refuses the investigation token everywhere outside the prefix (negative test over every `api/*` route and method).
- Free text, payloads, bodies, headers, IPs and state snapshots are replaced by booleans, key names or SHA-256 hashes.
- `investigation_ref` is read-only and only populated from `reconciliation_cases.metadata.investigation_ref`.

## Open items for the owner (no code changed for these)

1. The 20 pre-existing routes in `InternalInvestigationController` still use `auth.internal` with ability `service:internal`. They are GET only and are now audited, but they are not behind the flag, not tied to the new ability, and several return raw Eloquent models (a known leak risk from the FE-M00 investigation). The current Python client still uses them. Migrating or retiring them changes what the Python service sees, so it is an owner decision.
2. `correlation_id` filtering exists only where the table stores a correlation id (journals, workflows, audit events, outbox). Wallet movements, holds, webhook evidence, provider records, reconciliation and approvals have no such column; adding one is a schema change.
3. `RestrictInvestigationTokenScope` adds one token primary-key lookup to API requests that carry a bearer token.
4. Rotating `FINTECH_INVESTIGATION_ID_KEY` (or `APP_KEY` when unset) changes all opaque ids.
5. Writing findings back to Laravel (the `agio_finding` ingest endpoint in the roadmap) remains out of scope and needs separate authorization.
6. No Sentinel code or infrastructure was assumed or built (FE-M11.4 verifies it).

## Commands run and results (all through `docker exec payment-exchange-app`)

- `php artisan migrate`, `migrate:rollback --step=1`, `migrate` on the dev database: up, down and up again all succeeded.
- `php artisan route:list --path=internal/investigation`: 44 routes (20 older, 24 new), all GET|HEAD.
- `php artisan test tests/Feature/Investigation`: 71 tests in 6 classes, 0 failures after fixing fixture and filter-rule issues found during the run (string filter rules were not split on `|`; `entity_id` and `aggregate_id` did not require their type parameter).
- Full suite `php artisan test`: 1015 passed, 1 skipped, 0 failed (8612 assertions, 763 s). FE-M10 baseline was 941 passed, 1 skipped. Guest tests are part of this run and pass. Summary: `m11-test-results.txt`.

Test classes: `InvestigationApiAccessTest` (18), `InvestigationAuditTest` (8), `InvestigationCommandsTest` (11), `InvestigationEndpointsTest` (16), `InvestigationContractTest` (8), `InvestigationArchitectureTest` (10).

## Commits

See the final message of the step for hashes.
