# Guest manual-review state and guest-order reconciliation, behind two default-off flags

Adds a flag-gated "pending verification" state for guest orders that cannot get a deposit address, and a detection-only reconciliation of guest orders that opens `reconciliation_cases`. Both flags default to false, no status or provider logic changes, and no money moves. Evidence in the report is internally consistent (1394 passed / 6 skipped = 1332 baseline + 62 new tests; assertion delta 310 matches), and the output files exist. No blocking concerns were found.

Watch for: (1) the flag-on state never clears, so an order flagged and later given an address stays hidden from the guest (possible, fail-safe, non-blocking); (2) three shared/guest hook files (`ProvisionDepositAddress`, `GuestOrderController`, `TatumWebhookController`) are touched and need owner review, as the report states (confirmed, non-blocking); (3) severity `critical` for two guest case types is an owner decision (confirmed, non-blocking).

**Verdict**: APPROVED

## High-level view

Manual review is an additive pair of nullable columns on `orders` plus a service that every hook calls first and which returns immediately when `fintech.guest.manual_review.enabled` is false. `OrderResource` suppresses `deposit_instructions` while an order is in review and adds `manual_review*` fields only with the flag on. The frontend replaces the deposit UI with a notice carrying the order reference and "Do not send any funds", and keeps Cancel.

Late deposits and guest cancellation during review open `refund_required` cases for an operator. No code path issues a refund or payout.

Reconciliation reads guest orders (`user_id IS NULL`) through a new source, runs only when `fintech.reconciliation.enabled` is true, and writes only `reconciliation_cases`. One open case per (case type, order) is enforced in code and by a partial unique index. Amounts are BCMath strings. Case text and evidence carry order uuid, statuses, tx hashes and amounts, not PII.

Both migrations are additive and idempotent, and `down()` refuses to run while data depends on the change. The `EnsureUserIsAdmin` change, its test and `super-admin-review.md` remain uncommitted and are in no commit of the range. Nothing touches quotes, pricing, limits, pairs, provider adapters or routing, or Phase 2 concepts.

<details>
<summary>Issues (5)</summary>

1. **Review state never clears (possible)**: `isInReview` stays true while `manual_review_reason` is set and status is `awaiting_deposit`, even if an address is later provisioned (the test `never_exposes_an_address_even_if_one_is_set_while_in_review` codifies this). It is fail-safe, but the guest sees no deposit UI. Before enabling the flag, add an operator resolve path or clear the reason when an address is set.
2. **Hook files need owner review (confirmed)**: `ProvisionDepositAddress`, `GuestOrderController::cancel`, `TatumWebhookController` contain flag-gated calls. Flag-off characterization tests exist (`test_flag_off_*`); owner should review the three hunks.
3. **Late-deposit case scope (confirmed)**: `recordLateDeposit` opens a case for any cancelled or failed guest order matching the address, not only review orders. The report lists this as owner decision 9.
4. **Unscheduled, fixture-only reconciliation (confirmed)**: no run against live data, and `PROVIDER_VERIFICATION_REQUIRED` is unreachable until an adapter emits it. Both are acknowledged in the report.
5. **Report diff stats stale (confirmed)**: "41 files, 6902 insertions" in the report no longer matches the range, which includes the final report commit and evidence files (54 files). Update the numbers.

</details>

<details>
<summary>Details</summary>

## Flag defaults and default-path characterization

`fintech.guest.manual_review.enabled` reads `GUEST_MANUAL_REVIEW_ENABLED` with default false. `fintech.reconciliation.enabled` reads `FINTECH_RECONCILIATION_ENABLED` with default false. `GuestOrderReconciliationService::run` throws `ReconciliationDisabledException` when off. `GuestManualReviewTest` has explicit flag-off tests for a no-address order, cancel and double cancel, a normal order, and a late deposit, plus a test of the default value. These assert unchanged behavior and are meaningful. The migration test also checks `down()` refusal. `OrderResource` flag-off output is the old array (the structural change from `return [` to `$data = [` adds nothing when the flag is off). The cancel hook is gated by `enabled()` in the idempotent branch, and `onGuestCancelled` returns immediately when off.

## No deposit exposure while in review

In `OrderResource`, `deposit_instructions` requires `! $inReview`, where `inReview` requires the flag, a null `user_id`, a reason, and `awaiting_deposit`. In the wizard, the deposit block, the spinner ("Waiting for your deposit"), the "You send" label and the order-reference copy box are replaced or suppressed when `manualReview` is true. `GuestManualReviewNotice` renders no address, amount box or deposit CTA. It shows the full order reference and "Do not send any funds", with Cancel kept. Other frontend `deposit_instructions` consumers are authenticated `(app)` and admin pages, which never apply to guest orders, since the resource only suppresses for `user_id === null`. The legacy marketing `GuestExchangeWizard` is the retired legacy flow and not part of `guest/orders`.

The new `manual_review_reason` field is exposed to the order-token holder only while in review. That is acceptable (stable codes, no PII).

## No automatic refunds or payouts

The service writes `order_events` rows and `reconciliation_cases` (`refund_required`) only. Reconciliation writes only `reconciliation_cases`. Tests assert no payout rows after cancel and after late deposit. The cancel path is the pre-existing `OrderService::cancel`, which does not call the provider; the report discloses that funds sent before or after cancel are only detected, not returned.

## Reconciliation properties

`GuestOrderSource` filters `whereNull('o.user_id')`, so no authenticated user is needed. Idempotency is via `ReconciliationCase::openOrCreate` plus the unique index `rec_cases_guest_open_unique`, with `UniqueConstraintViolationException` handled for concurrent runs. Amount comparison uses `bccomp/bcsub/bcadd` at scale 18. The stored columns are `decimal(20,8)`, consistent with existing reconciliation columns. The only written table is `reconciliation_cases`. Severity goes through `SeverityClassifier`; config raises two guest types to critical.

## PII

Audit events and logs carry order uuid, reason code, tx hash, network and amount. `GuestOrderSource` documents and implements exclusion of email, addresses and token. Report commands state the same, and `refund_required` evidence has no addresses.

## Migrations

`2027_02_01` adds two nullable columns guarded by `hasColumn` and a partial index with `IF NOT EXISTS` on PostgreSQL only. `down()` throws when any order is flagged. `2027_02_02` is PostgreSQL only. It re-creates the case-type check constraint inside a transaction. I compared its `PREVIOUS` list with the M08 migration's constraint list and it matches. It adds a partial unique index with `IF NOT EXISTS`. `down()` refuses while rows use the new types and changes nothing in that case. Rollback evidence is recorded in `guest-review-migration-final.txt`.

## Git hygiene and scope

`git status` shows `EnsureUserIsAdmin.php` modified, `tests/Feature/Admin/EnsureUserIsAdminTest.php` and `super-admin-review.md` untracked, and `docker-compose.yml` modified. None appear in any file list of the six commits in the range. I found no evidence of `add -A`: the commits contain only the paths of this work, and many untracked review files from other tasks remain untracked. Guard tests `GuestWalletHardeningIsolationTest` and `GuestFilesDoNotReferenceGovernanceTest` have no diff in the range, and the report states no allow-list change. No adapter, `GuestExchangeController`, limit, jurisdiction or routing file is in the diff. No HoldService, reservation, settlement or release code was added.

## Test evidence

The report lists commands, per-suite counts and an output file for each; the full-suite file ends with `Tests: 6 skipped, 1394 passed (10935 assertions)`. The overlapping-runs failure episode is disclosed. I did not re-run any test; no specific doubt required a spot-check.

</details>

## File map

<details>
<summary>Files changed</summary>

Production: `OrderManualReviewService`, `GuestOrderReconciliationService`, `GuestOrderSource`, three guest console commands, hooks in `ProvisionDepositAddress`, `GuestOrderController`, `TatumWebhookController`, `OrderResource`, `Order`, `ReconciliationCase`, `ReconciliationServiceProvider`, `config/fintech.php`, two migrations, frontend wizard, notice component, `guestManualReview.ts`, `types.ts`. Tests: four new files under `tests/Feature/GuestExchange` and `Fintech/Reconciliation`, plus a Jest test. Docs and `.agents` evidence. Full diff: `git diff 8be691d..HEAD`.

</details>
