# AGIO Financial Investigation Integration (FE-M11)

Status: implemented and tested, shadow-only. `fintech.investigation.enabled` defaults to `false`, so every route under `/api/internal/investigation/v1/` answers 503 until the owner activates it.

This document describes a read-only data interface for an investigation service. It makes no claim of AML, KYC or any other regulatory certification, and nothing here replaces human review.

Related files:

| File | Content |
|---|---|
| `docs/fintech/investigation/README.md` | Request pipeline, audit log, endpoint allow-list, exposure rules, operations |
| `docs/fintech/investigation/EVENT_CONTRACTS.md` | RabbitMQ event contracts and outbox requirements (FE-M11.3) |
| `docs/fintech/investigation/schemas/v1/*.schema.json` | Machine-readable response schemas (JSON Schema 2020-12) |
| `docs/fintech/openapi/investigation-v1.yaml` | OpenAPI 3.0 description of the 24 routes |
| `docs/fintech/AGIO_SENTINEL_VERIFICATION.md` | Sentinel code and infrastructure verification (FE-M11.4) |
| `docs/fintech/AGIO_RULE_HANDOFF.md` | Proposed split of deterministic rules |
| `docs/fintech/milestone-reports/FE-M11-REPORT.md` | Milestone report, final program summary |

## 1. Architecture and locked boundaries

```
PaymentExchange (Laravel)            agio-investigation (Python, separate repo)
  ledger, wallets, workflows   --->    API consumer: evidence, correlation, findings
  PostgreSQL (source of truth)  GET     own database, own cases, own reports
  /api/internal/investigation/v1/       never writes to Laravel
  outbox -> RabbitMQ (agio.events) --->  event consumer (shadow)
Human reviewer                         makes every operational decision
```

| Boundary | Position |
|---|---|
| Transport | Authenticated internal Laravel API. No database credential for Python. |
| Identity | One service user with role `service_account`. Not an admin. |
| Credential | Sanctum personal access token with exactly one ability, `service:investigation:read`, and an expiry. |
| Methods | `GET` only, over an explicit allow-list of 12 endpoint families (24 routes). |
| Audit | Every request is written to `investigation_api_requests`. If the write fails the response is withheld (503). |
| Ledger | Remains the financial source of truth. The API never writes to it. |
| Guest Exchange | Excluded from every endpoint. Exposing it needs explicit owner authorization. |
| Sentinel | Not assumed. See `AGIO_SENTINEL_VERIFICATION.md`. |
| Python repository | Not modified by FE-M11. Python never becomes a second ledger. |
| Human approval | Stays outside Sentinel and Python. |

The 20 older routes in `InternalInvestigationController` (`auth.internal`, ability `service:internal`) still exist beside the new allow-list. They are audited but are not behind the flag or the new ability. This is an open owner decision (report section 14).

## 2. Authentication and authorization

Every request passes, in order: flag gate (503), throttle, `auth:sanctum`, `abilities:service:investigation:read`, and the strict identity check. The identity check refuses wildcard tokens, tokens with more than one ability, tokens without a future expiry, cookie sessions, admin users, and service users that hold any role other than `service_account`. Details and error codes are in `investigation/README.md`.

Response codes seen by the client:

| Status | Meaning |
|---|---|
| 200 | Success |
| 401 | No token, unknown token, revoked token, expired token |
| 403 | Token valid but not acceptable (codes `INVESTIGATION_TOKEN_SCOPE`, `INVESTIGATION_TOKEN_EXPIRY`, `INVESTIGATION_IDENTITY`, `INVESTIGATION_TOKEN_REQUIRED`) |
| 404 | Unknown id, or a guest record |
| 405 | Any method other than GET or HEAD |
| 422 | Unknown query parameter, bad filter value, `limit` above 200 |
| 429 | Rate limit exceeded (default 300 per minute per token). Honour `Retry-After`. |
| 503 | `INVESTIGATION_API_DISABLED` (flag off) or `AUDIT_UNAVAILABLE` |

## 3. Data contracts

All lists return `{"data": [...], "meta": {"schema_version": "v1", "correlation_id": "...", "per_page": N, "has_more": bool, "next_cursor": "..."|null}}`. Details return `{"data": {...}, "meta": {...}}`.

Common rules:

- Amounts are decimal strings at database scale. No float is ever emitted.
- Orders are referenced by uuid. Users, wallets and similar rows by opaque ids (`usr_`, `wal_`, `wtx_`, `hld_`, `aud_`, `pch_`, `prv_`, `lac_`, `lpo_`, `pex_`).
- Every resource has `id`, `correlation_id` (null where the source table has none) and `investigation_ref` (null except on reconciliation cases).
- Timestamps are ISO-8601 strings in UTC.
- Free text, payloads, headers, signatures, IPs, names, emails and state snapshots are never returned. Hashes (`*_hash`), booleans (`has_*`) or key names stand in.

Field tables (all fields are in the closed JSON schemas; `?` marks nullable):

### Ledger journal (`ledger/journals`, schema `ledger-journal`)

| Field | Type | Note |
|---|---|---|
| `id` | uuid | |
| `status`, `engine`, `entry_kind?` | string | |
| `posting_reference?`, `content_hash?` | string | |
| `reference?` | object | `{type, id}`, order as uuid |
| `reversal_of?`, `reversed_by?` | uuid | |
| `actor?`, `approver?` | object | opaque ids only |
| `workflow_id?`, `source_event_id?` | string | |
| `entry_count`, `total_debit`, `total_credit` | int, string, string | |
| `booked_at?`, `value_date?`, `posted_at?`, `reversed_at?`, `created_at?` | datetime | |
| `entries` | array | detail only, schema `ledger-entry`: `id`, `line_no?`, `currency?`, `debit?`, `credit?`, `account`, `dimensions` |

### Wallet movement (`wallet-movements`, schema `wallet-movement`)

`id`, `wallet_id?`, `user_id?`, `currency?`, `type`, `amount` (string), `balance_after?` (string), `reference?` (object), `created_by?`, `created_at?`.

### Reservation (`wallet-holds`, schema `reservation`)

`id`, `wallet_id?`, `user_id?`, `asset?`, `amount`, `settled_amount?`, `purpose?`, `state`, `reference?`, `released_reason?` (code, not free text), `expires_at?`, `settled_at?`, `released_at?`, `created_at?`.

### Workflow (`workflows`, schema `workflow`)

`id`, `type`, `state`, `current_step?`, `reference?`, `actor_id?`, `retry_count?`, `max_retries?`, `has_failure`, `expires_at?`, `created_at?`, `updated_at?`, `completed_at?`, `failed_at?`, `compensated_at?`. Detail adds `steps` and `events` (with `output_hash`, never payloads).

### Webhook evidence (`webhook-evidence`)

`id`, `provider_id?`, `provider_event_id?`, `event_type?`, `order_id?`, `status?`, `processing_status?`, `processing_attempts?`, `attempt_count?`, `source?`, `signature_algo?`, `signature_present`, `has_error`, `payload_hash?`, `payload_bytes?`, `processed_at?`, `received_at?`.

### Provider record (`provider-records`)

`id`, `provider_id?`, `provider_execution_id?`, `order_id?`, `direction?`, `operation?`, `http_method?`, `endpoint?` (host and path only, no query), `http_status?`, `latency_ms?`, `is_error`, `error_class?`, `request_body_hash?`, `response_body_hash?`, `recorded_at?`.

### Reconciliation run and case (`reconciliation/runs`, `reconciliation/cases`)

Run: `id`, `type?`, `scope?`, `status`, `is_dry_run`, `period_date?`, `period_from?`, `period_to?`, `total_checked?`, `total_matched?`, `total_breaks?`, `total_warnings?`, `records_*?`, `started_at?`, `completed_at?`, `created_at?`.
Case: `id`, `run_id?`, `order_id?`, `case_type?`, `severity?`, `status`, `provider_identifier?`, `provider_transaction_id?`, `internal_ref?`, `external_ref?`, `asset_code?`, `expected_state?`, `actual_state?`, `expected_amount?`, `actual_amount?`, `difference_amount?`, `source_a?`, `source_b?`, `amount_a?`, `amount_b?`, `correcting_journal_ref?`, `opened_at?`, `escalated_at?`, `sla_due_at?`, `resolved_at?`, `created_at?`.

### Audit event (`audit-events`, from `financial_audit_entries`)

`id`, `stream_id`, `sequence`, `entry_hash`, `prev_hash`, `action`, `actor?`, `entity` (`{type, id}`), `related_transaction_id?`, `approval_reference?`, `has_reason`, `before_state_keys`, `after_state_keys`, `before_state_hash?`, `after_state_hash?`, `request_id?`, `created_at?`.

### Approval event (`approval-events`)

`id`, `operation_type`, `status`, `maker_id?`, `checker_id?`, `escalated_to_id?`, `requires_step_up`, `emergency_override`, `has_override_reason`, `has_decision_reason`, `payload_hash?`, `expires_at?`, `decided_at?`, `created_at?`, `updated_at?`.

### Permission change (`permission-changes`)

`id`, `user_id?`, `changed_by?`, `action`, `permission_or_role`, `has_reason`, `created_at?`.

### Outbox event (`outbox-events`)

`id` (event id), `event_type`, `aggregate` (`{type, id}`), `schema_version?`, `causation_id?`, `status?`, `attempts?`, `retry_count?`, `max_retries?`, `has_error`, `replay_of?`, `payload_hash?`, `created_at?`, `scheduled_at?`, `published_at?`.

### Investigation reference

`investigation_ref` is an optional, read-only string (`^[A-Za-z0-9_.:-]{1,64}$`) linking a record to a case held by the investigation service. Laravel reads it from `reconciliation_cases.metadata.investigation_ref` and never writes it through this API. Findings are not accepted by Laravel (see section 8).

### Filters and pagination

Every list accepts `limit` (1 to 200, default 50), `cursor` (opaque, from `meta.next_cursor`), `from` and `to` (date column of the resource). Per-endpoint filters are listed in `investigation/README.md`. Unknown parameters return 422. Cursor pagination walks every row once; do not build cursors by hand.

## 4. Versioning and compatibility policy

- The version is the path segment (`/v1/`) and `meta.schema_version`.
- Within `v1` the changes allowed are additive: a new optional field, a new filter, a new endpoint, a new enum value documented here. Consumers must ignore unknown fields and tolerate new enum values.
- Breaking changes need a new prefix `/v2/` and a new schema directory: removing or renaming a field, changing a type or unit, changing id format, tightening a filter, changing guest or PII exposure rules.
- The JSON schemas are closed (`additionalProperties: false`), so an additive field needs a schema update in the same commit. The contract tests fail if the response and schema diverge.
- `v1` stays available for at least one release after `v2` ships. Deprecation is announced here and in the response (`Deprecation` header) before removal.
- Opaque ids are stable while `FINTECH_INVESTIGATION_ID_KEY` (or `APP_KEY` when unset) is unchanged. Rotating that key changes every opaque id and needs a coordinated re-sync of the consumer.
- Events follow their own versions (`event_version` `1.0`, `compatible_versions`), see `EVENT_CONTRACTS.md`.

## 5. Token issue, rotation and revocation

Commands run in the Laravel application (`docker exec payment-exchange-app php artisan ...` locally):

| Action | Command |
|---|---|
| Create role and permissions | `db:seed --class=RolesAndPermissionsSeeder` |
| Create the service user (idempotent, issues no token) | `db:seed --class=InvestigationServiceAccountSeeder` |
| Issue a token (default expiry 30 days, maximum 365) | `fintech:investigation-issue-token --expires-days=30` |
| Rotate: issue a new token and revoke earlier ones | `fintech:investigation-issue-token --rotate` |
| Revoke all tokens | `fintech:investigation-revoke-tokens` |
| Revoke one token | `fintech:investigation-revoke-tokens --token-id=<id>` |

Rules:

1. The token is shown once. Put it in the Python service secret store. Never place it in a repository, ticket, chat, log or this documentation.
2. Rotate at least every 90 days and on any suspected exposure. Procedure: issue new, deploy to the Python secret store, confirm new requests succeed in `investigation_api_requests`, revoke the old `token_id`, confirm it no longer appears with status 200.
3. Revocation takes effect on the next request.
4. The issue command refuses to run if the service user gained a role, direct permission or the admin flag.
5. Expiry is mandatory. A token without an expiry is refused.

## 6. Audit and monitoring

Table `investigation_api_requests` is append-only (database triggers block update, delete and truncate). It records identity, token id and name, method, route name, endpoint, a SHA-256 of the sorted query parameters, status, outcome, correlation id, request id, source IP, and duration. It stores no token, header, body or raw query. Alert candidates for the owner: any 401 or 403 burst, any request from an unexpected IP, 429 responses, and any status other than 200 on a quiet period.

Pass `X-Correlation-ID` to tie a Python investigation step to the audit row. If absent a UUID is generated and echoed.

## 7. Event contracts (summary)

Full detail is in `investigation/EVENT_CONTRACTS.md`.

- Exchange `agio.events` (topic). Routing key is the `event_type`. Planned dedicated queue `agio.investigation.events.v1` with exact bindings, behind `FINTECH_INVESTIGATION_EVENTS_ENABLED` (default false). Nothing declares it yet.
- Wire envelope fields: `event_id`, `event_type`, `event_version`, `occurred_at`, `producer`, `entity {type, id}`, `correlation_id`, `causation_id`, `data`.
- Delivery is at-least-once with no global order. Consumers dedupe on `event_id`, ack after the inbox write commits, and re-read authoritative state through this API.
- Consumers drop any message whose `data.user_id` is null (guest orders).
- Transactional outbox: the outbox insert must be in the same transaction as the business change for ledger and wallet events. Known exceptions and gaps G1 to G6 are listed in the event contract file.
- Sentinel receives nothing from PaymentExchange today. Its CloudEvents envelope does not match the wire envelope, and no publisher exists.

## 8. Security boundaries

What the Python service can do: call the allow-listed GET endpoints with its token.

What it cannot do, and how that is enforced:

| Capability | Control | Test |
|---|---|---|
| Write through the API | Only GET routes exist; other methods return 405 | `InvestigationArchitectureTest`, `InvestigationPythonClientTest::test_write_methods_are_rejected_on_every_list_and_detail_endpoint` |
| Use the token elsewhere in the Laravel API | `RestrictInvestigationTokenScope` returns 403 on every route outside the prefix | `test_investigation_token_is_refused_on_every_route_outside_its_api` |
| Use an admin or user token | Identity check | `test_admin_and_user_tokens_are_rejected_on_every_endpoint` |
| Use the API while disabled | 503 gate | `test_flag_off_returns_503_on_every_endpoint_and_with_every_token_kind` |
| Hide a request | Global audit middleware, fail closed | `test_every_request_produces_exactly_one_audit_record` |
| See guest exchange data | Per-endpoint exclusion | `test_guest_exchange_records_never_appear_in_any_response` |
| Change money state | Controllers have no write path | `test_financial_tables_are_unchanged_after_a_full_sweep` |
| Flood the API | Per-token throttle | `test_rate_limiting_returns_429_and_is_audited` |
| Read PII | Allow-listed fields only | `test_no_response_contains_planted_pii_or_secrets` |

Not provided and not authorized: any write-back of findings to Laravel (for example an `agio_finding` ingest endpoint), withdrawal approval, wallet adjustment, exchange execution, account freezing. Any of these needs a separate owner decision and a separately authorized interface.

Residual risks: a privileged database administrator can bypass the append-only triggers; a leaked token is valid until expiry or revocation; the older 20 routes keep the weaker `service:internal` model until the owner decides.

## 9. Read-only smoke script for the Python team (documentation only)

This script is not part of either repository. It uses only GET calls and reads the token from an environment variable. Run it only against an environment where the owner has enabled the flag.

```python
import os
import sys
import requests

BASE = os.environ["PX_BASE_URL"].rstrip("/") + "/api/internal/investigation/v1"
TOKEN = os.environ["PX_INVESTIGATION_TOKEN"]  # from the secret store, never hard-coded
HEADERS = {"Authorization": f"Bearer {TOKEN}", "Accept": "application/json",
           "X-Correlation-ID": "smoke-0001"}

PATHS = ["ledger/journals", "wallet-movements", "wallet-holds", "workflows",
         "webhook-evidence", "provider-records", "reconciliation/runs",
         "reconciliation/cases", "audit-events", "approval-events",
         "permission-changes", "outbox-events"]

failed = False
for path in PATHS:
    r = requests.get(f"{BASE}/{path}", headers=HEADERS, params={"limit": 1}, timeout=15)
    print(path, r.status_code)
    if r.status_code != 200:
        failed = True
        continue
    body = r.json()
    assert body["meta"]["schema_version"] == "v1"
    for row in body["data"][:1]:
        d = requests.get(f"{BASE}/{path}/{row['id']}", headers=HEADERS, timeout=15)
        print("  detail", d.status_code)
        failed = failed or d.status_code != 200

# A write must be refused. This sends no data and must return 405 (or 403).
w = requests.post(f"{BASE}/workflows", headers=HEADERS, timeout=15)
print("POST workflows ->", w.status_code)
failed = failed or w.status_code not in (403, 405)
sys.exit(1 if failed else 0)
```

Expected: 12 list calls and up to 12 detail calls return 200 and the POST returns 405. Each call appears as one row in `investigation_api_requests`.

## 10. Testing

`tests/Feature/Investigation` (Laravel side, Sanctum service token simulating the Python client):

| Class | Focus |
|---|---|
| `InvestigationApiAccessTest` | Flag, token, ability, identity, expiry, revocation |
| `InvestigationEndpointsTest` | All endpoints, filters, pagination, guest exclusion, PII |
| `InvestigationContractTest` | Responses validated against the JSON schemas |
| `InvestigationAuditTest` | Audit rows, append-only, fail closed |
| `InvestigationCommandsTest` | Seeder, issue, rotate, revoke |
| `InvestigationArchitectureTest` | GET-only routes, scope guard, no writes |
| `InvestigationPythonClientTest` (FE-M11.5) | Full client simulation: every endpoint, write refusal, wrong tokens, flag off, one audit row per request, guest absence, unchanged `ledger_postings`, `wallets`, `wallet_holds`, `journal_entries` (row count and checksum), rate limiting |

Not tested here: a real Python process calling a live Laravel instance, because that needs the flag on in a running environment and the Python repository is read-only for FE-M11.
