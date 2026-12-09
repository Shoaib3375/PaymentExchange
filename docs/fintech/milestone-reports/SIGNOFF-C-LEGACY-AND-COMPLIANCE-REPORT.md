# Sign-off C: legacy guest exchange sunset readiness, identity-document governance and compliance integrations

Branch `fintechEngineeringIntegration`, local only, nothing pushed. Base `f6846ac`. Commits: `2cc77f0` (parts 1 and 2), `f319608` (parts 3 and 4), plus the commit carrying this report, the readiness package revision and the pint whitespace fix.

**Plain statements**
- The legacy `POST guest/exchange` endpoint is NOT disabled. It still accepts requests and still collects identity documents.
- No identity document was opened, encrypted, moved or deleted. The tools exist and are off.
- The fail-closed screening pause is built but OFF, and it is not wired to any money-moving flow (it is checked only before a guest deposit address is provisioned, and only when the flag is on and `guest_order` is listed as required, which is empty by default).
- No compliance claim is made. No legal policy, vendor, threshold, sanctions list or retention period was chosen.
- Phase 2 is NOT approved and NOT started. No HoldService, reservation, settlement or release code was written.
- No flag was enabled in any `.env` file.

## 1. Parts 1 to 5 in brief

| Part | Content | Commit |
|---|---|---|
| 1 Legacy sunset readiness | `fintech:guest-legacy-exchange-readiness` (read-only gate, exits 1 until READY), optional retire-after-sunset switch (default off), default `Sunset` header date 2027-03-08 (owner-proposed), `wants_account` stays optional | `2cc77f0` |
| 2 Identity-document governance | `fintech:guest-documents-inventory` (counts only), `-encrypt`, `-purge` (dry run by default; a real run needs `--execute`, a `--confirm` token from the dry run of the same plan, and `tools_enabled=true`; the encryption and retention inputs are additionally required by the tools), append-only `guest_document_events` table, optional permission gate and access event on the two admin document endpoints, transparent decrypt for encrypted files | `2cc77f0` |
| 3 Compliance integrations | `ComplianceIntegrationRegistry`, null drivers for sanctions, fraud and geo, `fintech:compliance-integrations-status`, privacy and retention config (all null or protective defaults) | `f319608` |
| 4 Fail-closed gate | `ScreeningGate`, `OrderScreeningPause`, internal reason codes `SCREENING_UNAVAILABLE` and `SCREENING_HIT` mapped to the neutral provider-verification code for guests | `f319608` |
| 5 Readiness package | `PHASE2-READINESS-PACKAGE.md` revised in place (revision 2), section 9 holds all unresolved decisions | this commit |

## 2. Conflict resolution: "stop new document collection" versus "migrate before disabling"

The two owner instructions conflict: stopping new identity-document collection means disabling the legacy create endpoint, while the same decisions say not to disable it before consumers are migrated. Resolution: the machinery to stop collection is built (the retirement switches `GUEST_LEGACY_EXCHANGE_ENABLED` and `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET`, which return 410 with a pointer to `guest/orders`), but it is left in the current state, with the legacy endpoint ON. The owner flips it after `fintech:guest-legacy-exchange-readiness` reports READY. The in-repo frontend no longer uses the legacy endpoint (audit: 0 non-admin consumer files), but external consumers are unverified, so collection continues for any external caller until the owner decides.

## 3. Flags and defaults (all off or unchanged)

| Flag | Default | Effect |
|---|---|---|
| `GUEST_LEGACY_EXCHANGE_ENABLED` | true (unchanged) | legacy endpoint works |
| `GUEST_LEGACY_EXCHANGE_SUNSET_AT` | `2027-03-08T00:00:00Z` (was unset) | `Sunset` header on the deprecated endpoint only; no behavior change |
| `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET` | false | automatic 410 after the sunset date, off |
| `GUEST_LEGACY_EXCHANGE_READINESS_WINDOW_DAYS` | 30 | evidence window |
| `..._PRODUCTION_LOG_PATH`, `..._CONSUMER_NOTIFICATION_REF`, `..._WANTS_ACCOUNT_DECISION_REF` | empty | readiness inputs, unset |
| `GUEST_IDENTITY_DOCUMENTS_TOOLS_ENABLED` | false | `--execute` on encrypt and purge is refused |
| `GUEST_IDENTITY_DOCUMENTS_RETENTION_DAYS`, `_ENCRYPTION_KEY_ID`, `_ENCRYPTION_KEY` | unset | no retention, no key |
| `GUEST_IDENTITY_DOCUMENTS_RESTRICT_ACCESS` | false | permission gate on document viewing off (unchanged behavior) |
| `FINTECH_COMPLIANCE_FAIL_CLOSED_ENABLED` | false | gate inert; `required_products` is `[]` |
| `FINTECH_COMPLIANCE_IP_HASH_KEY` | unset | derived from `APP_KEY` when needed |
| `GUEST_MANUAL_REVIEW_ENABLED` (sign-off B) | false | unchanged |

The only changed default is the `Sunset` date (header only).

## 4. Commands and actual output (local dev DB and files; counts only, no PII)

Raw output: `.agents/tasks/fintech-m00/signoff-c-cmd-*.txt`.

**`fintech:guest-legacy-exchange-readiness`: NOT READY (exit 1).** Switches: enabled=true, retire_after_sunset=false, sunset 2027-03-08T00:00:00Z, effective behavior "ACTIVE: legacy create still collects identity documents".

| Item | Status | Detail |
|---|---|---|
| sunset_date | PASS | in the future, owner-proposed |
| usage_evidence | NEEDS_OWNER | 0 local log hits in 30 days, cache counter 0; no production log source, so production traffic cannot be verified |
| internal_consumers | PASS | audit doc present; 0 non-admin consumer files, 4 admin read-side references |
| external_consumer_notification | NEEDS_OWNER | no attestation |
| document_inventory | PASS | last report: files=6, rows=0, orphans=6 (this environment only) |
| retention_decision | NEEDS_OWNER | retention_days null |
| encryption_deletion_tooling | PASS | commands and events table exist; tools_enabled=false; key configured: no |
| wants_account_decision | NEEDS_OWNER | no owner decision recorded |

**`fintech:guest-documents-inventory` (exit 0).** The command is read-only on documents; it wrote a counts-only report file to `storage/app/reports`. Result: guest-kyc 3 files (55,352 bytes); guest-proofs 3 files (1,830,273 bytes); rows with a document 0; orphan files 6; rows referencing a missing file 0; ages `lt_30d` 0, `30_90d` 2, `90_365d` 4, `gt_365d` 0; "older than retention: retention undecided"; orphan ids printed as 12-character hashes. No file was opened.

**`fintech:compliance-integrations-status` (exit 1 by design while required integrations are on the null driver).** 8 readiness-required integrations on the null driver: sanctions_screening (null), aml_monitoring (monitoring_rules, 5 rules with null thresholds), fraud_detection (null), jurisdiction_restrictions (jurisdiction_policy, empty), geolocation (null), suspicious_activity_escalation (guest_manual_review+monitoring_cases), ip_geolocation_privacy (privacy_config), retention (retention_config). "fail-closed gate: disabled (default); required products: none".

## 5. Tests (executed in this run, strictly sequential, `payment-exchange-app`)

Raw output: `.agents/tasks/fintech-m00/signoff-c-runs/*.txt`.

| Run | Result |
|---|---|
| `--list-tests` for the four new groups | guest-legacy-sunset 16, guest-documents-governance 14, compliance-integrations 7, screening-gate 27 (counts match the executed runs) |
| `--group=guest-legacy-sunset` | 16 passed, 80 assertions (re-run after the pint fix: 16 passed, 80) |
| `--group=guest-documents-governance` | 14 passed, 82 |
| `--group=compliance-integrations` | 7 passed, 49 |
| `--group=screening-gate` | 27 passed, 126 |
| `--filter=GuestLegacyExchangeDeprecation` | 16 passed, 86 |
| `tests/Feature/GuestExchange` (guard tests) | 80 passed, 1 skipped, 595 |
| `--group=guest-exchange-regression` | 96 passed, 1 skipped, 810 (sign-off B: 96/1, 809) |
| `--group=guest-reconciliation` | 44 passed, 180 |
| `--group=guest-manual-review-ops` | 59 passed, 1020 |
| `--filter=Monitoring` | 57 passed, 1385 |
| `tests/Feature/Fintech/Reconciliation` | 170 passed, 668 |
| `tests/Feature/Governance` | 91 passed, 481 |
| **Full backend suite, once** | **1603 passed, 6 skipped, 0 failed, 13932 assertions, 1181 s** |

Versus the baseline 1539 passed, 6 skipped, 0 failed, 13594 assertions: +64 passed (equal to the 16+14+7+27 new tests), +338 assertions, same 6 skips, 0 failures. The working tree contained the uncommitted owner-held edits and untracked tests during every run.

The guard tests were not edited. The only existing test touched by sign-off C is `GuestLegacyExchangeDeprecationTest` (8 lines, for the new default Sunset header).

Pint: `pint --test` on the 29 new PHP files passes. The first run found one trailing-whitespace issue in `LegacyExchangeSunsetReadiness.php`; it was fixed with pint (whitespace only) and re-tested. PHPStan is not configured.

Docker incident: Docker Desktop stopped responding during the first verification pass. The monitoring, reconciliation, governance and full-suite runs from that pass were discarded and run again in full after the owner restarted Docker. No test-database reset was needed and no failure was seen, so none is attributed to a code defect or to the DB.

## 6. Migration and rollback evidence

New migration: `2027_05_01_000001_create_guest_document_events_table` (the only migration in sign-off C). Local dev DB, in this order: status (Ran [17]), `migrate:rollback --step=1` (succeeded, table empty), status (Pending), `migrate --pretend` (final SQL: `CREATE TABLE IF NOT EXISTS guest_document_events` with indexes `idx_gde_tool_event`, `idx_gde_subject`), `migrate` (applied), status (Ran [17]). Files: `signoff-c-migration-1-status-before.txt` through `signoff-c-migration-6-status-after.txt`. `down()` refuses while the table holds rows (tested, not exercised here) and is PostgreSQL-only. Earlier migrations are in `PHASE2-READINESS-PACKAGE.md` section 5.

## 7. Production files changed since `f6846ac` and why

Command: `git diff --name-only f6846ac HEAD`. Production files (everything outside `tests`, `docs`, `.agents`):
- New, not on any guest path: 5 commands (`GuestLegacyExchangeReadinessCommand`, `GuestDocumentsInventory/Encrypt/PurgeCommand`, `ComplianceIntegrationsStatusCommand`), `app/Domain/Compliance/*` (registry, fraud and geo interfaces and null drivers, `ScreeningGate`, `ScreeningDecision`, `OrderScreeningPause`), `ComplianceServiceProvider`, `app/Services/IdentityDocuments/*` (6 files), the `2027_05_01` migration.
- Modified: `config/fintech.php` (new keys only), `bootstrap/providers.php` (registers the provider), `DeprecateLegacyGuestExchange.php` (retire switch and Sunset date, legacy endpoint only), `KycController.php` and `FileServeController.php` (admin document access, gate default off), `OrderManualReviewService.php` and `OrderResource.php` (reason mapping inside the flag-gated manual-review block), `ProvisionDepositAddress.php` (5-line early return through `OrderScreeningPause`, inert by default).

Violation check: none of `GuestExchangeController`, `GuestOrderController`, `TatumWebhookController`, any provider adapter, quote, pricing or limit file, `CheckJurisdiction`, `HoldService` wiring, `Order.php`, `phpunit.xml`, `docker-compose.yml` or `EnsureUserIsAdmin.php` appears in the commits. No violation found. Judgment call for the owner: `ProvisionDepositAddress.php` and `OrderManualReviewService.php` are guest-adjacent. They were edited only for the owner-approved pause-instead-of-fail-open rule, and they are inert while the flags are off (guard and regression tests pass).

## 8. Security and privacy implications

- The documents already stored remain readable and unencrypted until the owner approves a retention period, a key and a run of the tools.
- The inventory command and its report contain counts and hashed ids only. Document access events store hashes, not names or contents.
- `guest_document_events` is append-only (trigger) and PII-free.
- The screening reasons never reach a guest: non-admin views show the neutral provider-verification code (no tipping off). Admins see the raw reason.
- IP and geolocation privacy: no raw IP stored, country precision, retention null. All are owner defaults to confirm.
- Risk: while the gate is off, nothing is screened.

## 9. Explicitly NOT implemented

No legal policy, no sanctions provider or list, no fraud or geo vendor, no match or AML threshold, no jurisdiction rule, no retention period, no SAR filing code, no enforcement enabled, no document encrypted, deleted or moved, no key generated, no gate wired to withdrawals, quotes or payouts, no retirement of the legacy endpoint, no `wants_account` replacement.

## 10. Remaining risks and owner/legal decisions

Ranked risks are in `PHASE2-READINESS-PACKAGE.md` section 6. The full list of unresolved owner and legal decisions (money flow, guest, legacy, compliance and legal, admin authorization, technical) and the sign-off table are in sections 8 and 9 of that file. Decisions specific to this sign-off: confirm the sunset date; who flips the retirement switch; external consumer notification; retention, key custody and permission to run encrypt and purge; the `wants_account` replacement; provider selection, lists, thresholds, jurisdiction rules, retention periods, SAR procedure; fail-closed activation and scope; IP and geo privacy basis.

## 11. Roadmap pointer

`docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` carries a status note for this sign-off. Phase 2 stays NOT APPROVED and NOT STARTED.
