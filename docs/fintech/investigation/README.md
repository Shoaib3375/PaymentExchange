# AGIO Investigation Integration: internal read-only API (FE-M11.1 and FE-M11.2)

Status: implemented, shadow-only. `fintech.investigation.enabled` defaults to `false`; every new route answers 503 until the owner activates it (production activation needs business and regulatory approval).

## Locked boundaries

| Boundary | Position |
|---|---|
| Transport | Authenticated internal Laravel API under `/api/internal/investigation/v1/`. No direct database access, no database credential for the Python service. |
| Identity | One dedicated service user, role `service_account` (permissions `view-ledger`, `view-wallet` only), not an admin, no direct permissions. |
| Credential | Sanctum personal access token whose abilities are exactly `["service:investigation:read"]`, with an expiry date. |
| Access | GET only, explicit endpoint allow-list. Every request is audited. |
| Sentinel | Independent, event-driven risk monitoring service. Its implementation is UNVERIFIED (FE-M11.4). Nothing here assumes it exists, rebuilds it, or lets it write. It must never modify balances, approve withdrawals, execute exchanges, freeze accounts, replace Laravel controls or claim certified AML compliance. |
| Python repo | Separate repository (`agio-investigation`). Not modified by FE-M11. Python must never become a second financial ledger. |
| Human decisions | Stay outside Sentinel and Python. The ledger stays the source of truth. No change to financial execution. |
| Guest Exchange | PROTECTED. Excluded from every endpoint. Exposing guest records would REQUIRE EXPLICIT OWNER AUTHORIZATION. |

## Request pipeline

Global middleware `AuditInvestigationRequest` wraps every request under the prefix, so it also records 401, 403, 404, 405, 429 and flag-off 503 responses. The route group then applies, in order:

1. `investigation.enabled`: 503 `INVESTIGATION_API_DISABLED` while the flag is off.
2. `throttle:investigation`: per token (hash of the bearer value) or per IP, `fintech.investigation.rate_limit_per_minute` (default 300).
3. `auth:sanctum`.
4. `abilities:service:investigation:read`.
5. `investigation.identity` (strict): the credential must be a real personal access token (not a cookie session, not a wildcard `*` token), have exactly the one ability, carry a future `expires_at`, and belong to an active non-admin user whose only role is `service_account`. Violations return 403 with a code (`INVESTIGATION_TOKEN_SCOPE`, `INVESTIGATION_TOKEN_EXPIRY`, `INVESTIGATION_IDENTITY`, `INVESTIGATION_TOKEN_REQUIRED`).

`RestrictInvestigationTokenScope` (api group) refuses the investigation token with 403 `INVESTIGATION_TOKEN_SCOPE_RESTRICTED` on every route outside this API. Sanctum does not enforce abilities on ordinary routes, so this closes the "any authenticated user" write routes to this credential. It adds one primary-key token lookup to API requests that carry a bearer token.

Fail closed: if the audit row cannot be written, the response is replaced by 503 `AUDIT_UNAVAILABLE` and no data is returned.

### Request audit log

Table `investigation_api_requests` (append-only, BEFORE UPDATE/DELETE/TRUNCATE triggers, same pattern as `financial_audit_entries`; no foreign keys). Columns: `service_user_id`, `token_id`, `token_name`, `http_method`, `route_name`, `endpoint`, `params_hash` (SHA-256 of key-sorted query parameters), `response_status`, `outcome`, `correlation_id`, `request_id`, `source_ip`, `duration_ms`, `created_at`. It never stores the token, headers, bodies, or the raw query string. `X-Correlation-ID` (8 to 64 chars of `A-Za-z0-9._:-`) is honoured, otherwise a UUID is generated; it is echoed in the response header and `meta.correlation_id`.

The dedicated table is used instead of `FinancialAuditWriter` because that writer is gated by `fintech.audit.enabled` (default false) and serialises on a per-stream advisory lock; request audit must not depend on that flag.

Trust limit (same as FE-M03): a privileged DBA can bypass triggers with `session_replication_role = replica`.

## Endpoint allow-list

All endpoints are `GET`, return `{ "data": ..., "meta": {...} }`, and support cursor pagination (`limit` 1 to 200, default 50, `cursor`) plus `from` / `to` on the date column. Unknown query parameters return 422. Detail endpoints are `/{id}`.

| Path | Source | Id | Filters (besides `from`, `to`, `limit`, `cursor`) |
|---|---|---|---|
| `ledger/journals` | `journal_entries` + `ledger_postings` (entries on detail) | uuid | `correlation_id`, `workflow_id`, `status`, `entry_kind`, `reference_type`, `order_id` (uuid), `user_id` (opaque) |
| `wallet-movements` | `wallet_transactions` | `wtx_` | `wallet_id`, `user_id`, `currency`, `type`, `reference_type`, `order_id` |
| `wallet-holds` | `wallet_holds` | `hld_` | `wallet_id`, `user_id`, `state`, `purpose`, `reference_type`, `order_id` |
| `workflows` | `financial_workflows` (+ steps, events on detail) | uuid | `correlation_id`, `state`, `type`, `reference_type`, `order_id` |
| `webhook-evidence` | `webhook_events` metadata | uuid | `provider_id`, `order_id`, `provider_event_id`, `event_type`, `status`, `processing_status` |
| `provider-records` | `provider_responses` | uuid | `provider_id`, `order_id`, `operation`, `direction`, `is_error`, `http_status` |
| `reconciliation/runs` | `reconciliation_runs` | uuid | `status`, `type`, `scope`, `dry_run` |
| `reconciliation/cases` | `reconciliation_cases` | uuid | `run_id`, `order_id`, `status`, `severity`, `case_type`, `provider_identifier` |
| `audit-events` | `financial_audit_entries` | `aud_` | `correlation_id`, `entity_type` + `entity_id`, `action`, `stream_id`, `actor_id`, `related_transaction_id` |
| `approval-events` | `approval_requests` (maker-checker) | uuid | `operation_type`, `status`, `maker_id`, `checker_id` |
| `permission-changes` | `permission_changes` | `pch_` | `user_id`, `changed_by`, `action` |
| `outbox-events` | `outbox_events` metadata | `event_id` | `correlation_id`, `event_type`, `aggregate_type` + `aggregate_id`, `status` |

Correlation filter coverage: `correlation_id` is filterable where the source table stores one (journals, workflows via `context.correlation_id`, audit events, outbox events). The other sources have no correlation column, so their resources return `correlation_id: null` and they are filtered by entity ids and order uuid instead. Linking those rows to a correlation id would need a schema change and is not part of this step.

### The 20 older routes

The pre-existing `InternalInvestigationController` routes (`users/{id}/...`, `orders/{uuid}/...`, `ledger/journal/{uuid}`, `deposits`, `withdrawals`, `providers`, `risk-cases`) are unchanged. They are GET only and authenticated by `auth.internal` with the older ability `service:internal`. They are now also audited by the global middleware, but they are NOT behind the feature flag, not limited to the new ability, and some return raw Eloquent models. Retiring or migrating them is an owner decision (see the report's open items).

## Exposure rules (FE-M11.2)

- Amounts are decimal strings at database scale (for example `"1.25000000"`). A float is never emitted.
- Ids are uuids (journals, webhooks, provider records, reconciliation, workflows, approvals) or opaque ids (`usr_`, `wal_`, `wtx_`, `hld_`, `aud_`, `pch_`, `prv_`, `lac_`, `lpo_`, `pex_`, 22 characters). Internal integer keys are never returned. Opaque ids are deterministic AES-256 blocks keyed from `FINTECH_INVESTIGATION_ID_KEY` (falls back to `APP_KEY`). Rotating that key changes every opaque id, so rotate only with a coordinated re-sync of the consumer.
- Orders are always referenced by their uuid.
- Never exposed: names, emails, phones, addresses, IPs, free-text notes and reasons, descriptions, payloads, raw bodies, headers, signatures, query strings, metadata, evidence, state snapshots, idempotency keys, error text. Where evidence matching is useful the API gives a SHA-256 hash (`payload_hash`, `request_body_hash`, `response_body_hash`, `before_state_hash`, `after_state_hash`, `output_hash`) or key names only (`before_state_keys`).
- Guest exclusion: rows linked to an order with `user_id IS NULL`, and rows whose reference or entity type contains `guest`, are filtered out of lists and return 404 on detail.

## Versioned schemas and contract

`docs/fintech/investigation/schemas/v1/*.schema.json` (JSON Schema 2020-12, closed with `additionalProperties: false`): `ledger-journal`, `ledger-entry`, `wallet-movement` (the transaction contract), `reservation`, `workflow`, `webhook-evidence`, `provider-record`, `reconciliation-run`, `reconciliation-case`, `audit-event`, `approval-event`, `permission-change`, `outbox-event`, `investigation-reference`. Every resource carries `id`, `correlation_id` and `investigation_ref`. `meta.schema_version` is `v1`. A breaking change needs a new `v2` directory and route prefix; additive fields need a minor note here. Python is expected to validate against these files; the Laravel contract tests do so on the Laravel side (`tests/Feature/Investigation/InvestigationContractTest.php`).

A wallet balance snapshot resource is not in the allow-list. Wallet state is reconstructable from `wallet-movements`, `wallet-holds` and the ledger journals.

### Investigation reference (`investigation_ref`)

Optional, nullable, READ-ONLY linkage to a case held by the investigation service (pattern `^[A-Za-z0-9_.:-]{1,64}$`). Laravel only reads it, today from `reconciliation_cases.metadata.investigation_ref`; it is null on every other resource. Laravel does not accept, store or change findings through this API. Writing findings back, including the narrow `agio_finding` ingest endpoint described in the roadmap, is OUT OF SCOPE here and needs a separately authorized interface and owner approval. Human reviewers, not the investigation service, make operational decisions.

## Operations

```
# 1. roles must exist (already part of the governance seed)
php artisan db:seed --class=RolesAndPermissionsSeeder
# 2. create the least-privilege service user (idempotent, issues no token)
php artisan db:seed --class=InvestigationServiceAccountSeeder
# 3. mint a token (shown once, never logged). Default expiry 30 days, maximum 365.
php artisan fintech:investigation-issue-token --expires-days=30
# rotation: issue a new token and revoke every earlier one
php artisan fintech:investigation-issue-token --rotate
# revocation
php artisan fintech:investigation-revoke-tokens                # all tokens of the service identity
php artisan fintech:investigation-revoke-tokens --token-id=12  # one token
```

Rotation procedure: (1) run `--rotate` (or issue, deploy to the Python secret store, then revoke the old token id), (2) confirm new requests succeed in `investigation_api_requests`, (3) confirm the old `token_id` no longer appears with status 200. Revocation takes effect on the next request. Store the token only in the Python service secret store, never in the repository, logs or tickets. Any token with a different ability set, no expiry, an extra role on the service user, or an admin flag is refused by the identity middleware. The issue command refuses to run when the service user has gained a role, a direct permission or the admin flag.

Activation (owner decision, not done here): set `FINTECH_INVESTIGATION_ENABLED=true`, then the Python service switches to the new paths with the new token. Before activation, confirm the legacy-route decision above.

## Out of scope for FE-M11.1 and FE-M11.2

- RabbitMQ event contracts and transactional outbox requirements (FE-M11.3).
- Sentinel verification, event schemas, rules and AWS infrastructure (FE-M11.4).
- Cross-repo integration testing from Python (FE-M11.5).
- Any change to `agio-investigation`.
