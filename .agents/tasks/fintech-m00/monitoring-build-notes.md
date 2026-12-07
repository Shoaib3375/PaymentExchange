# Shadow risk monitoring foundation: build notes (Part B)

Branch `fintechEngineeringIntegration`, base HEAD `7ec2780`. Design: `docs/fintech/RISK_MONITORING_ARCHITECTURE.md`. Inventory: `.agents/tasks/fintech-m00/monitoring-inventory.md`.
Everything below is shadow and detect-only. No legal conclusion or compliance claim is made. All thresholds are null (rule inert) or marked PLACEHOLDER "needs legal/compliance review". No sanctions list, country list or regulatory value ships.

## What was built

| Area | Where |
|---|---|
| Config `fintech.monitoring.*` (enabled=false, mode=shadow, rule toggles, null thresholds, empty jurisdiction policy, sanctions provider `null`, case and retention placeholders) | `config/fintech.php` |
| Domain (non-guest-named) | `app/Domain/Monitoring/**` |
| Rules MON-PLIM-001, MON-VEL-001, MON-ADDR-001, MON-CANCEL-001, MON-STALL-001, MON-JUR-001, MON-SCR-001 | `app/Domain/Monitoring/Rules/*` |
| Null sanctions driver, interface, DTOs | `app/Domain/Monitoring/Screening/*` |
| Evaluator, case service (transition map with self-edges), audit writer | `MonitoringEvaluator`, `MonitoringCaseService`, `MonitoringAuditWriter` |
| Ingestion: one observer on `Order`, `BlockchainDeposit`, `ProviderApiLog` (provider_responses) models; one queued job on queue `monitoring` | `Observers/MonitoringSignalObserver`, `Jobs/MonitoringEvaluateJob`, `app/Providers/MonitoringServiceProvider.php`, one line in `bootstrap/providers.php` |
| Persistence | `2027_03_01_000001_create_monitoring_evaluations_and_cases_tables`, `2027_03_01_000002_create_monitoring_audit_entries_table` |
| Admin API (read-mostly) | `app/Http/Controllers/Admin/MonitoringController.php`, routes in `routes/api.php` under `v1/admin/monitoring` |
| Permissions | `view-monitoring`, `resolve-monitoring-case` in `RolesAndPermissionsSeeder` (idempotent). `super_admin`: both. `compliance_officer`: both. `auditor`: view only. No other role. |
| Commands | `fintech:monitoring-report` (read-only), `fintech:monitoring-self-check` (read-only) |
| OpenAPI | `docs/fintech/openapi/admin-monitoring-v1.yaml` |
| Outbox registry | `monitoring.case.opened`, `monitoring.case.escalated` in `config/outbox_schemas.php` |
| Tests | `tests/Feature/Monitoring/*` (9 files) |
| Frontend | none added |

No guest controller, guest service, guest job, provider adapter, `CheckJurisdiction`, quote, pricing, limit, supported-pair or order-creation code was edited. `agio-investigation` was not touched.

## Decisions taken (from the architecture doc)

- Case table: new `monitoring_cases` (D-08). `reconciliation_cases` and `risk_cases` are untouched.
- Audit stream: option B, dedicated `monitoring_audit_entries` (D-09), hash-chained (`stream_id`, `sequence`, `prev_hash`, `entry_hash`, per-stream advisory lock) with BEFORE UPDATE / DELETE / TRUNCATE triggers, FE-M03 pattern. Reasons: `FinancialAuditWriter` writes nothing while `fintech.audit.enabled=false`, and `financial_audit_entries` is read by the investigation API. No guest guard was relaxed. The audit table has no `source_ip` column. `monitoring_evaluations` and `monitoring_cases` are ordinary mutable tables (the case row is updated on join and status change; every change is mirrored in the append-only audit table).
- Evaluations table follows the task spec (`monitoring_evaluations`, unique on subject, rule, version, `window_key`) instead of the doc's `monitoring_risk_events`. Added `is_guest boolean` to evaluations and cases so any future exposure can exclude guests at query level.
- Only triggered results, and `unnormalized` results, are written by default (`persist_clean=false`). A null threshold means the rule returns nothing at all.
- Window bucket: `floor(now / window_seconds)`, default 3600 s (PLACEHOLDER). Re-evaluating the same subject inside a bucket is a no-op. A rule that crosses its threshold later in the same hour is therefore only recorded in the next bucket. Accepted for a shadow foundation.
- Case opens at or above `cases.open_at_severity` (PLACEHOLDER `high`); lower results join an existing open case only.
- `MON-JUR-001` reads only `fintech.monitoring.jurisdiction.policy` (config). It does not read the enforcing `jurisdiction_rules` table. `deny` means flag for review.
- `MON-SCR-001` hands the driver only a hash, codes and the order uuid. A real vendor driver would need a legally approved path to the clear address. None exists.
- `MON-PLIM-001` uses the reconciliation `AssetUsdRateResolver`. An amount that cannot be normalized is not compared, is not triggered, is stored with `unnormalized` and a severity bumped one level capped at `high`, same convention as `SeverityClassifier`. `SeverityClassifier` was not changed and its 1000/10000 thresholds are not reused.
- Outbox: `monitoring.case.opened` and `monitoring.case.escalated` are written only for non-guest subjects. Guest-subject cases emit nothing. Consequence: non-guest monitoring outbox rows would be listed by the existing investigation `outbox-events` endpoint like any other non-guest outbox row. Flag D-13 for the owner.
- Investigation/AGIO: monitoring is NOT exposed as an investigation resource (owner decision D-13 stays open). The investigation controllers and routes do not reference monitoring. Tests prove guest-subject records never appear in any investigation list.

## Hot path and failure behaviour

- Flag off: each observer method returns on its first statement after one `config()` read. No job, no row. Tests assert this with `Bus::fake()`.
- Flag on: observer dispatches one `MonitoringEvaluateJob(orderUuid, source)` to queue `monitoring` with `afterCommit`, inside `try/catch(Throwable)`. Observer is `ShouldHandleEventsAfterCommit`. Failures are logged (exception class only) and counted in cache keys `monitoring:observer_failures` and `monitoring:rule_failures`.
- A rule that throws is isolated: logged, counted, other rules still run. Persistence runs in a DB transaction (savepoint when nested).
- With `QUEUE_CONNECTION=sync` the job runs inline in the request. A worker for queue `monitoring` is required in other environments. `fintech:monitoring-self-check` warns on `sync`.

## Signals NOT implemented: REQUIRES EXPLICIT OWNER APPROVAL

1. Rejected or blocked guest attempts (`GUEST_LIMIT_EXCEEDED`, `GUEST_LIMIT_UNVERIFIABLE`, `JURISDICTION_BLOCKED`, throttled requests): no row exists, recording needs an edit in a guest controller or middleware.
2. Device fingerprint, user agent, session identifiers.
3. Quote-request volume per IP (shared `QuoteController`).
4. Guest read/polling patterns (`X-Guest-Token` traffic).
5. Trusting the CDN country header (`TRUST_COUNTRY_HEADER`): changes guest jurisdiction outcomes. Until then `created_from_country` is usually null and `MON-JUR-001` has little to observe.
6. Using `liquidity_providers.restricted_countries`.
7. Setting manual-review flags or calling `OrderManualReviewService` from a monitoring recommendation.
8. Any guest-visible message, field or step produced by monitoring.
9. `MON-CANCEL-001` works only from the stored `orders.created_from_ip` and only for IPv4 /24 buckets. IPv6 is reported as unavailable (null). Raw IP is read transiently as a query predicate and never stored.

## Known limits (honest)

- With the null sanctions driver there is NO sanctions screening. The dashboard and self-check say so.
- Address and IP-bucket hashes are pseudonymous, not anonymous (D-11). Rotating `FINTECH_MONITORING_HASH_KEY` or `APP_KEY` breaks cross-period linkage.
- A fresh address per order defeats MON-VEL/ADDR. IP buckets over-merge users behind NAT.
- Human `decision_reason` is free text typed by a reviewer and is stored in the case and the audit entry. Reviewers must not enter personal data. The API cannot enforce that.
- No retention purge job exists. `retention_days` keys are null (never purge) pending legal review.
- No audit-chain verify command was built (not requested here). Hash input excludes the DB id; a verifier must recompute from the stored columns.
- A DBA can bypass the audit triggers with `session_replication_role = replica` (same limit as FE-M03).
- Provider-response and deposit observers resolve the order by `order_id`; rows without an order are ignored.
- `db:table` in the migration demo failed because the container lacks the PHP `intl` extension. Trigger and constraint presence was verified with `psql` instead (see `monitoring-commands-output.txt`).

## Migration demo (dev DB `paymentexchange`, local Docker)

Files: `monitoring-migration-status-before.txt`, `monitoring-migration-pretend.txt` (final SQL), `monitoring-migration-apply-rollback.txt` (migrate, rollback `--step=2`, re-apply, idempotent second run, final status), `monitoring-commands-output.txt`.
Result: both migrations applied, rolled back (tables empty), re-applied, second `migrate` printed "Nothing to migrate". Test DB `paymentexchange_test` was migrated the same way.
`down()` refuses (RuntimeException, no data changed) while `monitoring_cases`, `monitoring_evaluations` or `monitoring_audit_entries` hold rows; covered by `MonitoringFoundationTest::test_migration_down_refuses_while_rows_exist_and_changes_nothing`. The audit table cannot be emptied by design (triggers), so rollback after any audit row exists needs the owner to archive and a DBA-level action.

## Commands run and results

Raw output is in `monitoring-test-results.txt` (guard and related suites) and `monitoring-test-results-final.txt` (final monitoring run, outbox, unit). Each suite ran strictly one after another inside `payment-exchange-app` against `paymentexchange_test`.

| Suite (all executed in this run, sequentially) | Result |
|---|---|
| `tests/Feature/Monitoring` (new, final run) | 57 passed (1385 assertions) |
| `GuestWalletHardeningIsolationTest` (unchanged) | 4 passed |
| `GuestFilesDoNotReferenceGovernanceTest` (unchanged) | 3 passed |
| `GuestNoRegistrationNoKycTest` (unchanged) | 4 passed, 1 skipped (pre-existing skip) |
| `GuestReconciliationGuardsTest` (unchanged) | 10 passed |
| `GuestGovernanceIsolationTest` (unchanged) | 4 passed |
| `GuestLedgerBoundaryWithFlagsTest` (unchanged) | 3 passed |
| `Ledger/GuestRegressionTest` (unchanged) | 4 passed |
| group `guest-exchange-regression` (includes the new guest-flow and investigation tests) | 89 passed, 1 skipped |
| `tests/Unit/Architecture` | 16 passed |
| `tests/Feature/Governance` (incl. PermissionSeederTest) | 78 passed |
| `tests/Feature/Investigation` (guest exclusions) | 81 passed |
| `tests/Feature/Fintech` (reconciliation etc.) | 205 passed |
| `tests/Feature/Outbox` + `OutboxEventTest` | 21 + 6 passed |
| `--testsuite=Unit` | 454 passed |

No failures. NOT run: the full `--testsuite=Feature` (only the suites listed above), the Ledger concurrency suite, frontend tests. The existing guard test files were not edited.

Hard-rule test map: (a) `MonitoringEvaluatorTest` checksum and static-scan tests; (b) `MonitoringIngestionTest` flag-off tests and `MonitoringGuestFlowIdenticalTest`; (c) `MonitoringGuestFlowIdenticalTest` (off / on / throwing rule / failing pipeline); (d) `MonitoringEvaluatorTest` idempotency and `MonitoringFoundationTest` unique keys; (e) `MonitoringPrivacyTest` and column denylist; (f) `MonitoringAdminApiTest` transitions incl. self-edges; (g) `MonitoringAdminApiTest` permissions; (h) `MonitoringInvestigationExclusionTest`; (i) existing guard files run unchanged (table above).

Pint: `vendor/bin/pint --test` on the 43 new files only. First run: 8 style issues in the 43 new files; `vendor/bin/pint` was then applied to those new files only; final run PASS (`monitoring-pint-before.txt`, `monitoring-pint-after.txt`). Existing files were not reformatted.

## Git

Commits were made by explicit path only (no `git add -A`, `.` or `commit -a`). Untouched and unstaged: `app/Http/Middleware/EnsureUserIsAdmin.php`, `tests/Feature/Admin/EnsureUserIsAdminTest.php`, `.agents/tasks/fintech-m00/super-admin-review.md`, `docker-compose.yml`, `.env.docker`, `agio-investigation`.
