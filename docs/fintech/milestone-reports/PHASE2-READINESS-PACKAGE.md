# Phase 2 readiness package

Branch `fintechEngineeringIntegration`, local only, nothing pushed. HEAD when first written: `484fa94` plus that package's commit.
Pre-Phase-1 base used for path checks: `ae55132` (the FE-M11 baseline named in `WALLET-HARDENING-PHASE1-REPORT.md`).

**Phase 2 is NOT approved and NOT started.** No HoldService integration, fund reservation, withdrawal settlement or fund release exists in this branch. Section 7 is a proposal only.

> **Revision 2 (sign-off C, 2026-12-09).** Refreshed after sign-off A (bulk approval), sign-off B (guest manual review operations) and sign-off C (legacy sunset readiness, identity-document governance tooling, compliance integrations and the fail-closed screening gate). Base of sign-off C: `f6846ac`; sign-off C commits `2cc77f0`, `f319608` plus the commit carrying this revision. Sections 1.2, 1.3, 2, 3.2, 4, 5, 6, 7 and 8 were updated, and a new section 9 holds the consolidated list of unresolved owner and legal decisions. Full report: `SIGNOFF-C-LEGACY-AND-COMPLIANCE-REPORT.md`.
>
> **Built but OFF versus live (plain statement).** Live today: the legacy `POST guest/exchange` endpoint (still enabled and still collecting identity documents, now with a default `Sunset` header), `guest/orders`, the withdrawal flow, and `bulkAction` approve on the shared governed core (the governance gate itself only evaluates when `FINTECH_GOVERNANCE_ENFORCE` is true, which is off). Built but off or inert: guest manual review (flag false), the fail-closed screening gate (flag false, `required_products` empty, not wired to any money-moving flow), identity-document tools (flag false, no key, no retention), all compliance drivers (null), monitoring, reconciliation, audit, ledger, holds, investigation API. Nothing was enabled in any `.env` file. No compliance claim is made.

Sources: existing milestone reports, evidence files under `.agents/tasks/fintech-m00/`, `git` and the commands run for `RISK-MONITORING-SHADOW-REPORT.md`. Where a number comes from an older report it is marked "reported".

## 1. Overall architecture

### 1.1 Current (live) versus shadow components

```mermaid
flowchart LR
  subgraph LIVE["LIVE today (flag-independent)"]
    GO["guest/orders (canonical guest API)"]
    GL["GuestLimitService, CheckJurisdiction, quotes, providers"]
    WD["Withdrawal: submit (balance check) -> admin approve (debit)"]
    GATE["Governance gate on approve (checks only if enforce flag on)"]
    LEG["Legacy POST guest/exchange (deprecated, still enabled)"]
  end
  subgraph FLAGGED["Behind flags, default OFF (shadow / detect-only)"]
    MR["Guest manual-review state (GUEST_MANUAL_REVIEW_ENABLED)"]
    REC["Reconciliation engine and guest-order reconciliation (FINTECH_RECONCILIATION_ENABLED)"]
    MON["Risk monitoring (FINTECH_MONITORING_ENABLED)"]
    AUD["FE-M03 audit, idempotency, workflows, rate snapshots"]
    INV["AGIO investigation read-only API (FINTECH_INVESTIGATION_ENABLED)"]
    LED["Double-entry ledger (FINTECH_LEDGER_ENABLED, AUTHORITATIVE off)"]
    HOLD["HoldService (FINTECH_WALLET_HOLDS_ENABLED): exists, not wired into withdrawals"]
  end
  GO --> GL
  GO -. observed by .-> MON
  GO -. read by .-> REC
  MR -. flags orders from .-> GO
  REC --> INV
  WD --> GATE
  HOLD -. NOT connected .-> WD
  MON -. no effect on .-> GO
```

Reading the diagram: dotted arrows are read-only observation. Nothing in the shadow group can change a guest order, a quote, a limit or a balance. The `HoldService` to withdrawal link does not exist (`HoldService` is referenced only by itself, `WalletHold`, `ExpireHoldsCommand`, `AppServiceProvider` and `GuestOrderReconciliationService`; grep over `app/` found no withdrawal controller or service reference).

### 1.2 All flags in `config/fintech.php` (grep of `env(`)

| Env key | Default | State |
|---|---|---|
| `FINTECH_ROUNDING_POLICIES` | false | shadow |
| `FINTECH_DEFAULT_ROUNDING_MODE` | `FLOOR` | setting |
| `FINTECH_RATE_SNAPSHOTS` | false | shadow |
| `FINTECH_GOVERNANCE_ENFORCE` | false | gate off, not enforced |
| `FINTECH_GOVERNANCE_SIGNED_OFF` | false | gate off |
| `FINTECH_GOVERNANCE_STEP_UP_ENABLED` | false | off |
| `FINTECH_GOVERNANCE_STEP_UP_WINDOW` | 900 | setting |
| `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD` | 10000 | setting (USD) |
| `FINTECH_MC_WITHDRAWAL_THRESHOLD` | 10000 | setting |
| `FINTECH_MC_ADJUSTMENT_THRESHOLD` | 1000 | setting |
| `FINTECH_MC_CORRECTION_THRESHOLD` | 500 | setting |
| `FINTECH_AUDIT_ENABLED` | false | shadow |
| `FINTECH_AUDIT_RETENTION_DAYS` | 2555 | PROPOSED, legal review |
| `FINTECH_AUDIT_PII_RETENTION_DAYS` | 365 | PROPOSED, legal review |
| `FINTECH_IDEMPOTENCY_ENABLED` | false | shadow |
| `FINTECH_IDEMPOTENCY_TTL_DAYS` | 7 | PROPOSED |
| `FINTECH_IDEMPOTENCY_TRANSIENT_BACKOFF_SECONDS` | 60 | PROPOSED |
| `FINTECH_WORKFLOWS_ENABLED` | false | shadow |
| `FINTECH_WORKFLOWS_RECOVERY_STALENESS_MINUTES` | 10 | PROPOSED |
| `FINTECH_WORKFLOWS_MAX_RETRIES_DEFAULT` | 3 | PROPOSED |
| `FINTECH_WEBHOOK_REPLAY_PROTECTION` | **true** | live |
| `FINTECH_WEBHOOK_REPLAY_WINDOW_SECONDS` | 300 | live |
| `FINTECH_WEBHOOK_VERIFY_ONCHAIN` | false | shadow |
| `FINTECH_WALLET_HOLDS_ENABLED` | false | HoldService refuses while false |
| `FINTECH_RECONCILIATION_ENABLED` | false | off |
| `FINTECH_RECONCILIATION_DEAD_MAN_HOURS` | 25 | setting |
| `FINTECH_RECONCILIATION_AMOUNT_TOLERANCE_PCT` | `0.0000` | setting |
| `FINTECH_RECONCILIATION_TIME_WINDOW_MINUTES` | 0 | setting |
| `FINTECH_RECONCILIATION_SEVERITY_DEFAULT` | `high` | setting (owner-approved) |
| `FINTECH_RECONCILIATION_USD_RATE_MAX_AGE_HOURS` | 720 | setting |
| `FINTECH_MONITORING_ENABLED` | false | shadow (this milestone) |
| `FINTECH_MONITORING_MODE` | `shadow` | only mode |
| `FINTECH_MONITORING_QUEUE` | `monitoring` | setting |
| `FINTECH_MONITORING_PERSIST_CLEAN` | false | setting |
| `FINTECH_MONITORING_HASH_KEY` | unset | falls back to `APP_KEY` |
| `FINTECH_LEDGER_ENABLED` | false | shadow |
| `FINTECH_LEDGER_AUTHORITATIVE` | false | off |
| `FINTECH_LEDGER_AMOUNT_SCALE` | 8 | setting |
| `FINTECH_LEDGER_REQUIRE_APPROVER` | true | setting |
| `FINTECH_LEDGER_ALLOW_MANUAL_KINDS` | false | setting |
| `GUEST_LEGACY_EXCHANGE_ENABLED` | **true** | legacy endpoint works; `false` would return 410 |
| `GUEST_LEGACY_EXCHANGE_SUNSET_AT` | `2027-03-08T00:00:00Z` (changed in sign-off C; was unset) | owner-PROPOSED date; the `Sunset` header is now emitted by default; informational unless the next row is true |
| `GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET` | false | new; automatic retirement after the sunset date, off |
| `GUEST_LEGACY_EXCHANGE_READINESS_WINDOW_DAYS` | 30 | new; usage evidence window |
| `GUEST_LEGACY_EXCHANGE_PRODUCTION_LOG_PATH` | empty | new; evidence source, none configured |
| `GUEST_LEGACY_EXCHANGE_CONSUMER_NOTIFICATION_REF` | empty | new; owner attestation reference, unset |
| `GUEST_LEGACY_EXCHANGE_WANTS_ACCOUNT_DECISION_REF` | empty | new; owner decision reference, unset |
| `GUEST_IDENTITY_DOCUMENTS_TOOLS_ENABLED` | false | new; `--execute` on the encrypt and purge tools is refused while false (dry run is the default) |
| `GUEST_IDENTITY_DOCUMENTS_RETENTION_DAYS` | unset (null) | new; undecided, needs legal approval |
| `GUEST_IDENTITY_DOCUMENTS_ENCRYPTION_KEY_ID` / `_ENCRYPTION_KEY` | unset | new; no key configured |
| `GUEST_IDENTITY_DOCUMENTS_RESTRICT_ACCESS` | false | new; permission gate on document viewing, off (unchanged behavior) |
| `GUEST_MANUAL_REVIEW_ENABLED` | false | off |
| `GUEST_MANUAL_REVIEW_INITIAL_REVIEW_MINUTES` | 60 | owner-proposed target |
| `GUEST_MANUAL_REVIEW_RESOLUTION_MINUTES` | 1440 | owner-proposed target (24 h) |
| `GUEST_MANUAL_REVIEW_SOD_STRICT` | true | separation of duties enforced when the feature is on |
| `GUEST_MANUAL_REVIEW_TESTS_ATTESTATION`, `_NOTIFY_CHANNEL`, `_REFUND_POLICY_REF`, `_LEGAL_REVIEW_REF` | empty | activation readiness inputs, all unset |
| `FINTECH_COMPLIANCE_FAIL_CLOSED_ENABLED` | false | new; ScreeningGate pause, off; even when true it acts only for products in `fintech.compliance.sanctions.required_products`, which is empty |
| `FINTECH_COMPLIANCE_IP_HASH_KEY` | unset | new; falls back to a key derived from `APP_KEY` |

Non-env compliance settings in `config/fintech.php` (`fintech.compliance.*`) are all null, empty or off: sanctions `list_source` null, `required_products` `[]`, fraud provider `null`, geo provider `null`, privacy `store_raw_ip` false, retention periods null, `readiness_required` set per integration. The monitoring rule thresholds stay null.
| `GUEST_RECONCILIATION_LOOKBACK_DAYS` | 30 | PROPOSED SLA |
| `GUEST_RECONCILIATION_DEPOSIT_MINUTES` | 30 | PROPOSED SLA |
| `GUEST_RECONCILIATION_PAYOUT_MINUTES` | 30 | PROPOSED SLA |
| `GUEST_RECONCILIATION_STALLED_MINUTES` | 180 | PROPOSED SLA |
| `GUEST_RECONCILIATION_MANUAL_REVIEW_MINUTES` | 60 | PROPOSED SLA |
| `FINTECH_INVESTIGATION_ENABLED` | false | API answers 503 |
| `FINTECH_INVESTIGATION_SERVICE_EMAIL` | `service-investigation-read@internal.agio` | setting |
| `FINTECH_INVESTIGATION_TOKEN_TTL_DAYS` | 30 | setting |
| `FINTECH_INVESTIGATION_RATE_LIMIT` | 300 | setting |
| `FINTECH_INVESTIGATION_ID_KEY` | unset | falls back to `APP_KEY` |

Related flag outside `config/fintech.php`: `PERMISSION_EVENTS_ENABLED` (`config/permission.php`), which controls permission-history recording; reported as default on in the Phase 1 report.

Architecture changes since revision 1:
- `bulkAction` approve now calls the shared governed approval core (governance gate, ownership policy, locks, pending re-check, amount check, idempotency, per-item audit, partial-failure report). Bulk reject is unchanged.
- Guest manual review gained a case workflow with separation of duties, SLA markers, a hash-chained audit table and an admin API behind `GUEST_MANUAL_REVIEW_ENABLED` (503 while off).
- A compliance layer was added (`app/Domain/Compliance`): `ComplianceIntegrationRegistry` (status only), `ScreeningGate` and `OrderScreeningPause`. `ProvisionDepositAddress` checks `OrderScreeningPause`, which does nothing unless the fail-closed flag is on and `guest_order` is listed as required. It is not connected to withdrawals, quotes, limits or any payout.
- Identity-document governance services (`app/Services/IdentityDocuments`) back four commands (readiness, inventory, encrypt, purge) and an optional permission gate and access event on the two admin document endpoints.

### 1.3 Live versus shadow

- Live: Guest Exchange (`guest/orders`, legacy endpoint with deprecation headers), withdrawal submit and approve flow, webhook replay protection, the Phase 1 hardening (ownership policy, lock-time recheck, idempotent approve), permission history, reconciliation severity default `high`. The large-withdrawal governance gate only evaluates when `FINTECH_GOVERNANCE_ENFORCE` is true, which is off by default.
- Shadow or off: everything with a `false` default in the table, including monitoring, reconciliation runs, guest manual review, audit, ledger, holds, investigation API.

## 2. Consolidated test results

Counts come from the reports and evidence files named; the sign-off C row was executed in this revision's run (strictly sequential; Docker Desktop failed once mid-run and the interrupted suites were re-run in full; no test-DB reset was needed). Each full-suite run was sequential on the shared test DB.

| Work | Reported result | Source |
|---|---|---|
| Phase 1 (verification at `df0cceb`) | 1074 passed, 1 skipped, 0 failed (9414 assertions); baseline 1032/1/0; guest tests 23 passed | `WALLET-HARDENING-PHASE1-REPORT.md` |
| Phase 1 close-out | 1157 passed, 1 skipped, 0 failed (9723 assertions); 160 passed after pint on Reconciliation/Governance; guest and hold regression 52 passed | `WALLET-HARDENING-PHASE1-CLOSEOUT-REPORT.md` |
| Phase 1b (owner decisions) | 1241 passed, 5 skipped, 1 failed (10092 assertions); the 1 failure was `HotfixGroupCTest::test_h7_...` caused by the approved 422 to 200 idempotency change, test updated in `b55b740`; concurrency 6 passed | same file, section 3 |
| Phase 1b follow-ups | Run 1: 43 failed, 6 skipped, 1273 passed (3 real H7 failures, rest shared-DB interference per that report); **run 2 final: 1316 passed, 6 skipped, 0 failed (10540 assertions)** vs baseline 1281/6/0 | `PHASE1B-FOLLOWUPS-REPORT.md` |
| Guest regression suite | group `guest-exchange-regression` 39 passed + 1 skipped; full suite 1281 passed, 6 skipped, 0 failed (10421 assertions) | `GUEST-EXCHANGE-REGRESSION-REPORT.md` |
| Legacy guest endpoint deprecation | new `GuestLegacyExchangeDeprecationTest` 16 passed; group 55 passed + 1 skipped; full suite 1332 passed, 6 skipped, 0 failed (10625 assertions) | `GUEST-LEGACY-RETIREMENT-PHASE-A-REPORT.md` |
| Manual review and reconciliation | 62 new passed; group `guest-exchange-regression` 83 passed + 1 skipped; `guest-reconciliation` 44 passed; Jest 13 suites, 123 tests; full suite 1394 passed, 6 skipped, 0 failed (10935 assertions) | `GUEST-MANUAL-REVIEW-AND-RECONCILIATION-REPORT.md` |
| Monitoring (revision 1) | monitoring 57 passed (1385); group `guest-exchange-regression` 89 passed + 1 skipped (736); `guest-reconciliation` 44 passed (180); Governance 78; Fintech 205; Investigation 81; Architecture 16; Unit 454 | `monitoring-verify-tests.txt` |
| Monitoring full suite (revision 1) | 1451 passed, 6 skipped, 0 failed (12335 assertions), 1009.98 s | `monitoring-verify-tests.txt` |
| Sign-off A (bulk approval) | `BulkWithdrawalApprovalTest` 13 passed (122); concurrency 3 passed (33); Governance 91 passed (471); Hotfix 44 passed; guest regression 89 passed + 1 skipped; `guest-reconciliation` 44 passed; **full suite 1467 passed, 6 skipped, 0 failed, 12465 assertions** | `SIGNOFF-A-BULK-APPROVAL-REPORT.md`, `signoff-a-iter-*.txt` |
| Sign-off B (guest manual review ops) | `guest-manual-review-ops` 59 passed (1020); `tests/Feature/GuestReview` 72 passed; concurrency 4 passed (45); `guest-exchange-regression` 96 passed + 1 skipped (809); **full suite 1539 passed, 6 skipped, 0 failed, 13594 assertions** (1873 s) | `SIGNOFF-B-GUEST-MANUAL-REVIEW-REPORT.md`, `signoff-b-step2-runs`, `signoff-b-step3-runs` |
| **Sign-off C (this workflow)** | guest-legacy-sunset 16 passed (80); guest-documents-governance 14 passed (82); compliance-integrations 7 passed (49); screening-gate 27 passed (126); `GuestLegacyExchangeDeprecation` 16 passed (86); `tests/Feature/GuestExchange` 80 passed + 1 skipped (595); `guest-exchange-regression` 96 passed + 1 skipped (810); `guest-reconciliation` 44 passed (180); `guest-manual-review-ops` 59 passed (1020); monitoring filter 57 passed (1385); `tests/Feature/Fintech/Reconciliation` 170 passed (668); Governance 91 passed (481); **full suite 1603 passed, 6 skipped, 0 failed, 13932 assertions (1181 s) vs baseline 1539/6/0/13594 (+64 passed, matching the 64 new tests; same 6 skips)** | `signoff-c-runs/*.txt` |

Progression of full-suite passes: 1032, 1074, 1157, 1281, 1316, 1332, 1394, 1451, 1467, 1539, 1603. The skipped count is 6 in every full run since Phase 1b follow-ups (it includes the 4 `ExchangeRequestStatusFilterGuestLinkedTest` skips kept pending owner approval; I did not itemize the other 2). Frontend Jest was last run in the manual-review work (13 suites, 123 tests) and was not re-run because no frontend file changed afterward. PHPStan is not configured.

The Phase 1b run-1 and Phase 1 first-attempt failures were caused by overlapping test processes on the shared test DB (as documented in those reports). The same thing happened in this run on my first attempt, and the clean sequential re-run is the only one recorded.

## 3. Guest Exchange regression and protection verification

### 3.1 Regression results

- `--group=guest-exchange-regression`: 96 passed, 1 skipped, 810 assertions (revision 2 run; 89/1 in revision 1).
- `--group=guest-reconciliation`: 44 passed, 180 assertions (revision 2 run).
- `--group=guest-manual-review-ops`: 59 passed, 1020 assertions (revision 2 run).
- `tests/Feature/GuestExchange` (includes the guard tests): 80 passed, 1 skipped, 595 assertions (revision 2 run).
- Guard tests (`GuestWalletHardeningIsolationTest`, `GuestFilesDoNotReferenceGovernanceTest`, `GuestNoRegistrationNoKycTest`, `GuestReconciliationGuardsTest`, `GuestGovernanceIsolationTest`, `GuestLedgerBoundaryWithFlagsTest`, `Ledger/GuestRegressionTest`): not edited since written; part of the full suite, which passed.
- Monitoring-specific: `MonitoringGuestFlowIdenticalTest` (flag off, on, rule throws, pipeline fails: guest flow identical) and `MonitoringInvestigationExclusionTest`.

### 3.2 Path check since `ae55132`

Command: `git diff --name-status ae55132..HEAD` (253 files), filtered for guest, provider, quote, limit, jurisdiction and exchange paths, plus a listing of all modified production files. Result for each guest-area production file, with the owner decision that authorized it:

| File | Commit | Change | Authorization |
|---|---|---|---|
| `app/Http/Middleware/DeprecateLegacyGuestExchange.php` (new), `bootstrap/app.php` (+1), `routes/api.php` (legacy route group) | `2cc2d23` | Deprecation headers and counter on legacy `POST guest/exchange`; 410 only if `GUEST_LEGACY_EXCHANGE_ENABLED=false` (default true) | Phase 1B message, item 1 (retire legacy flow after consumer audit and deprecation) |
| `frontend/app/(marketing)/GuestExchangeWizard.tsx` | `2cc2d23` | Legacy wizard (identity fields, document upload) replaced by the `guest/orders` flow: -862/+6 lines | Same, "migrate consumers to guest/orders" |
| `app/Http/Controllers/Api/Guest/GuestOrderController.php` | `79f9686` | +10 lines: idempotent cancel of a review order, call to `OrderManualReviewService::onGuestCancelled`, all flag-gated | Phase 1B message item 3 (manual-review state, cancellation and refund handling) |
| `app/Http/Resources/OrderResource.php`, `app/Models/Order.php` (+3 committed lines) | `79f9686` | Manual-review fields exposed in the order resource (flag-gated) | Same |
| `app/Jobs/ProvisionDepositAddress.php` | `79f9686` | Flags the order for manual review when no deposit address is available or provider unavailable; flag off is a no-op | Same (never show fabricated deposit instructions) |
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | `79f9686` | +12 lines: after a deposit to a cancelled or failed guest order's address, records a refund-review case; wrapped in try/catch, flag off by default | Item 3 (refund handling) and item 4 (deposit tracking). A provider-integration file; the owner may want to confirm the edit falls inside the approved scope |
| `frontend/components/shared/QuoteExchangeWizard.tsx`, `GuestManualReviewNotice.tsx` (new), `frontend/lib/guestManualReview.ts` (new) | `e7aeaa9` | Pending-verification notice and order reference for a manual-review order; no deposit UI shown | Item 3 |
| `app/Services/OrderManualReviewService.php` (new), `GuestOrderReconciliationService.php` (new), `Sources/GuestOrderSource.php` (new), guest reconcile commands (new) | `79f9686`, `4521d49` | Detection only; guest orders read by uuid with null `user_id` | Items 3 and 4 |
| Migrations `2027_02_01_000001`, `2027_02_02_000001` | `79f9686`, `4521d49` | Nullable manual-review columns on `orders`; reconciliation case types | Items 3 and 4 |
| `app/Models/Currency.php` | `d8fba39` | Dedicated `rate_updated_at` for stablecoin freshness; shared model, not a guest path | Second Phase 1 decision list, item 5 |

Additions after revision 1 (`484fa94` to HEAD), each justified by an owner decision:

| File | Commit | Change | Authorization |
|---|---|---|---|
| `app/Services/OrderManualReviewService.php` | `130bded` (sign-off B workflow hooks), `f319608` (sign-off C) | Sign-off C adds internal reason codes `SCREENING_UNAVAILABLE` and `SCREENING_HIT`, and `outwardReason()` maps them to the neutral provider-verification code for guests | Readiness sign-off decision 6 (pause the affected transaction where required screening is unavailable; do not fail open). Inert while the manual-review and fail-closed flags are off |
| `app/Http/Resources/OrderResource.php` | `f319608` | One line: non-admin viewers get `outwardReason()` for `manual_review_reason`; admins see the raw reason. Only inside the existing flag-gated manual-review block | Same, plus Phase 1B item 3 (no tipping off, clear pending-verification message) |
| `app/Jobs/ProvisionDepositAddress.php` | `f319608` | 5 lines: returns early when `OrderScreeningPause::holds($order)`. No-op unless fail-closed is on and `guest_order` is listed as required (empty list by default). Not a money-moving change while off | Readiness sign-off decision 6 |
| `app/Http/Middleware/DeprecateLegacyGuestExchange.php` | `2cc77f0` | Adds the optional retire-after-sunset switch (default false) and the default `Sunset` header date | Readiness sign-off decision 5 (sunset 8 March 2027, audit consumers first) |
| `app/Http/Controllers/Api/Admin/KycController.php`, `FileServeController.php` | `2cc77f0` | Admin read-side only: optional permission gate (default off) and an access audit event for legacy identity documents; transparent decrypt if a file was encrypted by the tool | Readiness sign-off decision 5 (restrict access, encrypt, delete after retention). These are admin endpoints, not guest paths |
| `routes/api.php`, `app/Providers/AppServiceProvider.php`, `bootstrap/*` | monitoring, sign-off B, C | Admin-only routes and provider registration (monitoring API, guest review API, compliance provider) | Respective sign-off decisions; no guest route was changed |
| `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `TatumWebhookController.php`, `app/Models/Order.php` (committed part) | none since `79f9686` | Unchanged since revision 1 (`git diff 484fa94 HEAD` is empty for them) | n/a |

Not in the diff: `ExchangeRequestController` (commit `354b8da` changed it, `39f7547` reverted it; the net difference from `ae55132` is empty), `GuestLimitService`, `CheckJurisdiction`, quote and pricing code, provider adapters, supported pairs, order creation. The owner's instruction to keep guest logic untouched is met apart from the files in the table above.

Open item from this verification: uncommitted edits to `app/Models/Order.php`, `phpunit.xml`, `docker-compose.yml` and `app/Http/Middleware/EnsureUserIsAdmin.php` are owner-held in the working tree (details in `RISK-MONITORING-SHADOW-REPORT.md` section 6.5 and `UNCOMMITTED-EDITS-REVIEW-PACK.md`). They are not part of any commit, and `git diff --name-only f6846ac HEAD` lists none of them. The full backend suite in this revision ran with them present in the working tree.

Protected-path check for sign-off C (`git diff --name-only f6846ac HEAD`): no `GuestExchangeController`, no `HoldService`, no provider adapter, quote, pricing, limit or jurisdiction file, no `Order.php`, `phpunit.xml`, `docker-compose.yml` or `EnsureUserIsAdmin.php`.

## 4. Reconciliation verification

- Sources (`app/Services/Reconciliation/Sources`): `BankSettlementSource`, `BlockchainDepositSource`, `BlockchainPayoutSource`, `GuestOrderSource`, `LedgerSource`, `LiquidityProviderSource`, `LocalPaymentSource`, `NetworkFeeSource`, `ProviderApiLogSource`, `ProviderFeeSource`, `TatumSource`, `WalletBalanceSource`, `WebhookEventSource`.
- Gate: nothing runs while `FINTECH_RECONCILIATION_ENABLED` is false. Guest reconciliation uses the same flag (no second flag) and is detection only.
- Guest case types (reported): `guest_deposit_not_progressed` (high), `guest_completed_without_payout` (critical), `guest_payout_unverified` (high), `guest_payout_without_order` (critical), `guest_order_stalled` (high), `guest_manual_review_stale` (high), plus reused existing types for late deposits.
- Idempotency: one open case per case type and order (service check plus partial unique index `rec_cases_guest_open_unique`); same-status PATCH to a case is idempotent (self-edges); webhook replay for a guest order creates one `webhook_events` row and one queued job (reported test).
- Guest coverage: orders read by uuid, `user_id` stays NULL, no authenticated user required. 44 tests in group `guest-reconciliation` passed this run, covering each detection, dry run, idempotency, null `user_id`, no wallet or ledger change, flag off.
- Severity: default `high`; `WALLET_BALANCE` and `LEDGER_INTEGRITY` keep a hard high floor; thresholds 1000 and 10000 evaluated on USD-equivalent amounts with a fail-safe for unnormalizable amounts. Six explicit `medium` case types pinned by test.
- **Known false positive:** `ReconciliationService::reconcileOrderLedger` expects at least two journal entries for each completed order. Guest orders never post to the ledger, so each completed guest order raises `ledger_posting_missing`. Not fixed (touches shared ledger reconciliation); owner decision pending.
- Other gaps (reported): guest audit trail is not written to `financial_audit_entries`; reconcile commands are not scheduled; verification is fixture based; `PROVIDER_VERIFICATION_REQUIRED` is unreachable until an adapter emits `verification_required`.
- Monitoring does not write to reconciliation tables; it reads existing rows only.
- Revision 2 run: `tests/Feature/Fintech/Reconciliation` 170 passed (668 assertions), `guest-reconciliation` 44 passed (180), Governance 91 passed (481), monitoring filter 57 passed (1385). Evidence: `signoff-c-runs/reconciliation.txt`, `group-guest-reconciliation.txt`, `governance.txt`, `monitoring.txt`. Verification is still fixture based on the local dev DB; reconciliation remains off (`FINTECH_RECONCILIATION_ENABLED=false`) and its commands unscheduled. Guest manual-review cases (sign-off B) and screening pauses (sign-off C) are not reconciliation sources; a paused order surfaces only through the existing `guest_manual_review_stale` detection when manual review is on.

## 5. Migration and rollback inventory

Program migrations are those dated `2027_01_21` onward (Phase 1 onward). Earlier `2027_01_10` to `2027_01_20` files belong to FE-M08 to FE-M11 and are outside this program.

| Migration | Purpose | `down()` behavior | Rollback evidence |
|---|---|---|---|
| `2027_01_21_000001_add_status_expires_at_index_to_approval_requests` | Index | Drops the index (`DROP INDEX IF EXISTS`) | `phase1b-migrations.txt` (rollback `--step=2` and `--step=4` sequences include it); `closeout-d2-migration-evidence.md` lists it as Ran |
| `2027_01_22_000001_extend_reconciliation_cases_status_check` | Adds four statuses to the CHECK | Restores the old CHECK; refuses (RuntimeException, nothing changed) if a row uses an added status | `closeout-d2-migration-evidence.md` (down success and refusal), `closeout-final-rollback-rerun.txt`, `phase1b-migrations.txt` |
| `2027_01_23_000001_add_rate_updated_at_to_currencies` | Column | Drops the column if present | `phase1b-migrations.txt` (`--step=4` rollback, re-apply) |
| `2027_01_23_000002_add_asset_network_id_to_ledger_accounts` | Nullable FK tag | Drops FK and column if present | `phase1b-migrations.txt` |
| `2027_02_01_000001_add_manual_review_columns_to_orders_table` | Two nullable columns plus partial index | Refuses while any order has a `manual_review_reason`; otherwise drops index and columns | `guest-review-migration-final.txt` (rollback `--step=2`, re-apply, "Nothing to migrate") |
| `2027_02_02_000001_add_guest_reconciliation_case_types` | CHECK extended with guest types plus partial unique index | Refuses while any case uses a guest type; otherwise restores the CHECK and drops the index | `guest-review-migration-final.txt` |
| `2027_03_01_000001_create_monitoring_evaluations_and_cases_tables` | New tables | Refuses while rows exist; otherwise drops | `monitoring-verify-migration.txt` (this run), `monitoring-migration-apply-rollback.txt` |
| `2027_03_01_000002_create_monitoring_audit_entries_table` | New append-only table with triggers | Refuses while rows exist; otherwise drops table and function | `monitoring-verify-migration.txt` (this run) |

Added after revision 1 (all within the 2027_04 and 2027_05 series):

| Migration | Purpose | `down()` behavior | Rollback evidence |
|---|---|---|---|
| `2027_04_01_000001_create_guest_review_case_tables` | Guest review case, transition and SLA marker tables | Refuses while rows exist (per sign-off B); otherwise drops | `signoff-b-migration-rollback.txt` (`--step=4`, tables empty), `signoff-b-migration-pretend.txt`, `signoff-b-migration-apply.txt`, `signoff-b-migration-README.txt` |
| `2027_04_01_000002_create_guest_review_audit_entries_table` | Append-only hash-chained audit table | Refuses while rows exist; otherwise drops table and function | same files |
| `2027_04_01_000003_add_manual_review_resolved_at_to_orders_table` | Nullable `orders.manual_review_resolved_at` | Refuses (RuntimeException) when the column holds data; otherwise drops it | same files |
| `2027_04_02_000001_extend_guest_review_for_operator_workflow` | Extra nullable columns for the operator workflow | Refuses (RuntimeException) when added columns hold data; otherwise `DROP COLUMN IF EXISTS` | same files |
| `2027_05_01_000001_create_guest_document_events_table` | Append-only, PII-free identity-document tool events | Refuses while rows exist ("Export them first; no data was changed"); otherwise drops table and trigger function | `signoff-c-migration-1-status-before.txt` through `-6-status-after.txt`: rollback `--step=1` succeeded (table empty), `--pretend` printed the final SQL, re-apply succeeded, status Ran `[17]` |

Flag for the owner: the rollback refusal path of `2027_04_*` and `2027_05_01` (down() while rows exist) is covered by tests, not exercised on the dev DB, because the tables were empty. The rollback `--step=4` evidence for 2027_04 comes from sign-off B, not from this revision's run. The 2027_05 migration is PostgreSQL-specific (returns early otherwise). Nothing here has run outside the local Docker dev DB.

No migration lacks recorded rollback evidence. Caveats:
- The Phase 1b migration evidence file notes that earlier blocks were disturbed by tool timeouts and identifies a "CLEAN SEQUENCE" as authoritative; `guest-review-migration-final.txt` also records that an interrupted attempt rolled back and re-applied `2027_01_23_000001/2` unintentionally.
- Evidence was produced on the local Docker dev DB only. No migration has been run against any other environment.
- The `2027_01_22`, `2027_02_02` and monitoring migrations are PostgreSQL-specific (they return early on other drivers).

## 6. Remaining security and compliance risks (re-ranked, de-duplicated; revision 2)

Ranked by potential for money loss or regulatory exposure. None is claimed as a legal conclusion. Items fixed since revision 1 are listed at the end.

1. **No sanctions, AML or fraud screening is active for any guest or user flow.** Every compliance driver is the null driver (`fintech:compliance-integrations-status`: 8 integrations on null drivers). The fail-closed `ScreeningGate` is built but off, lists no required product, and is wired only to guest deposit-address provisioning. Until counsel decides provider, lists, thresholds and scope, and the owner enables it, guest orders proceed unscreened. Withdrawals are not covered at all.
2. **Legacy `POST guest/exchange` still live and still collects identity documents.** National ID numbers are stored in plain text, the document files are unencrypted, retention is undecided (null), production traffic is not verifiable from local data, external consumers are not attested as notified. Local inventory: 6 orphan files, 0 rows with a document. The encrypt and purge tools exist but are off, keyless and have not been run on any file.
3. **Withdrawal funds are not reserved at submission (the Phase 2 problem).** `WalletWithdrawalController::submitWithdrawal` only checks the balance, the wallet is debited at approval, and several pending requests can overlap one balance. Approval-time checks hold in concurrency tests, but overlap is not prevented. Not worked on, by decision.
4. **Large-withdrawal governance is not enforced.** `bulkAction` approve and single approve now share the governed core, but the gate only evaluates when `FINTECH_GOVERNANCE_ENFORCE=true` (default false). Bulk reject has no gate or per-item ownership check. Repeat approve returns 200 `already_approved` instead of 422; clients must be told.
5. **Guest funds with no refund path.** Cancellation does not call the provider, and a deposit that arrives after cancellation is only detected. Manual review (which carries cancel, refund and escalation handling) is built but off: no staffing, SOP, notification channel or refund policy is approved. Until it is activated, a guest on an order with no deposit address can still see misleading deposit messaging.
6. **`super_admin` change** in `EnsureUserIsAdmin.php` (uncommitted, rejected for now) would open about 180 admin routes by role alone. It stays isolated pending an authorization hierarchy. The guest manual-review roles do not depend on it.
7. **Guest jurisdiction control is largely inactive.** Country header untrusted by default and unknown country means allow. Per-country policy is empty and needs counsel.
8. **Audit and data protection.** Guest orders are not in the FE-M03 audit writer; the monitoring and guest-review audit chains have verifiers only through commands and a DBA can bypass append-only triggers; IP and geo privacy defaults (no raw IP, country precision) and all retention periods are unconfirmed; no purge job exists for monitoring or compliance data.
9. **Operational.** Monitoring needs a queue worker (`monitoring` queue); monitoring events have no outbox visibility; reconciliation and guest-review SLA commands are unscheduled; `DbReplicaLogger` is missing a `CacheService` import (existing defect, not touched); the shared test DB makes overlapping test runs fail falsely; the ExchangeRequest classic status filter is client-side only.
10. **Data quality.** Guest orders raise a false `ledger_posting_missing` when completed; stablecoins without rate history are treated as stale; custody accounts of multi-network assets are untagged; six reconciliation case types remain at `medium` pending individual review.
11. **Uncommitted owner-held edits** (`Order.php`, `phpunit.xml`, `docker-compose.yml`, `EnsureUserIsAdmin.php`) and three untracked tests are in the working tree and run with every suite; their effect on results is not isolated.
12. **Static analysis absent.** PHPStan is not configured. Pint was run on the sign-off C files (one trailing-whitespace issue was fixed); older files carry style debt.

Fixed since revision 1: `bulkAction` bypassing the gate and ownership policy; docblock `@group` tags that PHPUnit 12 ignored (converted in sign-off B); the legacy wizard that required documents (migrated to `guest/orders` in `2cc2d23`).

## 7. Phase 2 proposal OUTLINE

**PROPOSAL ONLY. NOT APPROVED. NOT STARTED.** This outline is for the owner's decision. No code for it exists.

Purpose: reserve funds when a withdrawal is requested so overlapping pending requests cannot exceed the balance.

Possible shape:
- Wire `HoldService` into the registered-user withdrawal flow behind a new flag (default off), additionally requiring the existing `FINTECH_WALLET_HOLDS_ENABLED` and the governance gate (`HoldService` already refuses to run without them).
- At submit: reserve the amount instead of only checking the balance. At approve: convert the hold into the debit inside the existing lock order (`withdraw_requests` then `wallets`). At reject, expiry or cancel: release the hold (the `ExpireHoldsCommand` already exists).
- `bulkAction` approve now uses the shared governed approval core, so a hold-aware approve can be added in one place for both single and bulk approval. Bulk reject is still outside that core and needs a decision before holds are released on reject.
- Keep Guest Exchange out of scope (`INV-GUEST-1` guard stays; no hold for guest operations).

What it would change: withdrawal submission semantics (a hold reduces available balance), admin approve and reject behavior, balance display, and reconciliation (new hold-versus-balance checks).

Tests required: hold at submit; two overlapping requests cannot exceed balance (concurrency); approve converts the hold and debits once (idempotent repeat); reject, expiry and cancel release the hold; `bulkAction` parity; flag-off identical to today; governance gate interaction; guest regression groups unchanged; guest flows never create a hold; reconciliation of holds versus wallet balance.

Rollback: flag off restores today's behavior for new requests. Existing holds need a documented release procedure before disabling. Any new migration needs a `down()` that refuses while holds exist and recorded rollback evidence.

Preconditions to decide first: bulk reject scope and batch-size cap (the bulk approve gap is closed), governance enforce and sign-off state, the screening and fail-closed decision for withdrawals (not covered by the current gate), repeat-approve contract, treatment of already-pending requests at activation, and who may release a hold manually.

## 8. Owner sign-off

Each item takes one of: approve, reject, defer.

| Item | Decision (approve / reject / defer) | Name | Date |
|---|---|---|---|
| Phase 1 and Phase 1b results accepted | | | |
| Sign-off A: bulk approval on the shared governed core | | | |
| Sign-off B: guest manual review built, flag stays off | | | |
| Sign-off C: legacy sunset readiness and document governance tooling (nothing executed) | | | |
| Sign-off C: compliance integrations and fail-closed gate built, flag stays off | | | |
| Guest Exchange protection verification accepted (section 3) | | | |
| Reconciliation verification accepted (section 4) | | | |
| Migration and rollback inventory accepted (section 5) | | | |
| Monitoring shadow foundation accepted (flag stays off) | | | |
| Uncommitted `Order.php` edit: commit, discard or keep local | | | |
| Uncommitted `phpunit.xml` edit: commit, discard or keep local | | | |
| Uncommitted `docker-compose.yml` edit: commit, discard or keep local | | | |
| `super_admin` change (`EnsureUserIsAdmin.php`) | | | |
| Reinstating the `354b8da` status filter | | | |
| Phase 2 proposal (section 7): written approval to start | | | |

Signature: ______________________ Date: ______________

## 9. Consolidated list of unresolved owner and legal decisions

Nothing below is decided. Phase 2 stays NOT APPROVED regardless of the answers.

### 9.1 Money flow
1. Bulk reject: should it also get the gate and ownership policy (scope, behavior change)?
2. Batch-size cap for `bulkAction` (none today; a number is needed).
3. Repeat-approve contract: keep 200 `already_approved`, or return 422 again; client notification.
4. Activation of `FINTECH_GOVERNANCE_ENFORCE` (and `SIGNED_OFF`): when, and for which thresholds.

### 9.2 Guest manual review
5. Activation of `GUEST_MANUAL_REVIEW_ENABLED` and its date (the readiness gate must pass first).
6. Staffing for Compliance Officer, Operations Reviewer and Finance Approver; separation-of-duties confirmation (strict mode is on by default).
7. Shift coverage against the 60-minute initial and 24-hour resolution targets.
8. Refund policy (who approves, which asset and amount, fees, partial refunds).
9. Destination handling: where a refund goes when the original sender cannot be refunded to.
10. Notification channel for review cases.
11. SOP approval (the SOP is a draft) and legal review reference.

### 9.3 Legacy guest endpoint
12. Confirm the 8 March 2027 sunset date.
13. Who flips the retirement switch (`GUEST_LEGACY_EXCHANGE_ENABLED=false` or `RETIRE_AFTER_SUNSET=true`) and when, after the readiness gate passes.
14. External consumers: who notifies them, and the attestation reference. Production log source for traffic evidence.
15. Identity-document retention period, encryption key custody, and approval to run encrypt and purge (inventory shows 6 orphan files locally; production unknown).
16. `wants_account`: replacement on `guest/orders` or drop it (optional only, never mandatory).

### 9.4 Compliance and legal (qualified counsel required)
17. Sanctions provider selection and applicable sanctions lists.
18. Match thresholds; AML rule thresholds (5 monitoring rules have null thresholds); fraud thresholds.
19. Jurisdiction rules per country and product.
20. Retention periods for screening results, fraud signals, IP data, compliance cases and audit data.
21. Suspicious-activity reporting procedure (external reporting is a human procedure; no code files reports).
22. Fail-closed activation and scope: which products belong in `required_products`, and whether to extend the gate beyond guest deposit-address provisioning (not done, not approved).
23. IP and geolocation privacy basis; confirm the defaults (no raw IP, country precision).

### 9.5 Admin authorization
24. `super_admin` hierarchy: approve a design, then the `EnsureUserIsAdmin.php` change and tests.
25. The four uncommitted edits: commit decisions for `Order.php`, `phpunit.xml` and `docker-compose.yml` (and `EnsureUserIsAdmin.php` above).
26. Reinstate the `354b8da` status filter on `ExchangeRequestController` (needs written approval and a Guest Exchange impact check).

### 9.6 Technical
27. `DbReplicaLogger` is missing a `CacheService` import: approve a fix.
28. Guest `ledger_posting_missing` false positive: fix, or exclude guest orders.
29. Review the six severity `medium` case types one by one.
30. Outbox visibility of monitoring events.
31. Queue worker for the `monitoring` queue.
32. Whether guest audit may use the FE-M03 writer, whether guest cases appear in the investigation API, and scheduling the reconciliation and SLA commands.
33. Adapter change so providers can emit `verification_required`.
34. Monitoring decisions D-01 to D-19 (`RISK_MONITORING_ARCHITECTURE.md` section 16).
35. Tracking or ignoring the untracked review files under `.agents/`.
