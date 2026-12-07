# Guest manual review and reconciliation report

Branch `fintechEngineeringIntegration` (not pushed). Starting HEAD `8be691d`. Commits in scope: `7acc548` (Part A docs), `79f9686` + `e7aeaa9` + `5e373c4` (Part B), `4521d49` + `d57d86b` (Part C), plus this report's commit.

**Default guest behavior is unchanged: both new flags are OFF. No automatic refunds. No HoldService, fund reservation, settlement or release. Phase 2 is NOT started and NOT approved.**

## SAFETY FINDING (Part A): YES

The UI never showed a fabricated deposit address. However, when no address exists, the order wizard showed misleading deposit messaging with no timeout:

- Heading "Send your funds" (`QuoteExchangeWizard.tsx` L1524).
- Spinner "Generating your deposit address... Usually under 10 seconds" (L1575).
- "Waiting for your deposit. Status refreshes every 5 seconds." (L1604).
- The guest polls forever. The only exit is Cancel.

`ProvisionDepositAddress` returns with a null address in five cases (provider not routable, no routable provider, no execution id, empty address, transient errors after the last retry). The order stays `awaiting_deposit`. The API omits `deposit_instructions` and gives no reason. Case (d) can leave an orphan provider-side transaction (execution created, address empty).

Mitigation: manual-review state (Part B), **behind a flag that is OFF by default**. Until the owner enables it, the misleading messaging remains.

## Part A: status of the owner's six items for guest orders

| Item | Status | Evidence |
|---|---|---|
| Provider references | PARTIAL | `provider_id` / `provider_execution_id` saved on the order. Orphan transaction possible when `createExecution` succeeds but the address is empty (ProvisionDepositAddress L103-118). |
| Deposit tracking | PARTIAL | Scanning and polling need a deposit address, so no-address orders are never tracked. |
| Payout tracking | IMPLEMENTED (runtime NEEDS_VERIFICATION) | Payout fields and FE-M08 payout source do not filter on `user_id`. |
| Webhook idempotency | IMPLEMENTED (cancelled-order replay adds another `unmatched_deposits` row, NEEDS_VERIFICATION) | Webhook event table and Tatum controller. Part C tests cover duplicate webhook for a guest order: one `webhook_events` row, one queued job. |
| Audit history | PARTIAL | `order_events` only. No `financial_audit_entries`, no activity log for orders. |
| Exception reporting | PARTIAL | Only the generic 180-minute stuck `awaiting_deposit` alert before this work. |

MISSING: none. Reconciliation gap found: `ReconciliationService::reconcileOrderLedger` (L577-593) requires at least two journal entries for each completed order. Guest orders never post to the ledger, so each completed guest order raises a false `ledger_posting_missing` break. **Not changed** (shared ledger reconciliation; needs owner decision). Full findings: `.agents/tasks/fintech-m00/guest-manual-review-findings.md`; docs `docs/fintech/GUEST_MANUAL_REVIEW_AND_RECONCILIATION.md`.

## What was built

### Part B: manual review (flag `fintech.guest.manual_review.enabled`)
- Status stays `awaiting_deposit`; no new status, `orders_status_check` untouched.
- Reason codes: `NO_DEPOSIT_ADDRESS`, `PROVIDER_UNAVAILABLE`, `PROVIDER_VERIFICATION_REQUIRED` (not reachable yet; no adapter emits `verification_required`, and adding that is a provider-integration change needing approval). First reason wins.
- `OrderManualReviewService` writes one `order_events` row and one PII-free log line per flag.
- `OrderResource` adds `manual_review`, `manual_review_reason`, `manual_review_message_key` only when the flag is on. `deposit_instructions` is never returned while in review.
- Cancel works for review orders; a second cancel returns 200 with no new event.
- Operator cases reuse `refund_required`: cancelling a review order with a provider execution id opens a medium case; a deposit to the address of a cancelled/failed guest order opens a high case (in addition to the `unmatched_deposits` row). One open case per order.
- Frontend: `GuestManualReviewNotice` ("Pending verification", full order reference, "Do not send any funds", cancel kept; no address, amount box or spinner). Strings in `lib/guestManualReview.ts` (no i18n framework).
- Command: `fintech:guest-manual-review-report [--all]`.
- Migration `2027_02_01_000001_add_manual_review_columns_to_orders_table`.

### Part C: guest reconciliation (detection only, flag `fintech.reconciliation.enabled`)
- `GuestOrderSource` + `GuestOrderReconciliationService`; no `user_id` requirement.
- New case types: `guest_deposit_not_progressed` (high), `guest_completed_without_payout` (critical), `guest_payout_unverified` (high), `guest_payout_without_order` (critical), `guest_order_stalled` (high), `guest_manual_review_stale` (high). Reused: `deposit_mismatch`, `ASSET_MISMATCH`, `payout_network_mismatch`, `payout_address_mismatch`, `payout_amount_mismatch`, `duplicate_deposit`, `refund_required`.
- One open case per case type and order (service check plus partial unique index `rec_cases_guest_open_unique`).
- Commands: `fintech:guest-reconcile [--dry-run] [--days=]` (exits 2 when the flag is off, exits 1 when exceptions exist), `fintech:guest-reconciliation-report` (read-only).
- Nothing is scheduled. No payouts, refunds, ledger or wallet writes.
- Migration `2027_02_02_000001_add_guest_reconciliation_case_types` (PostgreSQL only).

## Flags: defaults and how the owner enables them

| Flag | Config key | Env var | Default |
|---|---|---|---|
| Manual review | `fintech.guest.manual_review.enabled` | `GUEST_MANUAL_REVIEW_ENABLED` | `false` |
| Reconciliation | `fintech.reconciliation.enabled` | `FINTECH_RECONCILIATION_ENABLED` | `false` |

To enable: set the env var to `true` in the target environment's `.env` (not `.env.docker` from this work), run `php artisan config:clear` (or redeploy with config cache rebuilt), and restart queue workers. To disable, set it back to `false`. Enabling reconciliation only allows the two guest commands to run; scheduling them is a separate owner decision.

SLA keys under `fintech.guest.reconciliation` (proposed defaults, owner to confirm): `lookback_days` 30, `deposit_not_progressed_minutes` 30, `payout_grace_minutes` 30, `stalled_order_minutes` 180, `manual_review_sla_minutes` 60 (env: `GUEST_RECONCILIATION_LOOKBACK_DAYS`, `_DEPOSIT_MINUTES`, `_PAYOUT_MINUTES`, `_STALLED_MINUTES`, `_MANUAL_REVIEW_MINUTES`).

## Tests executed in this run (sequential, local Docker)

Output files are in `.agents/tasks/fintech-m00/` (`guest-review-final-*.txt`).

| Suite | Result |
|---|---|
| New tests (GuestManualReviewTest, GuestReconciliationGuardsTest, GuestOrderReconciliationTest) | 62 passed (310 assertions) |
| Group `guest-exchange-regression` | 83 passed, 1 skipped (608 assertions) |
| Group `guest-reconciliation` | 44 passed (180 assertions) |
| GuestLiveOrderTest, Ledger/GuestRegressionTest, QuoteOrderFlowTest, ExchangeRequestIndexTest, ExchangeRequestStatusFilterGuestLinkedTest | 52 passed, 4 skipped (257 assertions). The 4 skips are `ExchangeRequestStatusFilterGuestLinkedTest`, as expected. |
| GuestWalletHardeningIsolationTest + GuestFilesDoNotReferenceGovernanceTest | 7 passed (96 assertions) |
| `tests/Feature/Fintech/Reconciliation` | 170 passed (668 assertions) |
| `tests/Unit/Reconciliation` | 20 passed (106 assertions) |
| Frontend Jest | 13 suites, 123 passed |
| Frontend `tsc --noEmit` | no errors |
| **Full backend suite** | **1394 passed, 6 skipped, 0 failed (10935 assertions)**, 1527 s |

Baseline (Guest legacy retirement Phase A): 1332 passed, 6 skipped, 0 failed, 10625 assertions. Delta: +62 passed (equals the 62 new tests), +310 assertions (equals the new tests' assertions), skips unchanged, 0 failures. The working tree included the uncommitted `super_admin` change and its untracked test, so the full run covers them.

Earlier in Part C, 3 float-string assertion failures and a missing test helper were fixed in code added in that part. One run showed 32 failures because two runs overlapped on the shared test DB; the sequential rerun passed. Those failure outputs were overwritten by passing reruns and are not kept.

Lint: `pint --test` passed on all new PHP files (10 files). Pint was applied to new files only. **PHPStan is not configured in this repo, so no static analysis beyond `tsc` was run.**

## Reconciliation verification evidence

- 44 tests in group `guest-reconciliation` cover each detection, dry run, idempotency (one open case per type and order), null `user_id`, no wallet or ledger change, no HoldService reference, flag-off behavior, the report command, admin dashboard counts and exclusion from the investigation API.
- 170 existing reconciliation feature tests and 20 unit tests still pass, so non-guest reconciliation is unaffected.
- Guest webhook replay: one `webhook_events` row and one queued job.
- Not verified live: no scheduled run against real provider data; the commands were exercised on test fixtures only.

## Migrations and rollback

Evidence: `.agents/tasks/fintech-m00/guest-review-migration-final.txt` (this run: `migrate --pretend` with final SQL, `migrate`, `migrate:rollback --step=2`, re-apply, second run "Nothing to migrate"). Earlier per-part evidence: `guest-review-migration-b.txt`, `guest-review-migration-c.txt`. Local Docker DBs only (`paymentexchange` and `paymentexchange_test`).

| Migration | Change | Rollback |
|---|---|---|
| `2027_02_01_000001_add_manual_review_columns_to_orders_table` | Adds nullable `manual_review_reason varchar(64)`, `manual_review_at timestamp`, and partial index `orders_manual_review_at_idx` (PostgreSQL). Idempotent. | `down()` throws if any order is flagged. Otherwise drops index and columns. |
| `2027_02_02_000001_add_guest_reconciliation_case_types` | Rewrites `reconciliation_cases_case_type_check` to add 6 guest case types; adds partial unique index `rec_cases_guest_open_unique`. PostgreSQL only, idempotent. | `down()` refuses while any row uses a guest case type. Otherwise restores the previous constraint and drops the index. |

Note: the first attempt at this evidence run was interrupted by a shell hang. While recovering, `migrate` also applied the two pending, unrelated local migrations `2027_01_23_000001_add_rate_updated_at_to_currencies` and `2027_01_23_000002_add_asset_network_id_to_ledger_accounts` on the local dev DB. They were already committed earlier in Phase 1b and are not part of this work. Production deploy order: run the migrations before enabling either flag.

## Diff scope and Guest Exchange protection

`git diff --stat 8be691d HEAD`: 41 files, 6902 insertions, 7 deletions (the 7 deleted lines are `return [` and one `$this->deposit_address !== null,` line in `OrderResource.php`, restructured to add the new fields, and five re-wrapped JSX lines in `QuoteExchangeWizard.tsx`, where the deposit block is wrapped in a manual-review conditional).

Production files touched and classification:

| Path | Class |
|---|---|
| `database/migrations/2027_02_01_...`, `2027_02_02_...` | additive order fields / constraint migration (allowed) |
| `app/Models/Order.php` | additive order fields (allowed) |
| `app/Http/Resources/OrderResource.php` | resource additions (allowed) |
| `frontend/components/shared/QuoteExchangeWizard.tsx`, `GuestManualReviewNotice.tsx`, `frontend/lib/guestManualReview.ts`, `frontend/lib/types.ts` | guest frontend status component(s) (allowed) |
| `app/Services/OrderManualReviewService.php`, `app/Services/Reconciliation/GuestOrderReconciliationService.php`, `.../Sources/GuestOrderSource.php` | new services/sources (allowed) |
| `app/Console/Commands/Fintech/Guest*Command.php` (3) | new commands (allowed) |
| `config/fintech.php`, `app/Models/ReconciliationCase.php`, `app/Providers/ReconciliationServiceProvider.php` | config / constants / source registration (allowed) |
| `app/Jobs/ProvisionDepositAddress.php`, `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Http/Controllers/Webhooks/TatumWebhookController.php` | **hooks that call the new service, only active when the flag is on.** Flag-off behavior is covered by characterization tests. These are shared or guest-controller files, so they need owner review. They contain no provider-integration or exchange-logic change. |
| Tests, docs, `.agents` evidence | non-production |

**Violations: none** against the allowed list, with the owner-review note on the three hook files above. No provider adapter, `GuestExchangeController`, `ExchangeRequestController`, `GuestLimitService`, `CheckJurisdiction` or `LiquidityRouter` was touched. `GuestFilesDoNotReferenceGovernanceTest` and `GuestWalletHardeningIsolationTest` pass without allow-list changes.

Git hygiene: `app/Http/Middleware/EnsureUserIsAdmin.php` is still modified and unstaged; `tests/Feature/Admin/EnsureUserIsAdminTest.php` is untracked; no commit in `8be691d..HEAD` touches either. `docker-compose.yml` is also modified in the working tree and is not from this work. `.env.docker` and `agio-investigation` were not touched.

## Security and privacy implications

- Audit rows and logs carry the order reference and reason code only. No names, emails, addresses or tokens.
- The API exposes `manual_review*` fields only when the flag is on, to the holder of the order token (existing guest access model). `deposit_instructions` is withheld during review.
- No new guest data is collected; no registration, KYC or document upload added.
- Reconciliation cases for guest orders are visible to admins and excluded from the investigation API.
- No money movement of any kind was added.
- Existing sanctions, AML, fraud and provider-limit controls are unchanged. This work does not add new screening.

## Remaining risks

1. Flags are OFF, so the misleading "Send your funds / waiting" UI remains live until the owner enables manual review.
2. Cancel does not call the provider; funds already sent on-chain before the webhook, or sent after cancel, are only detected (case opened), not returned. No refund job exists.
3. A provider-side orphan execution can exist when the address is empty.
4. No guest emails or notifications are sent; `guest_email` is stored but unused.
5. Completed guest orders still raise false `ledger_posting_missing` in `ReconciliationService::reconcileOrderLedger`.
6. Network-mismatch detection uses a small alias table; unknown network names are not flagged.
7. `PROVIDER_VERIFICATION_REQUIRED` is unreachable until an adapter emits it.
8. The late-deposit case opens for any cancelled or failed guest order whose address matches, not only review orders (when the flag is on).
9. Guest reconciliation commands are unscheduled and exit 1 whenever exceptions exist.
10. Guest orders are not written to `financial_audit_entries` or `activity_log`.
11. Only fixture-based verification; no run against live provider data.

## Open owner and compliance decisions

1. Enable `GUEST_MANUAL_REVIEW_ENABLED`, and when.
2. Refund and cancellation policy for funds received after cancel or during review, and who operates manual review (staff, hours, SLA, escalation).
3. SLA values (the five proposed defaults above).
4. Whether the guest audit trail may use the FE-M03 writer (`financial_audit_entries` / activity log). This would relax the current guard; not done without approval.
5. Whether to expose guest cases to investigation (currently excluded).
6. Scheduling and enabling `FINTECH_RECONCILIATION_ENABLED` and the guest commands.
7. Severity: `critical` for `guest_completed_without_payout` and `guest_payout_without_order`.
8. Whether to fix the false `ledger_posting_missing` for guest orders (touches shared ledger reconciliation).
9. Narrow the late-deposit case to review orders only?
10. Approve an adapter change so providers can emit `verification_required`.
11. Legal/compliance review (placeholders, not implemented): jurisdiction restrictions, sanctions screening and AML monitoring requirements for guest transactions, suspicious-transaction escalation procedure, data-retention for guest audit records, and the guest email/notification content.

## Phase 2

**Not started and not approved.** No HoldService integration, fund reservation, withdrawal settlement or fund release was implemented. Waiting for the owner's explicit written approval.
