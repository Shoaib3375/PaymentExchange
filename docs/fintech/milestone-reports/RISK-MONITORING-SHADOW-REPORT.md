# Risk monitoring (shadow) report

Branch `fintechEngineeringIntegration`, local only, nothing pushed. Starting HEAD for this work: `e2a5da3340b900f71ab9c5b552d1c2958fe8b78b` (`monitoring-base-sha.txt`). Work commits: `7ec2780` (inventory and design), `983f7cd`, `59ff036`, `19126bc`, `484fa94`. Verification run for this report: see section 6.

## 0. Status statements

- **Shadow mode only.** Monitoring observes and records. It does not decide anything.
- **Flag default off:** `fintech.monitoring.enabled` (env `FINTECH_MONITORING_ENABLED`) is `false`.
- **No blocking, no delay, no added guest step.** Monitoring never rejects, holds, cancels or slows an order and adds no field, message or step for a guest.
- **No universal KYC.** No registration, document or identity requirement was added for anyone.
- **No compliance claim.** Nothing here asserts compliance with any AML, sanctions, Travel Rule or data-protection law. Every threshold is `null` (rule inert) or a PLACEHOLDER marked "needs legal/compliance review".
- **Guest Exchange untouched.** No guest controller, guest service, guest job, provider adapter, `CheckJurisdiction`, quote, pricing, limit, supported-pair or order-creation file is in the diff (section 6.4).
- **Phase 2 NOT started and NOT approved.** No HoldService integration, fund reservation, withdrawal settlement or fund release.

## 1. What exists today (controls inventory, summary)

Full inventory with file:line evidence: `.agents/tasks/fintech-m00/monitoring-inventory.md`.

| Control | Guests | Registered users | Evidence |
|---|---|---|---|
| USD order cap | Yes (live flow) | No | `GuestLimitService`, `GuestOrderController` |
| Provider no-KYC limit | Yes, as one input to the cap | No | `liquidity_providers.no_kyc_limit_usd` |
| Country allow/deny | Present but inactive by default (country header untrusted, unknown country = allow) | Yes | `CheckJurisdiction`, `jurisdiction_rules` |
| Sanctions screening | None | Stub, always returns `clear` | `app/Services/ScreeningService.php` |
| Velocity, structuring, fraud rules | None found | None found | grep, inventory section 5 |
| Risk case queue | None (`risk_cases.user_id` is NOT NULL) | `risk_cases` | inventory section 7 |
| Reconciliation cases | Yes, guest orders included, detection only | Yes | `GuestOrderReconciliationService` |
| FE-M03 audit trail | None for guests (by design) | Deposit, withdraw, config, role events | `FinancialAuditWriter` |
| Investigation API (FE-M11) | Guests excluded | Included | inventory section 11 |

Before this work there was no `fintech.monitoring.*` configuration.

## 2. Architecture

Design, data-flow diagram, rule catalogue, decisions register (D-01 to D-19), data-protection section and the list of signals that need owner approval: `docs/fintech/RISK_MONITORING_ARCHITECTURE.md`.

Summary: observers on `Order`, `BlockchainDeposit` and `ProviderApiLog` check the flag and, when on, dispatch one queued job (`MonitoringEvaluateJob`, queue `monitoring`, `afterCommit`, wrapped in try/catch). The job runs seven placeholder rules, writes idempotent rows to `monitoring_evaluations`, opens or joins `monitoring_cases` at or above a configured severity, and mirrors every change to the hash-chained, trigger-protected `monitoring_audit_entries`. A read-mostly admin API, two read-only artisan commands and an OpenAPI file expose the data. A null sanctions driver means no screening occurs.

## 3. What was built

Details: `.agents/tasks/fintech-m00/monitoring-build-notes.md`.

- Config `fintech.monitoring.*`, domain `app/Domain/Monitoring/**` (rules MON-PLIM-001, MON-VEL-001, MON-ADDR-001, MON-CANCEL-001, MON-STALL-001, MON-JUR-001, MON-SCR-001).
- `MonitoringServiceProvider` (one line added to `bootstrap/providers.php`).
- Migrations `2027_03_01_000001` (evaluations and cases) and `2027_03_01_000002` (audit entries).
- `MonitoringController` and routes `v1/admin/monitoring/{evaluations,cases,cases/{id},cases/{id}/status,dashboard}`; permissions `view-monitoring` and `resolve-monitoring-case` (seeded to `super_admin`, `compliance_officer`; `auditor` view only).
- Commands `fintech:monitoring-report` and `fintech:monitoring-self-check` (both read-only).
- Outbox types `monitoring.case.opened` and `monitoring.case.escalated` (non-guest subjects only).
- OpenAPI `docs/fintech/openapi/admin-monitoring-v1.yaml`. Tests: 9 files in `tests/Feature/Monitoring`. No frontend change.

## 4. Flag defaults and how the owner enables it

| Setting | Default | Meaning |
|---|---|---|
| `FINTECH_MONITORING_ENABLED` | `false` | Master switch. Off: each observer method returns after one `config()` read, no job and no row. |
| `FINTECH_MONITORING_MODE` | `shadow` | Only `shadow` exists. Any other value is treated as shadow and logged. |
| `FINTECH_MONITORING_QUEUE` | `monitoring` | Queue name. |
| `FINTECH_MONITORING_PERSIST_CLEAN` | `false` | Write only triggered or `unnormalized` results. |
| `FINTECH_MONITORING_HASH_KEY` | unset | HMAC key for address and IP-bucket hashes. Falls back to a key derived from `APP_KEY`. |
| `fintech.monitoring.rules.*` thresholds | `null` | A `null` threshold makes the rule return nothing. |
| `fintech.monitoring.jurisdiction.policy` | `[]` | Empty. |
| `fintech.monitoring.sanctions.provider` | `null` | No screening, no network call. |
| `fintech.monitoring.retention_days.*` | `null` | Never purge. No purge job exists. |

To enable (owner action, not done here):
1. Apply the two migrations (`php artisan migrate`) and run the permissions seeder (`RolesAndPermissionsSeeder`, idempotent).
2. Set `FINTECH_MONITORING_ENABLED=true` and start a worker for the queue: `php artisan queue:work --queue=monitoring`. With `QUEUE_CONNECTION=sync` the job runs inside the request, so do not enable it on a sync queue in production.
3. Run `php artisan fintech:monitoring-self-check`. It warns on sync queues and states that the null sanctions driver means no screening.
4. Set thresholds only after the legal/compliance decisions in section 9. Until then most rules stay inert. Decision D-01 (where and when) and D-10/D-11 (retention, hashes) gate production enablement per the architecture document.

To disable: set the flag back to `false`. Existing rows stay.

## 5. Not implemented (explicit)

- Enforcement mode of any kind (blocking, holds, step-up, auto-cancel). Needs owner written approval and legal sign-off (D-14).
- Sanctions vendor, list or screening of any address. The null driver always returns "not screened".
- Jurisdiction policy values. The policy array is empty. `deny` means "flag for review" and blocks nothing.
- Thresholds. Every rule threshold is `null`; severities and the 3600 s window are placeholders.
- Retention purge job and audit-chain verify command.
- Signals needing a guest, provider or middleware edit: rejected or blocked guest attempts, device fingerprint or user agent, quote volume per IP, guest polling patterns, trusting the CDN country header, `liquidity_providers.restricted_countries`, any manual-review flag set by monitoring, any guest-visible output. All listed in the architecture document section 15 as requiring explicit owner approval.
- Exposure of monitoring to the investigation API (D-13).
- Frontend UI.

## 6. Tests and verification (executed in this run, strictly sequential, shared test DB)

Raw output: `.agents/tasks/fintech-m00/monitoring-verify-tests.txt`, driver script `monitoring-verify-tests.ps1`.

Process note: my first attempt overlapped two test runs on the shared test DB and produced spurious failures (`drop table` query errors, 40 failures in the guest group). I discarded that output, confirmed nothing else was running, and re-ran the whole list sequentially. The table below is the clean run only.

### 6.1 Results

| Suite | Result |
|---|---|
| `tests/Feature/Monitoring` (new) | 57 passed (1385 assertions) |
| `--group=guest-exchange-regression` | 89 passed, 1 skipped (736 assertions) |
| `--group=guest-reconciliation` | 44 passed (180 assertions) |
| `tests/Feature/Governance` | 78 passed (349 assertions) |
| `tests/Feature/Fintech` (reconciliation and others) | 205 passed (911 assertions) |
| `tests/Feature/Investigation` | 81 passed (2675 assertions) |
| `tests/Unit/Architecture` | 16 passed (94 assertions) |
| `--testsuite=Unit` | 454 passed (2791 assertions) |
| **Full backend suite (once)** | **1451 passed, 6 skipped, 0 failed (12335 assertions), 1009.98 s** |

Baseline (last measured, guest manual review and reconciliation report): 1394 passed, 6 skipped, 0 failed, 10935 assertions. Delta: +57 passed (equal to the 57 new monitoring tests), +1400 assertions, skips unchanged at 6, failed 0. The working tree during the run included the uncommitted `super_admin` change, a `docker-compose.yml` edit and two further uncommitted edits described in 6.5, none made by this work.

The existing guest guard files (`GuestWalletHardeningIsolationTest`, `GuestFilesDoNotReferenceGovernanceTest`, `GuestNoRegistrationNoKycTest`, `GuestReconciliationGuardsTest`, `GuestGovernanceIsolationTest`, `GuestLedgerBoundaryWithFlagsTest`, `Ledger/GuestRegressionTest`) were not edited by this work. They run inside the full suite, which passed. The groups above include the new `MonitoringGuestFlowIdenticalTest` and `MonitoringInvestigationExclusionTest` checks.

Not run: frontend Jest and `tsc`, because no frontend file changed between `e2a5da3` and HEAD. PHPStan is not configured in this project (no `phpstan.neon`), so no static analysis was run.

### 6.2 Style

`vendor/bin/pint --test` on the 43 new PHP files: PASS (`monitoring-verify-pint.txt`). Pint was applied earlier to new files only (`monitoring-pint-before.txt`, `monitoring-pint-after.txt`). Existing files were not reformatted.

### 6.3 Migrations (dev DB `paymentexchange`, evidence `monitoring-verify-migration.txt`)

Executed in this run: `migrate:rollback --step=2` (both monitoring migrations down), status showed both Pending, `migrate --pretend` (SQL captured), `migrate` (both applied), `migrate:rollback --step=2`, `migrate` again, `migrate` a third time ("Nothing to migrate"), final status both Ran. Earlier evidence from the build: `monitoring-migration-*.txt`.

Rollback details:
- `2027_03_01_000001`: `down()` refuses (RuntimeException, nothing changed) while `monitoring_cases` or `monitoring_evaluations` hold rows; otherwise drops both tables. Covered by `MonitoringFoundationTest::test_migration_down_refuses_while_rows_exist_and_changes_nothing`.
- `2027_03_01_000002`: `down()` refuses while `monitoring_audit_entries` has rows, otherwise drops the table and the immutability function. The table's BEFORE UPDATE/DELETE/TRUNCATE triggers mean rows cannot be emptied by normal means, so rolling back after any audit row exists needs an external archive and a DBA action.
- Both migrations are additive (new tables only). No existing table or column changed.

### 6.4 Git diff versus starting HEAD (`e2a5da3..HEAD`)

64 files: 43 new PHP files plus tests, docs, evidence. Production files touched (13 outside `app/Domain/Monitoring`, and the 28 under it):

- New: `app/Console/Commands/Fintech/Monitoring{Report,SelfCheck}Command.php`, `app/Http/Controllers/Admin/MonitoringController.php`, `app/Providers/MonitoringServiceProvider.php`, the two migrations, `docs/fintech/openapi/admin-monitoring-v1.yaml`, `app/Domain/Monitoring/**` (28 files).
- Modified: `bootstrap/providers.php` (one provider line), `config/fintech.php` (new `monitoring` block), `config/outbox_schemas.php` (two event types), `database/seeders/RolesAndPermissionsSeeder.php` (two permissions), `routes/api.php` (monitoring route group).

Guest, provider, quote, limit, exchange check: filtering the diff for those words returns only monitoring-owned files whose names contain "Provider" or "Jurisdiction" (`ProviderLimitProximityRule`, `JurisdictionFlagRule`, `JurisdictionPolicy`, `MonitoringServiceProvider`, `bootstrap/providers.php`, which is the Laravel service-provider list) and `MonitoringGuestFlowIdenticalTest`. No existing guest controller, service, job, middleware, provider adapter, quote or limit file appears. **No violation.** No frontend file appears. `agio-investigation` is not touched.

### 6.5 Uncommitted working-tree items not made by this work (reported, not touched, not committed)

- `app/Http/Middleware/EnsureUserIsAdmin.php`, `tests/Feature/Admin/EnsureUserIsAdminTest.php`, `.agents/tasks/fintech-m00/super-admin-review.md`: the isolated `super_admin` change awaiting owner review.
- `docker-compose.yml`: pre-existing edit.
- **New finding:** `app/Models/Order.php` (adds a `blockchainDeposits()` HasMany relation) and `phpunit.xml` (adds `LOG_CHANNEL`, `LOG_STACK`, `LOG_SLACK_WEBHOOK_URL` overrides) show as modified. Their file times (23:18 and 23:23 on 2026-12-07) fall after the monitoring commits, and neither change is in this work's commits. `Order` is a model shared with Guest Exchange. I left both untouched and uncommitted. The owner should confirm who made them and whether they are wanted. The `Order.php` change is a production file in a guest-shared model and needs review before commit.

## 7. Security and privacy implications

- Read paths only add rows to monitoring tables. No outbound call, no provider call, no money movement.
- Stored data: opaque ids, decimal-string amounts, asset and network codes, provider ids, rule ids, evidence references, and HMAC hashes of destination addresses and IPv4 /24 buckets. Raw IP and clear address are not stored by monitoring. Hashes are pseudonymous, not anonymous (D-11). Rotating the hash key or `APP_KEY` breaks cross-period linkage.
- Reviewer free text (`decision_reason`) is stored in the case and audit entry. Reviewers must not enter personal data. The API cannot enforce this.
- Access: `view-monitoring` and `resolve-monitoring-case`, tested for each role. The audit table has no `source_ip` column.
- Audit table is append-only through triggers. A DBA can bypass triggers with `session_replication_role = replica` (same limit as FE-M03).
- Guest-subject cases emit no outbox events and are excluded from the investigation API by test.
- With `QUEUE_CONNECTION=sync` the job runs in the request path. Failures are caught and counted, but the added latency would be on the guest request.

## 8. Remaining risks

1. With the null driver there is no sanctions screening. Enabling monitoring does not change that. Anyone reading the dashboard could mistake "no hits" for "clear". The dashboard and self-check state it.
2. Rules are inert until thresholds are set. A fresh address per order defeats MON-VEL and MON-ADDR. IP buckets over-merge users behind NAT. IPv6 is not handled.
3. Rejected or blocked guest attempts are invisible to monitoring (no rows exist).
4. No retention purge and no audit-chain verifier.
5. A rule that first crosses a threshold later inside the same hourly bucket is recorded only in the next bucket.
6. Worker for queue `monitoring` must exist outside sync environments.
7. Fixture-based verification only. No run against live provider data.
8. Hash key custody and rotation are undefined.
9. Non-guest monitoring outbox rows would appear in the existing investigation `outbox-events` endpoint (D-13).
10. The unexplained `Order.php` and `phpunit.xml` edits in section 6.5.

## 9. Legal and compliance decisions needed (none are made here)

1. Sanctions provider and list, and the legally approved path to give a vendor a clear address (D-02).
2. Fail-open versus fail-closed on a screening error (D-03).
3. AML applicability, typologies, thresholds and legal triggers (D-05); fraud thresholds and which IP-derived signals are acceptable (D-06); provider-limit proximity percentage and which provider terms are authoritative (D-07).
4. Jurisdiction allow, deny and review policy per country, product and asset (D-04).
5. Suspicious activity reporting obligations and procedure, including tipping-off rules, who files and who contacts authorities.
6. Retention and erasure periods per record class (D-10).
7. IP and geo usage and the privacy basis; acceptance of pseudonymous address and IP-bucket hashes (D-11); whether the CDN country header may be trusted for guests (D-12, owner decision about guest behavior).
8. Who staffs the review queue, operating hours, SLA values and escalation contacts (D-16).
9. Travel Rule applicability (D-17), enforcement mode (D-14), exposure to AGIO (D-13), which section 15 signals to approve (D-15).

## 10. Roadmap

`docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` has a new "Risk monitoring (shadow)" status section. Phase 2 remains not approved and not started.
