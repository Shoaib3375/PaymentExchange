# Phase 2 readiness package

Branch `fintechEngineeringIntegration`, local only, nothing pushed. HEAD when written: `484fa94` plus this package's commit.
Pre-Phase-1 base used for path checks: `ae55132` (the FE-M11 baseline named in `WALLET-HARDENING-PHASE1-REPORT.md`).

**Phase 2 is NOT approved and NOT started.** No HoldService integration, fund reservation, withdrawal settlement or fund release exists in this branch. Section 7 is a proposal only.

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
| `GUEST_LEGACY_EXCHANGE_SUNSET_AT` | unset | no Sunset header |
| `GUEST_MANUAL_REVIEW_ENABLED` | false | off |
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

### 1.3 Live versus shadow

- Live: Guest Exchange (`guest/orders`, legacy endpoint with deprecation headers), withdrawal submit and approve flow, webhook replay protection, the Phase 1 hardening (ownership policy, lock-time recheck, idempotent approve), permission history, reconciliation severity default `high`. The large-withdrawal governance gate only evaluates when `FINTECH_GOVERNANCE_ENFORCE` is true, which is off by default.
- Shadow or off: everything with a `false` default in the table, including monitoring, reconciliation runs, guest manual review, audit, ledger, holds, investigation API.

## 2. Consolidated test results

Counts come from the reports named; the last row is this run. Each full-suite run was sequential on the shared test DB.

| Work | Reported result | Source |
|---|---|---|
| Phase 1 (verification at `df0cceb`) | 1074 passed, 1 skipped, 0 failed (9414 assertions); baseline 1032/1/0; guest tests 23 passed | `WALLET-HARDENING-PHASE1-REPORT.md` |
| Phase 1 close-out | 1157 passed, 1 skipped, 0 failed (9723 assertions); 160 passed after pint on Reconciliation/Governance; guest and hold regression 52 passed | `WALLET-HARDENING-PHASE1-CLOSEOUT-REPORT.md` |
| Phase 1b (owner decisions) | 1241 passed, 5 skipped, 1 failed (10092 assertions); the 1 failure was `HotfixGroupCTest::test_h7_...` caused by the approved 422 to 200 idempotency change, test updated in `b55b740`; concurrency 6 passed | same file, section 3 |
| Phase 1b follow-ups | Run 1: 43 failed, 6 skipped, 1273 passed (3 real H7 failures, rest shared-DB interference per that report); **run 2 final: 1316 passed, 6 skipped, 0 failed (10540 assertions)** vs baseline 1281/6/0 | `PHASE1B-FOLLOWUPS-REPORT.md` |
| Guest regression suite | group `guest-exchange-regression` 39 passed + 1 skipped; full suite 1281 passed, 6 skipped, 0 failed (10421 assertions) | `GUEST-EXCHANGE-REGRESSION-REPORT.md` |
| Legacy guest endpoint deprecation | new `GuestLegacyExchangeDeprecationTest` 16 passed; group 55 passed + 1 skipped; full suite 1332 passed, 6 skipped, 0 failed (10625 assertions) | `GUEST-LEGACY-RETIREMENT-PHASE-A-REPORT.md` |
| Manual review and reconciliation | 62 new passed; group `guest-exchange-regression` 83 passed + 1 skipped; `guest-reconciliation` 44 passed; Jest 13 suites, 123 tests; full suite 1394 passed, 6 skipped, 0 failed (10935 assertions) | `GUEST-MANUAL-REVIEW-AND-RECONCILIATION-REPORT.md` |
| Monitoring (this run) | monitoring 57 passed (1385); group `guest-exchange-regression` 89 passed + 1 skipped (736); `guest-reconciliation` 44 passed (180); Governance 78; Fintech 205; Investigation 81; Architecture 16; Unit 454 | `monitoring-verify-tests.txt` |
| **Full backend suite (this run)** | **1451 passed, 6 skipped, 0 failed (12335 assertions), 1009.98 s** | `monitoring-verify-tests.txt` |

Progression of full-suite passes: 1032, 1074, 1157, 1281, 1316, 1332, 1394, 1451. The skipped count is 6 in every full run since Phase 1b follow-ups (it includes the 4 `ExchangeRequestStatusFilterGuestLinkedTest` skips kept pending owner approval; I did not itemize the other 2). Frontend Jest was last run in the manual-review work (13 suites, 123 tests) and was not re-run because no frontend file changed afterward. PHPStan is not configured.

The Phase 1b run-1 and Phase 1 first-attempt failures were caused by overlapping test processes on the shared test DB (as documented in those reports). The same thing happened in this run on my first attempt, and the clean sequential re-run is the only one recorded.

## 3. Guest Exchange regression and protection verification

### 3.1 Regression results

- `--group=guest-exchange-regression`: 89 passed, 1 skipped (this run).
- `--group=guest-reconciliation`: 44 passed (this run).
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

Not in the diff: `ExchangeRequestController` (commit `354b8da` changed it, `39f7547` reverted it; the net difference from `ae55132` is empty), `GuestLimitService`, `CheckJurisdiction`, quote and pricing code, provider adapters, supported pairs, order creation. The owner's instruction to keep guest logic untouched is met apart from the files in the table above.

Open item from this verification: uncommitted edits to `app/Models/Order.php` and `phpunit.xml` appeared in the working tree during the run (details in `RISK-MONITORING-SHADOW-REPORT.md` section 6.5). They are not part of any commit.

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

No migration lacks recorded rollback evidence. Caveats:
- The Phase 1b migration evidence file notes that earlier blocks were disturbed by tool timeouts and identifies a "CLEAN SEQUENCE" as authoritative; `guest-review-migration-final.txt` also records that an interrupted attempt rolled back and re-applied `2027_01_23_000001/2` unintentionally.
- Evidence was produced on the local Docker dev DB only. No migration has been run against any other environment.
- The `2027_01_22`, `2027_02_02` and monitoring migrations are PostgreSQL-specific (they return early on other drivers).

## 6. Remaining security and compliance risks (consolidated, ranked)

Ranked by potential for money loss or regulatory exposure. None is claimed as a legal conclusion.

1. **Withdrawal flow gaps (relevant to Phase 2).**
   - No hold at submission: `WalletWithdrawalController::submitWithdrawal` checks the balance (line 185) but reserves nothing, and the wallet is debited only when an admin approves (`Admin/WithdrawRequestController` line 172).
   - Overlapping withdrawals: several pending requests can each pass the submission balance check against the same balance. Approval-time debit then depends on the wallet's own insufficiency check. Money assertions held in the concurrency tests, but the pending-request overlap is not prevented.
   - `bulkAction` approve bypasses both the governance gate and the ownership policy (`WithdrawRequestController::bulkAction`, no gate or policy call).
   - Approval is admin-only; with `FINTECH_GOVERNANCE_ENFORCE=false` (default) the large-withdrawal gate is not evaluated at all.
   - Repeat approve now returns 200 `already_approved` instead of 422 (clients must be told).
2. **No sanctions screening anywhere for guests** and a stub (always `clear`) for registered users. Monitoring's null driver does not change this.
3. **Guest funds with no refund path:** cancel does not call the provider; funds sent before cancellation or after it are only detected, and no refund job exists. Manual review flag is off, so the misleading "send your funds" UI persists until the owner enables it.
4. **Legacy guest endpoint** still enabled: stores identity documents and plain-text ID numbers; retention or erasure undecided; production traffic unverified; no Sunset date.
5. **`super_admin` change** (uncommitted) opens about 180 admin routes gated by role alone. Unreviewed.
6. **Unexplained uncommitted edits** to `app/Models/Order.php` and `phpunit.xml` (section 3).
7. **Guest jurisdiction control is largely inactive:** country header untrusted by default, unknown country = allow; monitoring `MON-JUR-001` has little to observe until that is decided.
8. **Audit gaps:** guest orders not in FE-M03 audit; monitoring audit chain has no verifier; DBA can bypass append-only triggers.
9. **Data protection:** pseudonymous hashes, reviewer free text, no retention purge, retention values undecided.
10. **Operational:** monitoring needs a queue worker; shared test DB means overlapping test runs give false failures; reconciliation commands unscheduled; ExchangeRequest classic status filter is client-side only (dashboard page can look short).
11. **Data quality:** stablecoins without rate history are treated as stale until a rate is saved through the model; custody accounts of multi-network assets stay untagged; stored reconciliation evidence for new rows is double-encoded (reads tolerate it).
12. **Static analysis absent:** PHPStan is not configured; Pint style debt remains in older files.

### Consolidated open owner decisions

1. Phase 2 approval (not requested here).
2. Whether `bulkAction` approve uses the governance gate and ownership policy (behavior change).
3. Approve or reject the `super_admin` change; commit separately if approved.
4. Identify and decide on the uncommitted `Order.php` and `phpunit.xml` edits.
5. Enable `GUEST_MANUAL_REVIEW_ENABLED` and when; refund and cancellation policy; who runs manual review and SLA values.
6. Legacy endpoint: sunset date, production traffic evidence, retention or erasure of `guest-kyc/`, `guest-proofs/`, `national_id_number`, replacement for `wants_account`, k6 scripts.
7. Reinstate the `?status=` filter on `ExchangeRequestController` after Guest Exchange impact verification (needs written approval); raise the explicit `by_case_type` severities; the six medium types review.
8. Accept 422 to 200 repeat-approve behavior; save rates once for stablecoins without history; tag custody accounts per network.
9. Fix the false `ledger_posting_missing` for guest orders; whether guest audit may use the FE-M03 writer; whether guest cases are exposed to investigation; scheduling the reconciliation commands.
10. Approve an adapter change so providers can emit `verification_required`.
11. Monitoring decisions D-01 to D-19 (`RISK_MONITORING_ARCHITECTURE.md` section 16) and the legal list in `RISK-MONITORING-SHADOW-REPORT.md` section 9, notably the sanctions provider and list, fail-open or fail-closed, AML thresholds, per-country jurisdiction policy, SAR procedure, retention, IP/geo privacy basis and staffing.
12. Whether to track or ignore the untracked review files in `.agents/`.

## 7. Phase 2 proposal OUTLINE

**PROPOSAL ONLY. NOT APPROVED. NOT STARTED.** This outline is for the owner's decision. No code for it exists.

Purpose: reserve funds when a withdrawal is requested so overlapping pending requests cannot exceed the balance.

Possible shape:
- Wire `HoldService` into the registered-user withdrawal flow behind a new flag (default off), additionally requiring the existing `FINTECH_WALLET_HOLDS_ENABLED` and the governance gate (`HoldService` already refuses to run without them).
- At submit: reserve the amount instead of only checking the balance. At approve: convert the hold into the debit inside the existing lock order (`withdraw_requests` then `wallets`). At reject, expiry or cancel: release the hold (the `ExpireHoldsCommand` already exists).
- Close or decide the `bulkAction` gap first, since a hold-aware approve must be used by every path.
- Keep Guest Exchange out of scope (`INV-GUEST-1` guard stays; no hold for guest operations).

What it would change: withdrawal submission semantics (a hold reduces available balance), admin approve and reject behavior, balance display, and reconciliation (new hold-versus-balance checks).

Tests required: hold at submit; two overlapping requests cannot exceed balance (concurrency); approve converts the hold and debits once (idempotent repeat); reject, expiry and cancel release the hold; `bulkAction` parity; flag-off identical to today; governance gate interaction; guest regression groups unchanged; guest flows never create a hold; reconciliation of holds versus wallet balance.

Rollback: flag off restores today's behavior for new requests. Existing holds need a documented release procedure before disabling. Any new migration needs a `down()` that refuses while holds exist and recorded rollback evidence.

Preconditions to decide first: `bulkAction` behavior, governance enforce and sign-off state, repeat-approve contract, treatment of already-pending requests at activation, and who may release a hold manually.

## 8. Owner sign-off

| Item | Decision (approve / reject / defer) | Name | Date |
|---|---|---|---|
| Phase 1 and Phase 1b results accepted | | | |
| Guest Exchange protection verification accepted | | | |
| Monitoring shadow foundation accepted (flag stays off) | | | |
| Uncommitted `Order.php` and `phpunit.xml` edits | | | |
| `super_admin` change | | | |
| `bulkAction` gate and ownership policy | | | |
| Phase 2 proposal (section 7): written approval to start | | | |

Signature: ______________________ Date: ______________
