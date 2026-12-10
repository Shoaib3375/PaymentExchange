# Withdrawal Holds Activation Runbook

Status: DRAFT for owner review. Nothing described here has been executed. Both flags are OFF everywhere. Production activation needs a separate explicit written owner approval. Guest Exchange is not part of this procedure.

Flags (both default false):
- `FINTECH_WALLET_HOLDS_ENABLED` (`fintech.wallet.holds_enabled`), master switch for `HoldService`.
- `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` (`fintech.wallet.withdrawal_holds.enabled`), creation of holds at withdrawal submit. Requires the master switch.
- `FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES` (default unset, no automatic expiry) and `..._EXPIRY_WARN_MINUTES` (default 60).
- `FINTECH_GOVERNANCE_ENFORCE` is a separate flag and is not part of this sequence.

## 1. Preconditions (all must be true and recorded)

1. Written owner approval for activation, and for the open decisions in the Phase 2 report (table decision, TTL, audit flag, admin adjust and exchange debits ignoring holds).
2. Full backend suite and the `withdrawal-holds` group green on the release candidate; concurrency and crash tests green.
3. `php artisan fintech:wallet-integrity-check` exits 0 and `php artisan fintech:detect-orphan-holds` reports 0 suspects.
4. Reconciliation is green for the period.
5. Finance staff with the `release-wallet-hold` permission exist in two distinct people (maker and checker).
6. Decision on `fintech.audit.enabled` (hold audit rows are written only when it is on).
7. Mixed mode accepted (section 3) or the pending queue drained.

## 2. Ordered activation steps (each step needs its own approval)

1. Deploy the code with both flags OFF.
2. Run migrations (`2027_06_01_000001`, `2027_06_01_000002`). Preview with `php artisan migrate --pretend`. The first takes a short ACCESS EXCLUSIVE lock on `withdraw_requests` (metadata-only add of a nullable column).
3. Run `php artisan fintech:withdrawal-holds-status`. Expected: every withdrawal is in the legacy population, no active holds.
4. Set `FINTECH_WALLET_HOLDS_ENABLED=true`. Run the integrity check (exit 0).
5. Set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=true` for a canary window. New submissions now reserve funds.
6. Monitor (section 5). Continue only if success metrics hold.

Success metrics: integrity check exit 0 at each run; zero `suspect` holds; every hold-backed pending withdrawal has an ACTIVE hold; no `HOLD_*` approve failures other than expected; no negative `available`.

Abort criteria: any integrity violation, any orphan hold, any approved withdrawal whose hold is still active, any unexplained `HOLD_MISSING` or `HOLD_STATE_INVALID`. Abort means the rollback in section 4.

## 3. Mixed mode (no backfill)

Withdrawals pending at activation have `funds_reserved_at = NULL`. They finish through the old workflow: debit at approval, no hold. Holds are never backfilled automatically. Their funds are not encumbered, so a wallet can show `available` that later cannot cover an old pending withdrawal; approve then fails safe with insufficient funds and the request stays pending. To avoid this, drain the pending queue before step 5. A backfill would need separate finance approval, reconciliation and a reviewed migration plan; none is built.

`fintech:withdrawal-holds-status` reports hold-backed and legacy populations separately, by status.

## 4. Rollback and drain

1. Set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=false`. New submissions become legacy. Existing hold-backed withdrawals still settle and release because the master switch is still on. Always safe.
2. Run `php artisan fintech:withdrawal-holds-rollback-check`. It is read-only and exits 1 while any active withdrawal hold exists, listing withdrawal ids. Resolve each by approving it, rejecting it, or, only if the hold is stranded (withdrawal missing or rejected), the maker-checker manual release.
3. Only when the check exits 0, set `FINTECH_WALLET_HOLDS_ENABLED=false`.
4. If the master switch is turned off while holds are active, approve and reject for those withdrawals return 409 `HOLD_SERVICE_DISABLED` and write nothing. Turn the master switch back on and finish the drain. The drain must complete before the master switch is turned off.
5. Schema `down()` for both migrations refuses while active holds, hold-backed pending withdrawals or `MANUAL_HOLD_RELEASE` rows exist.

## 5. Monitoring and verification

Commands (all report-only, none corrects data):
- `php artisan fintech:wallet-integrity-check` (exit 1 on any violation; withdrawal checks a-g).
- `php artisan fintech:detect-orphan-holds`.
- `php artisan fintech:withdrawal-holds-status`.
- `php artisan fintech:withdrawal-holds-expiry-monitor` (not scheduled; `fintech:expire-holds` is scheduled every 15 minutes in `routes/console.php`). With no TTL nothing expires. With a TTL, an expired hold on a pending withdrawal blocks approval with `HOLD_EXPIRED`; the operator rejects it. Re-reservation is not built.

Example queries (read-only):

```sql
-- active withdrawal holds with their withdrawal state
SELECT h.id, h.state, h.amount, h.settled_amount, h.expires_at, w.status
FROM wallet_holds h LEFT JOIN withdraw_requests w ON w.id::text = h.reference_id
WHERE h.reference_type = 'withdraw_request' AND h.state IN ('PENDING','RESERVED','PARTIALLY_SETTLED');

-- populations
SELECT status, (funds_reserved_at IS NOT NULL) AS hold_backed, count(*)
FROM withdraw_requests GROUP BY 1, 2;
```

## 6. What to tell operators and users

Operators: approving a hold-backed withdrawal debits and settles in one step; rejecting a pending one releases the reservation with no refund because nothing was debited. Never edit `wallet_holds` in the database. Stranded holds are released only through the maker-checker endpoints (`admin/wallet-holds/release-requests`), which need a reason and the withdrawal reference, and the maker cannot approve their own request.

Users: with the feature on, funds for a pending withdrawal are shown as reserved; available balance is lower than total until the request is approved or rejected. Wallet responses add `available_balance` and `reserved_balance` only while the master switch is on. The submit response adds `hold_reserved: true`.
