# Double-Entry Ledger (FE-M02)

Status: shadow build. `fintech.ledger.enabled` defaults OFF. Not called by any live
deposit/withdraw/exchange flow. Production activation requires the gates in section 15 of
`m02-design.md` (owner, legal, accountant G1, G2 review, M09a). Guest Exchange is untouched and
never posted.

This document covers the Part 2 service layer (posting, reversals, periods, trial balance). Part 1
(schema, models, immutability, chart of accounts) is in `m02-impl-schema.md`.

## 1. LedgerPostingService — the only writer of v2 ledger data

`app/Domain/Ledger/LedgerPostingService.php`. No controller, webhook, job or provider adapter
imports it (asserted by `NoDirectBalanceUpdateTest`). The architectural test also guards against
direct writes to ledger tables and financial balances by any new code.

### post(JournalDraft): PostingResult

One DB transaction (READ COMMITTED) with `LedgerWriteScope` raised:

1. **Gate.** `LedgerFlags::assertEnabled()` — throws `LedgerDisabledException` when OFF.
2. **Static validation.** Idempotency key format (8–191 chars, `[A-Za-z0-9:_\-.]`); ≥ 2 and ≤
   `max_lines` lines; every amount `Money` > 0 with scale ≤ `amount_scale`; `entryKind` in the
   allowed list (manual kinds only when `allow_manual_kinds`); actor/approver rules (`ActorRules`,
   AGIO rejected); reason required for reversal/correction/adjustment/opening_balance/reclass;
   approver required and ≠ actor when `require_approver`; value-date window; fx_conversion needs
   ≥ 2 assets, a rate snapshot and an FX_CLEARING account per asset group.
3. **Source reference validation.** `reference_type` must be in `fintech.ledger.reference_types`.
   Table-backed types must exist. Guest orders (`orders.user_id IS NULL`) and any type containing
   "guest" are rejected (`GuestFlowNotPostableException`, INV-GUEST-1).
4. **Idempotency pre-check** (no lock). If the key exists with the same content hash → return the
   original `PostingResult` with `replayed = true` (no new rows, no new outbox event). Different
   hash → `IdempotencyConflictException`. Content hash = sha256 of canonical JSON of entry_kind,
   reference, value_date and lines sorted by (account, side, amount, dimensions); actor,
   description and trace ids are excluded so a retry from another worker is a replay.
5. **Locks** (D-M02-5, same order for every path): (a) original journal `FOR UPDATE` (reverse/
   correct/adjust only); (b) open accounting period `FOR SHARE`; (c) all involved accounts
   ascending by id `FOR UPDATE`. Closing a period takes the period `FOR UPDATE` first.
6. **Idempotency re-check under lock.** A concurrent twin has committed by now (the unique index
   entry was visible at READ COMMITTED). Return replay or conflict.
7. **Account and asset validation** (under lock). Each account is v2, active, type enabled,
   currency active and not legacy_pooled (except reclass). Line asset equals account asset. Line
   dimensions are resolved against the account owner; user/wallet/provider existence checked.
8. **Per-asset balance.** Group lines by `currency_id`; each group `SUM(D) = SUM(C) > 0` using
   `Money` (same-asset arithmetic only). Assets are never compared across currencies.
9. **Non-negative check** (under lock). For each account with `allow_negative = false`, compute
   the post-journal balance from committed postings plus this journal's net effect. Negative →
   `InsufficientBalanceException`. Holds are never read (INV-HOLD-1).
10. **Persist.** Insert journal as `pending` with `INSERT … ON CONFLICT (idempotency_key) DO
    NOTHING RETURNING id`. If no row returned, a concurrent transaction won: re-read, return replay
    or conflict. Insert lines with `line_no`. Update journal to `posted` with `posted_at`,
    `booked_at`, `value_date`, `accounting_period_id`, `posting_reference` (`LJ-` + ULID),
    `content_hash`. The DB trigger re-validates ≥ 2 postings, per-asset balance, open period,
    booking time inside the period.
11. **Audit evidence.** `LedgerAuditWriter` inserts a `ledger_audit_events` row in the same
    transaction. `meta` keys are restricted to an allow-list (no PII, no secrets).
12. **Outbox event** (same transaction). `OutboxTableWriter` inserts an `outbox_events` row
    (`ledger.journal.posted` / `reversed` / `adjusted`). Data is PII-free: posting reference,
    entry kind, reference type/id, per-asset debit totals (asset_key + decimal string), period
    code, booked_at. No user names, emails or addresses.

On any exception the transaction rolls back: no journal, line, audit row or outbox row remains
(AT-M02-04, tested). Deadlocks (SQLSTATE 40P01) are retried up to 3 times by Laravel's
`DB::transaction` wrapper; the idempotency key makes retries safe.

### reverse(originalPostingReference, CorrectionRequest): PostingResult

Full reversal: mirrors every posting line (sides swapped, same accounts, same assets) in a new
journal booked now in the open period. The original is marked `reversed` with `reversed_by_id`,
`reversed_at`, `reversal_reason`. Refused if the original is a reversal, already reversed, or has
an un-reversed correction/adjustment child (PROPOSED rule Q-M02-3). One reversal per original is
enforced by the DB partial unique index `je_v2_one_reversal_per_original`.

### correct(originalPostingReference, JournalDraft): PostingResult

Partial correction: the caller supplies balanced compensating lines. The original stays `posted`.
The new journal has `entry_kind = correction`, `adjustment_of_id` = original. Reuses the original's
reference and rate snapshot.

### adjustDifference(originalPostingReference, targetLines, CorrectionRequest): PostingResult

Difference adjustment: the caller gives the corrected target net position per account (side D or
C with the target amount). The service computes the delta against the original's net per account
and posts only the delta. Zero delta is refused. Every account of the original must appear in the
targets (use zero to clear it).

## 2. Accounting period close

`AccountingPeriodService::close(code, actor, reason, approver)`. Takes the period `FOR UPDATE`
(waits for in-flight postings which hold it `FOR SHARE`, blocks new ones). Requires: no pending v2
journals, every posted journal has ≥ 2 postings, per-asset balance is zero. Records
`trial_balance_hash` (sha256 of sorted (account, asset, debit, credit) totals), `closed_at`,
actor, approver, reason. Writes a `period_closed` audit event and a `ledger.period.closed` outbox
event in the same transaction. A closed period is final (DB trigger rejects reopen, edit, delete).
Corrections for a closed period post in the current open period with `adjustment_of_id` linking back.

## 3. Trial balance command

`fintech:ledger-trial-balance [--asset=] [--as-of=] [--period=] [--scope=all|v2|legacy]
[--accounts] [--by=] [--json] [--fail-on-imbalance]`. Read-only: runs inside a `REPEATABLE READ
READ ONLY` transaction, takes no locks, writes nothing, corrects nothing. No apply/fix option.

- Per-asset totals (currency_id + asset_key): debit, credit, difference, BALANCED|UNBALANCED.
- Per-account balances signed by normal side (v2) or credit-minus-debit (legacy, labelled).
- 10 integrity checks: unbalanced journal, < 2 postings, posting asset ≠ account asset,
  incomplete/missing evidence (period, booking, key, hash, reference, audit, outbox), pending
  journal committed, reversal pair not summing to zero, non-negative account negative, posted
  after period closed, duplicate standard content, closed-period hash mismatch.
- Exit 0 when balanced and no finding; 1 with `--fail-on-imbalance` or any finding.

## 4. Shadow compare command

`fintech:ledger-shadow-compare [--json] [--sample=] [--apply]`. Dry-run only: compares wallet
balances with v2 customer liability account balances per user and asset. Prints differences and
PROPOSED opening-balance lines (Q9 proposed default). `--apply` is refused. Pooled legacy
currencies listed separately (Q22). Guest wallets are not applicable (guests have no wallets).
AT-M02-11 reported as "tool implemented, real-data run blocked" (test DB has 0 v2 rows).

## 5. Architectural guard

`tests/Unit/Architecture/NoDirectBalanceUpdateTest.php` scans `app/**/*.php` as PHP source
(comments stripped via `token_get_all`) for:
- Ledger table writes outside the allow-list (LedgerService legacy, app/Domain/Ledger, models).
- Balance writes (increment/decrement/update/forceFill/assignment on any `*balance` column,
  DB::table on wallets/provider_accounts, UPDATE on wallets/provider_accounts).
- New code importing `LedgerPostingService` (allow-list empty in M02).
- Ledger domain referencing holds, wallet models, ExchangeService/ExchangeRequest or guest
  classes.
- Commands being non-read-only or injecting the posting service.
- AGIO in the actor type list.

A frozen baseline (`baseline_balance_writers.txt`) lists the current legacy writers (one entry:
`WalletLedgerService`). The test fails if a new file matches, or if a baseline entry no longer
matches. Regenerate with `ARCH_BASELINE_WRITE=1` after owner approval.

## 6. Holds are off-ledger (INV-HOLD-1/2)

The posting service has no hold API, never reads or writes `balance_holds`, and never references
`Wallet`, `BalanceHold` or `ExchangeService`. Reservations are off-ledger encumbrances (D-01/D-02);
available balance is never reduced twice because posting never posts a reservation. Available-
versus-hold checks belong to FE-M04.

## 7. Staged cascade plan (from the design, not changed in Part 2)

| Stage | Change | Gate | M02 state |
|---|---|---|---|
| 0 | Triggers make cascading deletes fail closed; new FKs RESTRICT | none | implemented (Part 1) |
| 1 | Read-only data audit; global CHECKs NOT VALID then VALIDATE | staging + backup/restore | SQL drafted in docs only |
| 2 | ALTER legacy FKs to RESTRICT, one per migration | + maintenance window | SQL drafted in docs only |
| 3 | Role split; REVOKE UPDATE/DELETE/TRUNCATE (Q12) | DBA runbook | runbook text only |

## 8. Rollback

Nothing is wired in, so `fintech.ledger.enabled = false` (the default) is the full rollback.
Schema rollback: Part 1 Migration D, C, B, A `down()` in reverse order; A refuses if v2 data exists
(then restore from backup). No data is deleted by rollback of C or D.

## 9. Decisions (Part 2)

| ID | Decision | Reason |
|---|---|---|
| D-M02-5 | Lock order: original journal, period, accounts ascending by id | One global order removes lock-order deadlocks |
| D-M02-6 | Posting service ignores holds | Reservations are off-ledger; FE-M04 owns available-vs-hold |
| Q-M02-3 | Reversal refused while un-reversed corrections exist | PROPOSED, needs accountant review |

## 10. Amount precision

`ledger_postings.debit` and `ledger_postings.credit` are stored as `numeric(40,18)`: 40 total
digits, 18 decimal places, 22 integer digits. This matches migration
`2026_11_22_000002_ledger_widen_amount_scale.php`, which widened the original `numeric(30,8)`
columns to `numeric(40,18)` to handle on-chain assets with up to 18 decimal places (e.g. ETH).
The choice of 40 total digits over the design-spec 38 keeps 22 integer digits so the widening is
lossless from the original 22-integer-digit range.

The runtime guard `config('fintech.ledger.amount_scale')` (default 8, test DB 18) rejects amounts
with more decimal digits than the configured scale, so the posting service never silently rounds.

