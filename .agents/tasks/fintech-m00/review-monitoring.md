# Shadow risk monitoring foundation (detect-only, flag off by default)

The change adds a detect-only monitoring layer under `app/Domain/Monitoring`. A queued job is dispatched by one observer on `Order`, `BlockchainDeposit` and `ProviderApiLog`. Seven rules write PII-free evaluation rows, and a hash-chained, trigger-protected audit table records case changes. A read-mostly admin API and two read-only commands sit on top. Everything is behind `fintech.monitoring.enabled` (default false). Every threshold is null or marked PLACEHOLDER. The sanctions driver is a null driver. Review range: `e2a5da3..HEAD` (6 commits, 71 files, additions only). I did not re-run suites. I read the coder's evidence files and checked the diff, config, migrations and docs directly.

Watch for: the observer is attached to shared models (`Order`, `BlockchainDeposit`, `ProviderApiLog`) and the job runs inline when `QUEUE_CONNECTION=sync` (confirmed, build notes). Nothing blocks. Uncommitted `Order.php` and `phpunit.xml` edits sit in the working tree and are not in the diff. Outbox rows for non-guest cases appear in the investigation outbox listing (owner decision D-13 still open, confirmed in build notes).

**Verdict**: APPROVED

## High-level view

The flag defaults to false in `config/fintech.php` (`(bool) env('FINTECH_MONITORING_ENABLED', false)`), and the observer returns on its first statement when the flag is off. When the flag is on, the observer only queues a job after commit inside a catch-all. The monitoring code writes to its own three tables and, for non-guest subjects, two outbox rows. It never touches orders, balances, the ledger or providers.

No guest, provider, quote, limit, pricing or supported-pair file is in the diff. The only path-name matches are the monitoring-owned `ProviderLimitProximityRule`, `MonitoringServiceProvider` and `MonitoringGuestFlowIdenticalTest`, none of which are guest or provider code. The existing guard tests are not in the diff. No Phase 2 code exists.

Privacy and legal posture are conservative. Records hold hashes, codes and order UUIDs only. Jurisdiction policy is empty and the sanctions driver is null. The documentation disclaims compliance claims. The migrations are additive, pgsql-only, idempotent and reversible, with recorded apply, rollback and re-apply output.

The readiness package matches the evidence on test counts, the flag table and the file-count method. Its file count is stale by 6 (see the issues).

<details>
<summary>Issues (4)</summary>

1. **Outbox rows from monitoring appear in the investigation outbox listing** (confirmed, non-blocking) — `monitoring.case.opened` and `monitoring.case.escalated` are written for non-guest subjects and the existing investigation `outbox-events` endpoint will list them. Get the owner's decision D-13 before enabling the flag in any shared environment.
2. **Uncommitted working-tree edits** (confirmed, non-blocking) — `app/Models/Order.php` (adds `blockchainDeposits()`) and `phpunit.xml` (log channel overrides) are modified and uncommitted. Neither is in the diff and no monitoring code uses the relation. Decide separately whether to commit them. The relation fixes an existing caller in `ReconcileBlockchainDeposits`.
3. **Stale numbers in docs** (confirmed, non-blocking) — the readiness package says 253 files since `ae55132`. That count holds at `484fa94`, and HEAD gives 259 because of the package's own commit. The build notes say the full Feature suite was not run, while the readiness package cites a 1451-passed full run in `monitoring-verify-tests.txt`. Add a "superseded" note or refresh the counts.
4. **Inline job under sync queue** (confirmed, non-blocking) — with `QUEUE_CONNECTION=sync` the evaluation runs in the request, so latency lands on the order path (exceptions are caught). The self-check command warns about this. Ensure a `monitoring` queue worker before enabling the flag.

</details>

<details>
<summary>Details</summary>

## Checklist with evidence

(1) Default off. `config/fintech.php`: `'enabled' => (bool) env('FINTECH_MONITORING_ENABLED', false)`. `MonitoringSignalObserver::created` and `::updated` both start with `if (! MonitoringConfig::enabled()) return;`. The readiness flag table lists it as false. Confirmed.

(2) Shadow only. A grep of `app/Domain/Monitoring` for `HoldService`, `Http::`, `OrderManualReview`, cancel, freeze, ledger and Withdrawal found no operational use. The only matches are comments and status string comparisons. The write sites are `DB::table('monitoring_cases')` insert and update, `monitoring_evaluations` `insertOrIgnore`, the audit writer, and `OutboxEvent::create` (non-guest only). The observer comment says it reads the model and never writes it. Hard-rule tests: `MonitoringEvaluatorTest` has a checksum and static-scan test, and `MonitoringGuestFlowIdenticalTest` runs flag off, on, a throwing rule and a failing pipeline. Confirmed. The outbox write is the one write outside the monitoring tables (issue 1).

(3) No protected files. `git diff --name-only e2a5da3 HEAD` filtered for EnsureUserIsAdmin, super-admin-review, docker-compose, guest, quote, pricing, provider, limit and pair matches only the three monitoring-owned files above. The files touched outside the monitoring domain are `bootstrap/providers.php` (one line), `config/fintech.php`, `config/outbox_schemas.php`, `routes/api.php` (admin monitoring routes only), `RolesAndPermissionsSeeder` and the OpenAPI/docs files. No blocking finding.

(4) Guard tests unchanged. The diff touches no file under `tests/Feature/Guest`, `Ledger`, `Investigation` or `Fintech` (0 files). Evidence: GuestWalletHardeningIsolationTest 4 passed, GuestFilesDoNotReferenceGovernanceTest 3, GuestNoRegistrationNoKycTest 4 passed and 1 skipped (pre-existing), the ledger guest regression and the investigation suite (81 passed). Evidence file: `monitoring-test-results.txt`. The full suite passed at 1451, 6 skipped, 0 failed (`monitoring-verify-tests.txt`). I did not re-run them.

(5) No universal KYC, registration, document upload or guest step. No frontend or guest controller files were added. Nothing in the diff produces a guest-visible message or field, and the build notes list monitoring-driven guest effects as "NOT implemented: requires owner approval".

(6) No compliance or certification claims. A search for compliant, certified, certification and "meets" in the three docs found only the architecture doc line 7, which disclaims any such claim.

(7) Placeholders only. `jurisdiction.policy` is `[]`, `sanctions.provider` is `'null'`, rule thresholds are null or marked PLACEHOLDER, and `retention_days` are null. `NullSanctionsScreening` returns not-screened and makes no network call. An unsupported driver config falls back to null and logs a warning. No country or sanctions list ships.

(8) PII-free. The migration comment and column denylist test (`MonitoringPrivacyTest`) cover this. The audit table has no `source_ip` column. Address and IP-bucket values are HMAC hashes, and the raw IP is used only as a transient query predicate. The residual risk is that reviewer `decision_reason` is free text and could contain personal data (documented, API cannot enforce it).

(9) Idempotency. `monitoring_evaluations` has a unique key on subject, rule, version and `window_key`, with `insertOrIgnore`. The case insert also uses `insertOrIgnore`. Self-edge status updates are no-ops (`MonitoringCaseService:66`). Tests: `MonitoringEvaluatorTest`, `MonitoringFoundationTest`.

(10) Audit trail. The migration creates `prev_hash` and `entry_hash` char(64) columns and BEFORE UPDATE, DELETE and TRUNCATE triggers (`trg_mae_no_update`, `trg_mae_no_delete`, `trg_mae_no_truncate`). Hash chaining uses a per-stream advisory lock. The known limit (a DBA can bypass with `session_replication_role = replica`) and the missing chain-verify command are disclosed.

(11) Migrations. Both migrations are guarded for pgsql, use IF NOT EXISTS and DROP TRIGGER IF EXISTS, and their `down()` refuses while rows exist (tested). `monitoring-migration-apply-rollback.txt` shows migrate, rollback of 2 steps, re-apply and "Nothing to migrate", all DONE. Pretend SQL and pre-status are recorded. A rollback after any audit row exists needs DBA action (disclosed).

(12) Investigation exclusion. Monitoring is not an investigation resource. `MonitoringInvestigationExclusionTest` asserts guest-subject records never appear in investigation lists, and the evaluations and cases carry `is_guest`. The outbox caveat is issue 1.

(13) Not committed. The range diff contains none of `EnsureUserIsAdmin.php`, `EnsureUserIsAdminTest.php`, `super-admin-review.md` or `docker-compose.yml`. `git status` shows `EnsureUserIsAdmin.php`, `docker-compose.yml`, `Order.php` and `phpunit.xml` as modified and uncommitted. The commit paths were explicit per the build notes.

(14) No Phase 2 code. There is no HoldService reference in the monitoring domain, and the readiness package explicitly states that HoldService is not connected to withdrawals and that Phase 2 is a proposal only.

(15) Readiness package accuracy. The test counts (57, 89+1, 44, 78, 205, 81, 16, 454, and full 1451/6/0 with 12335 assertions) match `monitoring-verify-tests.txt`. The flag table matches `config/fintech.php` defaults (monitoring keys, severity default high). `ae55132` is a valid commit and `git diff --name-status ae55132..HEAD` gives 253 at `484fa94`, so the number was correct when written (259 at HEAD, issue 3). It does not itemize two of the six skipped tests, which it says openly. Nothing appears invented.

## Rate and evaluation behavior worth knowing

Window bucketing (one evaluation per subject, rule, version and hour) means a rule crossing its threshold late in the same hour is recorded only in the next bucket. The build notes accept this for a shadow foundation. Rule failures are isolated, counted and logged by class name only.

## Test coverage

Covered: flag off (`Bus::fake`), guest flow identity, privacy, idempotency, transitions with self-edges, permissions, investigation exclusion, migration `down()` refusal. Not tested or not run in this evidence: the audit chain verifier (none exists), load impact of the observer on the order hot path, and frontend tests (nothing changed).

</details>

<details>
<summary>File map</summary>

Full diff: `git diff e2a5da3 HEAD`.

- `app/Domain/Monitoring/**`: evaluator, rules, case service, audit writer, hasher, null screening, observer and job.
- `app/Providers/MonitoringServiceProvider.php`, `bootstrap/providers.php`: wiring.
- `app/Http/Controllers/Admin/MonitoringController.php`, `routes/api.php`: admin API.
- `app/Console/Commands/Fintech/Monitoring*Command.php`: read-only report and self-check.
- `database/migrations/2027_03_01_00000{1,2}_*.php`: tables, triggers.
- `config/fintech.php`, `config/outbox_schemas.php`, `RolesAndPermissionsSeeder.php`: flags, outbox types, permissions.
- `tests/Feature/Monitoring/*`: 9 test files.
- `docs/fintech/**`, `.agents/tasks/fintech-m00/monitoring-*`: architecture, reports, OpenAPI, evidence.

</details>
