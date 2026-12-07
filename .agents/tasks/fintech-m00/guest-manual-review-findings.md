# Guest order manual review and reconciliation: findings (Part A, read-only)

Base commit: `8be691dc0bce761b545d1b6a09074a3e1ac86620` (see `guest-review-base-sha.txt`).
No production code was changed. Paths below are relative to the repo root.

## SAFETY FINDING: YES

When a guest order has no deposit address, the current guest UI does not show a fabricated address,
but it does show misleading and indefinite deposit messaging and invites the guest to keep waiting
and to fund the order.

Evidence (`frontend/components/shared/QuoteExchangeWizard.tsx`, deposit step):

- L1524: heading is always `Send your funds`, including when there is no address.
- L1572-1578 (branch taken when `order.deposit_instructions` is absent): spinner with
  `Generating your deposit address…` and `Usually under 10 seconds`. There is no timeout or fallback, so the
  text stays forever if the address never arrives.
- L1601-1605: for `status === 'awaiting_deposit'` the page also shows
  `Waiting for your deposit. Status refreshes every 5 seconds.` (guest branch).
- L1633-1638: a `Cancel this order` button is the only exit.
- `frontend/lib/hooks/useGuestOrder.ts`: polls every 5 s while `awaiting_deposit`, forever.
- The order reference box (L1593) is shown, but the page carries no manual-review or support message.

Backend evidence: `app/Jobs/ProvisionDepositAddress.php` returns silently, with the order left in
`awaiting_deposit` and `deposit_address = null`, in five places (see table 1). The API does not signal
the condition: `app/Http/Resources/OrderResource.php:43` omits `deposit_instructions` with `when(...)`, and no other
field distinguishes "still provisioning" from "will never provision".

Recommendation: enable `fintech.guest.manual_review.enabled` once it exists. NOTE: this flag is NOT
defined anywhere today (`config/fintech.php` has only `guest.legacy_exchange`, L288-297; a grep of config, app
and migrations finds no `guest.manual_review`). The implementation step must add it. Do not enable it
in this step. The owner should enable it after the implementation step ships it.

## 1. Orders that end up without a deposit address

Order creation: `OrderService::createFromQuote` (app/Services/OrderService.php:56) creates the order with
`status='awaiting_deposit'` (L118), `risk_status='pending'`, `reconciliation_status='pending'`, then runs
`dispatch_sync(new ProvisionDepositAddress)` (L137). A generic exception is caught (L143-146) and the job is
re-queued; a `ProviderFatalException` becomes a 422 (L139-141) after the job has already failed the order.
`GuestOrderController::store` (app/Http/Controllers/Api/Guest/GuestOrderController.php:43) then returns 201 with
the order and the one-time `guest_token` (L143) even when no address exists.

| # | Cause | Evidence | Resulting state | Retry? | Signal |
|---|---|---|---|---|---|
| a | Selected provider not routable (inactive, unapproved, circuit open) | ProvisionDepositAddress.php:69-75 | `awaiting_deposit`, `deposit_address=null`, no `provider_id` | NO (plain `return`) | log `...manual review required.` (L73) |
| b | No routable provider (legacy/no-quote fallback) | :81-84 | same | NO | log `...awaiting manual address.` (L82) |
| c | Provider returns no execution id | :93-97 | same | NO | warning only |
| d | Provider returns empty deposit address after `createExecution` | :112-118 | `provider_id`/`provider_execution_id` already saved (L103-106), address null, NO `ProviderExecution` row, so an orphan provider-side transaction | NO | warning only |
| e | Transient provider error (network, 5xx) | :159-162 and OrderService:143-146 | `awaiting_deposit`, null address | YES, queue re-dispatch (`tries=3`, `backoff=10`) then job fails permanently, order left `awaiting_deposit` | log error |
| f | Provider fatal (bad address, unsupported pair, credentials) | :143-157 | order `failed` via `OrderService::fail` | n/a | frontend failed branch (L1532-1534) shows `Order could not be provisioned` |
| g | Provider-required verification (no-KYC cap) | pre-order: GuestOrderController.php:84-106 (`GUEST_LIMIT_EXCEEDED`, `GUEST_LIMIT_UNVERIFIABLE`), 422, no order created | no order | n/a | UI error block (wizard L1475-1481) |
| h | Jurisdiction block | route middleware `jurisdiction` (routes/api.php:161) before store | no order | n/a | 4xx |
| i | Guest disabled | GuestOrderController.php:46-51 `GUEST_DISABLED` 403 | no order | n/a | UI message |
| j | Provider requires extra verification AFTER order (provider hold) | status `provider_hold` (Order.php:88) exists but is reached only from `provider_execution_pending`, so after a deposit exists | n/a for no-address case | n/a | UI L1619-1621 `Transaction temporarily held` |

Summary: causes a-e leave a guest order in `awaiting_deposit` with no address and no machine-readable
"manual review" state. Only a log line exists. There is no `provider_verification_pending` or
`manual_review` status. `Order::STATUSES` (Order.php:55-73) and the DB check constraint do not contain one.
`DetectStuckSwaps` (app/Jobs/DetectStuckSwaps.php:40) alerts `swap.stuck` for `awaiting_deposit` older than 180 min
(env `SWAP_ALERT_AWAITING_DEPOSIT_MINUTES`), but only counts `updated_at`, and caps at 20 per status per run. There is no other expiry
for `awaiting_deposit` orders (no job found that moves them to a terminal state).

Order status values (`Order::STATUSES`): awaiting_deposit, deposit_detected, deposit_confirmed, risk_review,
provider_execution_pending, provider_executed, settlement_pending, completed, failed, cancelled, refund_pending,
refunded, provider_hold, amount_mismatch, reconciliation_required, payout_pending, payout_verified.
Terminal (`TERMINAL_STATUSES`): completed, failed, refunded. NOTE: `cancelled` is not terminal; it can go to `refund_pending` (Order.php:123).

DB constraint: `orders_status_check` CHECK on pgsql (`status::text = ANY(ARRAY[...])`), MySQL ENUM; last
rewritten by `database/migrations/2026_09_29_000006_add_m11_payout_statuses_to_orders_table.php:55-62`
(prior: `..._000002_add_m6_statuses_to_orders_table.php:77-87`). The 17 values above equal the constraint list.
Adding statuses needs a new migration that drops and recreates `orders_status_check` the same way (pgsql) and MODIFYs the ENUM (mysql).

State machine (`Order::TRANSITIONS`, Order.php:111-130):
`awaiting_deposit` -> deposit_detected, amount_mismatch, cancelled, failed. There is no edge to risk_review or
refund_pending. `cancelled` -> refund_pending. `failed` -> refund_pending. `refund_pending` -> refunded, failed.
Transitions go through `OrderService::transition` (OrderService.php:159), which takes a row lock, validates, updates, writes an
`order_events` row and an `order.status_changed` outbox event.

## 2. What the API returns and what the UI shows with no address

API (`POST/GET /v1/guest/orders`): `OrderResource` returns `status: "awaiting_deposit"`, no `deposit_instructions` key
(OrderResource.php:43-53), `is_guest: true`, `order_id` (uuid), `events[]`, `provider`. No
reason field, no manual-review flag. `GuestLiveOrderTest.php:80` asserts the happy path only; no test covers the no-address case
(grep of the test for `manual`, no match).

UI (see SAFETY FINDING). The wizard never renders a blank or fabricated address: the address `CopyBox`
(L1550) is behind `dep ?` (L1543). Hidden risks:

- `GuestExchangeWizard.tsx` and `QuoteExchangeWizard.tsx` resume a saved order (L844-858) and jump to the deposit step, which
  shows the same `Generating your deposit address…` text for a stale order that never got an address.
- Amount to send is not shown in the no-address branch, but the heading `Send your funds` and the
  `Waiting for your deposit` line are.
- Only terminal statuses `completed, failed, cancelled, refunded` stop polling and clear the saved order (L854, useGuestOrder.ts:5).
- No dedicated guest tracking page exists: tracking is the wizard deposit step, keyed by the token in browser storage
  (`lib/guestOrderStore`). The authenticated `app/(app)/orders/[id]/page.tsx` is not reachable by guests.
- `OrderStatusBadge` label map (wizard L211-222) has no entry for any manual-review status.

Notifications: `guest_email` is stored (OrderService.php:115, Order.php:27/156) and never read anywhere else
(grep: only the 4 files above). No email or notification is sent to guests today.

## 3. Cancel path

`POST /v1/guest/orders/{order}/cancel` with `X-Guest-Token` (routes/api.php:164, throttle `guest-order-read`).
`GuestOrderController::cancel` (L160) resolves the order by uuid AND `user_id IS NULL` AND constant-time token hash (L187-197), then
`OrderService::cancel` -> `transition(... 'cancelled')`.

- Allowed from: `awaiting_deposit` only (from-states that list `cancelled`: only `awaiting_deposit`, Order.php:112). Everything else raises
  `InvalidArgumentException` and the controller returns 422 `ORDER_NOT_CANCELLABLE` (L174-178).
- Race with a late deposit: `transition` locks the order row, so cancel vs. `markDepositDetected` is serialised. If the cancel wins, the later webhook
  finds no order in `awaiting_deposit/deposit_detected` (TatumWebhookController.php:108-111) and writes an `unmatched_deposits` row, reason
  `no_matching_order` (L115-126). If the deposit wins, cancel gets 422. The window between deposit on-chain and webhook is not covered:
  a guest can cancel while funds are already in flight to the deposit address.
- Funds already received after cancel: nothing automatic. The funds stay at the provider-issued address. The order is `cancelled`; the unmatched deposit
  is only a row for ops. There is no auto-refund. Admin can move `cancelled` -> `refund_pending` -> `refunded` (state changes only).
- Cancel does not call the provider to cancel the provider-side execution (no adapter call in `OrderService::cancel`).
- The guest UI shows the cancel button only in `awaiting_deposit` (L1633) and only works from the browser session that holds the token (L1009-1010).

## 4. Existing refund handling

- `orders.refund_address` captured at creation (GuestOrderController.php:57,124; OrderService.php:116) and passed to ChangeNOW
  (`ChangeNowProvider.php:249-250`, `refundAddress`) and SimpleSwap (`SimpleSwapProvider.php:174-175`, `userRefundAddress`). Provider
  performs its own refunds; the platform only records the address.
- State machine edges to `refund_pending`/`refunded`: Order.php:115,122-124,127-129.
- Admin endpoints: `Admin/OrderController::refund` (L99, `initiateRefund`), `markRefunded` (L127), `fail` (L155), `cancel` (L184); admin
  recovery action `RecoveryActionsController.php:231` calls `initiateRefund`; `RecoveryAction::ACTION_MARK_MANUAL_REVIEW` exists (RecoveryAction.php:41).
- Not found: a refund job, an automated payout of a refund, a provider refund status poller for guest orders, or any guest-visible refund state or message.
  `refunded` appears in the wizard label map (L222) only. Refund execution is manual and out of band. NEEDS_VERIFICATION for any ops runbook.

## 5. Reconciliation coverage

| Component | Guest orders included? | Evidence |
|---|---|---|
| `ReconciliationService` wallet_balance scope | n/a (wallets) | wallet scoped by `user_id` |
| `ReconciliationService::reconcileOrderLedger` | INCLUDED BUT WRONG: every completed guest order produces a `ledger_posting_missing` break | ReconciliationService.php:577-579 selects ALL completed orders, no `user_id` filter; requires >=2 `journal_entries` (L593); guest sell/buy legs are skipped (OrderService.php:246, 410) and `LedgerPostingService::validateReference` rejects guest orders (L434-435, 452-454). |
| `reconcileProviderExposure` | Yes (no user filter) | L621-679 stuck executions and `provider_execution_pending` > 2h |
| `reconcileWebhookEvents` | Yes | L683+ no user filter |
| `SwapReconciliationService` (payout_missing, provider_status_mismatch, deposit_mismatch, settlement_pending_too_long) | Yes | no `user_id` condition anywhere in the file (grep) |
| FE-M08 `BlockchainDepositSource` | Yes (reads `blockchain_deposits` only, no user join) | Sources/BlockchainDepositSource.php:31-49 |
| `BlockchainPayoutSource` | Yes | no user join (L40-60) |
| `ProviderApiLogSource` | Yes | reads `provider_responses`, order_id only |
| `WebhookEventSource` | Yes | reads `webhook_events`, order_id only |
| `LedgerSource` | Guest absent by design (no ledger lines) | reads `ledger_postings`/`journal_entries` v2 |
| `WalletBalanceSource` | Excludes null-user wallets | WalletBalanceSource.php:52 `whereNotNull('w.user_id')` |
| Orders with no deposit address or no deposit | NOT covered | `ReconcileBlockchainDeposits` and `ScanPendingBlockchainDeposits` require `deposit_address NOT NULL` (ReconcileBlockchainDeposits.php:66; Scan...:57). No scope reports "guest order awaiting_deposit with null address" other than the generic 180 min alert. |
| Legacy `exchange_requests` / `guest_exchanges` rows | NEEDS_VERIFICATION | Separate tables, `ExpireGuestAccount` job (hourly, routes/console.php:32) only expires `GuestExchange` `pending_payment`; no reconciliation scope found for them. |

Key gap: `order_ledger` raises a false break per completed guest order (ledger boundary mismatch). Any change must keep
INV-GUEST-1 (guest never posted to the ledger) and instead exclude `user_id IS NULL` from the ledger-entry requirement
while adding a guest-specific check (e.g. deposit confirmed + payout verified + provider execution present).

## 6. Status table: owner's six items for guest orders

| Item | Status | Evidence |
|---|---|---|
| Provider references | PARTIAL | `orders.provider_id`, `provider_execution_id` set only after `createExecution` (ProvisionDepositAddress.php:103-106); `ProviderExecution` row created only after an address exists (L124-133); case d leaves an orphan provider tx with no `ProviderExecution` row; `provider_responses` log feeds `ProviderApiLogSource`. |
| Deposit tracking | PARTIAL | `blockchain_deposits` unique `(tx_hash, network_identifier)` (migration 2026_09_29_000003:92); webhook match by `deposit_address` (TatumWebhookController.php:108-111); `unmatched_deposits` for orphans (L115-126); scanning and polling only run for orders with an address; no-address orders never tracked. |
| Payout tracking | IMPLEMENTED | `blockchain_payouts` unique `(tx_hash, network_identifier)` (migration 2026_09_29_000004:106), M11 `payout_pending`/`payout_verified`, `BlockchainPayoutSource`, `SwapReconciliationService::reconcilePayoutMissing`; no user filter. Runtime behaviour NEEDS_VERIFICATION. |
| Webhook idempotency | IMPLEMENTED | `webhook_events` unique `(provider_id, provider_event_id)` (migration 2026_08_31_150000:40), key `txHash:network` (Tatum controller ~L140), duplicate -> `DUPLICATE` (L171-176); `ProcessWebhookEvent` treats guest like user (L168). Caveat: dedupe happens after the "order found" step, so a replay for a cancelled order lands in `unmatched_deposits` as another row (no unique key on it; NEEDS_VERIFICATION). |
| Audit history | PARTIAL | `order_events` row for each transition with `actor_type` (`guest` for cancel) and an outbox event (OrderService.php:168-196, 672-691), so guest actions are traceable. FE-M03 `financial_audit_entries` observers cover only `DepositRequest`/`WithdrawRequest` (AuditServiceProvider.php:41-42) and skip `user_id IS NULL`; there is no `Order` audit observer and `Order` has no `LogsActivity`. So no `financial_audit_entries` rows for guest orders; no activity_log for orders (grep). The `events[]` is exposed to guests, including `reason`. |
| Exception reporting | PARTIAL | `DetectStuckSwaps` critical alert (180 min `awaiting_deposit`), `reconciliation_cases` via SwapReconciliation, `unmatched_deposits`, `RecoveryAction`. Missing: no case/alert for "no deposit address provisioned" within minutes; the existing alert reports `user_id` null and cannot tell the cause. |

## Key facts for later steps

- Status values and check constraint: above. Constraint name `orders_status_check`; migration pattern in `2026_09_29_000006`.
- Cancel allowed only from `awaiting_deposit`; no provider-side cancel; `cancelled` -> `refund_pending` allowed.
- FE-M03 observer guest guard: it does NOT block guest orders. It affects `DepositRequest`/`WithdrawRequest` only and skips guest rows
  (`DepositRequestAuditObserver.php:33`, `WithdrawRequestAuditObserver.php`). No FE-M03 observer exists on `Order`.
- Architecture guard tests: `Tests\Unit\Architecture\GuestFilesDoNotReferenceGovernanceTest` (group `guest-exchange-regression`). It scans
  `app/Http/Controllers/Api/Guest/*.php`, `GuestExchangeResource.php`, `app/Services/GuestLimitService.php`, `app/Models/GuestExchange.php`,
  `app/Jobs/ExpireGuestAccount.php` and forbids references to approval, step-up, governance, HoldService/WalletHold/`fintech.wallet`,
  WorkflowEngine and friends, `LedgerPostingService`/`App\Domain\Ledger`, `Kyc*`. New guest controller code must avoid these names.
  Other guest tests: `tests/Feature/GuestExchange/*` (`GuestControlsBaselineTest`, `GuestGovernanceIsolationTest`, `GuestLedgerBoundaryWithFlagsTest`,
  `GuestLegacyExchangeDeprecationTest`, `GuestNoRegistrationNoKycTest`, `GuestPerTransactionHandlingTest`, `GuestSupportedPairsPreservedTest`,
  `GuestWalletHardeningIsolationTest`), `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`,
  `tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php`. Other architecture tests: `tests/Unit/Architecture/NoDirectBalanceUpdateTest`,
  `tests/Feature/BackendArchitectureJobsTest`, `tests/Feature/Investigation/InvestigationArchitectureTest`.
- The flag `fintech.guest.manual_review.enabled` does not exist yet and must default to false.
- Not read in full (time-boxed): the product-requirement, retirement, regression-report and phase-A report docs were not
  re-read line by line in this step, and `guest-regression-inventory.md` was skimmed (its tail only). Items marked NEEDS_VERIFICATION above remain unverified. No tests were run in this step.
