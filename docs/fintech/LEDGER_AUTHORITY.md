# Ledger authority: target, current source of truth and the continuous comparison (Phase 2B-2, O5)

Owner decision O5: the ledger balance is the target source of truth. Until `fintech.ledger.authoritative` is approved and enabled, the existing operational balance stays the source and is continuously compared with the ledger.

## Sources of truth

| | Today | Target |
|---|---|---|
| Balance source | operational `wallets.balance` (moved only by `WalletLedgerService::record()`) | the ledger balance of the wallet's customer account |
| Flag | `fintech.ledger.authoritative` exists in `config/fintech.php` and is `false`. Nothing reads it to switch the source in this phase. | `true` only after the preconditions below and written owner approval |
| Balance APIs | `total_balance` is the operational balance (`WalletBalanceReader::operationalView`), see `API_BALANCE_FIELDS.md` | unchanged contract, different source |

`WalletBalanceReader::getBalance()` (used by the Phase 2 hold checks) still switches its total to the ledger when `fintech.ledger.enabled` is true. It sums every user-owned account for the wallet's user and currency, so if both engines held an account for one wallet it would double count. This is recorded as a risk and not changed here; the comparison below reports such wallets as `ambiguous_ledger_mapping`.

## The comparison: `fintech:wallet-ledger-compare`

```
php artisan fintech:wallet-ledger-compare [--wallet=<id>] [--json] [--allow-skip]
```

Service: `App\Services\Fintech\WalletLedgerComparator`. Read-only on money: it never corrects, posts, overwrites or locks a wallet or ledger row.

- Reads run in one `REPEATABLE READ READ ONLY` transaction when the command owns the transaction, so the wallet and ledger figures come from one snapshot and the database refuses writes.
- Mapping per wallet `(user_id, currency_id)` to user-owned customer accounts: legacy engine `account_type = 'customer_asset'` (the account `WalletLedgerService` mirrors every wallet movement into) or v2 engine `account_type_code = 'USER_LIABILITY'`.
- Ledger balance: sum of the account's postings, signed by the account's normal side (`D`: debit - credit, otherwise credit - debit), at scale 18 with BCMath. This is the `LedgerBalanceReader` convention. Raw sums are used because `LedgerBalanceReader::balance()` requires a canonical asset key per currency, which legacy currencies do not have (0 of 1598 currencies in the dev database have one).

| Status | When |
|---|---|
| `MATCH` | exactly one mapped account and operational == ledger |
| `DRIFT` | exactly one mapped account and operational != ledger; `difference = operational - ledger` (decimal string) |
| `NOT_COMPARABLE` | `ledger_disabled` (`fintech.ledger.enabled` false: every wallet), `no_ledger_account`, `ambiguous_ledger_mapping` (more than one account; the tool does not guess which engine is right, and opens no case) |

Exit codes (required operational check, `COMMAND_OUTCOMES.md`):

| Exit | Outcome |
|---|---|
| 0 | PASSED: at least one wallet was compared and every compared wallet is `MATCH` |
| 1 | FAILED: at least one `DRIFT` |
| 2 | USAGE: `--wallet` is not a positive integer or the wallet does not exist |
| 3 | SKIPPED: nothing was comparable (first line `SKIPPED: <reason>`, JSON `outcome: "skipped"`). Never PASSED. `--allow-skip` turns it into 0 |

JSON: `{outcome, database, ledger_enabled, source_of_truth, wallets, compared, matched, drift, not_comparable, not_comparable_reasons, cases_opened, corrections: "none", results: [{wallet_id, currency_id, currency, status, operational, ledger, difference, ledger_account_id, engine, reason, case_id}]}`. Ids, currency codes and amounts only; no names, emails or addresses. Text mode prints counts and lists only the `DRIFT` and `NOT_COMPARABLE` wallets.

### Drift cases (idempotent, never auto-correct)

- Case type `wallet_ledger_drift` (already in the `reconciliation_cases_case_type_check` CHECK and classified `critical` by `fintech.reconciliation.severity.by_case_type`). No migration.
- One OPEN case per wallet: `internal_ref = 'wallet:<id>'`, `source_a = 'wallet'`, `source_b = 'ledger'`, `asset_code`, `amount_a` (operational), `amount_b` (ledger), `difference_amount` (scale 8 columns), `evidence` with the exact scale-18 figures, `wallet_id`, `currency_id`, `ledger_account_id`, `engine`, `compared_at`, `command`.
- Idempotency without a schema change: the case write takes `pg_advisory_xact_lock(hashtext('wallet_ledger_drift:wallet:<id>'))` and creates a case only if none of that type and reference is in an open status. A re-run (or a parallel run, tested with three real processes) reports the existing case id and writes nothing. A changed difference does not modify the open case; the run output shows the current figures. A resolved case is history: a later drift opens a new case.
- Case writes happen after the read-only snapshot, each in its own short transaction.

### Monitoring hook

- One structured log line per run: `fintech.wallet_ledger_compare` (counts).
- One per drifting wallet: `fintech.wallet_ledger_drift` (wallet id, currency, account id, amounts, case id).
- One outbox event per NEW case, in the same transaction: `wallet.ledger_drift_detected` v1.0, registered in `config/outbox_schemas.php` with required fields `case_id, wallet_id, currency, operational, ledger, difference`.

### Cadence (owner/ops decision, OD-B2-5)

Not added to `routes/console.php`. Recommended once `fintech.ledger.enabled` is on: hourly, and after the daily `fintech:reconcile WALLET_BALANCE` (01:00). While the ledger is disabled every run is SKIPPED (exit 3); a scheduler entry before then would need `--allow-skip`, which hides that nothing is compared, so do not schedule it before the ledger is on.

## Preconditions for `fintech.ledger.authoritative = true`

None is met today. Each needs evidence and the owner's written approval; this document does not approve anything.

1. Written owner approval for switching the source of truth.
2. Governance enforced and independently signed off (M09a); `FINTECH_GOVERNANCE_ENFORCE` is false today.
3. A sustained clean comparison: zero `DRIFT` and zero `ambiguous_ledger_mapping` over an owner-agreed window with the ledger enabled, every wallet `MATCH` (no `no_ledger_account`).
4. Opening balances posted and reviewed (`fintech:ledger-shadow-compare` dry-run plan, Q9), with accountant review.
5. Independent ledger review.
6. Finance sign-off.
7. A reviewed change that makes balance reads use the ledger, with its own tests and rollback plan. Setting the flag alone changes nothing in this phase.

Current state: `fintech.ledger.enabled` false, `fintech.ledger.authoritative` false, governance enforce false, all reservation flags off, production activation NOT approved.
