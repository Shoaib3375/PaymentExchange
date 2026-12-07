# Guest orders: provider verification, manual review and reconciliation

Status: investigation notes (Part A). Owner decisions 3 and 4 of Phase 1B. Guest Exchange stays protected: no mandatory
registration, no mandatory KYC, no document upload by default. Full evidence: `.agents/tasks/fintech-m00/guest-manual-review-findings.md`.

## Current behaviour (base commit 8be691d)

- A guest order is created in `awaiting_deposit`. `ProvisionDepositAddress` then asks the selected provider for a deposit address.
- If the provider is not routable, returns no execution id, or returns an empty address, the job returns silently. The order stays
  `awaiting_deposit` with `deposit_address = null`. Only a log line records it. There is no retry in these cases.
- The API omits `deposit_instructions` in that case. The wizard then shows `Send your funds`, a spinner with
  `Generating your deposit address…`, and `Waiting for your deposit.` indefinitely. No fabricated address is shown, but the text is
  misleading. This is a safety finding.
- Guest cancel is allowed only from `awaiting_deposit` and does not cancel the provider-side execution. A deposit that arrives
  after cancel is stored in `unmatched_deposits`. Refunds are state changes done by an admin; the provider handles refunds to `refund_address`.

## Reconciliation gaps for guest orders

- `ReconciliationService::reconcileOrderLedger` requires two journal entries for every completed order. Guest orders never post to
  the ledger (INV-GUEST-1), so each completed guest order raises a false `ledger_posting_missing` break.
- Deposit scanning and reconciliation require a deposit address, so orders without one are not tracked beyond the 180-minute stuck-order alert.
- `financial_audit_entries` observers cover deposit and withdraw requests only. Guest order history lives in `order_events`.

## Planned controls (not yet implemented)

- Feature flag `fintech.guest.manual_review.enabled`, default off. It does not exist yet.
- Explicit order states for provider verification and manual review, with a pending-verification message, the order reference,
  and cancel and refund handling. No deposit instructions are shown until a real address exists.
- Guest orders included in reconciliation without a `user_id`, using guest-specific checks instead of ledger entries.

## Part B: manual-review state (implemented, flag OFF by default)

Flag: `fintech.guest.manual_review.enabled`, env `GUEST_MANUAL_REVIEW_ENABLED`, default `false`. With the flag off, guest
behaviour is unchanged (characterization tests in `tests/Feature/GuestExchange/GuestManualReviewTest.php`). The owner enables it.

When ON, a guest order that cannot get a deposit address stays in `awaiting_deposit` (no new status, `orders_status_check`
untouched) and is flagged in two nullable columns on `orders`:

| Column | Meaning |
|---|---|
| `manual_review_reason` | `NO_DEPOSIT_ADDRESS`, `PROVIDER_VERIFICATION_REQUIRED` or `PROVIDER_UNAVAILABLE` |
| `manual_review_at` | when the order was flagged |

Reason mapping (`ProvisionDepositAddress` -> `OrderManualReviewService::flag`): selected provider not routable, no routable
provider, or transient errors after the last queue retry -> `PROVIDER_UNAVAILABLE`; provider returned no execution id or an empty
address -> `NO_DEPOSIT_ADDRESS`, or `PROVIDER_VERIFICATION_REQUIRED` when the adapter response carries `verification_required`
(no current adapter sets it). The first reason wins. A flag writes one `order_events` row (`Manual review: <CODE>`, no PII) and
one log line with the order uuid.

API (`OrderResource`, only when the flag is ON and the order is a guest order): `manual_review` (bool), `manual_review_reason`,
`manual_review_message_key` (`guest_order.manual_review.<reason>`). While in review `deposit_instructions` is never returned.
Admin responses also carry `manual_review_reason` and `manual_review_at` for any guest order.

Cancel: the existing guest cancel route. For a manual-review order a second cancel returns 200 with the cancelled order
(idempotent, no new event). A cancel with a provider-side execution id opens a `refund_required` reconciliation case
(severity medium). A deposit to the address of a cancelled or failed guest order (Tatum webhook, no matching active order)
opens one `refund_required` case (severity high, evidence: trigger `LATE_DEPOSIT_AFTER_CANCEL`, tx hash, network, amount,
asset; no PII), in addition to the existing `unmatched_deposits` row. Nothing is refunded or paid out automatically; an operator
handles it. No CHECK change was needed because `refund_required` is an existing case type.

Operator report: `php artisan fintech:guest-manual-review-report [--all]` (read-only).

Frontend: `GuestManualReviewNotice` replaces the deposit block in `QuoteExchangeWizard` when `manual_review` is true. It shows the
reference, says not to send funds, and keeps the cancel button. Strings are in `frontend/lib/guestManualReview.ts`.

Migration: `2027_02_01_000001_add_manual_review_columns_to_orders_table.php` (idempotent, `down()` refuses while any order is flagged).
Demonstration output: `.agents/tasks/fintech-m00/guest-review-migration-b.txt`.

## Part C: guest order reconciliation (detection only)

Flag: `fintech.reconciliation.enabled` (`FINTECH_RECONCILIATION_ENABLED`, default false). No second flag. Nothing is scheduled.
Commands: `fintech:guest-reconcile [--dry-run] [--days=]` (opens cases, exit 1 when exceptions exist, 2 when disabled) and the read-only `fintech:guest-reconciliation-report [--days=]`.
Code: `GuestOrderSource` (read-only, `user_id IS NULL`, opaque ids, decimal strings, no emails or addresses) and `GuestOrderReconciliationService`. Both are outside the guest-only file list of the architecture guard on purpose; the guard allow-list is unchanged.

| Detection | Case type | Severity (default config) |
|---|---|---|
| Confirmed deposit, order still awaiting_deposit/deposit_detected | guest_deposit_not_progressed | high |
| Completed, no payout record | guest_completed_without_payout | critical |
| Completed with no verified payout, payout pending/failed past grace | guest_payout_unverified | high |
| Payout exists while order is awaiting_deposit/deposit_detected/cancelled | guest_payout_without_order | critical |
| Deposit under/over/mismatch, network differs | deposit_mismatch | high (amount escalates via SeverityClassifier) |
| Deposit or payout asset differs from order | ASSET_MISMATCH | high |
| Payout network / address / amount mismatch | payout_network_mismatch / payout_address_mismatch / payout_amount_mismatch | high |
| Several confirmed deposits, duplicate unmatched rows, webhook event processed twice | duplicate_deposit | high |
| In-flight order without update past SLA | guest_order_stalled | high |
| Manual review (Part B) past SLA | guest_manual_review_stale | high |
| Cancelled/failed order that received funds | refund_required (reused, shared with Part B) | high |

SLA config (OWNER DECISION, proposed defaults) under `fintech.guest.reconciliation`: `deposit_not_progressed_minutes` 30, `payout_grace_minutes` 30, `stalled_order_minutes` 180, `manual_review_sla_minutes` 60, `lookback_days` 30.
Severity: `SeverityClassifier` with `default` high; only the two customer-funds types above are raised to critical in `by_case_type` (OWNER DECISION).
Idempotency: one open case per (case type, order) via `ReconciliationCase::openOrCreate` plus the partial unique index `rec_cases_guest_open_unique`. Migration `2027_02_02_000001` (additive, idempotent, down() refuses while guest case types exist); evidence in `.agents/tasks/fintech-m00/guest-review-migration-c.txt`.
Audit gap (NEEDS OWNER DECISION): guest order history lives in `order_events` and structured logs. FE-M03 observers cover only DepositRequest/WithdrawRequest and intentionally exclude guest records, and the investigation API excludes guest cases. Writing guest records to `financial_audit_entries` or exposing them to investigation would relax those guards and is REQUIRES EXPLICIT OWNER APPROVAL. Not done.
