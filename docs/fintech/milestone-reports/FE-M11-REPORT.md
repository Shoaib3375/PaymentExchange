# FE-M11 Milestone Report: AGIO Financial Investigation Integration

**Completed:** 2027-01-20
**Branch:** `fintechEngineeringIntegration`
**Pre-FE-M11 commit:** `932acaa`
**Commits:** `b68c797` (FE-M11.1 internal read-only API), `5f7fb5b` (FE-M11.2 data contracts), `48752c1` (FE-M11.3 event contracts), `c18960e` (FE-M11.4 Sentinel verification), `59c5897` (FE-M11.5 integration tests), plus the final docs commit (this report, roadmap, integration guide, OpenAPI file)

---

## 1. Milestone Overview

FE-M11 gives the separate Python investigation service a read-only, authenticated, audited view of PaymentExchange financial records. It does this through an internal Laravel API at `/api/internal/investigation/v1/`. It does not rebuild Sentinel, does not change the Python repository, does not change financial execution, and does not touch Guest Exchange. The feature is shadow-only: `fintech.investigation.enabled` defaults to `false` and every route returns 503 until the owner activates it. Nothing in this milestone claims AML or compliance certification.

## 2. Scope Summary (what was built)

- FE-M11.1: 12 endpoint families (24 GET routes), flag gate, per-token rate limit, Sanctum service identity, single ability `service:investigation:read`, request audit table, token issue, rotate and revoke commands.
- FE-M11.2: 14 closed JSON schemas (v1), 12 API Resource classes, read-only `investigation_ref`, contract tests.
- FE-M11.3: event contracts (config and document only), registry entries for two emitted types that were unregistered, planned dedicated queue (not declared).
- FE-M11.4: read-only verification of Sentinel code and infrastructure and of the Python service's rule coverage (documents only).
- FE-M11.5: Laravel-side simulation of the Python client (10 tests), integration guide, OpenAPI file, this report.

## 3. Backend Endpoints Added

All are `GET`, under `/api/internal/investigation/v1/`, each as list and `/{id}` detail.

| Path | Source |
|---|---|
| `ledger/journals` | `journal_entries`, `ledger_postings` |
| `wallet-movements` | `wallet_transactions` |
| `wallet-holds` | `wallet_holds` |
| `workflows` | `financial_workflows`, steps, events |
| `webhook-evidence` | `webhook_events` (metadata and hashes) |
| `provider-records` | `provider_responses` |
| `reconciliation/runs` | `reconciliation_runs` |
| `reconciliation/cases` | `reconciliation_cases` |
| `audit-events` | `financial_audit_entries` |
| `approval-events` | `approval_requests` |
| `permission-changes` | `permission_changes` |
| `outbox-events` | `outbox_events` |

## 4. Frontend Pages/Components Added

None. FE-M11 has no frontend change.

## 5. Files Changed (complete list)

Source of truth: `git diff --name-only 932acaa HEAD`. 75 files changed before the final docs commit, grouped:

- Middleware (4): `AuditInvestigationRequest`, `EnsureInvestigationEnabled`, `EnsureInvestigationServiceIdentity`, `RestrictInvestigationTokenScope`.
- Controllers (13) and Resources (15) under `app/Http/Controllers/Api/Internal/Investigation/` and `app/Http/Resources/Investigation/`.
- Domain (3): `InvestigationServiceIdentity`, `OpaqueId`, `GuestExclusion`.
- Commands (2): `InvestigationIssueToken`, `InvestigationRevokeTokens`. Seeder: `InvestigationServiceAccountSeeder`.
- Config: `config/fintech.php` (investigation block), `config/investigation_events.php` (new), `config/outbox_schemas.php` (two types registered).
- Wiring: `bootstrap/app.php` (middleware aliases and global audit), `app/Providers/AppServiceProvider.php` (rate limiter `investigation`), `routes/api.php`.
- Migration: `2027_01_20_000001_create_investigation_api_requests_table.php`.
- Tests: 8 files under `tests/Feature/Investigation/` and `tests/Unit/Outbox/InvestigationEventContractTest.php`.
- Docs: `docs/fintech/investigation/` (README, EVENT_CONTRACTS, 14 schemas), `AGIO_SENTINEL_VERIFICATION.md`, `AGIO_RULE_HANDOFF.md`, and in the final commit `AGIO_FINANCIAL_INVESTIGATION.md`, `openapi/investigation-v1.yaml`, this report, a roadmap append.
- Agent notes: `.agents/tasks/fintech-m00/m11-*.md|txt`.

The only change to an existing route group in `routes/api.php` is an added block for the new prefix. The older `internal/investigation/v1` group is unchanged.

## 6. Files NOT Changed (Guest Exchange)

Guest Exchange files, none modified (checked with `git diff --stat 932acaa HEAD -- <paths>`, empty output):
- `app/Http/Controllers/Api/Guest/`
- `app/Http/Resources/GuestExchangeResource.php`, `app/Models/GuestExchange.php`
- `app/Services/GuestLimitService.php`, `app/Jobs/ExpireGuestAccount.php`
- `app/Exceptions/Fintech/GuestExchangeHoldException.php`, `app/Domain/Ledger/Exceptions/GuestFlowNotPostableException.php`
- `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`
- `frontend/app/(marketing)/`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`
- `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`

`python repository`: `git -C e:\laravel\payments\agio-investigation status --short` shows only ` M PaymentExchange.code-workspace`, the pre-existing workspace-file setting. No FE-M11 change. `agio-sentinel` is not a git repository and was only read.

## 7. Database Changes

One additive migration: `investigation_api_requests` (append-only through triggers, no foreign keys). `down()` was tested (up, rollback, up on the dev database). No existing table was altered.

## 8. Test Results

| | Passed | Failed | Skipped |
|---|---|---|---|
| Baseline (FE-M10 final) | 941 | 0 | 1 |
| After FE-M11.1 to FE-M11.4 (`m11-test-results.txt`) | 1015 | 0 | 1 |
| Final full suite (FE-M11.5, Docker) | 1032 | 0 | 1 |

Full suite via `docker exec payment-exchange-app php artisan test`: 1032 passed, 1 skipped, 9231 assertions, 587 s, no failures. The skipped test is `ProviderExecutionGuardTest`, skipped since before FE-M11. The count rose from 1015 to 1032 (+17): 10 from `InvestigationPythonClientTest` and 7 from the event-contract tests added in FE-M11.3 after the earlier run.

Investigation tests: 81 in `tests/Feature/Investigation` plus `tests/Unit/Outbox/InvestigationEventContractTest.php`. FE-M11.5 added `InvestigationPythonClientTest` with 10 tests and 434 assertions. Verification record: `.agents/tasks/fintech-m00/m11-verification.md`.

FE-M11.5 acceptance matrix:

| Requirement | Test |
|---|---|
| Every authorized endpoint retrievable | `test_every_authorized_endpoint_is_retrievable_with_the_service_token` |
| Write methods rejected | `test_write_methods_are_rejected_on_every_list_and_detail_endpoint` (403 or 405) |
| Token without the ability rejected | `test_token_without_the_ability_is_rejected_on_every_endpoint` |
| Admin and user tokens rejected | `test_admin_and_user_tokens_are_rejected_on_every_endpoint` |
| Flag off returns 503 | `test_flag_off_returns_503_on_every_endpoint_and_with_every_token_kind` |
| One audit record per request, including failures | `test_every_request_produces_exactly_one_audit_record` |
| Guest records never appear | `test_guest_exchange_records_never_appear_in_any_response` |
| Financial tables unchanged | `test_financial_tables_are_unchanged_after_a_full_sweep` (row count and md5 of `ledger_postings`, `wallets`, `wallet_holds`, `journal_entries`, after two full sweeps) |
| Rate limiting | `test_rate_limiting_returns_429_and_is_audited`, `test_rate_limit_is_per_token` |

## 9. Frontend Test Status

Not applicable. No frontend file changed. The five `CurrencyPicker` failures recorded in the FE-M10 report were not re-run and remain NEEDS_VERIFICATION.

## 10. Financial Value Safety

The API never writes. Amounts are decimal strings at database scale and no float is emitted (`test_amounts_are_decimal_strings_and_no_float_is_emitted`). No financial table changes during a read sweep (section 8). The only write caused by a request is the audit row in `investigation_api_requests`.

## 11. Package.json Changes

None. No Composer dependency was added (the schema validator used in tests is an in-repo class).

## 12. Known Limitations / Out of Scope

- A real Python process calling a running Laravel instance was not tested; the Python repository is read-only for this milestone and the flag is off.
- The 20 older routes in `InternalInvestigationController` remain with the weaker `service:internal` model and some return raw models.
- `correlation_id` filtering works only where the source table has a correlation column.
- Sentinel is not connected to PaymentExchange (see section 14 and `AGIO_SENTINEL_VERIFICATION.md`).
- Event contracts are documents and config. No queue was declared, no publisher changed.
- Four emitted event types use legacy raw payloads that the Python validator would dead-letter (gap G1).
- Request throttling is per token in the application cache. A shared cache store is needed if more than one app instance serves the API.
- Backend log noise from `DbReplicaLogger` (`App\Http\Middleware\CacheService` not found) is pre-existing.

## 13. Production Activation Gate

Do not enable until the owner has signed off in writing. Checklist for FE-M11 specifically:

1. Decide the fate of the 20 older routes (migrate the Python client to the new routes, or put them behind the flag and the new ability).
2. Run `php artisan migrate` and confirm `investigation_api_requests` exists with its triggers.
3. Seed roles, then `InvestigationServiceAccountSeeder`.
4. Set `FINTECH_INVESTIGATION_ID_KEY` explicitly to a dedicated secret so opaque ids do not depend on `APP_KEY`.
5. Confirm a shared cache store for the rate limiter, and set `FINTECH_INVESTIGATION_RATE_LIMIT` for the expected polling pattern.
6. Issue a token with `fintech:investigation-issue-token`, store it only in the Python secret store, record the token id and expiry date, schedule rotation.
7. Restrict network access to the internal network or an allow-listed source address.
8. Set `FINTECH_INVESTIGATION_ENABLED=true` for one environment, run the smoke script in `AGIO_FINANCIAL_INVESTIGATION.md`, and confirm one audit row per call.
9. Decide who reviews `investigation_api_requests` and how often. Add alerting on 401, 403 and 429 bursts.
10. Confirm in writing that Python findings are inputs to human review and that no automated action follows from them.
11. Keep `FINTECH_INVESTIGATION_EVENTS_ENABLED=false` until the queue, broker credentials and legacy payload gap (G1) are settled.

## 14. Decisions Needed and Open Items for the Owner

1. Older 20 routes: migrate, retire, or gate them. The current Python client uses them.
2. Sentinel (from the verification): is `e:\laravel\payments\agio-sentinel` the intended Sentinel, where is its real repository, is any stack deployed, who builds the PaymentExchange to Sentinel transport (EventBridge or a RabbitMQ bridge), and who owns its admin API authentication. The Sentinel admin API currently has no authorizer, its rule context is hard-coded, and no PaymentExchange publisher exists. None of this was fixed.
3. The `agio-sentinel/.env` file contains AWS credential variable names. If real keys were ever placed there, rotate them. The values were not read or recorded.
4. Event payload gap G1: wrap four legacy payloads in the factory envelope, or extend the Python allow list. Either changes what is published or the Python repository.
5. Emit ledger, wallet, adjustment and webhook events (G5), which today are registered but not emitted.
6. Add `correlation_id` columns to wallet movements, holds, webhooks, provider records, reconciliation and approvals (schema change).
7. Writing findings back to Laravel (the `agio_finding` ingest endpoint in the roadmap) needs separate authorization. It is not built.
8. Rotation policy for `FINTECH_INVESTIGATION_ID_KEY`, and the token expiry period (default 30 days, policy recommendation 90 days at most for rotation).
9. Whether AML or compliance wording may appear anywhere. It does not appear in this milestone.

## 15. Guest Exchange Untouched Confirmation

`git diff --stat 932acaa HEAD` over every Guest Exchange path in section 6 is empty. The one file with "Guest" in its name that FE-M11 added is `app/Domain/Investigation/GuestExclusion.php`, a new filter that removes guest rows from investigation responses. It is not Guest Exchange code and does not change guest behaviour. `tests/Feature/GuestLiveOrderTest.php` and `tests/Feature/Ledger/GuestRegressionTest.php` pass in the full suite. The API excludes guest rows and tests assert it (`test_guest_exchange_records_never_appear_in_any_response`, `test_guest_records_are_not_retrievable_by_id`).

### Locked decisions register

| Decision | Final position | Where enforced |
|---|---|---|
| AGIO connection | Internal Laravel API | `routes/api.php`, `AGIO_FINANCIAL_INVESTIGATION.md` |
| Database access | No direct database credentials | No credential issued; API only |
| Authentication | Sanctum service identity | `EnsureInvestigationServiceIdentity` |
| Permission | `service:investigation:read`, the only ability | `abilities:` middleware, identity check |
| Sentinel purpose | Deterministic risk monitoring | Documented, not built |
| Sentinel implementation | Needs verification: partial code, no integration, deployment unproven | `AGIO_SENTINEL_VERIFICATION.md` |
| Python repository | Independent, not modified | `git status` check, section 6 |
| Python financial writes | Prohibited | GET-only routes, scope guard |
| Human approval | Outside Sentinel and Python | Documented, no approval endpoint |
| Guest Exchange | Untouched and excluded | Section 15 |
| Ledger | Source of truth | No write path, table checksum test |
| Feature flag | `fintech.investigation.enabled`, default false | `config/fintech.php`, 503 test |
| Audit | Every request, fail closed | `AuditInvestigationRequest` |

## 16. Next Milestone Recommendation

FE-M11 is the last milestone of this program, so there is no next milestone to start. The next work is an owner decision and activation exercise, not further engineering by default: work through the activation checklist below, answer the open items in section 14, and then decide whether to plan any follow-up (for example the roadmap's FE-M12 to FE-M14 and FE-QA items, which were not part of this program run).

---

# FINAL PROGRAM SUMMARY (FE-M00 to FE-M11)

## A. Status of all milestones

All milestones are code-complete and shadow-only. No feature flag has been turned on in production by this program, and no milestone has been activated.

| Milestone | Subject | Status | Activation state |
|---|---|---|---|
| FE-M00 / FE-M00.1 | Audit, hardening, baseline fixes | Done. Partially fixed: H2 stale-rate flag blocked on Q21 | Fixes live in code |
| FE-M01 | Money and asset registry, rounding policy | Done, additive. S2 backfill blocked (Q22) | Flags off (`FINTECH_ROUNDING_POLICIES`, `FINTECH_RATE_SNAPSHOTS`) |
| FE-M02 | Double-entry ledger | Done | `FINTECH_LEDGER_ENABLED`, `FINTECH_LEDGER_AUTHORITATIVE` off |
| FE-M03 | Hash-chained financial audit trail | Done. Observer registration blocked until flag on | `FINTECH_AUDIT_ENABLED` off |
| FE-M04 | Wallet reservations (holds) | Done. Wiring to withdrawals and exchanges is later work | `FINTECH_WALLET_HOLDS_ENABLED` off; refuses to enable without governance |
| FE-M05 | Idempotency and durable workflow engine | Done | `FINTECH_IDEMPOTENCY_ENABLED`, `FINTECH_WORKFLOWS_ENABLED` off |
| FE-M06 | Provider and webhook reliability | Done. `intent_state` financial effects are stubs | Replay protection default on; `verify_onchain` off |
| FE-M07 | Outbox and RabbitMQ hardening | Done | Needs governance gate before production use |
| FE-M08 | Reconciliation engine | Done. Financial effects are log-only stubs | `FINTECH_RECONCILIATION_ENABLED` off |
| FE-M09 | Maker-checker and governance | Done | `FINTECH_GOVERNANCE_ENFORCE`, `FINTECH_GOVERNANCE_SIGNED_OFF`, step-up flags off |
| FE-M10 | Finance and operations dashboards | Done, read-only | No flag. Admin routes follow existing admin auth |
| FE-M11 | AGIO investigation integration | Done, read-only | `FINTECH_INVESTIGATION_ENABLED` off |

Test history (passed): FE-M06 822; FE-M07 852; FE-M08 864; FE-M09 917; FE-M10 941; FE-M11 1032 passed, 0 failed, 1 skipped. Earlier reports record 47 to 66 failures that were later resolved (commit `fb00b88` reached 739 passing with 0 failures; later reports note one or two pre-existing failures that are now gone).

## B. Outstanding non-blocking findings carried from earlier reviews

| Source | Finding |
|---|---|
| FE-M10 review | Frontend test fixtures are hand-written and could drift from PHP responses |
| FE-M10 review | `custody_assets_by_asset` always returns `network: null`, so the network column is empty |
| FE-M10 report | Legacy admin dashboard still uses `Number(...)` on a money value (`dashboard/page.tsx`); `decimal.js` (Q7) not adopted |
| FE-M10 report | Five `CurrencyPicker` frontend test failures, NEEDS_VERIFICATION whether they pre-date FE-M10 |
| FE-M10 report | `localStorage` token fallback and cookie-presence-only `middleware.ts` |
| FE-M10 report | Admin buttons are shown to all admins; backend enforces permissions |
| FE-M10 report | Ledger and hold endpoints return flat paginator JSON |
| FE-M00.1 | H2 stale-rate flag not implemented (Q21, needs additive column) |
| FE-M01 | `legacy_pooled` flagging and Bitcoin and Polygon backfill blocked (Q22) |
| FE-M03 | Audit observers not registered until `fintech.audit.enabled` is on |
| FE-M05 | Workflow recovery command not profiled on production-size data |
| FE-M06 | `ReconcileProviderExecution` financial consequences are stubs; per-provider capability flags default off |
| FE-M07 | Quorum queues, `mandatory` publish flag and per-type bindings not done |
| FE-M08 | Reconciliation financial effects are log-only; webhook replay endpoint deferred |
| FE-M11 | Older 20 investigation routes, no `correlation_id` on six sources, Sentinel gaps, event gaps G1 to G6 (section 14) |
| General | `DbReplicaLogger` reports a missing `App\Http\Middleware\CacheService` class during tests (log noise) |

## C. Consolidated production-activation checklist

Activation is an owner decision. None of these steps has been performed. Do them in this order, one environment first, with a rollback plan.

1. **Written owner sign-off** for each milestone after review of its report, and a named person for each governance role.
2. **Backups and rehearsal.** Back up the production database. Run all migrations on a production-sized staging copy and check each `down()`.
3. **Governance gate (FE-M09).** Map roles to named people, enable step-up (TOTP) for approvers, set `FINTECH_GOVERNANCE_ENFORCE=true` and `FINTECH_GOVERNANCE_SIGNED_OFF=true` only after sign-off. Everything below depends on this.
4. **Ledger (FE-M01, FE-M02).** Resolve Q4 (rounding), Q22 (backfill) and the chart of accounts. Enable `FINTECH_LEDGER_ENABLED` in shadow, run reconciliation against wallets, only then consider `FINTECH_LEDGER_AUTHORITATIVE`.
5. **Audit (FE-M03).** Enable `FINTECH_AUDIT_ENABLED`, run `audit-verify`, confirm retention settings with the compliance owner.
6. **Holds, idempotency and workflows (FE-M04, FE-M05).** Enable idempotency and workflows first, then holds. Wire holds to withdrawals and exchanges behind their own approval. Profile the recovery command.
7. **Providers and webhooks (FE-M06).** Set provider capability flags only after each provider's API is confirmed. Keep `verify_onchain` off until Q8 (chain data source) is decided.
8. **Outbox and broker (FE-M07).** Move to quorum queues and the `mandatory` flag before the first production consumer. Keep `FINTECH_INVESTIGATION_EVENTS_ENABLED` off until section 14 item 4 is settled.
9. **Reconciliation (FE-M08).** Run in shadow for an agreed period, review cases, sign off, then enable `FINTECH_RECONCILIATION_ENABLED` and its schedule. Decide the financial effects that are currently stubs.
10. **Dashboards (FE-M10).** Browser smoke test with real data, load check on `finance/summary` and `ledger/trial-balance`, close the frontend items in section B.
11. **Investigation (FE-M11).** Complete the 11-step list in section 13 of this report.
12. **Sentinel.** Treat as not integrated. Decide transport, repository, authentication and rule ownership before any connection, and rotate any real AWS keys that may sit in `agio-sentinel/.env`.
13. **Monitoring and incident response.** Alerts for 401, 403 and 429 bursts on the investigation API, outbox backlog, dead-letter growth, reconciliation breaks, and failed approvals. Name an on-call owner.
14. **Rollback.** Each flag can be turned off without data loss. Migrations are additive. Append-only tables keep their rows.
15. **Regulatory wording.** No component is certified for AML or compliance. Do not state otherwise in customer or regulator material until an authorized compliance process exists.

**Final state: the program stops here with a report. FE-M11 was the last milestone.**


Verification record: `.agents/tasks/fintech-m00/m11-verification.md`

