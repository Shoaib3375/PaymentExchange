# FE-M11 AGIO read-only investigation API for PaymentExchange

FE-M11 adds a feature-flagged, GET-only API under `/api/internal/investigation/v1/` so the separate Python agio-investigation service can read ledger, wallet, workflow, reconciliation, audit and outbox evidence. It does not add database credentials for Python. Access is by a Sanctum token holding only `service:investigation:read`. Every request is written to an append-only audit table. The change also adds JSON schemas, an OpenAPI spec, event contracts, a Sentinel verification doc, a rule handoff doc and the FE-M11 report. Guest Exchange code, the Python repository and existing exchange/queue behaviour are untouched.

Watch for: no blocking items. Two non-blocking notes: the audit middleware fails closed (503 on audit write failure) so an audit-table outage takes the API down (confirmed, intended); and the live Python-to-Laravel run was not performed (confirmed in the verification doc).

**Verdict**: APPROVED

## High-level view

The API is an explicit allow-list of 24 GET routes (12 resources, index and show), gated in order by the feature flag (503 while off, default false), a per-token throttle, `auth:sanctum`, the single ability, and a strict identity check. The identity check requires an exact one-ability token with a future expiry, owned by a non-admin user whose only role is `service_account`. This closes the Sanctum gap where wildcard tokens and cookie sessions satisfy any ability. A second middleware in the `api` group blocks the investigation token on every route outside its own prefix, since Sanctum does not enforce abilities on ordinary routes.

Auditing is global middleware, so 401, 404, 405, 429 and flag-off 503 responses are recorded too. Rows hold identity, token id and name, route, a SHA-256 of canonical query params, status, correlation id and IP. They hold no token, body or raw query. The table is Postgres-only, additive, protected by update/delete/truncate triggers and has a working `down()`.

Sentinel is documented as partially implemented as code with no verified deployment and no connection to PaymentExchange. No AML certification claim appears; the report says explicitly none exists. Event contracts add a new dedicated queue name and two registry entries and leave the existing `agio.investigation` queue alone.

<details>
<summary>Issues (3)</summary>

1. **Audit outage takes the API down** (confirmed, non-blocking) — the middleware replaces the response with 503 when the audit insert fails. Intended fail-closed behaviour; monitor audit-table health before activation.
2. **No live end-to-end run** (confirmed, non-blocking) — Python against a running Laravel with the flag on was not exercised; the HTTP-level Python-client contract test stands in. Do this at activation.
3. **Audit table not covered on non-Postgres drivers** (confirmed, non-blocking) — the migration returns early on non-pgsql; the project is Postgres-only, so this is acceptable. Keep tests on Postgres.

</details>

<details>
<summary>Details</summary>

## Token scoping and service identity

The route group is `investigation.enabled`, `throttle:investigation`, `auth:sanctum`, `abilities:service:investigation:read`, `investigation.identity`. `EnsureInvestigationServiceIdentity` rejects non-PAT credentials, any ability list other than exactly the one ability, missing or past expiry, admins and any owner whose roles are not exactly `service_account`. Admin and ordinary user tokens therefore get 403. `RestrictInvestigationTokenScope` is prepended to the `api` group and returns 403 for any bearer token carrying the ability when the path is outside the investigation prefix, so the credential cannot reach existing write routes. The throttle key is a SHA-1 of the bearer token, so the token itself is not stored in the rate-limiter key in clear.

The issue command mints a token with only that ability and an always-set expiry capped at 365 days. The plain-text value is printed once through `$this->line` and is not passed to the logger. `--rotate` revokes earlier tokens. Printing to stdout means a CI log capturing the command would capture the token; the command warns to store it immediately.

## Audit trail and fail-closed behaviour

`AuditInvestigationRequest` is appended as global middleware and writes one row per request under the prefix, including failures. It stores no PII beyond the source IP and the service identity, which is service-account data. Correlation ids from clients are accepted only if they match a strict pattern, otherwise a UUID is generated. The insert is in its own transaction, and a failure replaces the response with `AUDIT_UNAVAILABLE` 503 so no evidence is served unaudited. This is the only DB write in the API path. A grep of the investigation controllers and resources found no create/save/update/delete/insert calls and no float casts.

## Migration

`investigation_api_requests` is created with `IF NOT EXISTS`, has no foreign keys so rows outlive tokens and users, and has BEFORE UPDATE, DELETE and TRUNCATE triggers following the FE-M03 pattern. `down()` drops triggers, table and function. A DBA with `session_replication_role = replica` can bypass the triggers; the migration documents this as the same trust limit as FE-M03.

## Event registry and queue contracts

`config/outbox_schemas.php` gains two entries for events that were already written to the outbox but unregistered, so the change is additive. The new `agio.investigation.events.v1` queue is declared only as config and the file states no code in this repository declares it, so no existing exchange or queue behaviour changes. Guest events are excluded by contract (order messages with a null user are dropped).

## Sentinel verification and compliance wording

The verification doc classifies Sentinel as PARTIALLY_IMPLEMENTED as code with no verified deployment and not integrated, superseding the earlier "does not exist" statement for code only. It does not assume the AWS infrastructure exists. The report's regulatory item states no component is certified for AML.

## Test evidence and scope hygiene

The recorded full run is 1032 passed, 1 skipped, 0 failed (the skip predates FE-M11), above the 917 baseline. New tests cover access, architecture, audit, commands, contract, endpoints and a Python-client simulation. No tests were re-run in this review. The diff over the Guest Exchange paths is empty. The Python repo shows only the pre-existing workspace-file modification. `.env.docker` is tracked from an earlier commit and was not changed by FE-M11, and no workspace file is in the FE-M11 diff. Of the 81 changed files, every code path is under investigation, config, route, provider or bootstrap wiring. Docs present: AGIO_FINANCIAL_INVESTIGATION.md, AGIO_SENTINEL_VERIFICATION.md, AGIO_RULE_HANDOFF.md, openapi/investigation-v1.yaml, a roadmap append, and FE-M11-REPORT.md with sections 1 to 16 plus the FINAL PROGRAM SUMMARY.

Not tested: a live Python process against Laravel with the flag on.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff 932acaa HEAD` on branch fintechEngineeringIntegration.

Routes, bootstrap, provider and config wiring: `routes/api.php`, `bootstrap/app.php`, `AppServiceProvider.php`, `config/fintech.php`, `config/investigation_events.php`, `config/outbox_schemas.php`. Controllers, resources, middleware, commands and domain helpers sit under `Investigation` namespaces. The audit migration and a service-account seeder are new. Docs, JSON schemas, the OpenAPI spec and the FE-M11 report are new, and the roadmap is appended. Eight test files plus fixtures are under `tests/Feature/Investigation`.

</details>
