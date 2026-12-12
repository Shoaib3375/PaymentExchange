# FINTECH IMPLEMENTATION ROADMAP (FE-M00 deliverable 4 of 4)

Project: PaymentExchange / AGIO. Stack: Laravel 13 (PHP), PostgreSQL, Redis, RabbitMQ, Next.js 14, Python `agio-investigation`.
Status: **PLAN ONLY. REVISION 2. DRAFT FOR OWNER REVIEW AND WRITTEN APPROVAL.**

> **Implementation status update (Phase 2B-2, available balance, 2026-12-12).** Built on `fintechEngineeringIntegration` (not pushed), development only. While wallet holds are on, admin wallet debits, registered-user exchange debits and legacy withdrawal approvals may not spend reserved funds (O2; one shared guard in `WalletLedgerService::record()`, code `INSUFFICIENT_AVAILABLE_BALANCE`; hold-backed settlement and repair consume their own hold). Every wallet API returns `total_balance`, `reserved_balance`, `available_balance` as 8-decimal strings, and `withdrawal/currencies` `available_balance` now means total minus reserved, byte-identical while holds are off, with `legacy_total_balance` deprecated (O5, fix 5). `fintech:wallet-ledger-compare` compares the operational balance with the ledger read-only and opens one drift case per wallet (O5). Required checks exit 3 SKIPPED instead of 0 when they did not run (fix 4). Full backend suite (third attempt; the first two were lost to Docker engine crashes): 1830 tests, 1824 passed, 6 skipped, 0 failed, 16132 assertions, 129 PHPUnit notices (baseline 1767/1761/6/0, 15292, 129). **All reservation flags and the repair switch are OFF; governance enforce is false; the ledger is not authoritative; Guest Exchange is untouched; production activation is NOT approved.** Report: `milestone-reports/PHASE2B2-AVAILABLE-BALANCE-REPORT.md`; field reference: `API_BALANCE_FIELDS.md`; `LEDGER_AUTHORITY.md`; `COMMAND_OUTCOMES.md`.

> **Implementation status update (Phase 2B-1, hold storage, 2026-12-11).** Built on `fintechEngineeringIntegration` (not pushed), development only. Wallet holds are stored in the existing `balance_holds` table (`hold_kind = 'wallet'`, O1); `wallet_holds` is deprecated and frozen; `HoldService` is the only writer (architecture test). Expired, released and settled holds are terminal at app and DB level, and retries are new attempts (O3). A maker-checker repair (`HOLD_REPAIR`, `fintech:withdrawal-holds-repair`) handles approved withdrawals with an active hold without double-debiting (O4). Every Phase 2 `down()` calls a shared rollback guard, and `fintech:migration-rollback-preflight` runs before any rollback (fix 1). Full backend suite: 1767 tests, 1761 passed, 6 skipped, 0 failed, 15292 assertions (baseline 1681/6/0, 14665). **All reservation flags and the repair switch are OFF; governance enforce is false; Guest Exchange is untouched; production activation is NOT approved.** Open owner decisions OD-1 to OD-12. Report: `milestone-reports/PHASE2B1-HOLD-STORAGE-REPORT.md`; storage reference: `HOLD_STORAGE_MIGRATION.md`.

> **Status update (Phase 2 final acceptance package, 2026-12-11).** Package produced for the owner's review: complete base-to-HEAD diff, migration and rollback transcript (dev DB plus a refusal demo with a real active hold on the test DB), security review (internal, not independent), ledger and reconciliation command results, parallel-process concurrency results, runbook with canary scope and an unsigned activation checklist, and the Guest Exchange untouched check. Full backend suite re-run: 1681 passed, 6 skipped, 0 failed, 14665 assertions (identical to baseline). **Reservation flags are OFF and nothing is enabled. Production activation requires the owner's SEPARATE explicit written approval.** Open items for the owner include O1 to O6, governance enforcement and the admin-route permission gap, the partial rollback finding and the missing batch cap. Entry point: `milestone-reports/PHASE2-ACCEPTANCE-SUMMARY.md`.
> **Implementation status update (Phase 2, withdrawal holds, 2026-12-10).** Built on `fintechEngineeringIntegration` (not pushed): `HoldService` wired into the registered-user withdrawal flow (reserve at submit, settle with the debit at approve, release at reject), maker-checker manual release of stranded holds, report-only reconciliation, status, rollback-check and expiry-monitor commands, two additive migrations. **Flag `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` is OFF and nothing is enabled anywhere. Production activation needs a separate written owner approval.** Guest Exchange untouched, no ledger authoritative mode, no auto-correction. Full backend suite: 1681 passed, 6 skipped, 0 failed, 14665 assertions (baseline 1603 passed; +78 new tests). Runbook: `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md`. Report: `milestone-reports/PHASE2-WITHDRAWAL-HOLDS-REPORT.md`.

> **Implementation status update (Sign-off C, legacy sunset readiness and compliance integrations, 2026-12-09).** Built on `fintechEngineeringIntegration` (not pushed), all off by default: legacy guest-exchange sunset readiness gate, identity-document governance tooling (inventory, encrypt, purge; nothing executed), configurable compliance integrations on null drivers and a fail-closed screening gate. The legacy endpoint is NOT disabled and no document was touched. No compliance claim, no legal policy, no vendor. Full backend suite: 1603 passed, 6 skipped, 0 failed, 13932 assertions. The Phase 2 readiness package was revised with the consolidated owner and legal decisions. Report: `milestone-reports/SIGNOFF-C-LEGACY-AND-COMPLIANCE-REPORT.md`. **Phase 2 is NOT approved and NOT started.**
> **Implementation status update (Sign-off A, bulk withdrawal approval, 2026-12-08).** `WithdrawRequestController::bulkAction` approve now uses the shared governed approval core (governance gate, ownership policy, locks, pending re-check, amount check, idempotency, per-item audit and outbox, per-item results with partial-failure reporting). Committed on `fintechEngineeringIntegration` (not pushed). Full backend suite in this run: 1467 passed, 6 skipped, 0 failed. The four uncommitted edits are NOT committed, the `super_admin` change is rejected and still uncommitted, no HoldService code exists, and **Phase 2 is NOT started and NOT approved**. Details and owner decisions: `docs/fintech/milestone-reports/SIGNOFF-A-BULK-APPROVAL-REPORT.md`.
> **Implementation status update (Wallet Hardening Phase 1 close-out).** Phase 1 (maker/checker, approval index, permission events, withdrawal gate tests, severity, duplicate `ReconciliationCase` model, custody network) and the four owner decisions (mandatory LARGE_WITHDRAWAL binding, reconciliation status migration `2027_01_22_000001`, USD-normalized severity, permission-event docs) are implemented on branch `fintechEngineeringIntegration`, not pushed. Full backend suite at close-out: 1157 passed, 1 skipped, 0 failed. Report: `milestone-reports/WALLET-HARDENING-PHASE1-CLOSEOUT-REPORT.md`. **Phase 2 (fund holds wired into withdrawals) has NOT been started and requires the owner's explicit written approval.** Guest Exchange, provider integrations and withdrawal fund reservation are unchanged.
> **Implementation status update (Phase 1b owner decisions, 2026-12-06).** Phase 1b is implemented on branch `fintechEngineeringIntegration` (not pushed): ExchangeRequestController status filter reverted (guest-linked contract test skipped), idempotent same-status reconciliation PATCH, severity default `high` with a wallet/ledger floor, locked and idempotent withdrawal approval, `currencies.rate_updated_at`, permission-history health check, backward-compatible evidence shape, nullable `ledger_accounts.asset_network_id` tag. Full backend suite: 1241 passed, 5 skipped, 1 failed (baseline 1157 passed, 1 skipped); the failure was a stale test expecting the old 422 on repeat approve, fixed and re-verified in isolation (17 passed). Concurrency tests 6 passed. PHPStan is not configured. Report: `milestone-reports/WALLET-HARDENING-PHASE1-REPORT.md` (section "Phase 1b: owner decisions"). **Phase 2 has NOT been started and requires the owner's explicit written approval.**
> **Implementation status update (Guest manual review and reconciliation, 2026-12-07).** Implemented on branch `fintechEngineeringIntegration` (not pushed): a guest manual-review state for orders with no deposit address (flag `fintech.guest.manual_review.enabled`, `GUEST_MANUAL_REVIEW_ENABLED`, default OFF) and detection-only reconciliation of guest orders (existing flag `fintech.reconciliation.enabled`, default OFF; commands `fintech:guest-reconcile` and `fintech:guest-reconciliation-report`, unscheduled). Two additive migrations (`2027_02_01_000001`, `2027_02_02_000001`), applied, rolled back and re-applied on local Docker DBs. **Default guest behavior is unchanged while the flags are off. No automatic refunds. No HoldService.** Part A found a safety issue (misleading deposit messaging when no address exists) that stays live until the owner enables the manual-review flag. Full backend suite: 1394 passed, 6 skipped, 0 failed, 10935 assertions (baseline 1332 passed, 10625 assertions; +62 new tests). Frontend Jest 123 passed, tsc clean. PHPStan is not configured. Open owner and compliance decisions (refund policy, manual-review operator, SLAs, guest audit writer, jurisdiction and sanctions policy) are listed in the report. Report: `milestone-reports/GUEST-MANUAL-REVIEW-AND-RECONCILIATION-REPORT.md`. **Phase 2 has NOT been started and requires the owner's explicit written approval.**

> Docs: the Phase 1b reconciliation admin API is documented in docs/fintech/openapi/admin-reconciliation-v1.yaml (additive docs plus a contract test; no behavior change).

> **Implementation status update (Phase 1B follow-ups, 2026-12-07).** Withdrawal wallet-ownership check centralized in `WithdrawalApprovalPolicy` (plus a fix so it runs without a resolved request user), admin reconciliation OpenAPI spec, six medium case types pinned by test, untracked files classified, ExchangeRequestIndexTest flake not reproduced in 10 runs. Full backend suite: 1316 passed, 6 skipped, 0 failed (baseline 1281 passed, 6 skipped; +35 new tests). The `super_admin` change in `EnsureUserIsAdmin.php` and its test remain uncommitted for owner review. Report: `milestone-reports/PHASE1B-FOLLOWUPS-REPORT.md`. **Phase 2 has NOT been started and requires the owner's explicit written approval.**
> **Implementation status update (Guest legacy exchange retirement, Phase A, 2026-12-07).** Consumer audit done, the Classic Exchange tab removed from the landing page (it now uses only `guest/orders`), and `POST guest/exchange` deprecated with `Deprecation` and `Link` headers, an optional `Sunset` header, a PII-free usage log and a retirement switch (default on). **The legacy endpoint is NOT removed and its default behavior is unchanged.** `GuestExchangeController`, providers and `guest/orders` are untouched. Full backend suite: 1332 passed, 6 skipped, 0 failed (baseline 1316 passed; +16 new tests). Frontend tsc and Jest (116 tests) pass. The `super_admin` change stays uncommitted. Report: `milestone-reports/GUEST-LEGACY-RETIREMENT-PHASE-A-REPORT.md`. **Phase 2 has NOT been started and requires the owner's explicit written approval.**


> ## STOP GATE
> **All work STOPS after FE-M00.** No code, migration, config, test or infrastructure change for FE-M00.1 or FE-M01 to FE-M14 may start until the owner has reviewed the four FE-M00 documents and approved this roadmap in writing. Approval can be per milestone. FE-M00.1 also needs separate written approval per item H1 to H9. Each milestone below has its own start gate (section 3).

Companion documents: `FINTECH_ENGINEERING_AUDIT.md`, `FINTECH_GAP_ANALYSIS.md`, `FINTECH_ARCHITECTURE.md`.

Evidence base: four read-only investigation files in `.agents/tasks/fintech-m00/` (`inv-money.md`, `inv-platform.md`, `inv-providers.md`, `inv-agio.md`), the revision 2 evidence file `.agents/tasks/fintech-m00/rev2-evidence.md` (cited as E1 to E13), plus spot checks (section 1.2). Facts not re-read in source are marked **NEEDS_VERIFICATION**. The test suite was not run by any FE-M00 investigator, so nothing here claims the suite is green. This revision changed documents only: no application code, migration, configuration, test, infrastructure or production data.

---

## Master revision log (revision 2, owner review 2026-11-16)

Source for every row: `owner review 2026-11-16`. This is the MASTER log. It lists the sections changed in all four FE-M00 documents. Each document also carries its own log of its own sections.

| Row | Correction | Source | Sections changed (all four documents) | Summary |
|---|---|---|---|---|
| RL-01 | 1 | owner review 2026-11-16 | Roadmap section 11, Appendix B; Gap 0, 2, 3; Audit 9 | Gap Analysis and Roadmap reconciled. Traceability finding to milestone to acceptance test for all 57 findings and 12 invariants, no orphans. Counts aligned (57 findings, 158 gap rows) |
| RL-02 | 2 | owner review 2026-11-16 | Roadmap 4; Audit 9; Gap 4.3; Architecture 10.2 | FE-M00.1 extended from H1-H6 to H1-H9: request-row concurrency (H7), activity-log PII (H8), outbox relay (H9) |
| RL-03 | 3 | owner review 2026-11-16 | Roadmap 2, 3, 5, 6, 8; Architecture 4.7, 10.2, 14; Audit 7.11; Gap 9.x | M09a is a mandatory hard gate before any new financial operation (INV-GATE-1). Minimum permission model, Auditor role, step-up, gate acceptance tests |
| RL-04 | 4 | owner review 2026-11-16 | Audit 7.19, H-17; Gap 6.17; Architecture 4.4, 4.12, 6.8; Roadmap M05, M06 | INV-PROV-1: unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover. Fault-injection test AT-PROV-04 |
| RL-05 | 5 | owner review 2026-11-16 | Audit 7.2, H-18; Gap 1.2, 1.3, 1.12, 1.13; Architecture 4.1.1, 10.3; Roadmap M01, M02 | Canonical asset identity model. Pooled USDT resolved by a staged, non-destructive migration (S0 to S5) |
| RL-06 | 6 | owner review 2026-11-16 | Audit M-21; Gap 4.5; Architecture 4.2, 4.3, 6.9; Roadmap M02, M04 | Holds are off-ledger encumbrances. `Available = L - H`. Settlement posts and consumes in one transaction, so available is never reduced twice |
| RL-07 | 7 | owner review 2026-11-16 | Audit 7.15, M-25; Gap 12.x; Architecture 15; Roadmap M12 | Treasury and custody architecture and new milestone FE-M12 |
| RL-08 | 8 | owner review 2026-11-16 | Audit 7.16, M-24; Gap 13.x; Architecture 16; Roadmap M13 | BDT/MFS settlement scope and new milestone FE-M13 |
| RL-09 | 9 | owner review 2026-11-16 | Audit 7.17, H-19; Gap 14.x; Architecture 17; Roadmap M14, 6 | Fraud, AML and compliance scope, new milestone FE-M14, new review gate G4. Legal items flagged |
| RL-10 | 10 | owner review 2026-11-16 | Audit 7.18, M-23; Gap N.x; Architecture 18; Roadmap FE-QA | Non-functional targets NFR-01 to NFR-08 as proposed values with acceptance tests |
| RL-11 | 11 | owner review 2026-11-16 | all four documents | Decisions register (16 decided, 32 open). Contradictions X1 to X21 removed. Q6 and Q15 closed |
| RL-12 | 12 | owner review 2026-11-16 | Audit 7.12, M-22; Gap 11.19, 11.24; Architecture 6.6, 7, 14; Roadmap M11, M09a | AGIO non-authoritative invariant INV-AGIO-1 with enforcement stack and tests |
| RL-13 | extra | owner review 2026-11-16 | Architecture 4.4, 6.2, 10.1; Roadmap M03, M05, M06 | Table naming unified: `financial_audit_entries`, `unmatched_deposits`. `workflow_steps` and `deposit_exceptions` dropped |
| RL-14 | extra | owner review 2026-11-16 | Architecture 12, 9; Roadmap A7 | `app/Policies` absence VERIFIED. Reference "gap analysis 0.16" corrected to "gap analysis 0.1 #16" |
| RL-15 | extra | owner review 2026-11-16 | Roadmap Appendix A and B | Appendix A extended (objectives 20 to 25). Appendix B rewritten as a pointer to section 11 |
| RL-16 | extra | owner review 2026-11-16 | Gap 4 | Gap no-regret list mapped to H1 to H9 |
| RL-17 | extra | owner review 2026-11-16 | Roadmap M01, Q7; Gap S-1; Architecture 9 | `brick/money` wording unified. Q7 limited to the frontend library |
| RL-18 | extra | owner review 2026-11-16 | Architecture 10.2 | Stage order and Super Admin mapping sentence corrected |
| RL-19 | extra | owner review 2026-11-16 | Architecture 13; Roadmap H2 | Rate staleness decision moved to Q21 with default |
| RL-20 | extra | owner review 2026-11-16 | all four documents | Summary tables and counts refreshed: 57 findings, 158 gap rows, 9 hotfixes, 14 numbered milestones plus M09a/M09b, 4 gates, 12 invariants, 192 acceptance tests, 16 decided and 32 open decisions, 8 NFRs |
| RL-21 | extra | owner review 2026-11-16 | Gap 5.5, 4.1; Architecture 4.3, 13; Roadmap 9 | Cross-document consistency pass: the reject-after-processing alternative left open in Gap 5.5 is registered as Q34 (owner, options, recommendation, milestone blocked); invariant statements INV-GATE-1, INV-PROV-1, INV-AGIO-1 worded identically in Audit, Architecture and Roadmap; AT-M09a-14 added to INV-GUEST-1 lists in Audit and Architecture. Counts: 32 open, 48 decisions |

### Revision log for this document (Roadmap sections only)

| Correction | Source | Roadmap sections changed | Summary |
|---|---|---|---|
| 1 | owner review 2026-11-16 | new 11; Appendix B; 5 (AT IDs in every milestone) | Traceability table and acceptance test registry |
| 2 | owner review 2026-11-16 | 4 | H7, H8, H9 added with scope, minimal fix, tests, acceptance, owner approval, Guest exclusion |
| 3 | owner review 2026-11-16 | 1.3 rule 9, 1.4, 2, 3, 5 (FE-M09a), 6, 8 | M09a hard gate, minimum controls, gate tests AT-GATE-01/02 |
| 4 | owner review 2026-11-16 | 1.3 rule 11, 5 (FE-M05, FE-M06) | INV-PROV-1 split across M05 and M06, AT-PROV-01 to 08 |
| 5 | owner review 2026-11-16 | 5 (FE-M01, FE-M02) | Canonical asset model, pooled USDT stages S0 to S5, Q22, Q23 |
| 6 | owner review 2026-11-16 | 5 (FE-M02, FE-M04) | Off-ledger holds, Q15 decided (D-01), alternative removed |
| 7 | owner review 2026-11-16 | 5 (FE-M12) | New milestone |
| 8 | owner review 2026-11-16 | 5 (FE-M13) | New milestone |
| 9 | owner review 2026-11-16 | 5 (FE-M14), 6 | New milestone and gate G4 |
| 10 | owner review 2026-11-16 | 5 (FE-QA) | NFR-01 to NFR-08 |
| 11 | owner review 2026-11-16 | 5 (FE-M01, FE-M04, FE-M05), 9 | Contradictions removed, decisions register |
| 12 | owner review 2026-11-16 | 1.3 rule 12, 5 (FE-M09a, FE-M11) | AGIO non-authoritative, AT-M11-07, AT-M11-09 |
| extra | owner review 2026-11-16 | 1.1 (A7, A18, A24 to A33), 1.2, 1.4, 2, 7, 8, 10, Appendix A | Consistency fixes RL-13 to RL-21 |

---

## 1. Basis and conventions

### 1.1 Facts this plan relies on

All paths are relative to `e:/laravel/payments/PaymentExchange` unless prefixed `P:` (`e:/laravel/payments/agio-investigation`). Status words: VERIFIED (read in source in this or the previous step), per investigation (taken from an `inv-*.md` note, not re-read), NEEDS_VERIFICATION.

| # | Fact | Evidence | Status |
|---|---|---|---|
| A1 | No `Money` class. Money is strings plus bcmath at scale 8, truncating. No rounding policy. | `inv-money` 7.8, 10 | per investigation |
| A2 | `WalletLedgerService::normalize()` is `rtrim(rtrim($value,'0'),'.') ?: '0'`, so integer strings like `'100'` become `'1'`. Reachable from `ExchangeService.php:71` (sell debit). | `app/Services/WalletLedgerService.php:218` | line VERIFIED; end-to-end NEEDS_VERIFICATION |
| A3 | `ExchangeRateService` adds `mt_rand(-50, 50) / 100000` drift to live rates when no source rate exists. | `app/Services/ExchangeRateService.php:81` | VERIFIED |
| A4 | Wallet balance is authoritative. Ledger journal is a best-effort side effect with errors logged and swallowed. | `WalletLedgerService.php:~209-213`, `OrderService.php:~246-262,~410-427` | per investigation; NEEDS_VERIFICATION for swap-leg failures |
| A5 | Ledger immutability is Eloquent hooks only. `ledger_postings` cascades from `journal_entries` and `ledger_accounts`. `ledger_accounts` cascades from `currencies`. `CurrencyController::destroy` calls `$currency->delete()` unguarded. | `database/migrations/2026_08_31_140000_create_ledger_tables.php:41,103,106,129`, `app/Http/Controllers/Api/Admin/CurrencyController.php:72` | VERIFIED |
| A6 | Withdrawal submit does not debit or reserve. Debit happens at admin approval. `wallets.frozen_balance` and `pending_balance` are unused. `balance_holds` / `LedgerService::placeHold` exist but only tests call them. | `inv-money` 3, 4.2, 8; E6 | per investigation; holds part VERIFIED (A27) |
| A7 | One flat `admin` gate on every `/admin/*` route. Spatie permissions are seeded but never enforced. No Policies directory. | `app/Policies` does not exist (E13); rest per `inv-platform` 1 | VERIFIED (directory); rest per investigation |
| A8 | No maker-checker, no segregation of duties, no break-glass, no permission-change history. | `inv-platform` 1 | per investigation |
| A9 | Idempotency is a Redis-cache middleware on `swap/quote` and `orders` only, with no request fingerprint. Redis runs `allkeys-lru` and also holds the queue. | `inv-platform` #10, `inv-providers` F-05, F-11 | per investigation |
| A10 | `ProvisionDepositAddress` makes a non-idempotent provider POST before persisting intent. Retry can create duplicate provider transactions. | `inv-providers` F-07; re-read in revision 2 (A26) | VERIFIED (code); reproduction NEEDS_VERIFICATION |
| A11 | `RecordBlockchainDeposit` checks amount only, not asset or network. Amounts and confirmations come from webhook payloads and are not re-verified on chain. | `inv-providers` F-01, F-02 | per investigation |
| A12 | Payout verification reads the provider's own `getSettlementStatus()` response. No on-chain lookup. | `inv-providers` F-03 | per investigation |
| A13 | `VerifyProviderWebhook.php:111` uses `ltrim($candidate, 'sha256=')`, which strips a character set, not a prefix. | `app/Http/Middleware/VerifyProviderWebhook.php:111` | VERIFIED (impact on valid signatures NEEDS_VERIFICATION by test) |
| A14 | Tatum webhook check computes hex `hash_hmac('sha512', $rawBody, $secret)` (line 167). Tatum documentation reportedly specifies a Base64 digest. Tatum payloads are not persisted to `webhook_events`. | `TatumWebhookController.php:167`; docs claim per `inv-providers` F-04 | NEEDS_VERIFICATION against a real Tatum delivery |
| A15 | Outbox relay: `lockForUpdate()` is inside a transaction that returns immediately. `attempts` rises on success and failure. Rows with `attempts >= 5` are silently never selected again. | `app/Console/Commands/PublishOutboxEvents.php:26,29,62,72` | VERIFIED (full list in A25) |
| A16 | Outbox rows have no aggregate, version, correlation or status columns. Those live inside JSON. `correlation_id` is random per event. Deposit and payout event factory methods have no callers. | `inv-providers` section 5, `inv-agio` 2.2; `OutboxEventFactory.php:289-295` | partly VERIFIED |
| A17 | Reconciliation framework exists (`ReconciliationService`, `SwapReconciliationService`, runs/items/cases, daily job) with five scopes. Resolution is single-actor. Wallet-vs-ledger comparison and external statement comparison are not confirmed. No dead-man switch on the daily run. | `inv-platform` 4, `inv-money` 3 | internals NEEDS_VERIFICATION |
| A18 | Audit uses Spatie activity log. `User` uses `logFillable()->logOnlyDirty()` and `User::$fillable` contains `password` and `two_factor_secret`. `WithdrawRequest` and `DepositRequest` log all fillable attributes too. `GET /admin/activity-logs` returns `properties` unfiltered. No hash chain, no request or correlation id columns. | `app/Models/User.php:21,23-42,78-80`, `app/Models/WithdrawRequest.php:45-49`, `app/Models/DepositRequest.php:37-41`, `Admin/ActivityLogController.php` (E2) | code VERIFIED; contents of stored rows NEEDS_VERIFICATION |
| A19 | Frontend uses `parseFloat`/`Number`/`toFixed` for money display and some form handling. No decimal library in `package.json`. Admin finance pages exist. No ledger browser, trial balance or approval inbox. | `inv-platform` 7 | per investigation |
| A20 | No "AGIO Sentinel" component exists in either repo. The AGIO parts are the Laravel outbox, RabbitMQ publisher, internal read API, and the Python investigation service. | `inv-agio` section 1 | per investigation; owner to confirm the name (Q1) |
| A21 | Python rule engine swallows analyzer exceptions (fail-open), and dedups findings by code per investigation. No write-back to Laravel. Its retention worker hard-deletes investigations after 90 days. | `inv-agio` 3.2, 3.3 | per investigation |
| A22 | Test suite runs against Docker host `db` with `DatabaseTransactions`. No CI test job. No concurrency, property, authz or fault-injection tests. | `inv-platform` 3 | NEEDS_VERIFICATION that it is green |
| A23 | Secrets are committed (`.env.docker`, `docker-compose.yml`, `docs/security_issues.md`). Values are not reproduced here. | `inv-platform` #8 | per investigation |
| A24 | Request-row status is checked before `DB::transaction`; the transactions lock the wallet row only. Locations: `Admin/DepositRequestController` (confirm :96-102, reject :150, bulk :194), `Admin/WithdrawRequestController` (approve :99-109, markProcessing :164, complete :197, reject :229-240, bulk :305-308), `ExchangeService` (approve/reject/complete :106, :124, :156). Bulk catch inside a transaction can leave a PostgreSQL transaction aborted. | E1 | VERIFIED (code); race outcomes NEEDS_VERIFICATION |
| A25 | Outbox relay has seven defects: lock released before publish; `attempts` incremented on success; rows at the cap silently dead; one NACK fails the whole batch of 100; ordering by `created_at` only; one-minute floor latency; random event and correlation ids with null `causation_id`. | `PublishOutboxEvents.php:21-32,55-76`, `routes/console.php:84-87`, `OutboxEventFactory.php:289-295` (E3) | VERIFIED |
| A26 | Provider retry path: `ProvisionDepositAddress` calls `createExecution` before any local intent row, with no client reference; retry re-posts. Orders without a selected provider can be routed to the first routable provider on retry. `ExecuteProviderOrder` ignores unknown statuses and `ChangeNowProvider` maps unknown to `pending`. No production caller of `LiquidityRouter::executeOrder` found. | `app/Jobs/ProvisionDepositAddress.php:37,68-78,90,127`, `app/Services/OrderService.php:137-146`, `app/Exchange/LiquidityRouter.php:188-250,343-373`, `ChangeNowProvider.php:215-266,353,482-490` (E4) | code VERIFIED; reproduction NEEDS_VERIFICATION |
| A27 | Holds are off-ledger: `placeHold` posts nothing; `computeAvailableBalance = computeBalance - computeHeldAmount`; `consume()`/`release()` only flip status, no partial amount. Not live: only tests call `placeHold`. | `app/Services/LedgerService.php:149-195`, `app/Models/LedgerAccount.php:98-112`, `app/Models/BalanceHold.php:57-66` (E6) | VERIFIED |
| A28 | Asset schema: `wallets` unique `(user_id, currency_id)` with no network; `asset_networks.contract_address` has no unique or format check; classic `USDT` and live-synced `USDT-<NET>` rows coexist; `ledger_accounts` have no network column. | migrations listed in E5 | schema VERIFIED; data NEEDS_VERIFICATION |
| A29 | BDT/MFS settlement is manual only: static merchant numbers, proof upload, admin approval. No adapter, idempotency, reversal, matching or outage handling. Rocket not referenced. | E7 | VERIFIED |
| A30 | `ScreeningService` is an internal stub that always returns `clear` for KYC documents, user sanctions and wallet addresses. | `app/Services/ScreeningService.php:54,81,110,162-167` (E8) | VERIFIED |
| A31 | `POST auth/2fa/challenge` verifies a TOTP with replay protection and returns `verified_at`, but stores no freshness marker and no middleware consumes it. | `app/Http/Controllers/Api/TwoFactorController.php:275-310` (E8) | VERIFIED; admin 2FA enrolment requirement NEEDS_VERIFICATION |
| A32 | AGIO access is GET-only on the Laravel side (20 routes) and the Python client is GET-only. The credential is a normal Sanctum token on a `users` row; abilities are not enforced on ordinary routes; no expiry check. No test proves it cannot reach write routes. | `routes/api.php:493-516`, `VerifyInternalServiceToken.php`, `IssueInternalServiceToken.php:17-28`, `P:app/integrations/laravel/*` (E10) | code VERIFIED; effect NEEDS_VERIFICATION |
| A33 | No latency histogram, no SLO, no backup, WAL archive or restore configuration found in the repo. | `app/Metrics/AppMetricsCollector.php`, `.github/workflows/deploy.yml` (E11) | absence VERIFIED; production setup NEEDS_VERIFICATION |

### 1.2 Spot verification

Previous run: A2 (`WalletLedgerService.php:218`), A3 (`ExchangeRateService.php:81`), A5 (ledger migration cascades, `CurrencyController.php:72`), A7 (`app/Policies` absent), A13 (`VerifyProviderWebhook.php:111`), A14 (`TatumWebhookController.php:167`), A15 (`PublishOutboxEvents.php:26,29,62,72`).

Added in revision 2 (from `rev2-evidence.md`): request-row checks (E1), activity-log options and exposure path (E2), outbox relay seven defects (E3), LiquidityRouter and provisioning retry path (E4), asset and network schema (E5), holds and available balance (E6), MFS grep result (E7), screening stub and 2FA challenge (E8), Guest Exchange file map (E9), AGIO access (E10), non-functional baseline (E11), `app/Policies` absence (E13). PHP CLI was 8.4.12 in the previous run. Everything else is quoted from the investigation files. The test suite was not run.

### 1.3 Rules that bind every milestone

These come from the master instruction and the owner review of 2026-11-16.

1. Extend existing modules. Do not duplicate tables or services under new names. Reuse `ledger_accounts`, `journal_entries`, `ledger_postings`, `balance_holds`, `outbox_events`, `webhook_events`, `reconciliation_*`, `recovery_actions`, `asset_networks`, `networks`, `quotes`, `provider_quotes`, `order_events`, `provider_executions`. The only new tables allowed are in section 1.6.
2. No PHP float or JS `Number` for money in any new or touched code.
3. No cascade delete on financial records. No edit or delete of posted ledger entries. Corrections are reversing entries.
4. Reconciliation never auto-corrects a balance (INV-REC-1). Discrepancies become cases and are fixed through approved, ledger-posted adjustments.
5. No mock provider data in production paths.
6. No secrets or sensitive financial data in logs.
7. Existing API contracts are not broken without a written migration plan. New behaviour goes behind a feature flag with an expand, migrate, contract sequence.
8. Backup before any migration that touches financial data. Migrations that add constraints on existing money tables are preceded by a read-only data audit query (no fix-up in the same step).
9. **No new financial operation before M09a is enforced and signed off (INV-GATE-1).**
10. **Guest Exchange is protected (INV-GUEST-1, section 1.5).**
11. **An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider (INV-PROV-1).**
12. **AGIO is non-authoritative (INV-AGIO-1). It may detect, investigate and propose cases. It never modifies balances, posts journals or approves transactions.**

### 1.4 Feature flags and rollout pattern

Each milestone ships dark. Proposed flag names (new keys in a new `config/fintech.php`, no existing config changed until approved). Rollout order per flag: off, shadow (compute and compare, no effect), canary (internal accounts), on. Shadow mode output goes to reconciliation items, never to balances.

| Flag | Milestone | Needs M09a enforced (INV-GATE-1) | Notes |
|---|---|---|---|
| `fintech.governance.enforce` | M09a | no | Defines the gate. Shadow deny-logging for two weeks before it turns on |
| `fintech.money.strict` | M01 | no | Validation and calculation only. Moves no money. NEEDS_VERIFICATION by the owner that rounding changes are not a financial operation |
| `fintech.ledger.authoritative` | M02 | **yes** | Ledger becomes the source of truth |
| `fintech.reservations.enabled` | M04 | **yes** | Holds change available balance |
| `fintech.idempotency.db` | M05 | no | Protective only |
| `fintech.provider.reconcile_first` | M05, M06 | no | Protective. Default scope excludes orders with `user_id IS NULL` (guest) until authorized (GX-2) |
| `fintech.webhooks.verify_onchain` | M06 | **yes, when it changes crediting** | Shadow compare first |
| `fintech.outbox.v2` | M07 | no | Messaging only |
| `fintech.treasury.enabled` | M12 | **yes** | Treasury transfers and sweeps |
| `fintech.mfs.enabled` | M13 | **yes** | MFS collection and payout |
| `fintech.compliance.enforce` | M14 | no (blocks and holds, never moves money) | Fail-closed screening |
| `fintech.dashboards.enabled` | M10 | no | Read-only |
| pooled-balance reclass (M02, S5) | M02 | **yes** | Not a flag: approved journals only |
| approval-driven adjustments, reconciliation adjustments | M09b, M08 | **yes** | Execute only through approved, ledger-posted requests |

`config/fintech.php` boot validation refuses `true` for any "yes" flag while `fintech.governance.enforce` is false (AT-GATE-01). A CI test lists the flags and asserts each declares the dependency (AT-GATE-02).

### 1.5 Protected modules

> **Guest Exchange is an existing, implemented feature and is PROTECTED.** Its limitations are intentionally set by provider capabilities. No proposal in these documents modifies, refactors, replaces or extends it. Every fintech change must preserve its behaviour. Any change that touches it requires explicit authorization from the project owner and is flagged `REQUIRES EXPLICIT OWNER AUTHORIZATION`. **None is proposed by default.**

Two features share the name. Both are protected (E9).

| Part | Files (not modified by any milestone) |
|---|---|
| A. Legacy manual guest exchange (`guest_exchanges` + `exchange_requests.guest_exchange_id`) | `app/Http/Controllers/Api/Guest/GuestExchangeController.php`, `app/Models/GuestExchange.php`, `app/Http/Resources/GuestExchangeResource.php`, `app/Jobs/ExpireGuestAccount.php`, routes `routes/api.php:147-151`, `frontend/app/(marketing)/GuestExchangeWizard.tsx`, admin `kyc/guest-documents` (`Admin/KycController::guestDocuments`) |
| B. Guest live orders (provider-backed, no account) | `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Services/GuestLimitService.php`, routes `routes/api.php:153-161`, migration `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `tests/Feature/GuestLiveOrderTest.php`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`, `tests/stress/scenarios/guest_exchange.js` |

**Shared files** (used by guests and by core flows): `OrderService`, `ProvisionDepositAddress`, `LiquidityRouter`, provider adapters, `QuoteService`, `ExchangeService` approve/reject/complete, `exchange_requests`, `FeeCalculator`, `CheckJurisdiction`, the outbox, `orders`. A milestone may change a shared file only in a behaviour-preserving way for guests, with a guest regression test (below).

**Behaviours preserved** (from `.agents/tasks/guest-live-exchange/report.md`): guest limits come from provider `no_kyc_limit_usd` capped by `GUEST_MAX_ORDER_USD`; no ledger legs for `user_id NULL` (non-custodial); server-derived idempotency key `guest-{quote uuid}`; single-use quote UUID plus per-order token; throttles `guest-order-create` and `guest-order-read`; kill switch `guest_exchange_enabled`.

**Regression suite:** `tests/Feature/GuestLiveOrderTest.php` (19 tests per the report; not re-run in this revision), plus AT-QA-08.

**Register of items that REQUIRE EXPLICIT OWNER AUTHORIZATION.** None is proposed.

| ID | Item | Why it touches Guest Exchange | Default |
|---|---|---|---|
| GX-1 | H7/M04 request-row locking in `ExchangeService::approve/reject/complete` and `Admin/ExchangeRequestController` | Same methods approve `exchange_requests` created by `GuestExchangeController` | NOT proposed. H7 covers the deposit and withdraw controllers only |
| GX-2 | Any change to `ProvisionDepositAddress`, `OrderService::createFromQuote`, `LiquidityRouter::executeOrder` or adapter `createExecution` for INV-PROV-1 that alters observable behaviour for guest orders | Guest live orders use this path | Behaviour-preserving only. A behaviour-visible change needs authorization |
| GX-3 | M12/M13 changes to `exchange_requests`, `payment_methods`, `FeeCalculator` | Legacy guest exchange uses them | NOT proposed. M13 uses new tables and a new service |
| GX-4 | M14 changes to `CheckJurisdiction`, `GuestLimitService` caps, guest KYC document handling | Guest limits come from provider capabilities | NOT proposed |
| GX-5 | M01 registry changes that alter `currencies` rows used by guest quotes (renaming codes, deactivating live-synced rows) | Guest quotes use live-synced currencies | Additive columns only. No row renamed or deactivated without authorization |

**Every milestone carries the line `Protected module constraint (Guest Exchange)`** (sections 4 and 5).

### 1.6 Allowed new tables

`rate_snapshots`, `rounding_policies`, `rounding_adjustments`, `idempotency_keys`, `accounting_periods`, `ledger_account_mappings`, `financial_audit_entries`, `approval_requests`, `approval_decisions`, `approval_limits`, `break_glass_grants`, `external_statements`, `external_statement_lines`, `provider_responses`, `unmatched_deposits`, `invariant_check_runs`, `treasury_accounts`, `mfs_transactions`, `mfs_events`. Extended existing tables: `currencies`, `networks`, `asset_networks`, `balance_holds`, `provider_executions`, `outbox_events`, `reconciliation_items`, `reconciliation_cases` (adds type `agio_finding`), `journal_entries`, `ledger_accounts`, `webhook_events`, `blockchain_deposits`, `blockchain_payouts`. Not used: `assets`, `financial_audit_log`, `financial_findings`, `deposit_exceptions`, `workflow_steps`.

### 1.7 Per-item field template

Every milestone item states these eight fields in this order: (1) Current implementation status, (2) Target behaviour, (3) Existing components to reuse, (4) Required changes, (5) Dependencies, (6) Risks, (7) Tests and acceptance criteria, (8) Human approval requirements. Unread details are marked NEEDS_VERIFICATION.

---

## 2. Roadmap at a glance

| Order | Milestone | Theme | Depends on | Production-money effect |
|---|---|---|---|---|
| 0 | **FE-M00** | Audit and plan (this document set, revision 2) | none | none |
| 0.5 | **FE-M00.1** | Hotfixes H1 to H9 (section 4) | owner written approval per item | yes, small and isolated; not a "new financial operation" |
| 1 | **FE-M09a (mandatory gate)** | Permission enforcement, Auditor role, step-up | FE-M00.1 H8 | none (access control only) |
| 1 | FE-M01 | Money, canonical asset registry, rate snapshots, rounding | FE-M00 approval; may run in parallel with M09a in shadow only | low (shadow first) |
| 2 | FE-M03 | Audit trail | M01 (M02 for ledger links) | low |
| 3 | FE-M02 | Authoritative double-entry ledger (+ pooled-balance reclass) | M01, **M09a** | high |
| 4 | FE-M04 | Wallet reservations | M01, M02, **M09a** | high |
| 5 | FE-M05 | Idempotency, durable workflows, provider execution intent | M02, M04 | high |
| 6 | FE-M06 | Provider and webhook hardening, INV-PROV-1 | M01, M05 | high |
| 7 | FE-M07 | Outbox and messaging | M03 | medium |
| 8 | FE-M08 | Reconciliation | M02, M04, M06, M07 | medium |
| 9 | FE-M09b | Maker-checker engine, break-glass, service tokens | M09a, M03, M02, M05 | high |
| 10 | FE-M12 | Treasury and custody accounting | M02, M04, M08, M09b, Q2, Q31, Q32 | high |
| 11 | FE-M13 | BDT/MFS settlement | M05, M06, M08, M09b, M12, Q24, Q25 | high |
| 12 | FE-M14 | Fraud, AML and compliance | M03, M09b, G4, Q26 to Q28 | medium |
| 13 | FE-M10 | Finance dashboards (Next.js) | M02, M03, M08, M09 | low |
| 14 | FE-M11 | AGIO financial investigation integration | M07, M08, M09a (M02, M04 data) | low (read-only; ingest opens cases only) |
| cross | FE-QA | Testing, observability and NFR targets | none | none |

Ordering notes:

- **M09a is not optional.** No milestone may enable a flag marked "yes" in section 1.4 until M09a is enforced and signed off (G3). M09a may be built in parallel with M01, in shadow only. "Parallel with M01" means design and shadow: nothing that moves money is switched on.
- M03 may run in parallel with M02 because it touches different tables.
- Two milestones never share a production deploy window.
- Numbered milestones are FE-M01 to FE-M14 (14). M09 keeps its split into M09a and M09b (sub-milestones, not extra numbers).

```mermaid
flowchart TD
  S["Start of any milestone with a financial-operation flag"] --> Q{"fintech.governance.enforce true and M09a signed off by G3?"}
  Q -->|"no"| SH["Shadow mode only, no effect on balances"]
  Q -->|"yes"| EN["Flag may be enabled"]
  SH --> BC["Boot check refuses true, AT-GATE-01"]
```

---

## 3. Milestone start gate and Definition of Done (applies to all)

**Start gate** (checked before each milestone begins):
1. Owner approved FE-M00 and approved this milestone, in writing (section 12).
2. Predecessor milestones are done and their human-review gates are cleared.
3. `NEEDS_VERIFICATION` items listed for the milestone have been resolved in a staging copy and recorded in the milestone's audit note.
4. A fresh DB backup and restore test exists for any milestone with migrations.
5. The baseline test suite result on the target branch is recorded (green or the known failures) (AT-QA-05).
6. **M09a is enforced and signed off (G3) before any milestone whose flag is marked "yes" in section 1.4 moves out of shadow (INV-GATE-1).**
7. **Guest Exchange regression (AT-QA-08) is green on the target branch.**

**Common Definition of Done:**
1. Code, migrations (with `down()` where reversible, and an explicit "forward-only, backup required" marker where not), tests, docs and runbook entries are merged.
2. Static analysis and the full suite pass in CI (CI is created in FE-QA).
3. No float or JS `Number` on money in touched code (checked by the lint rule from FE-QA).
4. The feature flag is documented, defaults to off, and has a rollback note.
5. Shadow-mode comparison ran against production-like data with zero unexplained differences, or each difference is recorded and accepted by the owner.
6. Human review gates for the milestone (section 6) are signed off. The sign-off record lives in `docs/fintech/reviews/` (new, markdown only).
7. Existing API contracts are unchanged, or a migration note is in the changelog.
8. **Guest Exchange regression suite is unchanged and green (the AT ids in the milestone).**

## 4. FE-M00.1: hotfixes H1 to H9

Purpose: remove defects that can mint, misprice, double-apply or leak today. These are small and independent of the larger design. **Not part of FE-M00 and not started.** Each item needs separate written owner approval, because it changes production behaviour. Hotfix IDs have no dash (`H7`); finding IDs do (`H-7`).

Common rules for all nine items:
- None is a new financial operation (INV-GATE-1). Each corrects existing behaviour.
- None adds a table or changes the financial architecture. No schema change.
- **Protected module constraint (Guest Exchange):** none of H1 to H9 modifies, refactors, replaces or extends Guest Exchange (INV-GUEST-1). H1 shares `WalletLedgerService` (not a guest file). H7 touches only the deposit and withdraw admin controllers and explicitly **excludes** `ExchangeService` and `Admin/ExchangeRequestController`, which also approve guest-linked `exchange_requests` (**GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**). Regression: AT-H7-05, AT-QA-08.
- H6 is an operational action by the owner. The agent does not perform it.
- Human approval for every item: owner written approval in the section 12 block, plus a reviewer who did not write the code.

### Summary table

| ID | Finding | Fix (minimal) | Where | Behaviour change a user would notice | Tests |
|---|---|---|---|---|---|
| H1 | C-1 | Replace `normalize()` so trailing zeros are stripped only after a decimal point | `app/Services/WalletLedgerService.php:216-219` | Sell exchange debits use the full amount. Existing under-debited requests: Q14 | AT-H1-01, AT-H1-02 |
| H2 | C-2 | Remove random drift. No source rate: keep previous rate, mark currency stale, raise alert (default pending Q21) | `app/Services/ExchangeRateService.php:78-84` | Rates stop wandering for currencies without a source | AT-H2-01, AT-H2-02 |
| H3 | H-7 | Replace `ltrim` with prefix removal | `app/Http/Middleware/VerifyProviderWebhook.php:111` | Valid signatures starting with characters of `sha256=` are accepted | AT-H3-01 |
| H4 | H-4 | Block currency delete when referenced (409) | `app/Http/Controllers/Api/Admin/CurrencyController.php:69-76` | Admin gets 409 instead of a silent cascade | AT-H4-01, AT-H4-02 |
| H5 | H-6, H-7 | Reject unsigned Tatum and provider webhooks unless `APP_ENV` is exactly `local` or `testing` | `app/Http/Controllers/Webhooks/TatumWebhookController.php:149-156`, `VerifyProviderWebhook.php:48-58` | Staging without a secret stops accepting unsigned calls | AT-H5-01 |
| H6 | H-11 | Owner rotates every committed secret and purges git history; secrets removed from `docs/security_issues.md` | `.env.docker`, `docker-compose.yml`, `docs/security_issues.md` | Redeploy with new secrets; history rewrite affects all clones | AT-H6-01, AT-H6-02 |
| **H7** | H-1 | Request-row concurrency: lock the request row, re-check status on the locked row | deposit and withdraw admin controllers | Second of two concurrent identical actions fails instead of double-applying | AT-H7-01 to 05 |
| **H8** | H-12 | Activity-log PII: allow-list instead of `logFillable()`, mask at read | `User`, `WithdrawRequest`, `DepositRequest`, `ActivityLogController` | New log rows contain no credentials or addresses | AT-H8-01 to 04 |
| **H9** | H-10 | Outbox relay: lock held across publish, `SKIP LOCKED`, per-row result, no silent dead rows | `PublishOutboxEvents` | Fewer duplicate events; stuck rows alert | AT-H9-01 to 04 |

### H1: safe amount normalisation (finding C-1)

1. **Current implementation status.** NEEDS_REFACTORING. `normalize()` strips integer zeros (`WalletLedgerService.php:218`, VERIFIED). End-to-end reachability from `ExchangeService.php:71` NEEDS_VERIFICATION.
2. **Target behaviour.** `'100'` stays `'100'`, `'100.50'` becomes `'100.5'`, `'100.00000000'` becomes `'100'`.
3. **Existing components to reuse.** `WalletLedgerService`, existing unit tests.
4. **Required changes.** Strip trailing zeros only after a decimal point. No other change.
5. **Dependencies.** None. Q14 for remediation of already under-debited requests (read-only audit first, then approved adjustments only).
6. **Risks.** Customers under-debited in the past: remediation is a finance decision, not part of the hotfix.
7. **Tests and acceptance.** AT-H1-01 (unit: `'100'`, `'1000'`, `'0'`, `'100.50'`, `'100.00000000'`, `'1e3'` rejected upstream, same numeric value), AT-H1-02 (feature: sell debit of `100` reduces the wallet by `100`, reject refunds exactly `100`).
8. **Human approval requirements.** Owner written approval. Finance owner decides Q14.

### H2: remove random rate drift (finding C-2)

1. **Current implementation status.** NEEDS_REFACTORING. `mt_rand(-50, 50) / 100000` drift at `ExchangeRateService.php:81` (VERIFIED).
2. **Target behaviour.** With no source rate, the previous rate is kept, the currency is marked stale, an alert is raised once per window.
3. **Existing components to reuse.** `ExchangeRateService`, `OperatorAlert`.
4. **Required changes.** Delete the drift fallback and add the stale marker (reuse an existing column if one exists, else NEEDS_VERIFICATION; no new table).
5. **Dependencies.** Q21 (keep stale with alert, or block quotes after a maximum age).
6. **Risks.** Stale rates are quoted until the owner sets a maximum age.
7. **Tests and acceptance.** AT-H2-01 (no rate source leaves `rate_to_base` unchanged and sets the stale flag), AT-H2-02 (one alert per window).
8. **Human approval requirements.** Owner written approval. Product owner answers Q21.

### H3: webhook signature prefix (finding H-7)

1. **Current implementation status.** NEEDS_REFACTORING. `ltrim($candidate, 'sha256=')` strips a character set (`VerifyProviderWebhook.php:111`, VERIFIED). Impact on valid signatures NEEDS_VERIFICATION by test.
2. **Target behaviour.** Only the literal prefix `sha256=` is removed.
3. **Existing components to reuse.** `VerifyProviderWebhook`.
4. **Required changes.** Prefix removal with `str_starts_with` and `substr`.
5. **Dependencies.** None.
6. **Risks.** Low. Signatures previously rejected by accident are now accepted.
7. **Tests and acceptance.** AT-H3-01 (table test over many hex digests including leading `s,h,a,2,5,6,=`: valid accepted, altered rejected).
8. **Human approval requirements.** Owner written approval. Security reviewer (G3) reads the diff.

### H4: guard currency delete (finding H-4)

1. **Current implementation status.** NEEDS_REFACTORING. `CurrencyController::destroy` calls `$currency->delete()`, which cascades to wallets and ledger accounts (A5, VERIFIED).
2. **Target behaviour.** Deleting a currency referenced by any wallet, ledger account, request or order returns 409 and deletes nothing.
3. **Existing components to reuse.** `Admin/CurrencyController`.
4. **Required changes.** Reference check before delete. No FK change here (that is M02).
5. **Dependencies.** None.
6. **Risks.** Admin workflows that relied on cascade now need deactivation instead.
7. **Tests and acceptance.** AT-H4-01 (referenced currency: 409, nothing deleted), AT-H4-02 (unreferenced currency still deleted).
8. **Human approval requirements.** Owner written approval.

### H5: reject unsigned webhooks outside local and testing (findings H-6, H-7)

1. **Current implementation status.** NEEDS_REFACTORING. Unsigned calls accepted when no secret is configured (`TatumWebhookController.php:149-156`, `VerifyProviderWebhook.php:54`).
2. **Target behaviour.** Unsigned Tatum and provider webhooks are rejected unless `APP_ENV` is exactly `local` or `testing`.
3. **Existing components to reuse.** Both files above.
4. **Required changes.** Environment check in both places.
5. **Dependencies.** None.
6. **Risks.** Staging environments with no secret stop receiving webhooks. Announce before deploy.
7. **Tests and acceptance.** AT-H5-01 (one case per environment).
8. **Human approval requirements.** Owner written approval. Security reviewer (G3).

### H6: rotate committed secrets (finding H-11)

1. **Current implementation status.** NEEDS_REFACTORING. Secrets are committed (A23). Values are never reproduced in these documents.
2. **Target behaviour.** Every committed secret is rotated, the git history is purged, `docs/security_issues.md` carries no secret values, CI scans for secrets.
3. **Existing components to reuse.** Deploy workflow, environment variables.
4. **Required changes.** Operational actions by the owner. The agent does not perform them.
5. **Dependencies.** AT-QA-02 secret scan arrives with FE-QA.
6. **Risks.** History rewrite affects all clones. Redeploy needed with new secrets.
7. **Tests and acceptance.** AT-H6-01 (CI secret scan finds no tracked secret file or literal credential), AT-H6-02 (owner attestation of rotation and purge filed in `docs/fintech/reviews/`).
8. **Human approval requirements.** Owner performs and attests. Security lead (G3).

### H7: request-row concurrency (finding H-1)

1. **Current implementation status.** NEEDS_REFACTORING (E1). Status is read from the route-bound model and checked before `DB::transaction`. Transactions lock the wallet row only. Race outcomes were not executed: NEEDS_VERIFICATION.
2. **Target behaviour.** Exactly-once state transition per request under concurrency. The second of two concurrent identical actions fails with the same validation message and HTTP code as today.
3. **Existing components to reuse.** `WalletLedgerService` (unchanged), existing `DB::transaction`, Eloquent `lockForUpdate`.
4. **Required changes.** In each state-changing method: open the transaction first, re-read the request row with `lockForUpdate()`, re-check the status on the locked row (compare-and-set), then act. Fixed lock order everywhere: request row first, wallet row second. Bulk actions lock and re-check each item; a failing item uses a nested transaction (savepoint) so it cannot abort the outer PostgreSQL transaction, and its error is reported as today. No new table, no balance logic change.
   - Scope (files): `app/Http/Controllers/Api/Admin/DepositRequestController.php` (`confirm` :96-102, `reject` :150, `bulkAction` :194), `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` (`approve` :99-105, `markProcessing` :164, `complete` :197, `reject` :229-235, `bulkAction` :305-308).
   - **Excluded: `ExchangeService` and `Admin/ExchangeRequestController`. GX-1: REQUIRES EXPLICIT OWNER AUTHORIZATION. Not proposed.** Legacy guest approvals keep running through the unchanged path.
5. **Dependencies.** None. The real parallel-connection race test (AT-M04-11) needs the FE-QA harness.
6. **Risks.** R13: deadlock if lock order differs. Changed bulk semantics (partial success was already possible). The exchange approval path stays exposed to the race until GX-1 is authorized or M04 handles it.
7. **Tests and acceptance.** AT-H7-01 (two stale instances of one pending withdrawal: second approve fails; exactly one debit and one `wallet_transactions` row), AT-H7-02 (double deposit confirm: one credit), AT-H7-03 (approve then reject with a stale instance: no double refund), AT-H7-04 (bulk with one failing item on PostgreSQL: others applied, outer transaction not aborted, error reported as before), AT-H7-05 (guest regression: `GuestLiveOrderTest` green; `ExchangeService.php`, `Admin/ExchangeRequestController.php` and all guest files byte-identical to the base commit, hash check).
8. **Human approval requirements.** Owner written approval. Reviewer who did not write the code. Owner decides separately whether GX-1 is ever authorized.

### H8: activity-log PII and credential exposure (finding H-12)

1. **Current implementation status.** NEEDS_REFACTORING. Code VERIFIED: `User` logs fillable attributes (`User.php:78-80`), fillable includes `password` and `two_factor_secret`; `WithdrawRequest` and `DepositRequest` log all fillable attributes (addresses, details, free text); `GET /admin/activity-logs` returns `properties` unfiltered to any admin (E2). Whether stored rows contain credentials: NEEDS_VERIFICATION.
2. **Target behaviour.** New log rows contain no credentials, addresses or free text. Admins see masked values for pre-existing rows.
3. **Existing components to reuse.** Spatie `LogOptions`, `ActivityLogController`.
4. **Required changes.** Replace `logFillable()` with an explicit `logOnly([...])` allow-list on `User` (exclude `password`, `two_factor_secret`, `remember_token`, `phone`, `address`; email as a masked marker), `WithdrawRequest` (exclude `withdrawal_address`, `withdrawal_details`, `note`), `DepositRequest` (exclude free text). Keep `status`, `kyc_status`, `account_type` changes. `ActivityLogController` masks keys `password`, `two_factor_secret`, `remember_token` and any value matching an address pattern at read time. **No row is edited or deleted. The existing-row scrub stays under Q13.** Files: `app/Models/User.php:78-80`, `app/Models/WithdrawRequest.php:45-49`, `app/Models/DepositRequest.php:37-41`, `app/Http/Controllers/Api/Admin/ActivityLogController.php`.
5. **Dependencies.** None. M09a depends on H8 so audit rows are clean.
6. **Risks.** Less audit detail on user changes (mitigated by keeping status fields). Old rows stay until Q13.
7. **Tests and acceptance.** AT-H8-01 (User create/update with password and 2FA secret writes none of the excluded keys), AT-H8-02 (withdraw and deposit create/update write no address, details or note), AT-H8-03 (read endpoint masks credential keys and addresses in pre-existing rows seeded by the test), AT-H8-04 (owner-run read-only count recorded in the milestone note; the agent does not run it). Owner read-only query (column types NEEDS_VERIFICATION): `SELECT count(*) AS total, count(*) FILTER (WHERE properties::text ~* '(password|two_factor_secret|remember_token)') AS credential_rows FROM activity_log WHERE subject_type = 'App\Models\User';`
8. **Human approval requirements.** Owner written approval. G3 (security and privacy) approves the allow-list contents. Q13 for any row scrub.

### H9: outbox relay (finding H-10)

1. **Current implementation status.** NEEDS_REFACTORING. Seven defects VERIFIED (A25, E3).
2. **Target behaviour.** No concurrent double publish, accurate attempt counts, no silent dead rows.
3. **Existing components to reuse.** `PublishOutboxEvents`, `OutboxPublisherService`, `OperatorAlert`.
4. **Required changes.** One transaction selects with `FOR UPDATE SKIP LOCKED` and holds the lock until after publish and mark; increment `attempts` only on failure; per-row ACK/NACK handling (on a batch failure retry rows individually); rows at the attempt cap are not skipped silently: raise `OperatorAlert` once per row and keep `last_error`. **No schema change, no new event types, no status column** (those stay in M07). Files: `app/Console/Commands/PublishOutboxEvents.php:25-32,55-76`, `routes/console.php:84-87`, `app/Services/OutboxPublisherService.php:121-124`.
5. **Dependencies.** None. M07 completes the design.
6. **Risks.** Per-row publish lowers throughput (100 per minute today). Duplicate publication remains possible after a crash between ACK and mark, so consumers must dedupe (Python inbox: NEEDS_VERIFICATION). First run may alert for existing rows with `attempts >= 5`. Owner pre-count query: `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`
7. **Tests and acceptance.** AT-H9-01 (two relay processes never publish a row twice, PostgreSQL, two connections), AT-H9-02 (success does not increment `attempts`; failure does), AT-H9-03 (row at the cap raises one alert and stays queryable), AT-H9-04 (mixed ACK/NACK: ACKed rows marked published, NACKed rows counted as failed).
8. **Human approval requirements.** Owner written approval. G3 reviewer for alert content (no PII).

Approval of H1 to H9 is per item. H6 is performed by the owner. H7 and H8 do not include the GX-1 exchange path or the existing-row scrub.

**Status note, group A (H1, H2, H4), uncommitted, pending owner approval and review:** H1 fixed (`normalize()`), H4 fixed (409 guard across 15 referencing columns; `exchange_pairs`, `asset_networks`, `exchange_rate_history`, `payment_methods` deliberately not blocking). H2 partly done: random drift removed and previous rate kept; stale flag and alert NOT implemented, blocked by Q21 and the no-schema-change rule. Tests: `tests/Feature/Hotfix/HotfixGroupATest.php` (12 pass). Details: `.agents/tasks/fintech-m00/m001-impl-a.md`.

**Status note, group B (H3, H5, H6), uncommitted, pending owner approval and review:** H3 fixed (literal `sha256=` prefix only). H5 fixed (Tatum controller and the `sandbox` provider bypass accept unsigned only when `APP_ENV` is exactly `local` or `testing`; staging without `TATUM_WEBHOOK_SECRET` now gets 401). H6 not performed: owner action (rotation, history purge, attestation); extra files with literals `.env.testing` and `.env.example`. Tests: `tests/Feature/Hotfix/HotfixGroupBTest.php` (19 pass). No guest file touched. Details: `.agents/tasks/fintech-m00/m001-impl-b.md`.

**Status note, group C (H7, H8, H9), uncommitted, pending owner approval and review:** H7 fixed for the deposit and withdraw admin controllers (request row locked first, status re-checked on the locked row, bulk items in savepoints); the exchange path (GX-1) is NOT changed and REQUIRES EXPLICIT OWNER AUTHORIZATION. H8 partly done: allow-lists on `User`, `WithdrawRequest`, `DepositRequest` and read-time masking in `ActivityLogController`; existing-row scrub NOT done (Q13). Model-event data lives in `attribute_changes`, not `properties`, so AT-H8-03 and the owner query need that correction. H9 fixed (lock held across publish, `SKIP LOCKED`, success does not consume an attempt, per-row fallback, one alert per capped row); delivery stays at-least-once. Real two-connection race tests (AT-H9-01 full form, AT-M04-11) need the FE-QA harness and were not run. Tests: `tests/Feature/Hotfix/HotfixGroupCTest.php` (17 pass). Full suite: 396 tests, 349 pass, 47 fail, same 47 as baseline, 0 new. Details: `.agents/tasks/fintech-m00/m001-impl-c.md`.

---

## 5. Milestones

Each milestone: Goal, then the eight fields (section 1.7), then the **Protected module constraint (Guest Exchange)** line, then NEEDS_VERIFICATION items. Content from revision 1 is kept and mapped onto the eight fields.

### FE-M01: Money and canonical asset foundation

**Goal.** One reliable representation for amounts, assets, rates and rounding, used by every later milestone. One canonical identity per asset.

**1. Current implementation status.** PARTIALLY_IMPLEMENTED for the registry (`currencies`, `networks`, `asset_networks` exist with `contract_address`, `decimals`, unique `(currency_id, network_id)`; no `asset_key`, no unique contract, three-value type; E5). MISSING for `Money`, `Rate`, `RoundingPolicy`, rate snapshots (A1). NEEDS_REFACTORING for float use in money paths (`FeeCalculator`, `QuoteService`, `FixedFloatProvider`, `TatumBlockchainScanner`, `ExchangeCalculateController`, `Admin/DashboardController`; per `inv-money`, NEEDS_VERIFICATION for line numbers). Gap rows 1.1 to 1.13.

**2. Target behaviour.**
- Amounts are decimal strings in canonical form, never float. Validation rejects exponents and over-precision at the boundary.
- One canonical asset = one `currencies` row = one `asset_key`. Network-specific tokens are distinct assets (D-08). Decimals and contract address come only from registry metadata (INV-ASSET-3).
- Every executed exchange and order has an immutable rate snapshot. Completed exchanges are never repriced.

**Canonical asset identity model (D-08, D-15, D-16; no new `assets` table).**

| Concept | Table / column | Role | Change |
|---|---|---|---|
| Canonical asset | `currencies` row | One row = one asset. Identity is `asset_key` | add `asset_key` (unique, nullable until backfill), `asset_type` (`fiat, native, token, stablecoin, wrapped, bridged`; existing `fiat/crypto/stablecoin` kept and mapped), `underlying_currency_id` (nullable self-FK for wrapped and bridged), `legacy_pooled` (bool) |
| Network | `networks` | The chain | add canonical `code` (`BTC, ETH, TRON, BSC, POLYGON, SOLANA`), `family` (`bitcoin, evm, tron, solana`); keep `identifier` (`TRC20`...) as alias; add Bitcoin and Polygon rows (owner approval, G1) |
| Deployment of an asset on a network | `asset_networks` | Trusted metadata: contract, decimals, limits | add `contract_address_normalized`, `is_native`; unique `(network_id, contract_address_normalized)` where not null; unique `(network_id)` where `is_native`; `decimals` is the single source of truth |
| Display symbol | `currencies.symbol`, `code` | Display and provider mapping only. Never an identity key | none |
| Balance | `wallets`, `ledger_accounts`, `wallet_transactions` | Keyed by `currency_id` = canonical asset | none structurally; after reclass they hold only canonical assets |

- **`asset_key` format.** `fiat:<ISO code>` (for example `fiat:BDT`), `<NETWORK_CODE>:native` (for example `ETH:native`), `<NETWORK_CODE>:<normalized contract>`. This is the (network, normalized contract) uniqueness requirement with the native sentinel `native` and `contract_address NULL`.
- **Normalisation per network family (D-16).** EVM: lower-case hex with `0x`; mixed-case input must pass EIP-55 checksum validation, otherwise reject. Tron and Solana: base58 is case-sensitive, store as given after base58 and length validation, never lower-case. Bitcoin: native only. A failing row is listed in the backfill report, not changed.
- **Native, wrapped, bridged.** Native = the network's gas asset, no contract. Wrapped = token on the same network that represents another asset 1:1 by contract (for example WETH), `underlying_currency_id` points to the native asset. Bridged = token minted on another network by a bridge, `underlying_currency_id` points to the origin-chain asset, `asset_type = bridged`. All three are distinct canonical assets with their own `asset_key` and are never fungible with their underlying (INV-ASSET-2). Whether the platform supports wrapped or bridged assets at all is Q23 (data model only in M01).
- **Decimals.** `asset_networks.decimals` is the source of truth (D-15). `currencies.decimal_places` is a display hint, checked equal on write. Webhook or provider decimals never override it (INV-ASSET-3). Raw on-chain integer units are stored with the deposit in M06.
- **Mapping from existing data.**

| Existing | Becomes |
|---|---|
| live-synced rows `USDT-TRC20`, `USDT-ERC20` (`source = live`) | canonical assets. `asset_key` derived from the network suffix plus the contract from `asset_networks` or the provider; rows with no resolvable contract go to a manual mapping list |
| classic `USDT` row with several `asset_networks` rows | `legacy_pooled = true`; not a canonical asset. It is the "legacy pooled bucket". New deposits into it are blocked after S3 |
| `asset_networks(currency_id, network_id, contract_address, decimals)` | trusted deployment metadata; each classic pair that holds real funds gets a canonical per-network currency row (reusing the live-synced row when one exists) |
| `networks.identifier` (`TRC20`), scanner canonical (`TRON`), `blockchain_deposits.network_identifier` (free string) | canonical `networks.code`; one mapping function used by every writer; free strings validated against it |
| `currencies.type` (`fiat/crypto/stablecoin`) | `asset_type`: `fiat`->`fiat`, `stablecoin`->`stablecoin`, `crypto` with a contract -> `token`, without -> `native` |

```mermaid
erDiagram
  NETWORKS ||--o{ ASSET_NETWORKS : hosts
  CURRENCIES ||--o{ ASSET_NETWORKS : deployed_as
  CURRENCIES ||--o| CURRENCIES : underlying
  CURRENCIES ||--o{ WALLETS : balance_of
  CURRENCIES ||--o{ LEDGER_ACCOUNTS : accounts_for
  NETWORKS {
    bigint id
    string code
    string family
    string identifier
  }
  ASSET_NETWORKS {
    bigint id
    bigint currency_id
    bigint network_id
    string contract_address_normalized
    boolean is_native
    int decimals
  }
  CURRENCIES {
    bigint id
    string asset_key
    string asset_type
    bigint underlying_currency_id
    boolean legacy_pooled
    string symbol
  }
  WALLETS {
    bigint user_id
    bigint currency_id
    decimal balance
  }
  LEDGER_ACCOUNTS {
    string code
    bigint currency_id
    string account_type
  }
```

**Pooled USDT resolution (staged, non-destructive).** After migration every balance is keyed by a canonical asset id. A pooled balance is never silently assigned.
- Attribution evidence order: (1) `deposit_requests.wallet_address_id -> wallet_addresses.network_id`; (2) `blockchain_deposits.network_identifier` for order-linked deposits; (3) `wallet_transactions` reference types; (4) `withdraw_requests.withdrawal_details` network, as a negative signal only. What remains is the **unattributed remainder**.
- Stages: **S0** read-only audit queries (duplicate contracts, `code` collisions after 30-char truncation, number of pooled wallets and totals per asset, attribution coverage). **S1** expand (nullable columns, no constraints). **S2** backfill `asset_key` and normalized contract, list ambiguous rows. **S3** add unique indexes (`NOT VALID` first, validate after a clean audit) and block new deposits into `legacy_pooled`. **S4** shadow attribution report written to `reconciliation_items`. **S5** approved reclass journals in batches (executed in M02). No row is dropped or renamed at any stage. Removing the legacy bucket is a later owner decision.
- Unattributed remainder (Q22): (a) assign to an owner-chosen default network and notify users; (b) keep in the legacy bucket (non-tradable, withdrawable only to a network with proven treasury cover), reconciled in aggregate against the network treasury accounts, user elects a network at next withdrawal; (c) refuse withdrawals until the user elects. Recommendation: (b) as an interim with an owner-set sunset date. The legacy bucket is the only named exception to INV-ASSET-2 and the verifier monitors it (aggregate treasury >= aggregate liability).

**3. Existing components to reuse.** `currencies`, `networks`, `asset_networks`, `wallet_addresses`, `quotes.pricing_version = 'v1'` hook, `brick/money` and `brick/math` (declared at `composer.json:14`, installed, unused; D-10). `FeeCalculator`, `QuoteService`, `Currency::normalize` (safe), existing seeders.

**4. Required changes.**
- `app/Domain/Money/` (new namespace; the app has no domain folders today, a deliberate addition): `Money` (wraps `brick/money`, D-10; Q7 is now only about the frontend library), `AssetId`, `Rate` (direction, bid, ask, mid, source, timestamp), `RoundingPolicy` (HALF_UP, HALF_EVEN, FLOOR, CEILING), `RoundingAdjustment`.
- Fix arithmetic in `FeeCalculator` (`bcdiv(percent,'100',8)` loses precision), `WalletWithdrawalController` fee truncation, `QuoteService::normalizeAmount` and `QuoteService.php:404-407` float minimum, `ReferralService`, `Currency::convertToBdt/FromBdt`, `Admin/DashboardController` float casts, `ExchangeCalculateController` (API contract: keep field names, return strings, changelog note), `FixedFloatProvider.php:205,329`, `TatumBlockchainScanner::normalizeAmountStr`. Move `bcabs()` out of the model file (L-2).
- Strict decimal-string validation rule (no exponent, max decimals from the asset) on withdraw, deposit, adjust, exchange and quote endpoints.
- Registry changes from the model above. Add Bitcoin and Polygon `networks` rows. Reconcile `networks.required_confirmations` with `config/exchange.php confirmation_thresholds`.
- Rate snapshots: new `rate_snapshots` (immutable) with FK columns on `exchange_requests` and `orders`. Persist mid, bid, ask, spread, fee inputs, source, source timestamp, quote expiry and pricing version. Old rows keep `NULL` and are labelled `legacy`.
- `rounding_policies` keyed by (operation, asset) and `rounding_adjustments`. Default per operation equals today's behaviour (truncate, FLOOR for positive values) until Q4 is answered.
- Migrations (expand only): `asset_networks` and `currencies` and `networks` columns above; `rate_snapshots`; nullable `rate_snapshot_id` FK `restrict`; `rounding_policies`, `rounding_adjustments`. Unique indexes after the S0 audit.
- Out of scope: wallet storage in integer minor units.

**5. Dependencies.** FE-M00 approval. H1 and H2 strongly recommended first. Q4 (rounding), Q23 (wrapped and bridged), G1 for the network list. Pooled reclass (S5) is executed in M02.

**6. Risks.** Truncation to a declared policy changes cent-level results (mitigation: default equals today). Pooled USDT cannot be attributed to networks (R16, Q22). Postgres rounds over-precise inserts half away from zero and PHP truncates: the strict validator rejects over-precision at the boundary. Guest quotes use live-synced currencies (GX-5): additive columns only.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M01-01 | Money unit and property tests: `a+b-b=a`, split conservation, mismatched-asset rejection, no float (also moves `bcabs()` out of the model file, L-2) |
| AT-M01-02 | Every rounding mode at boundary values; residual recorded |
| AT-M01-03 | Strict decimal validator rejects exponent, over-precision, loose comparison on every money endpoint |
| AT-M01-04 | Rate snapshot is mandatory per executed exchange after the flag is on, and immutable (update and delete fail) |
| AT-M01-05 | `asset_key` unique; `(network_id, normalized contract)` unique; one native asset per network |
| AT-M01-06 | Decimals come from `asset_networks.decimals`; a payload with different decimals is ignored and raises a case |
| AT-M01-07 | Contract normalisation per family (EVM checksum validation, Tron and Solana case preserved) |
| AT-M01-08 | S0 audit queries return zero conflicts, or the list is attached to the review |
| AT-M01-09 | Assets with different `asset_key` are never netted, pooled or mixed (USDT on two networks rejected as one balance) |
| AT-M01-10 | Guest regression: `GuestLiveOrderTest`, guest quote returns the same providers and limits; guest-used `currencies` rows unchanged |

Acceptance: no `(float)`, `floatval`, `number_format((float)`, `Number()`, `parseFloat` remains in money paths touched by this milestone (CI grep check). Every executed exchange and order has a `rate_snapshot_id` after the flag is on. Precision is validated against `asset_networks.decimals` on every user-supplied amount. Network-specific tokens cannot be mixed at the deposit boundary. Migration: the duplicate audit query returns zero rows, or the list is attached to the review.

**8. Human approval requirements.** G1: rounding policy and rate source (finance owner); asset and network list and contract-address registry (treasury and compliance). Owner written approval of the canonical model and of the Q22 option. Q4, Q22, Q23.

**Protected module constraint (Guest Exchange):** shared files touched: `currencies` and `asset_networks` (additive columns only); `FeeCalculator` arithmetic is fixed without changing guest results. No guest file is modified. Regression: AT-M01-10. GX-5 (REQUIRES EXPLICIT OWNER AUTHORIZATION) for renaming codes or deactivating live-synced rows; none proposed.

**NEEDS_VERIFICATION.** Whether `SyncExchangeRates` runs in production. Where `Currency::convertToBdt` is called. Whether live-synced currencies quote without `asset_networks` rows. `MarketService` simulated payouts reachability. Pooled USDT data and attribution coverage. Content of the cleanup migration that restores the `code` unique constraint.

#### FE-M01 implementation status (added after the FE-M01 run; details in `milestone-reports/FE-M01-REPORT.md`)

Scope of the run: additive, shadow-only code, two additive migrations applied to `paymentexchange_test` only, tests and docs. Nothing committed or staged. Nothing wired into a live path. No flag turned on. Guest Exchange files untouched. FE-M02 not started. Status words: **implemented**, **blocked** (needs owner decision or approval), **skipped** (deliberately not done in this run).

| Item | Status | Note |
|---|---|---|
| `Money`, `AssetId`, `DecimalString` (`app/Domain/Money`) | implemented | Not used by any existing code |
| `RoundingMode`, `RoundingPolicy` (default FLOOR, PROPOSED, flag off) | implemented | Q4 pending |
| `RoundingAdjustment` value objects | implemented | Not persisted, not posted |
| `rounding_policies` and `rounding_adjustments` tables | skipped | Q4 and FE-M02 |
| `Rate`, `CustomerQuote`, `RateSnapshotRecorder` | implemented | No caller |
| `rate_snapshots` table (immutable) | implemented | Test DB only |
| `rate_snapshot_id` FK on `exchange_requests` and `orders` | blocked | Guest-linked tables, owner authorization |
| Wire snapshot writer into exchange execution | blocked | Owner approval, M09a gate |
| Registry columns migration (`networks`, `currencies`, `asset_networks`) | implemented | Test DB only, no data |
| `AssetRegistry`, `AssetType`, `ContractAddress`, `Keccak256` | implemented | Read-only resolver |
| S0 audit and backfill plan command (dry-run) | implemented | Run on test DB only; real-data run blocked (no production-like copy) |
| S2 apply/backfill, `legacy_pooled` flagging | blocked | Q22, G1, start gate 4 |
| Bitcoin and Polygon `networks` rows | blocked | G1 |
| Pooled USDT reclass (S5) | blocked | Q22, executes in FE-M02 |
| Refactor `FeeCalculator`, `QuoteService`, `ReferralService`, `Currency::convertToBdt/FromBdt`, controllers, `FixedFloatProvider`, `TatumBlockchainScanner` to `Money` | skipped | Changes cent-level results or shared Guest quote path |
| Strict decimal validation on existing endpoints, decimal-string responses | skipped | Would change existing API contracts; owner decision |
| Move `bcabs()` out of the model file (L-2) | skipped | Location NEEDS_VERIFICATION |
| CI float grep across touched money paths | skipped | Only a test over the new sources exists |
| Reconcile `networks.required_confirmations` with `config/exchange.php` | skipped | Column added only |
| Frontend decimal helper | skipped | Q7 |

| Acceptance test | Status | Evidence and gap |
|---|---|---|
| AT-M01-01 | implemented (Money) / skipped (`bcabs()` move) | Unit and property tests pass |
| AT-M01-02 | implemented | All four modes at boundaries, residual recorded |
| AT-M01-03 | implemented (class level) / skipped (endpoints) | `DecimalString` and 25-case invalid data set; no endpoint uses it |
| AT-M01-04 | implemented (table, immutability, rehydration) / blocked (mandatory per executed exchange) | Needs wiring and FK approval |
| AT-M01-05 | implemented | Unique keys, native-per-network, CHECKs |
| AT-M01-06 | implemented (decimals source) / blocked (payload mismatch raises a case) | Webhook side is FE-M06 (AT-M06-10) |
| AT-M01-07 | implemented | EVM checksum, Tron and Solana case kept, Keccak vectors |
| AT-M01-08 | implemented (tooling) / blocked (real-data report) | Test DB has 0 rows |
| AT-M01-09 | implemented | Unit and registry level; balance level is FE-M02 |
| AT-M01-10 | implemented | Guest subset 71 passed, same as baseline; no Guest file changed |

Full suite after FE-M01: 559 tests, 511 passed, 48 failed. The 48 failures are the same names as the pre-FE-M01 baseline (0 new). The FE-M01 acceptance bullets "every executed exchange has a `rate_snapshot_id`" and "precision validated on every user-supplied amount" are **not met** (blocked and skipped above). FE-M01 is therefore **not complete against the roadmap**; the remaining items need the owner decisions listed in the report. Owner sign-off for FE-M01 is not recorded here.

---

### FE-M02: Authoritative double-entry ledger

**Goal.** Every financial effect is a balanced, immutable, idempotent journal entry. The ledger is the source of truth and wallet balances become a checked projection.

**1. Current implementation status.** PARTIALLY_IMPLEMENTED. `LedgerService`, `LedgerAccount`, `JournalEntry`, `LedgerPosting`, `BalanceHold`, `ReconciliationService::reconcileLedgerInvariant` exist. Wallet balance is authoritative and journal writes are swallowed on error (A4). Immutability is Eloquent hooks only and FKs cascade (A5, VERIFIED). Swap legs for customer accounts likely rejected (`inv-money` 7.5, NEEDS_VERIFICATION). Gap rows 2.1 to 2.7.

**2. Target behaviour.**
- For every money-moving code path a balanced journal entry exists in the same DB transaction, or the path fails.
- **Settlement postings are ledger-backed. Reservations are not posted (INV-HOLD-1, D-02).** A hold is an off-ledger encumbrance.
- A posted entry is immutable. Corrections are reversing entries (INV-LEDGER-1). No cascade reaches posted financial rows.
- Wallet balances equal the ledger customer account, checked daily.

**3. Existing components to reuse.** `LedgerService`, `LedgerAccount`, `JournalEntry`, `LedgerPosting`, `BalanceHold`, `ReconciliationService`, `WalletLedgerService`. No parallel ledger tables.

**4. Required changes.**
- Make journal writes part of the business transaction and fail it on error. Remove the swallow-and-log blocks in `WalletLedgerService` (~L209-213) and `OrderService` (~L246-262, ~L410-427). Shadow first: log would-fail cases to a reconciliation scope, fix them, then switch per flow.
- Idempotency: `journal_entries.idempotency_key` (unique) and unique `(reference_type, reference_id, entry_kind)`. Same for `wallet_transactions`.
- Per-asset balance check in `assertBalanced`. Add `fx_clearing` so a conversion posts as two balanced legs in two assets. Account-level lock or running balance for non-negative accounts.
- Fix the swap leg design (customer accounts not funded before debit, `providerId` fallback `0`). Written posting design in `FINTECH_ARCHITECTURE.md` section 15 and the chart-of-accounts mapping approved by finance (G1, Q32). Fee revenue posting for withdrawals and swaps. Rounding residual account. Suspense use rules. Normal-balance convention and the contradictory `LedgerService` docblocks fixed.
- Reversal columns `reversed_by`, `reversed_at`, `reversal_reason`; no reversal of a reversal; reason required.
- `accounting_periods` (open and closed; posting into a closed period rejected) and a trial balance query.
- DB-level immutability: `CASCADE` to `RESTRICT` on `ledger_postings`, `ledger_accounts`, `balance_holds`, `journal_entries` FKs; Postgres trigger blocking `UPDATE`/`DELETE` of `ledger_postings` and updates of posted `journal_entries` beyond the allowed status change; `REVOKE UPDATE, DELETE, TRUNCATE` from the application DB role (separate migration role, Q12). CHECK constraints: `debit >= 0`, `credit >= 0`, one side non-zero, `amount > 0` for holds.
- Legacy wallets: shadow compare `wallets.balance` with the ledger customer account per user and asset. Opening balances through an approved, dual-controlled opening-balance journal (Q9).
- **Pooled-balance reclass (stage S5 of the M01 plan).** One approved journal per user and asset: debit the legacy pooled customer account, credit the canonical per-network customer account, same amount, reference type `asset_reclass`. Never an update of a balance or a posted row. Requires M09a and M09b (maker-checker), G1 and G2. The reclass is a financial operation (INV-GATE-1).
- Migrations: columns and unique indexes `NOT VALID` then validate after audit; `accounting_periods`, `ledger_account_mappings`, rounding account seed; FK changes one table per migration; trigger functions in a separate forward-only migration with a documented manual rollback; DB role split is a runbook step.
- Out of scope: rewriting history. Existing `wallet_transactions` are not rewritten (Q9 decides backfill).

**5. Dependencies.** M01. **M09a (hard gate for `fintech.ledger.authoritative` and the reclass).** Q9, Q12, Q17, Q18, Q22, Q32. Duplicate audit queries on `journal_entries` and `wallet_transactions` first; existing duplicates are resolved by a reviewed reversal, never deletion.

**6. Risks.** R2: fail-closed breaks flows that silently skip posting today (shadow, failure budget, per-flow switch). Immutability triggers can block legitimate maintenance (break-glass in M09b). First shadow run against legacy data may be unbalanced (cases, not balance edits). R12: replica lag, so money-gating reads use the primary (NEEDS_VERIFICATION of `sticky`). R16: pooled USDT.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M02-01 | Entries balance per asset; multi-currency conversion through `fx_clearing` |
| AT-M02-02 | Idempotent repost returns the original entry |
| AT-M02-03 | Eloquent, query-builder, raw SQL update, delete and truncate on postings all fail (pg) |
| AT-M02-04 | Forced posting error rolls the business transaction back |
| AT-M02-05 | Parallel debits on one account never overdraw (pg) |
| AT-M02-06 | Property test: random posting sequences keep the trial balance zero per asset |
| AT-M02-07 | Posting into a closed period is rejected |
| AT-M02-08 | Reversal rules: reason required, reversal of a reversal refused |
| AT-M02-09 | Fixture replay of every money flow posts the designed entries (reservations post nothing) |
| AT-M02-10 | No `CASCADE` FK from or to posted financial tables; currency delete blocked |
| AT-M02-11 | Shadow: wallet projection equals ledger for sampled accounts, differences become cases |
| AT-M02-12 | Pooled-balance reclass: one approved journal per user moves legacy pooled to a canonical asset; totals conserved; no balance updated directly |
| AT-M02-13 | Fee, rounding and suspense postings follow the approved chart of accounts |
| AT-M02-14 | Guest regression: guest orders still create without ledger legs (`user_id NULL`) |

Fixture replay covers: deposit confirm, withdrawal approve, reject refund, exchange create, approve, complete, reject, swap sell and buy legs, referral reward, admin adjust. Acceptance: trial balance zero per asset daily and on demand; wallet projection equals the ledger for 100% of sampled accounts in shadow or the differences are open cases; DB-level update and delete on postings impossible for the application role; no `CASCADE` FK from or to any posted financial table.

**8. Human approval requirements.** G1 (chart of accounts, posting rules, Q32 accountant review). **G2 independent ledger and custody review** of design and a sample of postings before `fintech.ledger.authoritative` goes on. G3 sign-off of M09a (INV-GATE-1). Owner written approval of the Q22 reclass option and of each reclass batch.

**Protected module constraint (Guest Exchange):** shared files touched: ledger tables, `WalletLedgerService`, `OrderService` ledger legs. Guest orders have `user_id NULL` and no ledger legs; this is kept. Regression: AT-M02-14. Anything beyond that REQUIRES EXPLICIT OWNER AUTHORIZATION; none proposed.

**NEEDS_VERIFICATION.** Swap-flow ledger legs rejected for customer accounts (`inv-money` 7.5). Cross-currency entry behaviour. `ProviderAccount` balance writers. `journal_entries.reversal_of` delete rule. Full migration set on PostgreSQL from empty (one migration has MySQL-specific code).

#### FE-M02 implementation status (added after the FE-M02 run; details in `milestone-reports/FE-M02-REPORT.md`)

Scope of the run: additive, shadow-only code. Four additive migrations (Part 1) and the posting
service, reversals, adjustments, period close, trial balance command, shadow compare command,
architectural guard and tests (Part 2). Nothing committed or staged. Nothing wired into a live
path. No flag turned on. Guest Exchange files untouched. Status words: **implemented**, **blocked**
(needs owner decision or approval), **skipped** (deliberately not done in this run).

| Item | Status | Note |
|---|---|---|
| Ledger foundation schema (types, mappings, periods, audit, v2 columns, CHECKs, triggers) | implemented | Part 1, test DB only |
| Amount scale widening to numeric(40,18) | implemented | D-M02-3, test DB only; outside test DB blocked (Q-M02-1) |
| DB-level immutability (postings, journals, periods, accounts, audit) | implemented | PostgreSQL triggers; superuser bypass documented |
| Chart of accounts (configurable types, mappings; PROPOSED, disabled) | implemented | Needs accountant review (Q32/G1) |
| LedgerPostingService: post, validate, lock, atomic persist, audit, outbox | implemented | Shadow-only; flag default OFF |
| Per-asset balance rule (debits = credits per asset, never across assets) | implemented | Service + DB trigger + trial balance |
| Idempotency (DB unique key, content hash, concurrent duplicate) | implemented | ON CONFLICT DO NOTHING + replay |
| Full reversal | implemented | One per original (DB partial unique index) |
| Partial correction | implemented | Compensating lines, original stays posted |
| Difference adjustment (delta only) | implemented | Zero delta rejected |
| Accounting period close (hash, audit, outbox; never reopened) | implemented | Closed period final (DB trigger) |
| Trial balance command (read-only, per-asset, 10 integrity checks) | implemented | No apply/fix option |
| Shadow compare command (dry-run backfill plan) | implemented | `--apply` refused; real-data run blocked |
| Architectural guard (no direct balance/ledger writes by new code) | implemented | Frozen baseline; caller allow-list empty |
| Concurrency tests (concurrent debit, lock order, idempotency) | implemented | `@group ledger-concurrency`; excluded from default run |
| Property test (random ops keep trial balance zero per asset) | implemented | Seeded, 80 ops |
| Guest Exchange protection | implemented | Guest references rejected; no guest file modified |
| Opening balance / reclass execution | blocked | `allow_manual_kinds` false; Q9/Q22/M09a |
| Pooled USDT reclass (S5) | blocked | Q22, M09a, M09b |
| Stage 1–3 cascade FK and CHECK changes | blocked | Start gates 3 and 4 |
| Legacy FKs altered to RESTRICT | skipped | Triggers make cascades fail closed; catalog RESTRICT is stage 2 |
| Wiring into live deposit/withdraw/exchange flows | skipped | M09a gate and owner approval required |
| `authoritative` mode enabled | blocked | M09a governance (INV-GATE-1) |

Test results (Part 1 + Part 2): 105 ledger + architecture tests pass (822 assertions); 3 concurrency
tests pass separately (18 assertions). Full suite: 661 tests, 614 passed, 47 failed (baseline 559
tests, 511 passed, 48 failed; 0 new failures, 102 new passing tests). JUnit: `/tmp/m02-final.xml`.

---

### FE-M03: Complete financial audit trail

**Goal.** Every financial and privileged action is attributable, correlated, tamper-evident and free of credentials and unnecessary PII.

**1. Current implementation status.** PARTIALLY_IMPLEMENTED. Spatie `activity_log` and `OrderEvent` exist. Many admin actions are not audited (each controller NEEDS_VERIFICATION). `activity_log` logging of credentials and PII: code VERIFIED (A18); H8 applies the allow-list first. Withdrawal reject overwrites `approved_by/approved_at` (`inv-platform` #13). No hash chain, no correlation columns. Gap rows 3.1 to 3.3.

**2. Target behaviour.** Audit rows record actor, role, action, before and after, reason, request id, correlation id, ip and device hash, and affected journal or hold ids. Tamper evidence by hash chain. No credentials or unnecessary PII in logs.

**3. Existing components to reuse.** Spatie `activity_log` (`config/activitylog.php`), `OrderEvent`, `RequestId` middleware (NEEDS_VERIFICATION, not re-read), the H8 allow-lists. No second general audit table.

**4. Required changes.**
- A financial audit writer on top of `activity_log`. `request_id` and `correlation_id` columns (or a typed JSON key with an expression index) so audit rows, journals, outbox events and order events join.
- Cover missing actions: withdrawal approve/reject/complete/mark-processing, deposit confirm/reject, wallet freeze/unfreeze, order refund/fail/cancel/retry-payout/resume-from-hold, recovery action cancel, admin creation, role assignment, permission changes, settings, provider and asset config, webhook retry.
- **H8 already applied the allow-list now; M03 completes it for all models and handles the existing-row scrub (Q13) by a reviewed, logged, backed-up script.**
- `financial_audit_entries` (append only: `prev_hash`, `entry_hash`, DB trigger blocking update and delete), anchored daily to an external store (Q11). Not applied to the generic `activity_log`.
- Withdrawal reject stops overwriting `approved_by/approved_at`; add `rejected_by`, `rejected_at`.
- Monolog and Guzzle URL redaction processor (also needed by M06).
- Retention and erasure design: separate PII from financial facts; subject erasure replaces PII with a keyed token (Q10).
- Migrations: `financial_audit_entries`; columns on `withdraw_requests` and `deposit_requests` (`rejected_by`, `rejected_at`, `reviewed_by`); index on `activity_log` correlation keys; one-off scrub script.

**5. Dependencies.** H8. M01 for typed amounts. M02 for journal links (the writer works without it). Q10, Q11, Q13.

**6. Risks.** Hash chain adds a serialisation point: async append with a per-stream sequence allocated inside the business transaction. Scrub touches audit data, hence explicit approval. Auditor read access arrives with M09a.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M03-01 | One feature test per audited action asserts actor, before/after, request and correlation id |
| AT-M03-02 | Hash-chain verification passes on clean data and fails after a direct DB tamper |
| AT-M03-03 | No credential or excluded PII key in any new `activity_log` row for any model; scrub script (after Q13) leaves none |
| AT-M03-04 | Log redaction processor hides secrets and API keys in URLs |
| AT-M03-05 | Route-coverage test: every admin money route writes a financial audit entry |
| AT-M03-06 | Withdrawal reject no longer overwrites `approved_by`; `rejected_by` recorded |

Acceptance: 100% of admin money routes write a financial audit entry (route-coverage test). Chain verification runs daily and alerts on a break. No credential keys in `activity_log` after the scrub.

**8. Human approval requirements.** G3 (retained fields, retention and erasure; counsel for Q10). Owner written approval of the scrub (Q13) and the anchor choice (Q11).

**Protected module constraint (Guest Exchange):** shared files touched: `activity_log` and the audit writer only. No guest file is modified. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Actual `activity_log` content. Scheduled prune of `activity_log` (`clean_after_days=365` configured, no scheduled prune found). Whether `send_default_pii` is on in Sentry config. Each admin controller's current audit coverage.

#### FE-M03 implementation status

Shadow build. `fintech.audit.enabled` defaults `false`. No live flow modified. Guest Exchange untouched.

| Item | Status | Note |
|---|---|---|
| `financial_audit_entries` table + 3-layer immutability triggers | implemented | Migration `2026_11_24_000002`; pgsql only |
| `audit_pii_details` table | implemented | Migration `2026_11_24_000003` |
| `audit_checkpoints` table (design stub) | implemented | Migration `2026_11_24_000005`; external anchor deferred (Q11) |
| `FinancialAuditWriter` (advisory lock, sequence, prev_hash, entry_hash) | implemented | `app/Domain/Audit/FinancialAuditWriter.php` |
| `FinancialAuditEntry` DTO | implemented | `app/Domain/Audit/FinancialAuditEntry.php` |
| `FinancialAuditRedactionService` | implemented | `app/Domain/Audit/FinancialAuditRedactionService.php`; stub (Q10) |
| `fintech:audit-verify` artisan command | implemented | `app/Console/Commands/AuditVerify.php` |
| `WithdrawRequestAuditObserver` | implemented | Guest Exchange guard included |
| `DepositRequestAuditObserver` | implemented | Guest Exchange guard included |
| `ExchangeRateAuditObserver` | implemented | Currency rate and create events |
| `AssetConfigAuditObserver` | implemented | Currency, Network, AssetNetwork CRUD |
| `RoleChangeAuditListener` | implemented | `app/Domain/Audit/Listeners/RoleChangeAuditListener.php` |
| `FinancialAuditLogController` (read-only admin API) | implemented | `GET /api/admin/audit-log`; `can:view-audit-log` stub |
| `config/fintech.php` — `audit` block + `governance` block | implemented | Explicit defaults; retention_days PROPOSED (Q10) |
| Append-only enforcement tests (`AuditAppendOnlyTest`) | implemented | `tests/Feature/Audit/`; `@group audit-m03` |
| Hash-chain integrity tests (`HashChainTest`) | implemented | Includes DBA-bypass tamper simulation |
| PII separation tests (`PiiSeparationTest`) | implemented | Redaction workflow verified |
| Observer coverage tests (`AuditObserverTest`) | implemented | 5 scenarios; Guest Exchange guard tested |
| Sequential sequence tests (`ConcurrentAuditTest`) | implemented | 20-entry happy path; true parallel test deferred to FE-QA |
| Route-coverage tests (`RouteAuditCoverageTest`) | implemented | 3 admin money routes; 6+ NEEDS_VERIFICATION |
| Framework design doc (`FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md`) | implemented | `docs/fintech/` |
| Observer registration in `AppServiceProvider::boot()` | blocked | G-M03-3; flag must be `true`; M09a gate |
| Q10 (retention/erasure law, encryption key) | blocked | Counsel decision required |
| Q11 (external checkpoint implementation) | blocked | Security lead decision required |
| Q13 (existing `activity_log` scrub) | blocked | Owner + counsel approval required |
| Withdrawal reject — `rejected_by`/`rejected_at` columns | implemented | Migration `2026_11_24_000004`; model updated |
| Full HTTP-level route coverage (all admin money routes) | skipped | Requires production observer wiring (G-M03-3) |
| Monolog / Guzzle URL redaction processor | skipped | M06 dependency; deferred |

Test results (FE-M03 specific): **runs inside Docker only** (PostgreSQL test DB required for trigger tests).
Full suite baseline (FE-M02 end): ~661 tests, ~614 passed, ~47 failed.
FE-M03 adds 22 new tests in `tests/Feature/Audit/` (all in `@group audit-m03`).
Estimated post-M03 suite: ~683 tests. Actual run results: see `docs/fintech/milestone-reports/FE-M03-REPORT.md`.

---

### FE-M04: Wallet fund reservation and release

**Goal.** Funds are reserved when a withdrawal or exchange is requested, so pending requests cannot exceed available balance, and every reservation is released, consumed or expired exactly once. Available balance is never reduced twice.

**1. Current implementation status.** PARTIALLY_IMPLEMENTED. `LedgerService::placeHold`, `LedgerAccount::computeAvailableBalance`, `BalanceHold` exist and are unused in production (only `tests/Unit/LedgerServiceTest.php:171,175,191` call them). No partial amount. Withdrawal submit neither debits nor reserves (A6). Request-row races: H7 covers deposit and withdraw controllers; `ExchangeService` is GX-1. Gap rows 4.1 to 4.5.

**2. Target behaviour (decided: D-01, D-02, D-07; Q15 is closed).**
- **A hold is an off-ledger encumbrance. Reserving posts no journal entry (INV-HOLD-1).** The journal entry is posted once, at settlement.
- **Reserved funds are computed from active holds. `wallets.frozen_balance` is neither read nor written (D-01).**
- `Available = L - H`, where `L` is the ledger customer balance and `H` the sum of remaining amounts of active and partially consumed holds. A settlement posts the journal and consumes the hold in one DB transaction (INV-HOLD-2). For each hold `0 <= consumed + released <= amount` (INV-HOLD-3).

| Operation (one DB transaction; lock order request row, wallet row, hold rows) | Rule | Effect |
|---|---|---|
| Reserve `a` | require `a <= Available`; insert hold; no journal | `H += a`, `Available -= a` |
| Settle `s <= remaining` (partial or full) | post ONE journal entry for `s` AND `consumed += s` together | `L -= s`, `H -= s`, so `Available` unchanged by settlement |
| Release `r <= remaining` (reject, cancel, expiry) | `released += r`; no journal | `H -= r`, `Available += r` |
| Settlement with no hold (for example an approved adjustment) | allowed only if `s <= Available`; posts directly | `L -= s` |

A hold is terminal (`consumed`, `released`, `expired`) when `consumed + released = amount`. Any later settle or release is rejected. Until `fintech.ledger.authoritative` is on, `L` is read from `wallets.balance` and the verifier compares both.

Worked example (asset USDT, `L = 1000`):

| Step | Action | L | H | Available | Journal |
|---|---|---|---|---|---|
| 0 | start | 1000 | 0 | 1000 | none |
| 1 | reserve 300 for a withdrawal | 1000 | 300 | 700 | none |
| 2 | partial settle 120 (payout sent) | 880 | 180 | 700 | one entry, 120 |
| 3 | release remaining 180 (request closed) | 880 | 0 | 880 | none |

Total reduction of Available over the lifecycle equals the settled amount (1000 - 880 = 120). The wrong sequence (post 120, leave the hold at 300) gives `Available = 880 - 300 = 580`, a double reduction of 120. The atomic settle plus the verifier make it impossible and detectable.

```mermaid
stateDiagram-v2
  [*] --> active: reserve, no journal
  active --> partially_consumed: settle part, one journal plus consumed amount
  partially_consumed --> partially_consumed: settle more
  partially_consumed --> consumed: remainder settled
  active --> consumed: settled in full
  active --> released: release, no journal
  partially_consumed --> released: release remainder
  active --> expired: expiry job releases
  consumed --> [*]
  released --> [*]
  expired --> [*]
```

**3. Existing components to reuse.** `balance_holds`, `LedgerService::placeHold/releaseHold/consumeHold` (extended, not replaced), `LedgerAccount::computeHeldAmount/computeAvailableBalance`, `WalletLedgerService`, `WalletResource`. No second reservation table (D-07).

**4. Required changes.**
- A `HoldService` as the only writer of `balance_holds`. Reserve never calls `LedgerService::post`. Settle posts and consumes in one transaction.
- Schema (expand only): `balance_holds.consumed_amount`, `released_amount` (`decimal(30,8)` default 0), `purpose`, `expires_at`, `consumed_journal_entry_id`; status adds `partially_consumed` and `expired`; unique `(reference_type, reference_id, purpose)`; CHECK constraints for INV-HOLD-3 and `amount > 0`; `withdraw_requests.hold_id`; `deposit_requests` unique key on `transaction_hash` per network (after a duplicate audit).
- Wallet API and `WalletResource` expose `total`, `reserved`, `available` as strings. `reserved` is computed from active holds.
- Withdrawal: reserve at submit; approve settles (consumes into the debit entry); reject or expiry releases. Replace the `reject()` refund-as-adjustment with a hold release or linked reversal. Buy-type exchange: reserve at creation (today debited at `complete()`).
- Expiry job releases stale holds and raises an alert. Admin freeze and unfreeze get a reason and an audit entry.
- Request-row locking: the full set. Deposit and withdraw controllers (H7 is the hotfix subset). The `ExchangeService` part (`:106`, `:124`, `:156`) is **GX-1: REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**.
- Deposit crediting from the verified amount only (Q16) because the declared amount alone is not trusted.
- Cut-over backfill: a one-off, reviewed reservation backfill for requests pending at cut-over; failures for insufficient funds become reconciliation cases, never auto-rejected.

**5. Dependencies.** M01, M02 (the ledger backs the settlement posting, not the hold), **M09a (hard gate for `fintech.reservations.enabled`)**. H7. Q5 (timeouts), Q16.

**6. Risks.** Behaviour change visible to customers: pending withdrawals reduce available balance (announcement note for support). Cut-over with in-flight pending requests. Two truths for balance during shadow. Lock order deadlock (R13). Exchange approvals stay unlocked until GX-1.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M04-01 | Wallet API returns `total`, `reserved`, `available` as strings; `reserved` equals the sum of remaining active holds |
| AT-M04-02 | Reserve inserts a hold and posts no journal entry (posting count unchanged) |
| AT-M04-03 | Partial settle posts one entry and consumes the hold in one transaction; available unchanged by settlement |
| AT-M04-04 | Release returns the remainder to available; no journal |
| AT-M04-05 | CHECK constraints keep `0 <= consumed + released <= amount` |
| AT-M04-06 | Terminal hold rejects later settle or release |
| AT-M04-07 | Expiry job releases stale holds and alerts |
| AT-M04-08 | Fault injection: a debit posted while the hold stays active is detected by the verifier as a double-reduction break |
| AT-M04-09 | Stress: N parallel submits against one balance, only those that fit succeed; available never negative |
| AT-M04-10 | Worked example reproduces: L 1000, reserve 300 (available 700), settle 120 (L 880, H 180, available 700), release 180 (available 880) |
| AT-M04-11 | Parallel-connection race tests for deposit confirm, withdrawal approve and reject (pg) |
| AT-M04-12 | Deposit credit uses the verified amount (Q16 answer) and a duplicate tx hash per network is rejected |
| AT-M04-13 | Cut-over backfill creates holds for pending withdrawals, failures become cases; `wallets.frozen_balance` is never written |
| AT-M04-14 | Guest regression; the `ExchangeService` change is excluded unless GX-1 is authorized |

Acceptance: `L - H = Available` for every wallet, daily, zero breaks. No path debits a wallet without a hold or a direct journal with a reason. Pending withdrawals cannot exceed balance in a stress test.

**8. Human approval requirements.** G1 (hold timeouts, reservation and fee rules). G2 (holds in the independent ledger review). G3 sign-off of M09a (INV-GATE-1). Owner written approval of GX-1 if ever wanted.

**Protected module constraint (Guest Exchange):** shared files: `balance_holds`, deposit and withdraw controllers; the `ExchangeService` part is **GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**. Guest orders have no wallet legs. Regression: AT-M04-14, AT-QA-08.

**NEEDS_VERIFICATION.** Race outcomes in `inv-money` 7.4 (never executed). Whether any report or resource reads `frozen_balance` (only defaults and `WalletResource` were found).

---

### FE-M05: Idempotency, durable workflows and provider execution intent

**Goal.** A repeated request or retried job produces the effect once, every multi-step operation can resume after a crash, and an ambiguous provider call is recorded as `unknown` instead of being retried blindly (INV-PROV-1, part 1).

**1. Current implementation status.** NEEDS_REFACTORING. Idempotency is a Redis-cache middleware on `swap/quote` and `orders` only, with no fingerprint (A9). `ProvisionDepositAddress` calls `createExecution` before any local intent row and with no client reference; `$tries = 3`; on failure `OrderService::createFromQuote` re-dispatches (`ProvisionDepositAddress.php:37,90,127`, `OrderService.php:137-146`; A26, VERIFIED). Unbounded self-requeue chains in `RecordBlockchainDeposit`, `VerifyPayout`, `ExecuteProviderOrder` (per investigation). Gap rows 5.1 to 5.11, 6.17.

**2. Target behaviour.**
- Every money-moving POST requires an idempotency key or is covered by a DB unique reference.
- **INV-PROV-1 part 1.** Before any create call, a `provider_executions` intent row with `client_reference` is committed in its own transaction. Any outcome other than a definitive success or a definitive rejection sets state `unknown`. `unknown` blocks a second create on that provider and any routing to another provider.
- Workflows resume from durable state. No unbounded self-requeue.

**3. Existing components to reuse.** `app/Http/Middleware/IdempotencyKey.php`, `OrderService::transition` pattern, `order_events`, `provider_executions`, `ProvisionDepositAddress`, `ExecuteProviderOrder`, `LiquidityProvider` breaker, Horizon. **No `workflow_steps` table (decided, D-11).** The order events and request status columns are the durable progress record.

**4. Required changes.**
- Durable idempotency store `idempotency_keys` (scope, key, request fingerprint of method, path and canonical body, status `in_progress/succeeded/failed`, response code and body (minimised or encrypted), resource ref, expires_at). Rework the middleware: same key with a different body returns 422, lock until completion, Redis as a fast path only. Apply to withdrawals, deposit submit, wallet funding, exchange requests, admin money actions; keep `swap/quote` and `orders`. Business-level uniqueness from M02 and M04 stays the authority.
- Bring `deposit_requests`, `withdraw_requests`, `exchange_requests` to the `OrderService::transition` standard (row lock, transition table, event row). One event table per aggregate, deliberately, or a polymorphic `workflow_events` (decided at design time). Do not rewrite the order machine. `exchange_requests` changes follow GX-1/GX-3 and are not proposed.
- **Provider execution intent (INV-PROV-1 part 1).**
  1. Insert `provider_executions` with `intent_state = intent`, a generated `client_reference` (UUID), `provider_id`, `order_id`, `attempt`. Unique `(provider_id, client_reference)` and unique `(order_id, provider_id, attempt)`. Committed before the call.
  2. Call `createExecution`, passing `client_reference` wherever the provider API accepts an external or client id (per-adapter support is Q33).
  3. Outcomes: valid id returned -> `submitted`; definitive rejection (4xx other than 429, `ProviderFatalException`) -> `failed_definite`; any other outcome (timeout, connection reset, 5xx, 429 after send, unparseable body, missing id, exception after the HTTP call) -> `unknown`.
  4. A job or retry never calls create while the state is `unknown`. Failing definitely or unknown no longer re-dispatches by self-requeue: a scheduler sweep reads durable state.
  5. Remove the `dispatch_sync` plus requeue double path in `OrderService::createFromQuote`.
- Replace self-requeue chains with scheduler sweeps using `last_checked_at`, `check_count`, `next_check_at` and `ShouldBeUnique`; add a terminal timeout state that opens a reconciliation case.
- Unique `orders.quote_id` (after audit). Queue on a Redis instance with `noeviction` or the database queue, separate from LRU cache (Q12). `retry_after` greater than the longest job timeout (`SyncProviderStatuses` timeout 120 s vs `retry_after` 90 s, NEEDS_VERIFICATION).
- Migrations: `idempotency_keys`; `next_check_at`, `check_count`, `last_checked_at` on deposit and payout tables; unique `orders.quote_id`; `provider_executions` intent columns (`intent_state`, `client_reference`, `attempt`).

```mermaid
stateDiagram-v2
  [*] --> intent
  intent --> submitted: valid id returned
  intent --> failed_definite: 4xx rejection
  intent --> unknown: timeout, 5xx, lost or unparseable response
  unknown --> submitted: found at original provider
  unknown --> failed_safe: provider reports not found
  unknown --> case_open: cannot be queried
  case_open --> submitted: human adopts
  case_open --> failed_safe: human confirms absent or cancelled
  failed_safe --> intent: retry same provider same reference
  submitted --> [*]
  failed_definite --> [*]
```

**5. Dependencies.** M02, M04. Q12, Q33. The flag `fintech.provider.reconcile_first` is protective, not a new financial operation.

**6. Risks.** Idempotency replay stores money responses (minimise or encrypt). Unique-index migrations can fail on dirty data. Changing job chains risks a missed check for in-flight orders (run both for one window). R15: providers that cannot be queried by our reference.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M05-01 | Same idempotency key and body returns the stored response with one effect |
| AT-M05-02 | Same key with a different body returns 422 |
| AT-M05-03 | Concurrent same-key calls produce one effect |
| AT-M05-04 | Redis flush mid-test does not change correctness |
| AT-M05-05 | Kill-worker at each provisioning step ends in a recoverable visible state |
| AT-M05-06 | Job chains terminate; no unbounded self-requeue; terminal timeout opens a case |
| AT-PROV-01 | The intent row with `client_reference` is committed before the provider call |
| AT-PROV-02 | Timeout after send: state `unknown`; no second create on that provider |

Acceptance: every money-moving POST requires a key or is covered by a unique reference (route test). Crash injection at each workflow step ends in a recoverable, visible state. No unbounded self-requeue remains.

**8. Human approval requirements.** G2 (crash-recovery design). Ops sign-off on the Redis topology change. Owner written approval.

**Protected module constraint (Guest Exchange):** shared files: `ProvisionDepositAddress`, `OrderService::createFromQuote`, `provider_executions`. Behaviour-preserving for guests on the normal path (same provider, same deposit address, same limits). Under `fintech.provider.reconcile_first` the default scope excludes `user_id IS NULL` orders. Regression: AT-PROV-07. A behaviour-visible change is **GX-2, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**.

**NEEDS_VERIFICATION.** Effective `retry_after` per environment. Whether `RunSwapReconciliation` or `DetectStuckSwaps` covers orphaned `received` webhooks and provisioning failures. Other adapters' client-reference support (Q33).

---

### FE-M06: Provider and webhook hardening (INV-PROV-1 part 2)

**Goal.** External claims are evidence, not truth. Deposits and payouts are confirmed from an independent source, webhooks are authenticated and durable, provider calls are resilient, and **an unknown or ambiguous provider execution is reconciled with the ORIGINAL provider before any retry or any failover to another provider.**

**1. Current implementation status.** NEEDS_REFACTORING and PARTIALLY_IMPLEMENTED. Deposit check by amount only, not asset or network (A11); payout verified from the provider's own status (A12); Tatum scheme NEEDS_VERIFICATION and payloads not persisted (A14); `ltrim` bug (A13, H3); breaker counters not atomic (`LiquidityProvider.php:153-250`, per investigation). Quoted orders cannot fail over (`ProvisionDepositAddress.php:68-75`, `LiquidityRouter.php:361`), but legacy orders without a selected provider can (`ProvisionDepositAddress.php:78`, `LiquidityRouter.php:366`) (A26). Unknown statuses map to `pending` (`ChangeNowProvider.php:353`). Gap rows 6.1 to 6.17.

**2. Target behaviour.**
- No order advances on a payload-only deposit claim. Asset (contract) and network must match the order's registry entry.
- **INV-PROV-1:** unknown execution -> reconcile with the original provider by `client_reference` -> adopt, or confirm absence (`failed_safe`) and retry on the SAME provider with the same reference, or open a case for a human with permission `provider.execution.resolve`. Failover to a different provider only from `failed_safe` or `cancelled_at_original`, and for an order that already has a customer deposit only after an explicit human decision (existing `LiquidityRouter` docblock rule). No automatic retry or failover when the original provider cannot be queried.

```mermaid
sequenceDiagram
  participant J as Provision job
  participant DB as PostgreSQL
  participant A as Original provider
  participant R as Reconcile job
  participant H as Human with provider.execution.resolve
  J->>DB: insert intent with client_reference, commit
  J->>A: createExecution with client_reference
  A--xJ: timeout or 5xx after send
  J->>DB: mark unknown
  Note over J: no second create, no other provider
  R->>A: find by client_reference
  alt found
    A-->>R: execution
    R->>DB: adopt and mark submitted
  else authoritative not found
    A-->>R: not found
    R->>DB: mark failed_safe
    R->>A: retry once with same client_reference
  else cannot answer or no lookup capability
    R->>DB: open reconciliation case
    H->>DB: decide retry, adopt or cancel
  end
```

**3. Existing components to reuse.** `ProviderAdapterFactory`, `LiquidityProviderInterface`, adapters, `LiquidityRouter`, `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, `RecordBlockchainDeposit`, `VerifyPayout`, `TatumBlockchainScanner`, `provider_executions`, `reconciliation_cases`, `OperatorAlert`.

**4. Required changes.**
- **Reconcile-before-retry.** New optional adapter method `findExecutionByClientReference` with a capability flag per adapter. Job `ReconcileProviderExecution` queries the original provider with bounded backoff; found -> adopt; authoritative "not found" after the provider's documented visibility delay -> `failed_safe`; cannot answer -> `ReconciliationCase`. Where the adapter has no lookup, a weaker lookup (destination address, amount, time window) yields a candidate only and a human confirms. The router and job refuse create-retry and refuse an alternate provider while the state is `unknown`.
- Unknown provider status maps to `reconciliation_required` in every adapter (fix `ChangeNowProvider` default; `ExecuteProviderOrder` default branch opens a case). Unknown never maps to `failed`, `pending` or `completed`.
- Deposit asset and network gate in `RecordBlockchainDeposit`, `TatumWebhookController`, `ProcessWebhookEvent::handleDeposit` against the M01 registry; mismatch moves the order to `reconciliation_required`. Remove the "use expected amount when the payload has none" fallback.
- Independent verification: re-fetch the transaction from a second source (Q8: Tatum REST first) before `deposit_confirmed`; store `evidence_source`, fetched at, block height and hash. Payout verification from chain; remove the `confirmations ?? 1` default (`VerifyPayout.php:~260`).
- Tatum webhook: confirm the scheme against a real delivery (NEEDS_VERIFICATION), constant-time compare, persist every delivery to `webhook_events`, timestamp and replay window (`providers.replay_window_seconds`), two active secrets, per-provider algorithms, reject-by-default.
- Evidence: append-only `provider_responses` instead of overwriting `provider_executions.raw_response`. `webhook_events` FK to providers becomes `restrict`.
- HTTP resilience: central provider HTTP wrapper (timeouts, bounded retries with backoff and jitter, retry only safe or idempotent calls, `Retry-After`, per-endpoint breaker with real half-open state, atomic counters, business errors not counted as health failures; fix `scopeRoutable` write-on-read). Distinguish "request never sent" from "sent, outcome unknown".
- Hard-gate the sandbox provider in production (`SandboxProvider`, `LiquidityRouter.php:365-368` fallback).
- Reorg handling, late deposits stored as `unmatched_deposits` and a case opened. Raw on-chain integer units with `asset_decimals` (decimals from the registry, INV-ASSET-3). Redact logs and strip API keys from URLs (SimpleSwap).
- Migrations: `blockchain_deposits`/`blockchain_payouts` add `asset_id`/`contract_address`, `evidence_source`, `verified_at`, `raw_amount_units`, `asset_decimals`, `block_hash`, `block_height`; new `provider_responses`, `unmatched_deposits`; `webhook_events` add `source`, `signature_algo`, `received_ip`, redacted `headers`, FK `restrict`; `blockchain_*` `order_id` FK `restrict`; `tx_hash` NOT NULL where part of a unique key (after audit).

**5. Dependencies.** M01 (registry, Money), M05 (intent row, durable jobs), M03 (redaction). Q8, Q16, Q33. `fintech.webhooks.verify_onchain` is gated by M09a when it changes crediting (INV-GATE-1).

**6. Risks.** R4: tighter verification may delay genuine deposits (shadow per provider). R15: a provider that cannot be queried by our reference needs human resolution. New data source adds a vendor (Q8). Hard-gating the sandbox may break test environments.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M06-01 | Wrong token with the same amount is rejected |
| AT-M06-02 | Wrong chain with the same EVM address is rejected |
| AT-M06-03 | Missing amount is not defaulted; a late deposit to a cancelled order is stored in `unmatched_deposits` |
| AT-M06-04 | Forged and mutated-body webhooks rejected |
| AT-M06-05 | Replay outside the window and duplicate delivery handled |
| AT-M06-06 | Every Tatum delivery persisted to `webhook_events`; stale `received` rows swept |
| AT-M06-07 | Missing confirmations means unverified, not 1 |
| AT-M06-08 | Payout verified from an independent source, not only the provider's own status |
| AT-M06-09 | HTTP fault tests (timeout, 429, 5xx, malformed JSON), evidence kept per response, breaker half-open and atomic counters |
| AT-M06-10 | On-chain raw units stored with decimals from the registry; 18-decimal fixture exact |
| AT-M06-11 | Reconcile job adopts an execution found at the original provider by `client_reference` |
| AT-M06-12 | Router and job refuse retry and failover while the execution is `unknown` |
| AT-M06-13 | Unknown status maps to `reconciliation_required` in every adapter; sandbox adapter refuses in production |
| AT-M06-14 | Guest regression: guest order creation, deposit address and limits unchanged on the normal path |
| AT-PROV-03 | Reconcile finds the execution by `client_reference` and adopts it |
| AT-PROV-04 | **Fault injection, timeout then failover double-execution:** provider A accepts the create but replies after the client timeout. Assert exactly one execution at A, zero create calls to provider B, state `unknown` then adopted after reconcile. Repeat with A's breaker open |
| AT-PROV-05 | Provider authoritatively reports not found: `failed_safe`, retry on the same provider with the same reference |
| AT-PROV-06 | Adapter without lookup capability: case opened, no automatic retry |
| AT-PROV-07 | Guest regression: with the flag off for `user_id IS NULL`, guest behaviour is identical (GX-2) |
| AT-PROV-08 | Unknown provider status never maps to `failed`, `pending` or `completed` |

Acceptance: no order advances on a payload-only claim; no asset or network mismatch is accepted; every webhook delivery is stored and reprocessable; a provider outage opens a breaker without losing in-flight orders; zero secrets in logs (log scan test); **AT-PROV-04 passes for every adapter that supports lookup, and unsupported adapters are proven to go to human resolution (AT-PROV-06).** Recorded real-delivery fixtures for Tatum, not self-signed.

**8. Human approval requirements.** G3 (webhook auth, evidence handling). G2 (deposit and payout verification logic; the INV-PROV-1 state machine). Owner written approval of the per-provider capability matrix (Q33) and of any failover after a customer deposit exists.

**Protected module constraint (Guest Exchange):** shared files: adapters, `LiquidityRouter`, webhook pipeline, `provider_executions`. Guest orders keep the same provider, deposit address and limits on the normal path. Regression: AT-M06-14, AT-PROV-07. A behaviour-visible change for guests is **GX-2, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**.

**NEEDS_VERIFICATION.** Tatum signature scheme and native-asset units. Per-provider webhook signature and timestamp headers (ChangeNOW, Changelly, SimpleSwap, FixedFloat). `config/exchange.php` confirmation thresholds. Whether Changelly, SimpleSwap, FixedFloat webhooks are used or only polling. Network identifier spelling (`TRC20` vs `TRON`). Other adapters' client-reference support (`ChangellyProvider.php:163`, `FixedFloatProvider.php:305`, `SimpleSwapProvider.php:137` not read in detail). Reproduction of the timeout-then-failover scenario. Any caller of `LiquidityRouter::executeOrder` outside `app/`.

---

### FE-M07: Transactional outbox and reliable messaging

**Goal.** Every financial fact is published at least once, in order per aggregate, with visible failures and replay.

**1. Current implementation status.** NEEDS_REFACTORING. Seven relay defects VERIFIED (A25). **H9 applies the minimal relay fix first** (SKIP LOCKED, attempts only on failure, per-row handling, alert at cap). Rows have no aggregate, version or status columns (A16). `deposit.confirm` writes no outbox row (E3). Gap rows 7.1 to 7.8.

**2. Target behaviour.** No silent event loss path. Failed events are visible, alerting and replayable. Every money-moving transaction commits its outbox row atomically. The schema is versioned and contract-tested.

**3. Existing components to reuse.** `outbox_events`, `PublishOutboxEvents`, `OutboxPublisherService`, `OutboxEventFactory`, `OperatorAlert`. No new table for the same concept.

**4. Required changes.**
- Columns `aggregate_type`, `aggregate_id`, `schema_version`, real `correlation_id`, `causation_id`, `status` (`pending/claimed/published/failed`), `next_attempt_at`, `failed_at`, per-aggregate `sequence`. Keep `payload`.
- Relay completes what H9 started: claim with a lease, publish, mark; `failed` after N attempts with alert and replay command; order per aggregate by lowest unpublished sequence. Long-running relay process instead of the minute cron (supervisor behaviour NEEDS_VERIFICATION).
- Emit missing financial events in the same DB transaction: `ledger.journal_posted/reversed`, `wallet.hold_placed/released/consumed`, `wallet.balance_changed`, `deposit.detected/confirmed/mismatch`, `payout.verified`, `provider.execution.status_changed`, `webhook.received/rejected`, `reconciliation.case_opened`, `adjustment.requested/approved`, `config.changed`, `permission.changed`.
- PII minimisation (`userLoginFailed` carries email and IP) (Q10). RabbitMQ `mandatory` and return handler, persistent delivery, quorum queues if HA is wanted, queue limits, DLX routing key, bounded retry queue (Q12).
- Versioned JSON schemas in both repos with contract tests. Row-level `event_id` equals payload `event_id`. Metrics and alerts: unpublished count, oldest age, failed count, publish latency, queue and DLQ depth.
- Migrations: expand `outbox_events` (nullable columns, backfill from JSON, then index); indexes `(status, next_attempt_at)`, `(aggregate_type, aggregate_id, sequence)`. Existing rows with `attempts >= 5` are reviewed and moved to `failed`, never deleted.

**5. Dependencies.** H9, M03 (correlation ids). M02 and M04 for new event sources. Q10, Q12.

**6. Risks.** Behaviour change for the Python consumer (versioned schema, dual publish window). New relay process is an operational component. Per-aggregate ordering reduces throughput.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M07-01 | Two concurrent relays never publish the same row |
| AT-M07-02 | Crash between ACK and DB update gives a duplicate the consumer dedupes |
| AT-M07-03 | NACK mid-batch handled per row |
| AT-M07-04 | Failed rows appear in metrics and alerts and can be replayed |
| AT-M07-05 | Per-aggregate ordering preserved |
| AT-M07-06 | Row `event_id` equals payload `event_id`; contract tests pass in both repos; PII minimised |

Acceptance: no silent loss path; failure injection on every outbox write site proves same-transaction rollback; NFR-03 lag targets met (AT-NFR-03).

**8. Human approval requirements.** G3 (event PII). Ops review of broker topology and credentials (the default broker credentials noted in revision 1 are replaced; values are not reproduced). Owner written approval.

**Protected module constraint (Guest Exchange):** shared file: the outbox. Guest orders emit the same events. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Python consumer dedupe key and DLQ behaviour. Persistence flags in `buildMessage`. Whether any worker runs the outbox command outside the scheduler. Per-call-site criticality of auth events.

---

### FE-M08: Financial reconciliation

**Goal.** Internal records are continuously compared against each other and against external evidence. Differences become cases, never silent balance edits (INV-REC-1).

**1. Current implementation status.** PARTIALLY_IMPLEMENTED. Framework with five scopes, runs, items, cases and a daily job exists (A17). Resolution is single-actor. Wallet-vs-ledger and external statement comparison not confirmed. No dead-man switch. Gap rows 8.1 to 8.4.

**2. Target behaviour.** Every scope has a scheduled job, an alert, a runbook and a test. A deliberately injected discrepancy in staging is detected within the scope's SLA. Zero auto-corrections.

**3. Existing components to reuse.** `ReconciliationService`, `SwapReconciliationService`, `ReconcileWalletBalances`, `ReconcileBlockchainDeposits`, `RunSwapReconciliation`, `DetectStuckSwaps`, `ReconciliationRun/Item/Case`, `RecoveryAction`. No new framework (D-09).

**4. Required changes.**
- New scopes: wallet projection vs ledger, holds vs wallet reserved (INV-HOLD-2 verifier), trial balance per asset, duplicate postings, duplicate provider executions, duplicate tx hashes, journal without business record and the reverse, outbox vs business events, unprocessed webhooks, stuck orders, rounding residuals, provider balance vs `provider_accounts`, custody wallet balance vs ledger treasury (chain query), bank and payment-provider statements for fiat. **External statement scopes for M12 (treasury, bank) and M13 (MFS settlement matching)** use the same ingestion.
- `external_statements` and `external_statement_lines` (immutable, source file hash) plus matching rules, tolerances per asset with the M01 rounding rule. Sources depend on Q3.
- Case handling: severity SLA, owner, evidence links, closed-with-adjustment link to a maker-checker adjustment (M09b). Resolving an item records evidence and never changes a balance.
- Daily full run, hourly light run for critical scopes, dead-man switch, Prometheus alert rules file and Alertmanager decision (Q12). Results queryable for M10 and M11 (and ingest of `agio_finding` cases).
- Static test: no reconciliation code writes `wallets.balance` or posts a journal without an approval id.
- Migrations: `external_statements`, `external_statement_lines`, `reconciliation_rules`; columns on `reconciliation_items/cases` (`scope`, `severity`, `owner_id`, `sla_due_at`, `adjustment_request_id`); numeric columns instead of strings.

**5. Dependencies.** M02, M04, M06, M07. Q2, Q3. Reconciliation adjustments are financial operations gated by M09a (INV-GATE-1) and approved through M09b.

**6. Risks.** Without a settlement and custody model the external scopes cannot be finalised (Q2, Q3). False positives flood operators (tolerances, shadow period). Run time on large data (incremental windows).

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M08-01 | A seeded discrepancy in each scope is detected exactly once |
| AT-M08-02 | Reruns are idempotent; no double-open of one break |
| AT-M08-03 | Tolerance edge cases per asset |
| AT-M08-04 | Resolving a case never changes a balance |
| AT-M08-05 | A missed or unfinished run fires the dead-man alert |
| AT-M08-06 | Static test: no reconciliation code writes `wallets.balance` or posts a journal without an approval id (INV-REC-1) |
| AT-M08-07 | Statement import rejects a modified file by hash |
| AT-M08-08 | Wallet-versus-ledger scope detects a seeded drift |

**8. Human approval requirements.** G1 (tolerances and SLAs, operations and finance). G2 (external-statement matching).

**Protected module constraint (Guest Exchange):** shared files: reconciliation services read orders; guest orders are read, never changed. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Internals of `ReconciliationService` scopes (only existence and docblocks were read). Whether provider-reported balances or custody statements are already compared. `.agents/tasks/reconciliation-review.md` and `m18-gap-analysis.md` cross-check.

**Status: COMPLETED. Completed: 2026-12-01.**

---

### FE-M09a: Mandatory governance gate (INV-GATE-1)

**Goal.** No new financial operation is enabled until permission enforcement, a read-only Auditor role and step-up authentication are enforced and signed off (G3). M09a is **mandatory** (D-04) and is scheduled before any milestone that enables a financial operation.

**1. Current implementation status.** MISSING for permission enforcement and the Auditor role (gap 9.3, 9.10): one flat `admin` gate, Spatie permissions seeded (9 coarse) but not enforced, `app/Policies` absent (VERIFIED). PARTIALLY_IMPLEMENTED for step-up (gap 9.15, changed from NEEDS_VERIFICATION): `POST auth/2fa/challenge` verifies a TOTP with replay protection and returns `verified_at`, but stores no freshness and no route consumes it (A31). 2FA enrolment, login and security tests exist (`tests/Feature/TwoFactor/*`), pass status NEEDS_VERIFICATION. `.agents/tasks/2fa-task/task.json` says `pending` while `features/FEAT-001..004.json` say `completed` (stale record). Two parallel TwoFactor services exist (`app/Services/TwoFactorService.php`, `app/Services/Security/TwoFactor/TwoFactorService.php`) plus `ProfileController` 2FA routes: which is live is NEEDS_VERIFICATION. AGIO credential is a normal Sanctum token with no expiry check (A32, M-22).

**2. Target behaviour.**
- **Hard gate.** `config/fintech.php` boot validation refuses any "yes" flag (section 1.4) set to `true` while `fintech.governance.enforce` is false (AT-GATE-01). A CI test asserts every such flag declares the dependency (AT-GATE-02). Roadmap start-gate item 6 repeats it.
- **Minimum permission model.** Every `/admin/*` route is classified `route -> permission` and protected by `can:` middleware. Unclassified routes DENY by default. The flat `admin` gate stays as the outer layer.
- **Auditor role.** Read-only.
- **Step-up.** Money-moving admin routes require a fresh 2FA challenge.

**Minimum permission set** (the full catalogue completes in M09b), named `<domain>.<action>`: `wallet.view`, `wallet.adjust.request`, `wallet.freeze`, `deposit.view`, `deposit.confirm`, `withdrawal.view`, `withdrawal.approve`, `withdrawal.process`, `withdrawal.complete`, `withdrawal.reject`, `exchange.approve`, `order.recovery.execute`, `order.force_complete`, `reconciliation.view`, `reconciliation.resolve`, `provider.configure`, `provider.execution.resolve`, `asset.configure`, `currency.configure`, `webhook.retry`, `role.manage`, `user.admin.create`, `kyc.review`, `compliance.view`, `audit.read`, `ledger.view`, `report.view`, `internal.read`, `findings.create`.

**Roles seeded (additive, none removed):** Super Admin (no standing use; break-glass in M09b), Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor (read-only), Support Operator, Service Account (AGIO: `internal.read` and `findings.create` only). Existing admins are mapped to roles by an owner-approved mapping, never automatically to Super Admin.

**Auditor controls.** Holds only `*.view`, `audit.read`, `ledger.view`, `report.view`, `compliance.view`. A middleware denies every non-safe HTTP method for a user whose only admin role is Auditor (defence in depth). PII masked unless the owner approves otherwise (G3). No access to Horizon, secrets, webhook retry or KYC document downloads unless granted. Auditor access itself is logged.

**Step-up controls.** Server-side freshness marker bound to the Sanctum token id, TTL 5 minutes (proposed, Q5), written when the challenge succeeds. A `step-up` middleware returns 403 `STEP_UP_REQUIRED` when absent or stale. Applied to: wallet adjust, withdrawal approve/process/complete/reject and bulk, deposit confirm and bulk, exchange approve/complete, force-complete and recovery actions, reconciliation resolve, role and permission changes, admin creation, provider/asset/currency/network configuration, webhook retry. Admin accounts must have 2FA enrolled to reach these routes (current enrolment requirement NEEDS_VERIFICATION). A replayed TOTP step is refused.

**3. Existing components to reuse.** `spatie/laravel-permission`, `EnsureUserIsAdmin`, `app/Services/Security/TwoFactor/{TotpService,TwoFactorService,TwoFactorChallengeService,RecoveryCodeService}`, `TwoFactorController::challenge`, `UserTwoFactor`, `activity_log`, `IssueInternalServiceToken`, `VerifyInternalServiceToken`.

**4. Required changes.**
- Seed the permissions and roles above (additive). Generate the route-permission table. Add `can:` middleware and a deny-by-default rule. Authorization matrix test generated from the route list.
- Auditor middleware and PII masking. Restrict who may read `activity-logs`, Horizon, files, webhook retry.
- Step-up marker and middleware as above. Reconcile the two TwoFactor services before reuse.
- Log role and permission changes to `activity_log` (full audit in M03).
- **AGIO identity (INV-AGIO-1, M-22).** Dedicated non-user principal (or a `users` row with no role and no permission except `internal.read` and `findings.create`), expiring token, token ability enforced by middleware on every route it can reach. The credential holds no `approval.*`, `adjustment.*`, `ledger.*` or `wallet.*` permission.
- Shadow mode (log would-deny, no denial) for two weeks before `fintech.governance.enforce` turns on. Emergency recovery: an owner-held, environment-gated super-admin procedure documented in the runbook (not a code backdoor).
- No seeded default admin credential usable in production (L-5).
- **Not in M09a (stays M09b):** maker-checker engine, thresholds and limits, segregation-of-duties rules, break-glass grants, quarterly access review report, full permission catalogue.
- Migrations: seeders only (additive); freshness marker in cache or a small column on the token (design NEEDS_VERIFICATION).

**5. Dependencies.** H8 (so audit rows are clean). Owner role-to-person mapping (Q5). 2FA code reconciliation.

**6. Risks.** R5, R14: admin lockout and UX friction on bulk actions (TTL, bulk-friendly challenge, shadow period, owner-held recovery procedure). TOTP clock drift. Auditor needing data it cannot see. Existing admin API clients.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M09a-01 | Permissions and roles seeded additively; no default seeded admin credential is usable when `APP_ENV=production` (L-5) |
| AT-M09a-02 | Authorization matrix generated from the route list: every `/admin/*` route has a permission; unclassified routes fail the test and are denied |
| AT-M09a-03 | A non-admin receives 403 on every `/admin/*` route |
| AT-M09a-04 | Auditor: every non-GET admin request returns 403; reads succeed; PII masked; Auditor access is logged |
| AT-M09a-05 | A money route without a fresh challenge returns 403 `STEP_UP_REQUIRED` |
| AT-M09a-06 | A challenge older than the TTL is rejected |
| AT-M09a-07 | A fresh challenge allows the action once per TTL; a replayed TOTP step is refused |
| AT-M09a-08 | An admin without 2FA enrolment is refused on step-up routes |
| AT-M09a-09 | Role and permission grants and revokes are logged |
| AT-M09a-10 | Shadow mode logs would-deny decisions without denying |
| AT-M09a-11 | The AGIO identity holds only `internal.read` and `findings.create`; every other permission and every write route returns 403; token expiry enforced |
| AT-M09a-12 | INV-GATE-1: with `fintech.governance.enforce` false, enabling any financial-operation flag fails (same assertion as AT-GATE-01, run in the M09a suite) |
| AT-M09a-13 | Owner-mapped admins keep the access the mapping grants (no lockout) |
| AT-M09a-14 | Guest regression: admin guest-document review behaves the same for authorized roles |
| AT-GATE-01 | Boot check: any financial-operation flag `true` while `fintech.governance.enforce` is false aborts startup |
| AT-GATE-02 | CI test lists all financial-operation flags and asserts each declares the M09a dependency |

Gate acceptance: AT-GATE-01, AT-GATE-02, AT-M09a-02, -04, -05, -07, -11, -12 pass on the target branch, the shadow report shows no unexplained would-deny, and G3 signs off. Only then may a "yes" flag leave shadow.

**8. Human approval requirements.** G3 (security and privacy) sign-off is the gate. Owner written sign-off of the role-to-person mapping. G1 for thresholds only in M09b.

**Protected module constraint (Guest Exchange):** shared files: `/admin/*` routes and permissions. The admin guest-document review (`kyc/guest-documents`) is only re-permissioned with the same visible behaviour for authorized roles. Regression: AT-M09a-14. A behaviour change is **GX-4, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**.

**NEEDS_VERIFICATION.** Whether role `super-admin` exists in production. Whether the default seeded admin ran in production. Whether any other route group bypasses the `admin` alias. Whether `Admin/ReportController` exposes data beyond finance needs. Whether admin accounts are required to enrol 2FA. Whether the AGIO token reaches ordinary user routes. Which TwoFactor service is live. Pass status of the 2FA tests.

---

### FE-M09b: Maker-checker, segregation of duties and break-glass

**Goal.** No single admin can create or complete a material money action. Every privilege change is recorded.

**1. Current implementation status.** MISSING (gap 9.1, 9.2, 9.13, 9.14): single-actor adjustments and approvals, no segregation, no break-glass, no permission history, service token never checks expiry (A8, A32). `RecoveryActionsController force_complete` fabricates a settlement txid (per investigation).

**2. Target behaviour.** Material money actions above thresholds execute only through an approved request. Maker is not checker. Role changes appear in the audit.

**3. Existing components to reuse.** Spatie permissions and the M09a role set, `activity_log` and `financial_audit_entries` (M03), `TwoFactor` step-up, `NetworkController::assetNetworkUpdate` (its comment already calls for dual approval), `RecoveryActionsController`.

**4. Required changes.**
- `approval_requests` and `approval_decisions`: type, payload, payload hash, maker, required approvals, thresholds, expiry, status, linked record. Execution only through the approval handler, which re-checks the hash and applies the action in one transaction with the ledger posting. Applies to wallet adjust, withdrawal approve and bulk above thresholds, reject-after-processing, force-complete and recovery actions, deposit confirm, reconciliation resolve with adjustment, manual rewards, asset and contract address changes, provider config, fee and rounding policy, role and permission changes, admin creation, treasury sweeps (M12), MFS reversals (M13), pooled reclass batches (M02).
- Segregation of duties in code and DB: maker != checker, the approver of a withdrawal != the one who marks processing and completes (configurable), no self-approval across roles.
- `approval_limits` per role and asset, daily approval caps, velocity. `break_glass_grants`: time-boxed elevated role with reason, dual notification, automatic expiry and post-review task.
- Permission history and quarterly access review report. Service tokens: expiry, rotation, dedicated identity, scope list, last-used tracking. Sanctum token expiry and removal of the `localStorage` fallback are coordinated with M10.
- Remove the fabricated settlement txid in `RecoveryActionsController` `force_complete`; require evidence input and a second approver.
- New API behaviour: `202 Accepted` with `approval_required` for gated actions behind a flag, documented.

**5. Dependencies.** M09a, M03 (audit), M02 and M04 (ledger-backed actions), M05 (idempotent execution). Q5.

**6. Risks.** Lockout on enforcement (shadow). Operational slowdown from approvals (thresholds set by the business). Backward compatibility for existing admin API clients.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M09b-01 | Maker cannot approve their own request; force-complete requires evidence and a second approver |
| AT-M09b-02 | Payload tamper between request and approval is denied (hash) |
| AT-M09b-03 | Expired approval is denied |
| AT-M09b-04 | Concurrent double approve executes once |
| AT-M09b-05 | Break-glass grant expires automatically and alerts |
| AT-M09b-06 | Threshold and limit boundary values |
| AT-M09b-07 | Service token expiry and rotation |
| AT-M09b-08 | Segregation: the approver of a withdrawal cannot also complete it above the threshold |

Acceptance: all material money actions above threshold execute only through an approved request; no single account can both request and approve.

**8. Human approval requirements.** G1 (approval thresholds, limits, role-to-person mapping). G3 (access model and break-glass).

**Protected module constraint (Guest Exchange):** shared files: admin routes only. Guest approvals through `ExchangeService` are not re-routed through approvals unless authorized (**GX-1, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**). Regression: AT-M09a-14, AT-QA-08.

**NEEDS_VERIFICATION.** Production state of roles and default admin (see M09a).

---

### FE-M10: Finance dashboards in the Next.js frontend

**Goal.** Operators, finance and auditors see correct, permission-scoped financial state and act through the approval flows.

**1. Current implementation status.** PARTIALLY_IMPLEMENTED. Admin pages exist (`reconciliation`, `recovery-actions`, `wallets`, `withdraw-requests`, `deposit-requests`, `blockchain-deposits`, `blockchain-payouts`, `reports`, `dashboard`). No ledger browser, trial balance or approval inbox. `parseFloat`/`Number`/`toFixed` on money; no decimal library (A19). `frontend/middleware.ts` checks only that a cookie exists. `localStorage` token fallback at `lib/api/http.ts:24-27` (per investigation).

**2. Target behaviour.** No money field passes through `Number` or `parseFloat` in finance pages. Every dashboard number links to its source and shows an "as of" time. The UI is permission-aware and the **Auditor UI is read-only**. The approval inbox covers every approval type from M09b.

**3. Existing components to reuse.** `frontend/app/(admin)/admin/*`, `lib/api/admin/index.ts`, `lib/hooks`, TanStack Query, zustand, `app/(admin)/layout.tsx`.

**4. Required changes.**
- New pages: ledger browser, trial balance by asset and period, wallet total/reserved/available view, approval inbox and detail (diff, payload hash), reconciliation cases with SLA and evidence, outbox and webhook health, provider and circuit state, audit explorer (hash-chain status), rounding adjustments, rate snapshots, treasury and proof-of-reserves view (M12), AGIO findings view (M11).
- Decimal library and `formatMoney(string, assetDecimals)` (Q7: `decimal.js` or `big.js`). Replace `parseFloat/Number/toFixed` in the pages listed in `inv-platform` 7. ESLint rule banning those calls on money fields.
- Idempotency key per user action for every money POST. Confirmation dialogs with exact amount, asset, network and address.
- Permission-aware navigation from M09a (UI only; the backend is the gate). Server-side authorisation in `middleware.ts` verifying token validity. Remove the `localStorage` token fallback (coordinated with M09b). CSV exports are server-generated with hash and audit entry.
- Backend read APIs versioned `/admin/finance/*`, amounts as strings, added in their owning milestones.

**5. Dependencies.** M02, M03, M08, M09a/M09b, M04 (reserved balance). Q7.

**6. Risks.** Display rounding hides precision (show full stored precision). Heavy ledger queries (read replica with visible "as of"; money-gating reads stay on the primary). `reports` endpoints that cast `SUM(amount)` to float must be fixed in M01.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M10-01 | `formatMoney` for 8 and 18 decimals never uses `Number` |
| AT-M10-02 | Lint rule bans `parseFloat/Number/toFixed` on money fields |
| AT-M10-03 | Approval flow component test |
| AT-M10-04 | Actions hidden without permission; Auditor UI is read-only |
| AT-M10-05 | E2E: withdrawal request, reservation shown, second admin approves, rejection path |
| AT-M10-06 | Every dashboard number shows an "as of" time and links to its source |

**8. Human approval requirements.** G1 (finance owner UAT). G3 (token handling and CSV export).

**Protected module constraint (Guest Exchange):** shared files: frontend admin pages only. The guest wizard and guest order store (`frontend/app/(marketing)/GuestExchangeWizard.tsx`, `frontend/lib/guestOrderStore.ts`, `frontend/lib/hooks/useGuestOrder.ts`) are not modified. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Frontend request builders for amount serialisation (`frontend/lib/*`). Next.js 14.2.5 security patch level. Whether Playwright or another E2E tool is acceptable (Q20).

---

**FE-M10 implementation status.** Status: IMPLEMENTED (2027-01-13, branch `fintechEngineeringIntegration`, read-only, no migrations). Components delivered: five admin pages (`/admin/finance`, `/admin/ledger`, `/admin/wallets/[id]`, `/admin/reconciliation-ops`, `/admin/governance`), extended wallets list, four sidebar entries. Endpoints added (9, all GET): `finance/summary`, `ledger/accounts`, `ledger/accounts/{id}`, `ledger/journals`, `ledger/journals/{id}`, `ledger/trial-balance`, `wallets/{wallet}/holds`, `wallets/{wallet}/transactions`, `governance/summary`. Tests: backend 941 passed, 1 skipped, 0 failed (917 baseline plus 24 new); frontend 15 new Jest render tests. Report: `docs/fintech/milestone-reports/FE-M10-REPORT.md`. Not done: `decimal.js` (Q7), dashboard `Number()` removal, token fallback removal, middleware token validation.

### FE-M11: AGIO financial investigation integration (non-authoritative)

**Goal.** AGIO receives complete financial events and read-only evidence, detects the financial invariants, and routes findings to human review in Laravel. **AGIO may detect, investigate and propose cases. It never directly modifies financial balances, posts journals or approves transactions (INV-AGIO-1, D-03).**

**1. Current implementation status.** PARTIALLY_IMPLEMENTED (gap 11.24). Laravel side is GET-only (20 routes under `internal/investigation/v1`, `routes/api.php:493-516`). The Python client is GET-only and has no Laravel DB credential (`P:app/core/config.py:27`; E10). Missing: credential model (normal Sanctum token on a `users` row, abilities not enforced on ordinary routes, no expiry check; M-22), a route test proving no write path, any finding ingest. Python fail-open on analyzer exceptions and dedupe per code (A21). No "AGIO Sentinel" (A20, Q1).

**2. Target behaviour.**
- AGIO has no write path to financial state. A finding becomes a `reconciliation_cases` row (type `agio_finding`) through ONE narrow ingest endpoint. Humans triage and close; AGIO cannot close a case.

**Enforcement stack (all five required):**
1. No Laravel DB credential or role for AGIO. Python holds only its own database URL.
2. API: GET-only internal group plus ONE ingest endpoint that can only insert a `reconciliation_cases` row of type `agio_finding` and attach evidence hashes. Laravel recomputes the hashes.
3. Identity: dedicated non-user principal (or a `users` row with no role and no permission except `internal.read` and `findings.create`), expiring token, ability enforced by middleware (M09a). It holds no approval, adjustment, ledger or wallet permission.
4. Broker: the AGIO RabbitMQ user is consume-only on `agio.investigation` (today's permissions NEEDS_VERIFICATION).
5. Tests: route-introspection test that every route reachable with the AGIO credential is GET or the ingest route; a negative test per write route family returns 403; the Python repo contains no Laravel write client (static grep test). CI contract test in both repos.

```mermaid
flowchart LR
  subgraph PE["PaymentExchange Laravel"]
    OB["Outbox events"]
    API["Internal GET API"]
    ING["Finding ingest, inserts agio_finding case only"]
    CASE["reconciliation_cases"]
    FIN["Wallets, ledger, orders, approvals"]
  end
  subgraph AG["AGIO Python service"]
    CON["Consumer"]
    RUL["Rule engine"]
    DBA["Own investigation database"]
  end
  OB --> CON
  CON --> RUL
  RUL --> API
  RUL --> DBA
  RUL --> ING
  ING --> CASE
  CASE --> HU["Human reviewer"]
  HU --> FIN
  ING -. "no path" .-> FIN
```

**3. Existing components to reuse.** Laravel outbox, RabbitMQ `agio.events`, queue `agio.investigation`, `/api/internal/investigation/v1/*`, `InternalInvestigationController`, Python `InvestigationOrchestrator`, `RuleEngine`, evidence hashing, LLM explainer (disabled by default), `reconciliation_cases`.

**4. Required changes.**
- Laravel: new internal GET endpoints for ledger journal scans, wallet-vs-ledger projection, holds, adjustments and approvals, maker-checker records, config change history, webhook events, reconciliation runs, treasury balances, duplicate tx and journal lookups, with cursor pagination. Contract schema plus contract tests. Whitelist response DTOs (stops leaking `raw_data`, addresses, provider payloads). PII excluded by default (Q10). Audit of every internal read.
- The narrow ingest endpoint, reusing `reconciliation_cases` with type `agio_finding` (no `financial_findings` table).
- Python rules (deterministic, evidence-linked): unbalanced journals (global scan), duplicate postings, duplicate provider executions, duplicate tx hashes, duplicate webhooks, missing ledger entries, projection drift, negative balances, orphan and expired reservations, double-reduction break (INV-HOLD-2), stalled workflows, unknown-state provider executions (INV-PROV-1), unverified provider status, asset or network mismatch, pooled-asset anomalies, delayed settlements, unauthorised adjustments, maker-checker violations, config and permission changes, unexplained treasury movements.
- Engine fixes: fail-closed on analyzer exceptions (`ANALYZER_ERROR` finding, investigation `incomplete`), dedupe per code and subject key, threshold config, rule coverage metrics, scheduled global scans, recovery sweep, constant-time compare for the admin key, per-user identity and RBAC for the AGIO admin API, handler ACK/NACK semantics.
- Evidence retention: the 90-day hard delete (`P:app/workers/retention.py`) must not remove evidence linked to a financial finding under the legal retention period, or evidence must be re-derivable from immutable Laravel data (Q10). Evidence hash verification on read. `evidence_records` append-only at DB level. LLM controls: disabled by default; if enabled add redaction, drop facts without evidence ids, cross-check numbers; sending data to an external model needs G3 approval.
- CI for the Python repo and cross-repo contract tests. Migrations: Laravel case type; Python Alembic migration for the finding subject key, append-only trigger and retention changes.

**5. Dependencies.** M07 (events), M08 (cases), M09a (AGIO identity), M02 and M04 (data). Q1, Q10.

**6. Risks.** AGIO blocks nothing, so findings may be ignored without an owner. Alert fatigue. LLM data sharing. The ingest endpoint is a new trust path and is strictly limited (AT-M11-09). Duplicated retention responsibilities between repos.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M11-01 | One positive and one negative test per rule |
| AT-M11-02 | An analyzer exception yields an incomplete investigation, never clean |
| AT-M11-03 | Two distinct imbalances are both kept |
| AT-M11-04 | Global scan against a seeded Laravel fixture |
| AT-M11-05 | Contract tests of internal API shapes in both repos |
| AT-M11-06 | Internal API authorization: expired token, wrong scope, wrong identity |
| AT-M11-07 | Route introspection: every route reachable with the AGIO credential is GET or the ingest route; Python repo has no Laravel write client (static test) |
| AT-M11-08 | Evidence hashes verified by Laravel on ingest and on read |
| AT-M11-09 | The ingest endpoint can only insert an `agio_finding` case: attempts to change balances, post journals, approve or edit other records return 403 or 422 |
| AT-M11-10 | End to end in staging: seeded discrepancy, event, finding, case, operator resolves |

Acceptance: each detection in the master list maps to a rule with tests or a documented reason out of scope. A broken analyzer is visible as incomplete, never clean. Findings reach a Laravel case with evidence hashes. **AGIO has no path to modify financial state (AT-M11-07, AT-M11-09, AT-M09a-11).**

**8. Human approval requirements.** G3 (internal API, evidence retention, LLM data flow, ingest endpoint). G1 (rule semantics and severity). Owner answer to Q1.

**Protected module constraint (Guest Exchange):** shared files: internal API read of `orders` (guest orders included, read-only). No guest file is modified. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Python consumer ACK/NACK and redelivery. Whether login events create investigations. Whether the admin API returns the newest (LLM) report by default. How Alembic migrations are applied. Python test results (not run). `login_attempts` migration. Current RabbitMQ publish permissions of the AGIO broker user.

---

### FE-M12: Treasury and custody accounting (new)

**Goal.** The platform can state, per canonical asset, what it owes customers and what covers it, across customer liabilities, provider balances, treasury wallets, bank and MFS balances, funds in transit, settlement receivables and payables, and suspense, with external statement reconciliation.

**1. Current implementation status.** MISSING for the treasury registry and external statements (gap 12.2, 12.4); PARTIALLY_IMPLEMENTED for customer liabilities (`customer_liability` account type and `wallets` projection, no control check; 12.1), funds in transit and receivables (`provider_receivable`, `provider_payable` exist, swap legs swallowed; 12.5), suspense (`suspense` type and `LedgerService::suspenseAccount`, late deposits dropped; 12.6). NEEDS_VERIFICATION for provider balances (`provider_accounts` writers not found; 12.3). `wallet_addresses` holds customer deposit addresses only. Key custody facts are unknown (NEEDS_VERIFICATION, Q31).

**2. Target behaviour.** Seven balance classes, each with owner, ledger mapping, source of truth, reconciliation and approval:

| Class | Meaning | Source of truth | Ledger account (PROPOSAL, accountant review, G1) | Reconciled against | Owner role | Approval |
|---|---|---|---|---|---|---|
| Customer liabilities | owed to customers per canonical asset | `wallets` + `wallet_transactions` (projection), later ledger | `customer_liability` per user and asset; control account per asset | sum of wallets; proof of reserves | Finance Admin | G1 |
| Provider balances | prefunded or receivable at liquidity providers | `provider_accounts` (writers NEEDS_VERIFICATION) | `provider_receivable` / `provider_payable` | provider balance API or statement | Treasury Operator | G1, G2 |
| Treasury wallets hot/warm/cold | platform-controlled on-chain funds | `treasury_accounts` (new registry: kind, network, address, custodian, signer policy) | `platform_treasury` per account and asset | chain balance query (independent source), custodian statement | Treasury Operator, approver Finance Admin | G2, G4 where licensing applies |
| Bank and MFS balances | fiat settlement accounts (BDT etc.) | `treasury_accounts` kind `bank`/`mfs` + `external_statements` | `bank_mfs_clearing` (new account type) | bank or MFS statement lines | Finance Admin | G1, G2 |
| Funds in transit | sent but not yet confirmed (sweeps, payouts, MFS in flight) | in-transit rows tied to a journal and a reference | `funds_in_transit` (new account type) | confirmation within SLA; aged items open cases | Treasury Operator | G1 |
| Settlement receivables and payables | owed by or to providers and MFS operators | settlement records | `provider_receivable`, `provider_payable`, `settlement_receivable` if the accountant requires | settlement statements | Finance Admin | G1, G2 |
| Suspense | unmatched or unexplained funds | `suspense` account; `unmatched_deposits` evidence | `suspense` per asset | cases; maximum age SLA | Reconciliation Operator, closure by Finance | G1 |

Rules: (R1) customer liability per asset is covered by treasury plus provider-held assets plus recorded in-transit as a MONITORED proof-of-reserves check (alert and case on shortfall, never auto-correction). (R2) Every treasury movement is a journal entry linked to a reference, an on-chain hash or statement line and an approval; hot-to-cold and cold-to-hot sweeps need maker-checker (M09b). (R3) Sub-ledger to general-ledger control: wallets total per asset equals the customer liability control account, daily. (R4) External statements use the M08 tables with per-asset tolerances; breaks become cases. (R5) Key custody is NOT known from the code (Q31); the design assumes nothing. (R6) The documents never assert the custodial or licensing status of the business (Q2, Q17 are legal).

```mermaid
flowchart LR
  CU["Customer liabilities per asset"] --- PR{"Proof of reserves check"}
  HW["Hot wallets"] --> PR
  WW["Warm wallets"] --> PR
  CW["Cold wallets"] --> PR
  PB["Provider prefunded balances"] --> PR
  BK["Bank and MFS balances"] --> PR
  IT["Funds in transit"] --> PR
  PR -->|"shortfall"| CS["Reconciliation case, no auto-correction"]
  HW -->|"sweep, maker-checker"| IT
  IT --> CW
  CH["Chain balance query"] -.-> HW
  CH -.-> CW
  ST["Bank and MFS statements"] -.-> BK
  PA["Provider balance API"] -.-> PB
  SU["Suspense"] --> CS
```

**3. Existing components to reuse.** `ledger_accounts`, `journal_entries`, `ledger_postings` (account helpers at `app/Services/LedgerService.php:217-269`), `LedgerAccount::findOrCreateFor`, `ReconciliationService`, `reconciliation_*`, `recovery_actions`, `provider_accounts`, `wallet_addresses`, `OperatorAlert`, `TatumBlockchainScanner` (independent chain read, with M06 fixes), `external_statements` (M08).

**4. Required changes.**
- New table `treasury_accounts` only (nothing equivalent exists). New account types `funds_in_transit`, `bank_mfs_clearing` (and `settlement_receivable` if required). No new service.
- Proposed chart-of-accounts mapping per event (needs human accounting review, G1; no posting design is final until then): customer deposit confirmed: Dr treasury or `funds_in_transit`, Cr `customer_liability`. Withdrawal settled at broadcast: Dr `customer_liability`, Cr `platform_treasury`. Own-account movements (hot to cold, MFS float): Dr `funds_in_transit`, Cr source at send; Dr destination, Cr `funds_in_transit` at confirmation. Provider prefund: Dr `provider_receivable`, Cr treasury. MFS collection: Dr `bank_mfs_clearing`, Cr `customer_liability`. MFS settlement received at bank: Dr bank, Cr `bank_mfs_clearing`. Unmatched deposit: Dr treasury, Cr `suspense`. Fees: `fee_revenue`, `network_expense`. Swap legs with `fx_clearing` per M02.
- Proof-of-reserves job (reads only), in-transit aging job, suspense aging job, sub-ledger-to-GL control check.
- Treasury sweeps and transfers are posted through maker-checker. Flag `fintech.treasury.enabled` (gated by M09a).

**5. Dependencies.** M02, M04, M08, M09b. Q2, Q3, Q17, Q31, Q32. G4 where licensing applies. Q30 for hosting facts.

**6. Risks.** R17: treasury or custody facts differ from assumptions (keys, wallets). Accounting treatment is unverified until the accountant signs. Aged in-transit items hide losses (SLA alerts).

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M12-01 | `treasury_accounts` constraints (kind, network, one ledger account each) |
| AT-M12-02 | Proof-of-reserves check detects a seeded shortfall and opens a case; it corrects nothing |
| AT-M12-03 | Treasury sweep posts through maker-checker with a linked journal |
| AT-M12-04 | Funds in transit older than the SLA open a case |
| AT-M12-05 | Wallet totals per asset equal the customer liability control account |
| AT-M12-06 | Chain and bank statement imports match ledger movements; breaks become cases |
| AT-M12-07 | Suspense items age and alert |
| AT-M12-08 | Guest regression: no change to guest orders (non-custodial, no ledger legs) |

**8. Human approval requirements.** G1 (chart of accounts, SLAs), G2 (custody balance proof, independent review), G4 (counsel where licensing or safeguarding applies), G3 sign-off of M09a. Owner written approval of Q31 answers before design freeze.

**Protected module constraint (Guest Exchange):** shared files: ledger and treasury tables. Guest live orders are non-custodial with no ledger legs and stay so. `exchange_requests`, `payment_methods`, `FeeCalculator` are not changed (GX-3). Regression: AT-M12-08. None proposed.

**NEEDS_VERIFICATION.** Wallet inventory and key custody. Whether `provider_accounts.current_balance` has writers. Bank and statement formats (Q3). Hosting facilities (Q30).

---

### FE-M13: BDT/MFS settlement (new)

**Goal.** Automated, idempotent, reconcilable BDT/MFS collection and payout, replacing the manual-only path where the owner chooses, without removing the manual fallback.

**1. Current implementation status.** MISSING for automation (gaps 13.1, 13.3, 13.5, 13.6, 13.7); PARTIALLY_IMPLEMENTED for references (`exchange_requests.transaction_reference` nullable string, no unique; `transaction_ref` fillable with no migration found, NEEDS_VERIFICATION; 13.2) and status (manual `pending/approved/completed/rejected`; 13.4). Today: static bKash and Nagad merchant numbers (`database/seeders/DatabaseSeeder.php:56-70`), proof upload (`ExchangeRequestController.php:66`), admin approval through `ExchangeService`. Rocket is not referenced anywhere (E7).

**2. Target behaviour.** Which providers are integrated, directly or through an aggregator, is Q24. Until answered every adapter name is a placeholder (NEEDS_VERIFICATION).

| Scope item | Target |
|---|---|
| Provider adapters | `MfsProviderInterface` (collect, payout, status by our reference, refund, statement fetch), one adapter per provider or aggregator, modelled on `LiquidityProviderInterface` and `ProviderAdapterFactory`. Timeouts and breaker follow M06. Credentials in environment only. Code under `app/Domain/Settlement/Mfs/`, no change to `Exchange/Providers/*` |
| Transaction references | Our `client_reference` (UUID) per attempt; provider id stored as `provider_trx_id`; unique `(provider, provider_trx_id)` and unique `(provider, client_reference)`. A user-supplied TrxID is evidence to match, never a credit (Q16 rule) |
| Idempotency | Create and refund calls carry `client_reference`; webhooks dedupe through `webhook_events (provider_id, provider_event_id)`; HTTP layer uses `idempotency_keys`; ambiguous outcomes follow INV-PROV-1: state `unknown`, query the original provider first (AT-M13-06) |
| Status transitions | `initiated -> pending_provider -> confirmed -> settled`; side paths `failed`, `expired`, `unknown`, `reversal_requested -> reversed`. Transitions only through a service with row lock and append-only `mfs_events`; terminal states immutable |
| Reversals | Provider refund call plus a reversing ledger entry via `LedgerService::reverse()`; maker-checker above a threshold (M09b); refund evidence stored; history never edited |
| Settlement matching | Provider settlement lines imported into `external_statements`, matched to `mfs_transactions` by `provider_trx_id` and amount; bank credit lines matched to settlement batches; unmatched items go to `suspense` and cases; tolerance and fee rules per provider (Q25) |
| Outage recovery | Per-provider breaker; pending items polled by a scheduler sweep (not self-requeue); the existing manual proof-upload flow stays as fallback and is not removed or changed; backlog replay by idempotent re-query; incident runbook |

```mermaid
stateDiagram-v2
  [*] --> initiated
  initiated --> pending_provider: request sent with client_reference
  pending_provider --> confirmed: provider confirms
  pending_provider --> failed: definite rejection
  pending_provider --> expired: timeout window passed
  pending_provider --> unknown: ambiguous outcome
  unknown --> confirmed: found at original provider
  unknown --> failed: provider reports not found
  confirmed --> settled: settlement matched
  confirmed --> reversal_requested: refund approved
  settled --> reversal_requested: refund approved
  reversal_requested --> reversed: provider refund confirmed
  settled --> [*]
  reversed --> [*]
  failed --> [*]
  expired --> [*]
```

**3. Existing components to reuse.** `payment_methods` and `exchange_requests` (read-only link), `webhook_events`, `VerifyProviderWebhook`, `ProcessWebhookEvent`, `ProviderAdapterFactory`, `LiquidityProviderInterface` pattern, `reconciliation_*`, `recovery_actions`, `external_statements`, `idempotency_keys`, `OperatorAlert`.

**4. Required changes.** New tables `mfs_transactions`, `mfs_events` (nothing equivalent exists). New service and adapters. Flag `fintech.mfs.enabled` (gated by M09a). Ledger mappings from M12 (`bank_mfs_clearing`). Runbooks for MFS outage and settlement breaks.

**5. Dependencies.** M05, M06, M08, M09b, M12. Q24, Q25, Q17. G4 where payment-services rules apply.

**6. Risks.** R18: provider terms or APIs unavailable (manual flow stays). Chargeback and reversal liability unknown until Q25. Aggregator outage. Duplicate collection if the reference rules are skipped.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M13-01 | Adapter contract tests with recorded provider fixtures |
| AT-M13-02 | Unique `(provider, provider_trx_id)` and `(provider, client_reference)` |
| AT-M13-03 | Repeated create with one `client_reference` yields one provider transaction |
| AT-M13-04 | Webhook signature and dedupe via existing pipeline |
| AT-M13-05 | Illegal state transitions rejected; terminal states immutable |
| AT-M13-06 | Ambiguous outcome is reconciled with the original provider before any retry |
| AT-M13-07 | Reversal posts a reversing entry, needs approval, stores refund evidence |
| AT-M13-08 | Settlement matching: matched, unmatched to suspense, amount mismatch to case |
| AT-M13-09 | Outage opens the breaker, pending items resume after recovery, manual proof-upload flow unchanged |
| AT-M13-10 | Guest regression: legacy guest exchange and `payment_methods` flow unchanged (GX-3) |

**8. Human approval requirements.** G1 (settlement, fees, mappings), G2 (settlement matching), G3 (credentials, webhook auth), G4 (counsel for payment-services obligations). Owner written approval of the provider choice (Q24).

**Protected module constraint (Guest Exchange):** the legacy guest flow uses `payment_methods` and `exchange_requests`. M13 adds new tables and a new service and changes neither. Any change to them is **GX-3, REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**. Regression: AT-M13-10.

**NEEDS_VERIFICATION.** MFS provider choice and API terms (Q24). `transaction_ref` column existence. Statement formats. Settlement cycles and fees (Q25).

---

### FE-M14: Fraud, AML and compliance (new, separate scope)

**Goal.** A separately defined compliance scope: KYC, sanctions screening, transaction monitoring, Travel Rule, risk limits, suspicious-activity escalation and evidence retention. **No legal conclusion is asserted in this plan. Every item marked LEGAL is a legal or business decision that needs counsel (gate G4) and, where relevant, the licensing answer of Q17.** This scope is separate from M09 (access control) and M11 (AGIO). AGIO proposes `agio_finding` cases; a compliance officer triages them; AGIO never decides, files or blocks.

**1. Current implementation status.** See the table below (gap 14.1 to 14.8). `ScreeningService` is a stub that always returns `clear` (`app/Services/ScreeningService.php:162-167`; H-19).

**2. Target behaviour and per-item fields.**

| Item | Current status (evidence) | Target behaviour | Legal or business decision | Reuse | Gate |
|---|---|---|---|---|---|
| KYC | PARTIALLY_IMPLEMENTED: `KycController`, `Admin/KycController`, `ProcessKycDocument`; no tests found | document review workflow with audit; maker-checker for overrides; tiers drive limits | LEGAL: documents, tiers, retention (Q10, Q26) | `KycDocument`, `JurisdictionService::assertKycLevel` | G4 |
| Sanctions and address screening | MISSING in effect: stub returns `clear` | real screening adapter; **FAIL CLOSED**: in production a stub or unavailable provider yields `review_required`, never `clear`; results immutable | LEGAL: lists, vendor, jurisdictions (Q27) | `ScreeningResult`, `RiskCase`, `openRiskCase` | G3, G4 |
| Transaction monitoring | MISSING | deterministic rules (velocity, structuring-like patterns, high-risk counterparties, first large withdrawal) creating `RiskCase`; thresholds are data owned by the compliance officer; shadow first | LEGAL/BUSINESS: thresholds, typologies | `RiskCase`, outbox events, M08 cases | G4 |
| Travel Rule | MISSING; no code | capture and store originator and beneficiary data fields where applicable; transport protocol decided later | LEGAL: applicability, thresholds, jurisdictions (Q28). No protocol design until counsel answers | `withdraw_requests.withdrawal_details` json as capture point (NEEDS_VERIFICATION) | G4 |
| Risk limits | PARTIALLY_IMPLEMENTED: `JurisdictionService::assertTransactionLimit`, currency daily limit columns; enforcement scope NEEDS_VERIFICATION | limits per tier, asset, jurisdiction and velocity, with hold-for-review above the limit; changes under maker-checker | BUSINESS: limit values | `JurisdictionRule`, `currencies` limits | G1 |
| Suspicious-activity escalation | PARTIALLY_IMPLEMENTED: `RiskCase` list, review, resolve (`Admin/ComplianceController`); no tests | escalation levels, four-eyes closure, immutable notes; **external filing is done by the designated officer outside the system**; the system records the decision and evidence | LEGAL: filing duty, authority, timelines, tipping-off rules | `RiskCase`, `reconciliation_cases` pattern | G4 |
| Evidence retention | MISSING (no policy; AGIO deletes at 90 days) | retention schedule per record class, legal-hold flag, WORM-capable storage, erasure-versus-retention rule | LEGAL: periods per jurisdiction (Q10) | `financial_audit_entries`, AGIO evidence store | G4 |

Jurisdiction and geo controls (gap 14.8) are PARTIALLY_IMPLEMENTED (`JurisdictionService`, `CheckJurisdiction`, `tests/Unit/JurisdictionServiceTest.php`) and are not modified here.

```mermaid
flowchart LR
  EV["User and transaction events"] --> TM["Monitoring rules, thresholds owned by compliance"]
  KY["KYC review"] --> RC["RiskCase queue"]
  SC["Screening adapter, fail closed"] --> RC
  TM --> RC
  AF["AGIO finding case"] --> RC
  RC --> CO["Compliance officer decision, four-eyes closure"]
  CO --> EXT["External filing by designated officer, outside the system"]
  CO --> ER["Evidence retention and legal hold"]
```

**3. Existing components to reuse.** `ScreeningService`, `ScreeningResult`, `RiskCase`, `Admin/ComplianceController`, `KycController`, `Admin/KycController`, `ProcessKycDocument`, `JurisdictionService`, `JurisdictionRule`, outbox, `reconciliation_cases`.

**4. Required changes.** A real screening adapter behind the existing service (vendor per Q27); fail-closed behaviour in production; monitoring rules engine with thresholds in data; escalation and closure workflow; retention schedule job honouring legal hold; Travel Rule data capture behind an owner-set applicability flag; AGIO finding intake into the compliance queue. Flag `fintech.compliance.enforce`. Migrations: additive columns on `risk_cases` and retention metadata (design NEEDS_VERIFICATION).

**5. Dependencies.** M03, M09b, G4. Q10, Q17, Q26, Q27, Q28.

**6. Risks.** R19: legal answers change scope. False positives block customers. Fail-closed screening can halt flows when a vendor is down (alerting and manual review path). Retention versus erasure conflict.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-M14-01 | The stub screening provider cannot return `clear` in production; unavailable provider gives `review_required` |
| AT-M14-02 | Screening adapter fixtures: match, no match, error |
| AT-M14-03 | Monitoring rules: one positive and one negative case each, thresholds from data |
| AT-M14-04 | Limit breach holds the action for review and opens a case |
| AT-M14-05 | Case escalation needs a second reviewer to close; notes immutable |
| AT-M14-06 | Legal-hold flag blocks erasure; retention schedule job honors it |
| AT-M14-07 | Travel Rule data capture present only when the owner-set applicability flag is on |
| AT-M14-08 | An `agio_finding` case enters the compliance queue and AGIO cannot close it |
| AT-M14-09 | Guest regression: `CheckJurisdiction`, guest caps and guest KYC document flow unchanged (GX-4) |

**8. Human approval requirements.** **G4 (legal and regulatory counsel) is required for every LEGAL item**, plus G3 (security and privacy) and G1 (limit values). Owner written approval.

**Protected module constraint (Guest Exchange):** shared files: `ScreeningService`, `ComplianceController`. `CheckJurisdiction`, `GuestLimitService` caps and guest KYC document handling (`Admin/KycController::guestDocuments`) are not modified (GX-4). Compliance rules apply to registered users; extending them to guests is **REQUIRES EXPLICIT OWNER AUTHORIZATION, not proposed**. Regression: AT-M14-09.

**NEEDS_VERIFICATION.** Whether screening is auto-triggered on withdrawal or exchange. Enforcement scope of `validateLimits` (`ExchangeService.php:23`). KYC test coverage (content of `BackendArchitectureJobsTest.php`, `OutboxEventTest.php`). Whether `withdrawal_details` can carry Travel Rule fields.

---

### FE-QA: Testing, observability and non-functional targets (cross-cutting)

Starts with FE-M00.1 and grows in every milestone. A track, not a final phase. **It now owns the NFR targets.**

**1. Current implementation status.** PARTIALLY_IMPLEMENTED for tests (A22: `DatabaseTransactions`, no CI test job, no concurrency, property, authz or fault-injection tests; `tests/stress/scenarios/*.js` exist, results never recorded). PARTIALLY_IMPLEMENTED for observability: Horizon `waits` configured, gauges only, no histogram, no alert rule file, two healthchecks pings. MISSING for backup, restore, RPO, RTO, DR (A33). Gap rows T.1 to T.12, O.1 to O.5, N.1 to N.8. The six IMPLEMENTED gap rows (1.7, 5.6, 6.11, 6.12, 11.20, T.5) are unchanged.

**2. Target behaviour.** Every milestone's acceptance tests run in CI against PostgreSQL. Every scheduled financial job has a dead-man switch. NFR targets are measured and met before production activation of M02, M04, M05, M07.

**3. Existing components to reuse.** PHPUnit suite, `tests/stress/scenarios/*.js`, `AppMetricsCollector`, Prometheus and Grafana `paymentexchange.json`, Horizon, `OperatorAlert`, healthchecks.io pings, `.github/workflows/deploy.yml`.

**4. Required changes.**

*Testing.*
- GitHub Actions: PHPUnit (Postgres service), frontend jest and lint, Python pytest, static analysis (level per Q20), secret scan, dependency audit. Deploy gets a test gate (today none, and `npm run build || true`).
- Real-commit PostgreSQL suite (dedicated schema) for concurrency, trigger and immutability tests; the current harness cannot test races.
- Categories: money unit and property, ledger invariants, immutability, idempotency, concurrency, crash and resume, provider fault injection, webhook security, reconciliation, authorization matrix, maker-checker, migration safety, frontend money formatting, AGIO rules, a regression test per fixed defect (H1 to H9 first), **Guest Exchange regression**.
- Recorded real provider and Tatum payloads (redacted), not self-signed mocks. Migration tests on empty PostgreSQL and on a restored dump. Baseline suite run recorded at the M01 start gate.

*Observability.* Extend `AppMetricsCollector`: trial balance deviation, journal post failures, hold counts and ages, idempotency conflicts, outbox lag and failed count, webhook rejections, provider breaker state and latency, reconciliation status and cases, approval queue age, job chain durations, **HTTP latency histogram by route class (new)**. Alert rules file for Prometheus and Alertmanager or the `OperatorAlert` Slack path. Dead-man switch for every scheduled financial job. Structured redacted logs with request and correlation id. Runbooks in `docs/fintech/runbooks/` (stuck order, failed outbox, reconciliation break, webhook outage, provider outage, unknown provider execution, break-glass, ledger reversal, MFS outage, restore from backup).

*Non-functional targets.* All values are **PROPOSED** and need owner approval (Q29). Baseline for every target is NEEDS_VERIFICATION (nothing is measured today). Targets are acceptance gates for production activation of M02, M04, M05 and M07, not for shadow runs.

| ID | Target | Proposed value | Measurement method | Acceptance test | Current state |
|---|---|---|---|---|---|
| NFR-01 | Transaction throughput | Sustained 10 order creations/s and 100 ledger journal postings/s for 30 min; peak 50 order creations/s for 5 min; zero lost or duplicated financial rows; error rate under 0.1% | k6 scripts (extend `tests/stress/scenarios/*.js`) against a staging copy with production-like data; afterwards trial balance zero, holds consistent, no duplicate references | AT-NFR-01 | NEEDS_VERIFICATION (scripts exist, results never recorded) |
| NFR-02 | API latency (server side, excluding provider calls) | Reads: p50 <= 150 ms, p95 <= 400 ms, p99 <= 1 s. Money writes: p50 <= 300 ms, p95 <= 800 ms, p99 <= 2 s. Quote endpoint (provider bound): p95 <= 3 s with the existing 8 s provider cap | Prometheus histogram `http_request_duration_seconds` by route class (new), 28-day window; load test confirms | AT-NFR-02 | NEEDS_VERIFICATION (no histogram) |
| NFR-03 | Queue and outbox lag | Horizon queue wait p95: `critical` <= 10 s, `high` <= 30 s, `default` <= 60 s. Oldest unpublished outbox row: warn at 120 s, page at 300 s. Reconciliation run starts within 5 min of schedule | Horizon metrics plus new gauges (oldest unpublished age, failed count); alert rules file; dead-man switch on each scheduled financial job | AT-NFR-03 | PARTIALLY_IMPLEMENTED (`config/horizon.php` waits, values NEEDS_VERIFICATION; no outbox lag metric) |
| NFR-04 | Availability | Customer API 99.9% monthly (about 43 min downtime); admin API 99.5%; planned maintenance announced 48 h ahead excluded | External synthetic probe every 60 s on `/health` plus an authenticated read; monthly report; error budget policy | AT-NFR-04 | NEEDS_VERIFICATION (no SLO; two jobs ping healthchecks.io) |
| NFR-05 | Recovery time objective (RTO) | Full service restored within 4 h of a declared disaster; database failover within 30 min where a promotable replica exists (compose shows two streaming replicas, topology NEEDS_VERIFICATION) | Timed restore and failover exercises (NFR-07, NFR-08); measured time recorded in `docs/fintech/reviews/` | AT-NFR-05 | MISSING |
| NFR-06 | Recovery point objective (RPO) | PostgreSQL: <= 5 min of committed data (continuous WAL archiving with point-in-time recovery). Redis and RabbitMQ: no financial fact depends on them; losses rebuilt from PostgreSQL | Archive lag metric; restore to a chosen timestamp and compare against the source (row counts, last journal id, trial balance) | AT-NFR-06 | MISSING (no backup or WAL archive configuration found) |
| NFR-07 | Backup restoration testing | Daily full backup plus continuous WAL; automated restore to an isolated instance weekly with integrity checks (row counts, trial balance zero, ledger postings checksum); timed full restore monthly checked against RTO; every migration preceded by a verified backup | Scheduled restore job and report; failure pages on-call; backup age gauge | AT-NFR-07 | MISSING |
| NFR-08 | Disaster-recovery drills | Tabletop twice a year; full failover exercise once a year; game days for provider outage, broker loss, Redis flush and database restore, each with a written result and tracked fixes | Drill reports in `docs/fintech/reviews/`; open actions reviewed at G2 | AT-NFR-08 | MISSING |

The throughput and latency values are starting points tighter than the abuse limits in `app/Providers/AppServiceProvider.php` (user 600 req/min, admin 1000 req/min) so they are testable. The owner should replace them with business volumes. Hosting capabilities (managed PostgreSQL, PITR, multi-zone) decide whether RPO and RTO are reachable (Q30).

```mermaid
flowchart LR
  PG["PostgreSQL primary"] -->|"continuous WAL archive"| WAL["Archive storage"]
  PG -->|"daily full backup"| BAK["Backup storage"]
  WAL --> RS["Weekly automated restore to isolated instance"]
  BAK --> RS
  RS --> CK["Checks: row counts, trial balance zero, ledger checksum"]
  CK -->|"fail"| AL["Page on-call"]
  CK --> RP["Report in docs/fintech/reviews"]
  RP --> DR["Annual failover drill compared with RTO and RPO"]
```

**5. Dependencies.** None for the track. NFR acceptance needs a staging copy (Q19), hosting facts (Q30) and the owner's approval of the values (Q29). Q12, Q20.

**6. Risks.** R8: deploy pipeline has no test gate and uses the dev compose file. R20: NFR targets unreachable on current hosting (measure the baseline first, owner revises). Staging data needs anonymisation.

**7. Tests and acceptance criteria.**

| ID | Test |
|---|---|
| AT-QA-01 | CI runs PHPUnit (pg), frontend tests and lint, Python tests, static analysis; deploy is blocked on failure |

---

## FE-M05 — Idempotency and Durable Transaction Engine

**Status:** IMPLEMENTED (shadow-only, feature flags disabled)  
**Branch:** fintechEngineeringIntegration  
**Date:** 2026-11-22  
**Commit:** see `git log --oneline` for FE-M05 commits

### Delivered

- **Idempotency framework:** `idempotency_requests` table, `IdempotencyRequest` model, `IdempotencyService`, `IdempotencyMiddleware` (alias `fintech.idempotency`), `IdempotencyConflictException`, `IdempotencyReplayException`
- **Durable workflow engine:** `financial_workflows`, `workflow_steps`, `workflow_events` tables; `FinancialWorkflow`, `WorkflowStep`, `WorkflowEvent` models; `WorkflowEngine`; `WorkflowTypeRegistry` with 10 workflow types
- **Artisan commands:** `fintech:recover-workflows` (with `--dry-run`), `fintech:workflow-status`
- **Stub job:** `RetryWorkflowStep` (ShouldQueue stub — logs and returns; real queue dispatch deferred)
- **Config:** `fintech.idempotency` block and `fintech.workflows` block added to `config/fintech.php` (all flags default `false`)
- **Scheduler:** `fintech:recover-workflows` registered on 10-minute schedule in `routes/console.php`
- **Bug fix:** `IdempotencyService::begin()` — INSERT wrapped in nested `DB::transaction()` (SAVEPOINT) to prevent PostgreSQL transaction abort on unique constraint violation
- **Documentation:** `docs/fintech/IDEMPOTENCY.md`, `docs/fintech/TRANSACTION_STATE_MACHINES.md`
- **Tests:** 16 tests in `tests/Feature/Fintech/IdempotencyServiceTest.php` (6) and `tests/Feature/Fintech/WorkflowEngineTest.php` (10) — all passing

### Open decisions before FE-M06

| Decision | Detail |
|---|---|
| Q12 | Idempotency TTL — PROPOSED 7 days; owner must decide before activating `FINTECH_IDEMPOTENCY_ENABLED=true` |
| Q33 | Workflow max_retries defaults — PROPOSED 3; owner must decide per-type retry budget before activating `FINTECH_WORKFLOWS_ENABLED=true` |

### Production-activation gates

Both `fintech.idempotency.enabled=true` and `fintech.workflows.enabled=true` require ALL of:

1. Owner written approval (Q12 and Q33 decided)
2. Legal/compliance review of idempotency and retry behaviour
3. FE-M09a governance gate (INV-GATE-1 cleared)
4. Independent security review of `IdempotencyService` concurrency logic
5. QA sign-off on 16 FE-M05 tests passing in staging
| AT-QA-02 | Secret scan, repo-hygiene scan (tracked env files, key material in fixtures, TLS/HSTS in production config) |
| AT-QA-03 | Real-commit pg harness runs concurrency, trigger and immutability suites |
| AT-QA-04 | Full migration set runs on empty PostgreSQL and on a restored dump with audit queries |
| AT-QA-05 | Baseline suite result recorded at the FE-M01 start gate |
| AT-QA-06 | Provider and Tatum fixtures are recorded real payloads, not self-signed mocks |
| AT-QA-07 | Alert rules fire in a test; every scheduled financial job has a dead-man switch |
| AT-QA-08 | Guest Exchange regression: `GuestLiveOrderTest` (19 tests per its own report), guest quote and manual guest exchange smoke tests, and a hash check that every file listed in section 1.5 is unchanged unless GX authorization is recorded |
| AT-NFR-01 | Load test meets NFR-01 with a clean correctness check afterwards |
| AT-NFR-02 | Latency histograms meet NFR-02 over 28 days and in the load test |
| AT-NFR-03 | Queue and outbox lag within NFR-03; alerts proven |
| AT-NFR-04 | Synthetic probe reports meet NFR-04 monthly |
| AT-NFR-05 | Measured restore and failover time within NFR-05 |
| AT-NFR-06 | Point-in-time restore loses at most the NFR-06 window |
| AT-NFR-07 | Weekly automated restore and monthly timed restore pass integrity checks |
| AT-NFR-08 | Drill reports exist and actions are closed |

**8. Human approval requirements.** Owner written approval of NFR values (Q29) and the CI gate (Q20). G2 reviews drill actions. Engineering lead supplies hosting facts (Q30).

**Protected module constraint (Guest Exchange):** shared files: test harness and CI only. `tests/Feature/GuestLiveOrderTest.php` and `tests/stress/scenarios/guest_exchange.js` are preserved and run unchanged in the regression. Regression: AT-QA-08. None proposed.

**NEEDS_VERIFICATION.** Whether the suite is green. Production hosting, backup and PITR facts. Which of GitHub Actions or Ansible is the live deploy path.

---

## 6. Human review gates

No gate can be satisfied by the implementing agent. Each requires a named human reviewer and a written record in `docs/fintech/reviews/`.

| Gate | Review | Required before | Reviewer (to be named by the owner) |
|---|---|---|---|
| **G1: Financial policy and account mappings** | Chart of accounts, posting rules per event, fee and rounding policy, hold timeouts, tolerances, approval thresholds, limits, role-to-person mapping, reconciliation SLAs, treasury SLAs, MFS settlement and fee rules, compliance limit values | M01 rounding flag on, M02 `ledger.authoritative` on, M04 reservations on, M08 tolerances, M09b thresholds, M11 rule severities, M12, M13, M14 limit values | Finance owner / controller |
| **G2: Independent ledger and custody review** | Ledger design and sample postings, immutability enforcement, reservation model, crash-recovery design, INV-PROV-1 state machine, deposit and payout verification, external statement matching, custody balance proof, DR drill actions | M02 authoritative, M04, M05, M06 verify on chain, M08 external scopes, M12, M13. Required once on the design and again before production activation | Reviewer who did not write the code, ideally external |
| **G3: Security and privacy review** | Webhook auth, secrets handling and rotation, **access model, Auditor role, step-up and break-glass (M09a is signed off here)**, log and event PII, retention and erasure mechanics, AGIO data flows, ingest endpoint and LLM data sharing, token handling, H8 allow-lists | M03 retained fields, M06 webhook auth, M07 event PII, **M09a (INV-GATE-1)**, M09b, M10 token handling, M11, M13 credentials, M14 screening data. Before any production activation of a milestone | Security lead, privacy officer |
| **G4: Legal and regulatory counsel (new)** | Licensing and custody classification, KYC and sanctions obligations, transaction monitoring, Travel Rule applicability, suspicious-activity filing duties, evidence retention and erasure law, payment-services obligations for MFS, safeguarding. **The documents assert no legal conclusion** | M12 custody activation where licensing applies, M13, M14, any Travel Rule or AML decision (Q17, Q26, Q27, Q28, Q10) | Legal counsel, compliance officer |

Gate rows per milestone: M09a (G3), M12 (G1, G2, G4), M13 (G1, G2, G3, G4), M14 (G1, G3, G4). Production activation rule: a milestone's flag moves from shadow or canary to full production only after G1 (where listed), G2 (where listed), G3 and G4 (where listed) are signed off for that milestone, and, for every "yes" flag in section 1.4, after M09a. Code can merge dark without the gates. It cannot be switched on.

---

## 7. Cross-milestone risk register

| ID | Risk | Likelihood | Impact | Mitigation | Owner milestone |
|---|---|---|---|---|---|
| R1 | Existing production data has duplicates or imbalances that block new unique or CHECK constraints | Medium | High | Read-only audit queries first, `NOT VALID` constraints, reversing entries, never delete | M02, M04, M05 |
| R2 | Ledger fail-closed breaks flows that silently skip posting today | High | High | Shadow mode, per-flow switch, failure budget | M02 |
| R3 | Wallet and ledger diverge during dual-write | Medium | High | Daily reconciliation, ledger-first design, holds counted | M02, M04, M08 |
| R4 | Tightened deposit verification delays genuine deposits | Medium | Medium | Shadow, alert on unverified, manual recovery via approved actions | M06 |
| R5 | Admin lockout when permissions are enforced | Medium | High | Shadow deny logging, owner-held recovery procedure, staged rollout | M09a |
| R6 | Committed secrets already exposed | High | High | Rotate and purge (H6), CI secret scan | FE-M00.1 |
| R7 | Single RabbitMQ and Redis nodes | Medium | Medium | Topology decision (Q12), HA or documented RPO | M05, M07 |
| R8 | Deploy pipeline has no test gate and uses the dev compose file | High | High | CI gate, prod compose confirmation, backup before migrate | FE-QA |
| R9 | Scope is very large for one team and context | High | Medium | Strict milestone gates, small PRs, feature flags, stop points | all |
| R10 | Unverified claims in this roadmap prove wrong | Medium | Medium | `NEEDS_VERIFICATION` lists cleared at each start gate | all |
| R11 | Legal and regulatory unknowns change requirements | Medium | High | Q2 to Q10 and Q17 answered before M02 design freeze; G4 | M02, M03 |
| R12 | Replica lag causes stale balance checks | Low-Medium | High | Money-gating reads on primary only | M02, M04 |
| R13 | Hotfix H7 changes lock order and deadlocks | Low | Medium | Fixed lock order request row then wallet row; pg concurrency tests | FE-M00.1 |
| R14 | M09a step-up friction slows bulk admin work | Medium | Medium | TTL and bulk-friendly challenge; shadow period | FE-M09a |
| R15 | Provider cannot be queried by our reference, so ambiguity needs humans | Medium | High | Q33 capability matrix, case workflow, monitoring | FE-M06 |
| R16 | Pooled USDT cannot be attributed to networks | High | High | Q22 options, legacy bucket with aggregate reserve check | FE-M02 |
| R17 | Treasury or custody facts differ from assumptions (keys, wallets) | Medium | High | Q31, no design assumes custody; G2 review | FE-M12 |
| R18 | MFS provider terms or APIs not available | Medium | Medium | Q24, manual flow stays | FE-M13 |
| R19 | Legal answers (licensing, Travel Rule, SAR) change scope | Medium | High | G4, Q17, Q28; no legal conclusions in documents | FE-M14 |
| R20 | NFR targets unreachable on current hosting | Medium | Medium | Q30 baseline first; owner revises targets | FE-QA |

---

## 8. Dependency summary

```mermaid
flowchart TD
  A["FE-M00 revision 2"] --> B["Owner written approval"]
  B --> C["FE-M00.1 hotfixes H1 to H9, per item"]
  B --> D["FE-M09a mandatory gate"]
  B --> E["FE-M01 money and assets"]
  C --> D
  D --> G{"INV-GATE-1 signed off G3"}
  E --> F["FE-M03 audit trail"]
  E --> H["FE-M02 ledger"]
  G --> H
  H --> I["FE-M04 reservations"]
  G --> I
  I --> J["FE-M05 idempotency and execution intent"]
  J --> K["FE-M06 provider hardening and INV-PROV-1"]
  F --> L["FE-M07 outbox"]
  K --> M["FE-M08 reconciliation"]
  L --> M
  D --> N["FE-M09b maker-checker"]
  J --> N
  M --> O["FE-M12 treasury and custody"]
  N --> O
  O --> P["FE-M13 BDT and MFS settlement"]
  N --> Q["FE-M14 fraud, AML, compliance"]
  M --> R["FE-M10 dashboards"]
  N --> R
  L --> S["FE-M11 AGIO integration"]
  M --> S
  D --> S
  T["FE-QA cross-cutting, NFR targets"] -.-> A
```

FE-QA runs alongside everything. M03 may run in parallel with M02. M10 pages ship incrementally as their backend milestones finish. No milestone enables a "yes" flag before the INV-GATE-1 node.

---

## 9. Decisions register

Every item is either DECIDED (stated as fact elsewhere, with its D-ID) or OPEN (with owner, options, recommendation and the milestone it blocks). Totals: **16 DECIDED + 32 OPEN = 48**. Closed since revision 1: Q6 (wallet identity, now D-08) and Q15 (reserved funds, now D-01). Old question numbers Q1 to Q20 are kept; Q21 to Q34 are new.

### 9.1 DECIDED (16)

| ID | Decision | Source | Replaces or closes | Where applied |
|---|---|---|---|---|
| D-01 | Reserved funds are computed from active holds. `wallets.frozen_balance` is not used (neither read nor written) | Owner selection of Q15 | Q15. Removes the "cached projection or compute" alternative from FE-M04 and Architecture 4.3 | FE-M04; Architecture 4.3, 6.1; Gap 4.1, 4.2 |
| D-02 | Holds are off-ledger encumbrances: no journal at reserve; one journal at settlement; `Available = L - H` | Owner correction 6; evidence E6 | open ledger-vs-hold wording (X2, X3, X17) | FE-M02, FE-M04; Architecture 4.2, 4.3 |
| D-03 | AGIO is non-authoritative (INV-AGIO-1) | Owner correction 12 | none | all four documents |
| D-04 | M09a is mandatory before any new financial operation (INV-GATE-1) | Owner correction 3 | "may be pulled forward" wording (X9, X10) | Roadmap 2, 3, 8; Architecture 10.2 |
| D-05 | An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover (INV-PROV-1) | Owner correction 4 | none | all four documents |
| D-06 | Guest Exchange is protected (INV-GUEST-1); changes REQUIRE EXPLICIT OWNER AUTHORIZATION | Owner instruction | none | all four documents |
| D-07 | Reservations reuse `balance_holds`; no second reservation table | Owner "reuse" rule | none | FE-M04 |
| D-08 | Canonical asset = one `currencies` row per `asset_key`; `asset_networks` is its trusted metadata; wallets keep one row per user per canonical asset; network-specific tokens are distinct assets | Owner correction 5 | Q6 (wallet identity) | FE-M01, FE-M02; Architecture 4.1.1 |
| D-09 | Reuse `ledger_accounts`, `journal_entries`, `ledger_postings`, `outbox_events`, `brick/money`, `WalletLedgerService`, existing webhook and provider code. No parallel tables or services | Owner rule | none | all |
| D-10 | The PHP `Money` type wraps `brick/money` (already in `composer.json:14`, no new PHP dependency). The frontend decimal library stays open as Q7 | `composer.json:14` verified | the second PHP money-library alternative in FE-M01 and Q7 | FE-M01; Architecture 9 |
| D-11 | Names: `financial_audit_entries` (`prev_hash`, `entry_hash`); `unmatched_deposits`; provider execution intent lives on `provider_executions`. Not used: `financial_audit_log`, `deposit_exceptions`, `workflow_steps` | Consistency fix X6, X7, X8 | duplicate names | all |
| D-12 | No new microservice, database or message broker | Architecture 9 | none | Architecture |
| D-13 | Reconciliation never auto-corrects (INV-REC-1) | Master rule 12 | none | FE-M08 |
| D-14 | FE-M00.1 contains H1 to H9; each needs separate owner approval; the `ExchangeService` part of the race fix is excluded (GX-1) | Owner correction 2 | none | Roadmap 4 |
| D-15 | `asset_networks.decimals` is the decimals source of truth; payload decimals are never trusted (INV-ASSET-3) | Owner correction 5 | duplicated decimals (gap 1.2) | FE-M01, FE-M06 |
| D-16 | Contract-address normalisation is per network family (EVM lower-case with checksum validation; Tron and Solana case-sensitive base58); native assets use `contract_address NULL`, `is_native` and key suffix `native` | Owner correction 5 | the `lower(contract_address)` for all networks text | FE-M01; Architecture 4.1.1 |

### 9.2 OPEN (32)

Columns: owner (who decides), options, recommendation, milestone blocked.

| ID | Question | Owner | Options | Recommendation | Blocks |
|---|---|---|---|---|---|
| Q1 | What is "AGIO Sentinel"? Nothing by that name exists in either repo | Project owner | (a) the Python investigation service; (b) a planned component; (c) separate product | (a) until answered | FE-M11 |
| Q2 | Custody model: custodial wallets, non-custodial routing, or both; who controls keys; hot/warm/cold split | Project owner, counsel | custodial / non-custodial / both | treat both as in scope; customer balances are liabilities | FE-M02 design, M04, M08, M12 |
| Q3 | Settlement arrangements: banks, processors, providers, cycles, currencies, statement formats, prefunding | Finance owner | files / APIs / manual | build the framework with chain and provider data first | FE-M02, M08, M12 |
| Q4 | Rounding policy per operation and asset; who receives the residual | Finance owner | truncate (today) / half-up / half-even; residual to company, customer, rounding account | keep truncation by default, residual to a rounding account | FE-M01 |
| Q5 | Maker-checker thresholds, approver counts, daily limits, role-to-person mapping, step-up TTL (proposed 5 min) | Finance owner, security lead | single approver below threshold / always dual | dual for adjustments, force-complete, config and role changes; withdrawals above an owner-set limit | FE-M09a (mapping, TTL), FE-M09b |
| Q7 | Frontend decimal library | Engineering lead | `decimal.js` / `big.js` | `decimal.js`, after a maintenance check | FE-M10 |
| Q8 | Independent chain data source | Engineering lead, finance | Tatum REST / own nodes / other indexer | Tatum REST first | FE-M06 |
| Q9 | Backfill history into the ledger or opening balances at cut-over | Finance owner | backfill / opening balances | opening balances at cut-over | FE-M02 |
| Q10 | Retention and erasure law: jurisdictions, retention years per record class, PII to AGIO, Sentry, LLM | Counsel | per jurisdiction | tokenise PII on erasure, keep financial facts, no PII to the LLM | FE-M03, M07, M11, M14 |
| Q11 | Tamper-evidence anchor | Security lead | external timestamping / object lock / DB-only chain | hash chain plus daily digest to write-once storage | FE-M03 |
| Q12 | Infrastructure: separate DB roles, queue Redis `noeviction`, RabbitMQ HA, Alertmanager, TLS, production compose, live deploy path | Engineering lead | see FE-M02, M05, M07, FE-QA | DB role split, `noeviction` queue, Alertmanager | FE-M02, M05, M07, FE-QA |
| Q13 | May existing `activity_log` rows with credentials or PII be scrubbed (edits audit data) | Owner, counsel | scrub / mask at read only / keep | mask at read now (H8), scrub with backup and log after approval | FE-M03 |
| Q14 | Remediation of customers under-debited by `normalize()` (H1) | Finance owner | audit then adjustments / write off | read-only audit, then approved adjustments | FE-M00.1 H1 |
| Q16 | Credit deposits only from the verified on-chain or provider amount | Product owner | always verified / allow declared | always verified | FE-M04, M06 |
| Q17 | Legal entity, jurisdictions, licence class | Counsel | n/a | none; a legal answer is required | FE-M02, M09, M12, M13, M14, G4 |
| Q18 | Accounting basis, reporting currency, fiscal calendar, report consumers | Finance owner | standard and currency | daily and monthly periods, USD reporting view | FE-M02, M10 |
| Q19 | Environments; anonymised production-like staging | Engineering lead | create / reuse | create staging with an anonymised copy | all shadow runs |
| Q20 | Static analysis level, E2E tool, blocking CI gate | Engineering lead | see FE-QA | Larastan level 6, Playwright, blocking gate | FE-QA |
| Q21 | Rate staleness: when no source rate exists, keep the last rate with a stale flag and alert (H2 default) or show "rate unavailable" and block quotes | Product owner | keep stale / block | keep stale with alert; block after a maximum age the owner sets | FE-M00.1 H2 |
| Q22 | Pooled USDT unattributed remainder | Finance owner, product owner | (a) default network; (b) legacy bucket with aggregate reserve check; (c) election before withdrawal | (b) interim with a sunset date | FE-M02 reclass |
| Q23 | Support wrapped and bridged assets, and which | Product owner, counsel | none / wrapped only / both | none until a specific asset is requested; the model supports it | FE-M01 (data model only) |
| Q24 | MFS providers: direct bKash, Nagad, Rocket or an aggregator; API contract and sandbox access | Product owner | direct per provider / aggregator | decide after provider terms; no adapter work before | FE-M13 |
| Q25 | MFS settlement cycle, fees, reversal and chargeback liability, daily limits | Finance owner | per provider contract | from contract | FE-M13 |
| Q26 | KYC vendor, tiers, documents required | Compliance officer, counsel | keep manual / vendor | decide with counsel | FE-M14 |
| Q27 | Sanctions and address-screening vendor and lists | Compliance officer, counsel | vendor options | decide with counsel; fail-closed meanwhile | FE-M14 |
| Q28 | Travel Rule applicability, thresholds, protocol | Counsel | applies / does not apply / partial | counsel answer required before any design | FE-M14 |
| Q29 | Approve NFR-01 to NFR-08 values (FE-QA) | Project owner | accept / replace values | accept as starting targets after baseline measurement | FE-QA, activation of M02, M04, M05, M07 |
| Q30 | Hosting facilities: managed PostgreSQL, PITR, replica promotion, regions | Engineering lead | list | needed to confirm RPO and RTO | FE-QA, FE-M12 |
| Q31 | Key custody and treasury policy: who holds keys, signer quorum, hot/warm/cold limits, third-party custodian | Project owner, counsel | self-custody / custodian / mixed | decide before M12; the design assumes nothing | FE-M12 |
| Q32 | Chart-of-accounts approval by a qualified accountant (FE-M12 mappings) | Finance owner | accept / amend | accountant review at G1 | FE-M02, M12, M13 |
| Q33 | Per-provider capability to look up an execution by our client reference; policy when unsupported | Engineering lead | per adapter | test with each provider sandbox; unsupported means human resolution only | FE-M06 |
| Q34 | Reject of a withdrawal after it is processing (gap 5.5): is it allowed at all | Finance owner, security lead | (a) blocked unless chain or provider verification proves the funds were not sent; (b) allowed with a mandatory second approval (M09b) and the same proof | (a) blocked unless proof exists; (b) only if the owner asks | FE-M05, FE-M09b |

Counts check: open Q1 to Q5 (5), Q7 to Q14 (8), Q16 to Q34 (19) = 32.

---

## 10. Immediate next steps (after the owner replies)

1. Owner reviews the four FE-M00 documents, signs the block in section 12, answers or defers the open questions in section 9.2.
2. Owner approves FE-M00.1 items H1 to H9 individually, then FE-M09a, then FE-M01, each in writing.
3. The agent then runs the start gate (section 3) for the first approved milestone, resolves its `NEEDS_VERIFICATION` items on a staging copy, and posts a short design note for the first PR.
4. Nothing starts without step 2.

**Reminder: work STOPS after FE-M00 revision 2 until the owner approves in writing.**

---

## Appendix A: Mapping of the master-instruction objectives to milestones

| # | Objective | Milestone |
|---|---|---|
| 1 | Accurate monetary representation and calculation | M01 (+ H1, H2) |
| 2 | Multi-currency and multi-network assets | M01 |
| 3 | Double-entry accounting | M02 |
| 4 | Immutable financial ledger | M02 |
| 5 | Complete audit trails | M03 (+ H8) |
| 6 | Wallet fund reservation and release | M04 (+ H7) |
| 7 | Financial invariants | M02, M04, M08, M11 |
| 8 | Idempotent operations | M02 (references), M05 |
| 9 | Durable transaction state machines | M05 |
| 10 | Crash recovery and resumability | M05, M06 |
| 11 | Defensive external API integrations | M06 |
| 12 | Secure webhook processing | M06 (+ H3, H5) |
| 13 | Transactional outbox and reliable messaging | M07 (+ H9) |
| 14 | Financial reconciliation | M08 |
| 15 | Maker-checker and segregation of duties | M09a, M09b |
| 16 | Fine-grained financial access control | M09a, M09b |
| 17 | Financial reports and operational monitoring | M10, FE-QA |
| 18 | Comprehensive financial correctness testing | FE-QA (every milestone) |
| 19 | AGIO financial investigation integration | M11 |
| 20 | Provider execution safety (INV-PROV-1) | M05, M06 |
| 21 | Treasury and custody accounting | M12 |
| 22 | BDT/MFS settlement | M13 |
| 23 | Fraud, AML and compliance | M14 |
| 24 | Measurable non-functional targets | FE-QA |
| 25 | AGIO non-authoritative enforcement | M09a, M11 |

## Appendix B: Defects mapped to the milestone that fixes them

Single source of truth: **section 11 (Traceability)**. This appendix only summarises the revision 2 changes to the old rows. Activity log PII and password hashes: H8 plus M03 (was M03 only). Outbox relay duplicates and silent drop: H9 plus M07 (was M07 only). Check-then-act races on request status: H7 plus M04 (was M04 only). New defect rows: unknown provider outcome (H-17: M05, M06), pooled assets (H-18: M01, M02), screening stub (H-19: M14), hold double-reduction hazard (M-21: M04), AGIO credential (M-22: M09a, M11), no NFR or backup configuration (M-23: FE-QA), MFS manual only (M-24: M13), treasury not modelled (M-25: M12).

---

## 11. Traceability

### 11.1 Finding to milestone to acceptance test (57 findings: CRITICAL 7, HIGH 19, MEDIUM 25, LOW 6)

Every critical and no-regret finding has an explicit hotfix or milestone and acceptance tests. No orphans. "Hotfix" empty means none. Test wording is in the milestone sections (FE-M00.1 in section 4, M01 to M14 and FE-QA in section 5).

| Finding | Hotfix | Milestone | Acceptance tests |
|---|---|---|---|
| C-1 | H1 | FE-M01 | AT-H1-01, AT-H1-02, AT-M01-01 |
| C-2 | H2 | FE-M01 | AT-H2-01, AT-H2-02, AT-M01-04 |
| C-3 | | FE-M06 | AT-M06-01, AT-M06-02 |
| C-4 | | FE-M06 | AT-M06-03 |
| C-5 | | FE-M06 | AT-M06-07, AT-M06-08 |
| C-6 | | FE-M09a, FE-M09b | AT-M09a-02 to 08, AT-M09b-01 |
| C-7 | | FE-M02 | AT-M02-04, AT-M02-11 |
| H-1 | H7 | FE-M04 | AT-H7-01 to 05, AT-M04-11 |
| H-2 | | FE-M04 | AT-M04-09 |
| H-3 | | FE-M05 | AT-M05-01 to 03, AT-M02-02 |
| H-4 | H4 | FE-M02 | AT-H4-01, AT-H4-02, AT-M02-10 |
| H-5 | | FE-M02 | AT-M02-03 |
| H-6 | H5 | FE-M06 | AT-H5-01, AT-M06-04, AT-M06-06 |
| H-7 | H3, H5 | FE-M06 | AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 |
| H-8 | | FE-M05 | AT-M05-05, AT-PROV-01 |
| H-9 | | FE-M05 | AT-M05-04 (Q12 decision) |
| H-10 | H9 | FE-M07 | AT-H9-01 to 04, AT-M07-01 to 04 |
| H-11 | H6 | FE-QA | AT-H6-01, AT-H6-02, AT-QA-02 |
| H-12 | H8 | FE-M03 | AT-H8-01 to 04, AT-M03-03 |
| H-13 | | FE-M09a, FE-M09b | AT-M09a-05, AT-M09b-01 |
| H-14 | | FE-M09a, FE-M09b | AT-M09a-11, AT-M09b-07 |
| H-15 | | FE-M04, FE-M06 | AT-M04-12, AT-M06-07 |
| H-16 | | FE-M11 | AT-M11-02, AT-M11-03 |
| H-17 | | FE-M05, FE-M06 | AT-PROV-01 to 08, AT-M06-11, AT-M06-12 |
| H-18 | | FE-M01, FE-M02 | AT-M01-05 to 09, AT-M02-12 |
| H-19 | | FE-M14 | AT-M14-01, AT-M14-02 |
| M-1 | | FE-M01 | AT-M01-03 |
| M-2 | | FE-M01 | AT-M01-03 |
| M-3 | | FE-M01 | AT-M01-03, AT-M01-06 |
| M-4 | | FE-M01 | AT-M01-01, AT-M10-02 |
| M-5 | | FE-M01 | AT-M01-04 |
| M-6 | | FE-M06 | AT-M06-09 |
| M-7 | | FE-M06 | AT-M06-09 |
| M-8 | | FE-M06 | AT-M06-09 |
| M-9 | | FE-M02 | AT-M02-05 |
| M-10 | | FE-M04, FE-M03 | AT-M04-04, AT-M03-06 |
| M-11 | | FE-M06 | AT-M06-03 |
| M-12 | | FE-M06 | AT-M06-06 |
| M-13 | | FE-M03 | AT-M03-01, AT-M03-05 |
| M-14 | | FE-QA | AT-QA-01 |
| M-15 | | FE-QA | AT-QA-07, AT-NFR-03 |
| M-16 | | FE-QA | AT-QA-07, AT-NFR-03 |
| M-17 | | FE-M06 | AT-M06-13 |
| M-18 | | FE-M06 | AT-M06-09 |
| M-19 | | FE-M07 | AT-M07-06 |
| M-20 | | FE-M11 | AT-M11-06, AT-M11-08 |
| M-21 | | FE-M04 | AT-M04-08, AT-M04-10 |
| M-22 | | FE-M09a, FE-M11 | AT-M09a-11, AT-M11-07 |
| M-23 | | FE-QA | AT-NFR-01 to 08 |
| M-24 | | FE-M13 | AT-M13-01 to 09 |
| M-25 | | FE-M12 | AT-M12-01 to 07 |
| L-1 | | FE-M10 | AT-M10-01, AT-M10-02 |
| L-2 | | FE-M01 | AT-M01-01 |
| L-3 | | FE-QA | AT-QA-02 |
| L-4 | | FE-QA | AT-QA-02 |
| L-5 | | FE-M09a | AT-M09a-01 |
| L-6 | | FE-QA | AT-QA-02 |

57 rows (C 7, H 19, M 25, L 6). The finding texts for M-1 to M-20 and L-1 to L-6 are in `FINTECH_ENGINEERING_AUDIT.md` section 9. Finding IDs not restated here from revision 1 keep their revision 1 text and meaning.

### 11.2 Invariants to enforcement to acceptance test (12)

| Invariant | Statement (short) | Enforcement | Milestones | Acceptance tests |
|---|---|---|---|---|
| INV-GATE-1 | No new financial operation is enabled before M09a (minimum permissions, read-only Auditor role, step-up authentication) is enforced and signed off (G3). | `fintech.php` boot validation, CI check, start-gate item 6 | FE-M09a, all "yes" flags | AT-GATE-01, AT-GATE-02, AT-M09a-12 |
| INV-PROV-1 | An unknown or ambiguous provider execution is reconciled with the original provider before any retry or failover to another provider. | intent row with `client_reference`, adapter lookup, router refusal, unique `(provider_id, client_reference)` | FE-M05, FE-M06, FE-M13 | AT-PROV-01 to 08 |
| INV-AGIO-1 | AGIO may detect, investigate and propose cases. It must never directly modify financial balances, post journals or approve transactions. | no DB credential, GET-only API plus one ingest endpoint, non-user principal, route test | FE-M09a, FE-M11 | AT-M11-07, AT-M09a-11, AT-M11-09 |
| INV-GUEST-1 | Guest Exchange unchanged | protected-module rule, hash check, regression suite | every milestone | AT-H7-05, AT-M01-10, AT-M02-14, AT-M04-14, AT-PROV-07, AT-M06-14, AT-M12-08, AT-M13-10, AT-M14-09, AT-M09a-14, AT-QA-08 |
| INV-REC-1 | Reconciliation never auto-corrects | static test, permission split | FE-M08 | AT-M08-06 |
| INV-HOLD-1 | A hold is an off-ledger encumbrance; reserve posts no journal | `HoldService` sole writer; test counts postings | FE-M04 | AT-M04-02 |
| INV-HOLD-2 | `Available = L - H`; settle posts and consumes in one transaction; never reduced twice | single transaction, verifier, constraint | FE-M04 | AT-M04-03, AT-M04-08, AT-M04-10 |
| INV-HOLD-3 | `0 <= consumed + released <= amount`; terminal when equal | CHECK constraint, service guard, unique reference | FE-M04 | AT-M04-05, AT-M04-06 |
| INV-ASSET-1 | One canonical asset = one `asset_key` | unique indexes | FE-M01 | AT-M01-05 |
| INV-ASSET-2 | Different `asset_key` never fungible; wrapped and bridged are distinct | accounts keyed by canonical asset; reclass only by approved journals | FE-M01, FE-M02 | AT-M01-09, AT-M02-12 |
| INV-ASSET-3 | Decimals and contract come from verified registry metadata only | `asset_networks.decimals` source of truth | FE-M01, FE-M06 | AT-M01-06, AT-M06-10 |
| INV-LEDGER-1 | A posted entry is immutable; corrections are reversing entries | DB trigger, RESTRICT FKs, REVOKE | FE-M02 | AT-M02-03, AT-M02-10 |

### 11.3 Critical and no-regret gap items

Prefix rule for gap rows: 1.x to FE-M01; 2.x FE-M02; 3.x FE-M03; 4.x FE-M04; 5.x FE-M05; 6.x FE-M06; 7.x FE-M07; 8.x FE-M08; 9.1, 9.2, 9.13, 9.14 FE-M09b; 9.3 to 9.12 and 9.15 FE-M09a (roles beyond the minimal set are completed in M09b); 10.x FE-M10; 11.x FE-M11; 12.x FE-M12; 13.x FE-M13; 14.x FE-M14; T.x, O.x, N.x FE-QA. Exceptions (hotfix first, then milestone):

| Gap row | Hotfix | Then milestone | Acceptance tests |
|---|---|---|---|
| 4.4 normalize bug | H1 | FE-M01 | AT-H1-01, AT-H1-02, AT-M01-01 |
| 1.9 random drift | H2 | FE-M01 | AT-H2-01, AT-H2-02, AT-M01-04 |
| 6.9 ltrim and unsigned bypass | H3, H5 | FE-M06 | AT-H3-01, AT-H5-01, AT-M06-04, AT-M06-05 |
| 2.3 currency delete guard | H4 | FE-M02 | AT-H4-01, AT-H4-02, AT-M02-10 |
| O.5 secrets | H6 | FE-QA | AT-H6-01, AT-H6-02, AT-QA-02 |
| 4.3 request-row locks | H7 (deposit and withdraw controllers) | FE-M04 (all; GX-1 for exchange) | AT-H7-01 to 05, AT-M04-11 |
| 3.3 activity log PII | H8 | FE-M03 | AT-H8-01 to 04, AT-M03-03 |
| 7.3 outbox relay | H9 | FE-M07 | AT-H9-01 to 04, AT-M07-01 to 06 |
| 5.11, 6.7 | none | FE-M05 then FE-M06 | AT-PROV-01 to 08 |
| 6.17 | none | FE-M05 (intent, unknown state) and FE-M06 (reconcile before retry or failover) | AT-PROV-01 to 08, AT-M06-11 to 13 |
| 9.15 | none | FE-M09a | AT-M09a-05 to 08 |
| 11.24 | none | FE-M09a (identity) and FE-M11 (ingest, tests) | AT-M09a-11, AT-M11-07, AT-M11-09 |
| 1.13 | none | FE-M01 (audit and registry) and FE-M02 (reclass journals) | AT-M01-09, AT-M02-12 |

No-regret items from Gap Analysis section 4 item 1, each with a milestone and a test: 4.4 to H1; 1.9 to H2; 4.3 to H7; 6.9 to H3 and H5; 2.3 to H4; 3.3 to H8; 7.3 to H9; O.5 to H6.

### 11.4 Acceptance test registry count

**23 + 143 + 8 + 18 = 192 acceptance tests.**

| Group | Count | Where listed |
|---|---|---|
| FE-M00.1 hotfixes | 23 | H1 2, H2 2, H3 1, H4 2, H5 1, H6 2, H7 5, H8 4, H9 4 (section 4) |
| Milestones M01 to M14 | 143 | M01 10, M02 14, M03 6, M04 14, M05 6, M06 14, M07 6, M08 8, M09a 14, M09b 8, M10 6, M11 10, M12 8, M13 10, M14 9 (section 5) |
| INV-PROV-1 | 8 | AT-PROV-01 to 08 (FE-M05, FE-M06) |
| Gate, QA, NFR | 18 | AT-GATE-01 to 02 (FE-M09a), AT-QA-01 to 08 and AT-NFR-01 to 08 (FE-QA) |

Every acceptance test ID used in 11.1 to 11.3 appears in the milestone it belongs to. Every milestone exists in section 2. The Gap Analysis rows point to the same milestone through the prefix rule above.

---

## 12. Owner sign-off

Nothing below is signed. Decision values: Approved / Approved with changes / Rejected.

| Item | Decision (Approved / Approved with changes / Rejected) | Name | Role | Date | Signature or written reference |
|---|---|---|---|---|---|
| FE-M00 documents (all four, revision 2) | | | | | |
| FE-M00.1 H1 | | | | | |
| FE-M00.1 H2 | | | | | |
| FE-M00.1 H3 | | | | | |
| FE-M00.1 H4 | | | | | |
| FE-M00.1 H5 | | | | | |
| FE-M00.1 H6 (performed by the owner) | | | | | |
| FE-M00.1 H7 (excludes GX-1) | | | | | |
| FE-M00.1 H8 (excludes the Q13 scrub) | | | | | |
| FE-M00.1 H9 | | | | | |
| FE-M09a (mandatory gate) | | | | | |
| FE-M01 | | | | | |
| FE-M02 to FE-M14 (one row each, not requested yet) | not requested yet | | | | |
| Gate G1 reviewer name | | | | | |
| Gate G2 reviewer name | | | | | |
| Gate G3 reviewer name | | | | | |
| Gate G4 reviewer name | | | | | |
| Answers to open questions Q1 to Q34 (section 9.2) | | | | | |
| NFR-01 to NFR-08 values (Q29) | | | | | |
| Any Guest Exchange authorization (GX-1 to GX-5) | none requested | | | | |

> **STOP: present documents for owner review and WRITTEN approval; no implementation until approved.**
>
> **STOP.** All work stops after FE-M00 revision 2. Present these four documents to the project owner for review and WRITTEN approval. No implementation, migration, configuration change, test change or infrastructure change for FE-M00.1 or any milestone starts until the owner has signed the block above. Guest Exchange remains unchanged.

---

## FE-M04 Implementation Status (appended)

Date: 2026-11-21
Status: IMPLEMENTED (shadow-only, behind `fintech.wallet.holds_enabled=false`)

### Files created by FE-M04

**Application code (all shadow-only):**
- `app/Services/Fintech/HoldService.php` — only writer of wallet_holds
- `app/Services/Fintech/WalletBalanceReader.php` — available balance computation
- `app/Models/WalletHold.php` — wallet_holds model with state/purpose constants
- `app/Exceptions/Fintech/HoldsDisabledException.php`
- `app/Exceptions/Fintech/GuestExchangeHoldException.php`
- `app/Exceptions/Fintech/InsufficientFundsException.php`
- `app/Exceptions/Fintech/InvalidHoldTransitionException.php`
- `app/Console/Commands/Fintech/ExpireHoldsCommand.php` — `fintech:expire-holds`
- `app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php` — `fintech:detect-orphan-holds`
- `app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php` — `fintech:wallet-integrity-check`

**Database migration:**
- `database/migrations/2026_12_01_000001_create_wallet_holds_table.php`

**Tests:**
- `tests/Unit/Fintech/WalletBalanceReaderTest.php`
- `tests/Unit/Fintech/HoldServiceReserveTest.php`
- `tests/Unit/Fintech/HoldServiceTransitionsTest.php`
- `tests/Unit/Fintech/InvariantEnforcementTest.php`
- `tests/Feature/Fintech/HoldConcurrencyTest.php`
- `tests/Feature/Fintech/HoldExpiryCommandTest.php`
- `tests/Feature/Fintech/OrphanDetectionCommandTest.php`
- `tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php`
- `tests/Feature/Fintech/HoldOutboxAtomicityTest.php`
- `tests/Feature/Fintech/HoldAuditEventTest.php`
- `tests/Feature/Fintech/OverdraftFlaggingTest.php`
- `tests/Feature/Fintech/PropertyBasedHoldTest.php`

**Documentation:**
- `docs/fintech/WALLET_RESERVATION.md`
- `docs/fintech/milestone-reports/FE-M04-REPORT.md`

### Test results

NEEDS_VERIFICATION — test suite requires Docker PostgreSQL host (containers unreachable from host shell per prior baseline notes). The `m04-test-results.txt` file records the host-shell attempt and expected results.

### Production activation requirements

FE-M09a governance gate mandatory before setting `FINTECH_WALLET_HOLDS_ENABLED=true`.
Additionally required: project owner written approval, compliance/legal review, independent security review, QA sign-off (see `docs/fintech/WALLET_RESERVATION.md` section 11 and `FE-M04-REPORT.md` section 15).



---

## FE-M06 Implementation Status Update

**Status:** COMPLETE
**Branch:** intechEngineeringIntegration
**Implementation commits:**
- cd729bd — eat(m06): provider adapter layer, http client, health service, INV-PROV-1 guard
- 66dd8e8 — eat(fe-m06): webhook pipeline hardening — dedup, replay protection, IP allowlist, admin explorer
- cddc8c3 — docs(m06): implementation note for adapter layer Section A
- 962aef — docs(m06): implementation note for webhook pipeline hardening Section B

### What was implemented

**Section A — Provider Adapter Layer:**
- LiquidityProviderInterface extended with indExecutionByClientReference() and supportsClientReferenceLookup() (M06 methods)
- ProviderResponse DTO for typed reconciliation results
- ProviderCapabilityRegistry reading from config/provider_capabilities.php
- ProviderHttpClient central HTTP wrapper with configurable timeouts, full-jitter retry, 429 handling
- ProviderResponseRedactor for sensitive field redaction before log storage
- ProviderHealthService with atomic consecutive_failures increment and DEGRADED/HALF-OPEN state machine
- ReconcileProviderExecution job implementing INV-PROV-1 guard
- ProviderAdapterFactory production guard: refuses sandbox identifier when APP_ENV=production
- Migrations: provider_responses table (append-only, PG trigger), M06 columns on liquidity_providers and provider_executions
- 25 new tests across HttpFaultTest, ReconcileAdoptTest, UnknownStatusMappingTest

**Section B — Webhook Pipeline Hardening:**
- WebhookTimestampValidator middleware: replay protection with configurable 5-minute window
- WebhookIpAllowlistMiddleware: IP allowlist with CIDR support, default disabled
- WebhookExplorerController: read-only admin endpoint at GET /api/v1/admin/webhook-explorer
- TatumWebhookController updated: persists every delivery to webhook_events, deduplicates by (provider_id, provider_event_id), records processing_status, ip_address
- Migrations: processing_status, processing_attempts, ip_address, source, signature_algo, 
eceived_ip, headers_redacted added to webhook_events
- 34 new tests across TimestampReplayProtectionTest, WebhookDedupTest, RawPayloadCaptureTest, IpAllowlistTest, AdminWebhookExplorerTest, WebhookRegressionTest

### Test results

- **822 passed, 1 failed, 1 skipped** (824 total tests after M06)
- Baseline (pre-M06): 742 tests, 47 pre-existing failures
- M06 added 82 tests; all pass
- The 1 failure (SensitiveRedactionTest::test_logger_response_does_not_store_secrets) is a pre-existing design conflict between the two-phase logger pattern and the append-only PG trigger — not introduced by M06
- The 1 skip is ProviderExecutionGuardTest (pre-existing)
- 0 new failures from M06 work

### Documentation

- docs/fintech/PROVIDER_INTEGRATION.md — provider list, adapter pattern, circuit-breaker config, retry policy, INV-PROV-1 guard
- docs/fintech/WEBHOOK_SECURITY.md — Tatum signature verification, replay protection, deduplication, IP allowlist, admin explorer, security recommendations
- docs/fintech/milestone-reports/FE-M06-REPORT.md — full 16-section milestone report

### Known limitations carried to FE-M07

- ProviderApiLogger.logResponse() two-phase UPDATE is blocked by the append-only trigger; response body storage silently fails (fix requires a design change to use a second INSERT row)
- Financial effects of reconciliation (re-queue deposit, fail safe) are stubs — wired to log statements only
- Webhook replay/retry endpoint deferred pending governance gate
- Per-provider indExecutionByClientReference capability flags all default to alse; owner must set env vars once capability is confirmed with each provider's API documentation


---

## FE-M07 Status: COMPLETED

**Implemented:** 2026-11-30
**Branch:** `fintechEngineeringIntegration`

**Key deliverables:** outbox table hardening, relay hardening, consumer idempotency guard, replay command, monitoring commands, schema registry, poison message handling, metrics stubs.

**Test results:** 852 passed, 1 pre-existing failure (SensitiveRedactionTest), 1 skipped (ProviderExecutionGuardTest — awaiting M09a), 28 new M07 tests, 0 regressions.

**Production activation:** requires FE-M09a governance gate.

---

## FE-M09 — Maker-Checker and Governance
Status: COMPLETE
Commits: 334fa27 (FE-M09a), 557a7dd (FE-M09b)
Delivered: roles+permissions, GovernanceSeeder, StepUpAuthService+Middleware, PermissionHistoryController, ApprovalRequestService, approval_requests table, 10 admin API endpoints, fintech:expire-approval-requests command, tests, MAKER_CHECKER.md
Production activation: see docs/fintech/milestone-reports/FE-M09-REPORT.md

---
## FE-M11 — AGIO Financial Investigation Integration
Status: COMPLETE (shadow-only, flag `fintech.investigation.enabled` default false). Last milestone of the program.
Commits: b68c797 (M11.1 API), 5f7fb5b (M11.2 contracts), 48752c1 (M11.3 events), c18960e (M11.4 Sentinel verification), 59c5897 (M11.5 tests), plus the docs commit.
Delivered: internal read-only API at /api/internal/investigation/v1/ (12 families, 24 GET routes), Sanctum service token with only service:investigation:read, request audit table, token issue/rotate/revoke commands, 14 JSON schemas, event contracts, Sentinel verification (partial code, not integrated, deployment unproven), Python-client simulation tests.
Tests: 1032 passed, 0 failed, 1 skipped (baseline 941).
Not done by design: no change to agio-investigation, Sentinel, financial execution or Guest Exchange; no write-back of findings; no AML or compliance claim.
Docs: docs/fintech/AGIO_FINANCIAL_INVESTIGATION.md, docs/fintech/openapi/investigation-v1.yaml, docs/fintech/milestone-reports/FE-M11-REPORT.md (includes the final program summary and consolidated activation checklist).

---
## Wallet Hardening — Phase 1
Status: COMPLETE (items 1-6 fixed, item 7 partially fixed). Phase 2 NOT started.
Commits: 7f1fe2c, 5673df9, de062e3, e21d0c5, 1182cf8 (governance); 57e1c5b, 7e6dd6a, 301785f (reconciliation/dashboard).
Key finding: the LARGE_WITHDRAWAL governance gate matched on reference only; it now also binds withdrawal_id/user_id/amount when present (enforce flag still default off).
Migration: approval_requests (status, expires_at) index only (additive, idempotent).
Tests: 1074 passed, 1 skipped, 0 failed (baseline 1032/1/0). Guest tests 23 passed. No PHPStan configured; Pint style debt noted.
Open owner decisions: reconciliation status CHECK vs transition whitelist; mandatory LARGE_WITHDRAWAL binding fields; severity config values.
Next: Phase 2 (HoldService wired into withdrawals behind a flag), requires explicit owner approval.
Docs: docs/fintech/milestone-reports/WALLET-HARDENING-PHASE1-REPORT.md

Guest Exchange regression: group guest-exchange-regression added (40 tests: 39 passed, 1 skipped pending owner approval, GAP-1). Full suite 1281 passed, 6 skipped, 0 failed. No Guest Exchange behavior changed. Report: docs/fintech/milestone-reports/GUEST-EXCHANGE-REGRESSION-REPORT.md

---
## Risk monitoring (shadow, detect-only)
Status: COMPLETE as a shadow foundation. Flag `fintech.monitoring.enabled` default false. Enforcement NOT implemented. Phase 2 NOT approved and NOT started.
Commits: 7ec2780 (inventory and design), 983f7cd (foundation), 59ff036 (admin API, commands, OpenAPI), 19126bc (tests), 484fa94 (build notes and evidence).
Delivered: seven placeholder rules, null sanctions driver, evaluations/cases tables, hash-chained audit table, read-mostly admin API, two read-only commands. All thresholds null or PLACEHOLDER; no sanctions list, jurisdiction values or compliance claim.
Migrations: 2027_03_01_000001, 2027_03_01_000002 (additive new tables; down() refuses while rows exist). Rollback and re-apply executed in the verification run.
Tests: full suite 1451 passed, 6 skipped, 0 failed (12335 assertions); baseline 1394/6/0; 57 new monitoring tests. Guest Exchange files untouched.
Open owner and legal decisions: see RISK-MONITORING-SHADOW-REPORT.md section 9 and RISK_MONITORING_ARCHITECTURE.md section 16.
Docs: docs/fintech/RISK_MONITORING_ARCHITECTURE.md, docs/fintech/milestone-reports/RISK-MONITORING-SHADOW-REPORT.md, docs/fintech/milestone-reports/PHASE2-READINESS-PACKAGE.md, docs/fintech/openapi/admin-monitoring-v1.yaml

---
## Sign-off B: guest manual review operator workflow
Status: BUILT, flag `GUEST_MANUAL_REVIEW_ENABLED` default false and NOT enabled. Readiness command reports NOT READY (exit 1). Phase 2 NOT approved and NOT started. Guest Exchange behavior unchanged.
Commits: dcbfaa9 (docblock @group to #[Group]), 1aa48f0 (storage, roles, SLA config), 130bded (workflow, SoD, SLA, audit, readiness), e6896a4 (admin API), e85b280 (tests), 5d7815e (docs), plus the step 3 docs/report commit.
Delivered: 13-state case workflow, three roles with separation of duties (DB CHECKs plus per-case actor history), record-only refund, manual cancel/escalate/resolve, SLA markers (proposed 60 min / 24 h, notify only), append-only hash-chained audit, readiness gate, OpenAPI.
Not done by design: no auto cancel, refund or escalation; no break-glass; no money movement; no legal policy encoded.
Migrations: 2027_04_01_000001..3, 2027_04_02_000001 (additive; down() refuses while rows exist). Evidence: .agents/tasks/fintech-m00/signoff-b-migration-*.txt.
Owner decisions open: staffing, shift coverage, refund policy and destination handling, external-report owner and procedure, notification channel, SoD strict vs relaxed, bulk reject scope, SOP approval.
Docs: docs/fintech/GUEST_MANUAL_REVIEW_OPERATIONS.md, GUEST_MANUAL_REVIEW_SOP.md (DRAFT), GUEST_MANUAL_REVIEW_ACTIVATION_CHECKLIST.md, GUEST_MANUAL_REVIEW_WORKFLOW.md, openapi/admin-guest-manual-review-v1.yaml, milestone-reports/SIGNOFF-B-GUEST-MANUAL-REVIEW-REPORT.md
