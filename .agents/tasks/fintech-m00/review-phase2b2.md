# Available-balance guard, standardized wallet balance fields, ledger comparison and SKIPPED command outcomes (Phase 2B-2)

Phase 2B-2 closes O2, O5, fix 4 and fix 5 from the owner's Phase 2 findings, plus the Phase 2B-1 review follow-ups. Every wallet debit now passes one shared check inside `WalletLedgerService::record()` that refuses spending funds reserved by active wallet holds, gated on `fintech.wallet.holds_enabled`. Wallet APIs gain `total_balance`, `reserved_balance` and `available_balance` as scale-8 decimal strings, and `withdrawal/currencies` corrects `available_balance` in place while adding a deprecated `legacy_total_balance`. A new read-only `fintech:wallet-ledger-compare` reports MATCH, DRIFT or NOT_COMPARABLE and opens one idempotent drift case per wallet. Required fintech checks now exit 3 when skipped unless `--allow-skip` is passed. No guest, provider, quote, pricing, order, exchange, deposit, config, `.env` or migration file changed, and all flags stay off.

Watch for: if the holds master switch is turned off while holds are still active, the guard turns off with it and reserved funds become spendable again (confirmed, by design, covered by the runbook drain order). Legacy-withdrawal refusals (D4) skip the guard's structured log line (confirmed). Neither blocks.

**Verdict**: APPROVED

## High-level view

The O2 guard sits on the one choke point every `wallets.balance` writer goes through. A grep of `app/` finds no other writer, so admin adjust (D1), registered-user exchange sell create (D2) and buy completion (D3), and legacy withdrawal approval (D4) are all covered without touching exchange code. The guard reads active wallet-kind holds after `record()` locks the wallet row, and every hold writer locks the wallet first, so the reserved figure cannot move under the debit. Hold-backed approval (D5) and O4 repair branch A (D6) are exempt through `debitConsumingHold()`. That method only exempts a debit that exactly consumes an active hold on the same wallet and currency, so a caller cannot get the exemption by passing some other hold id.

With holds off the guard returns before any query and the money paths behave as before. The API change is additive: existing keys keep their values and types, and `withdrawal/currencies` `available_balance` stays byte-identical while reserved is zero. Once holds are on, that field shrinks by the reserved amount. That is the intended fix-5 semantics and it is documented with a 90-day minimum before `legacy_total_balance` can be removed.

The ledger comparison fails safe. Ledger off, no mapped account and ambiguous mappings all give NOT_COMPARABLE, a run with zero comparisons exits 3, and DRIFT writes only a reconciliation case plus one outbox event for a new case. Because the ledger is disabled, the command can only report SKIPPED today and provides no assurance until the ledger is turned on. The fix-4 trait gives every required check a `SKIPPED:` first line and exit 3. The only scheduled caller that runs with the feature off on purpose (`expire-holds`) passes `--allow-skip`.

The single completed full-suite run (1830 tests, 0 failed, 129 notices) ran on a container rebuilt from the uncommitted working-tree `Dockerfile` (PHP 8.4.28). The targeted group and concurrency runs used the earlier image (8.4.26). The report discloses this. The release-candidate evidence should still come from one committed image.

<details>
<summary>Issues (4)</summary>

1. **Reserved funds spendable after the master switch goes off** (confirmed, non-blocking): with `holds_enabled` off, the guard ignores leftover active holds. This is intended, and `test_d1_holds_off_ignores_leftover_active_holds_exactly_as_today` asserts it. Add it to the report's remaining risks, and add a runbook line stating that admin adjust and exchange debits can spend reserved funds if the drain is skipped.
2. **D4 refusals are not logged** (confirmed, non-blocking): the legacy-approval pre-check `shortfall()` returns before `assertCanDebit`, so `fintech.available_balance_guard.refused` never fires for D4. Emit the same log line from the pre-check so monitoring sees OD-B2-1 refusals.
3. **Per-wallet reserved query in `WalletResource`** (confirmed, non-blocking, not a regression): with holds on, the user and admin wallet lists run one reserved query per wallet, although the design says index endpoints use the batch `operationalViews()`. Either use the batch view in the index endpoints or correct the design text.
4. **Mixed-image test evidence** (confirmed, non-blocking): the full suite and the targeted runs come from different container images, and one of them was built from an uncommitted `Dockerfile`. Produce the acceptance-package evidence from a single committed image on staging or CI.

</details>

<details>
<summary>Details</summary>

### O2 guard placement and the D4 logging gap

```
Admin adjust (D1) ──┐
Exchange sell (D2) ─┤
Exchange buy  (D3) ─┼─► WalletLedgerService::record()
Legacy approve(D4) ─┘     lock wallets FOR UPDATE
Hold approve  (D5) ─┐     negative-total check ─► frozen check
Repair A      (D6) ─┴─►   AvailableBalanceGuard::assertCanDebit (debits only, holds_enabled only)
   via debitConsumingHold      consumes_hold_id set? ─► verify own hold, compare vs total
                               else ─► debit <= total - reserved(active wallet holds)
```

The guard runs after the two existing checks, so with holds on an over-total debit still gets "Insufficient wallet balance." In D3, a refusal rolls back the to-wallet credit as well, and the request stays `approved`, the same end state as today's insufficient-funds path. The exchange endpoints return the refusal without the new `code` key (OD-B2-11), unlike admin adjust and withdrawal approve. Clients therefore cannot tell "reserved" from "insufficient" on exchange calls except by the message text.

D4 pre-checks with `shortfall()` so single approve can return 422 with `code` and bulk can mark the item `failed` before any write. The pre-check does not emit `fintech.available_balance_guard.refused` (confirmed: only `assertCanDebit` logs, and the later `debit()` is never reached on refusal). A monitor built on that log line will never see legacy-approval refusals. OD-B2-1 names those refusals as the most likely surprise at activation.

The guard is gated only on `holds_enabled`, and holds cannot be created while that flag is off (`HoldService::assertHoldsEnabled`). Holds left active after the master switch goes off are ignored on purpose, so the protection then depends on operators following the runbook drain order: `withdrawal-holds-rollback-check` must exit 0 before the flag goes off. The report's remaining-risk list does not mention this exposure (confirmed).

### Balance source and the batch-view claim

`WalletBalanceReader::operationalView()` uses operational `wallets.balance` as the total, even when `fintech.ledger.enabled` is on. This changes the old holds-on `WalletResource` fields, which used the ledger total through `getBalance()`. The change follows O5 and has a test (`test_total_is_the_operational_balance_even_when_the_ledger_is_enabled`). `getBalance()` is untouched, so the withdrawal-submit and `HoldService::reserve` checks still use their existing source.

The design says index endpoints use the batch `operationalViews()`. In the code only `getCurrencies()` does. `WalletResource` calls the per-wallet view, so with holds on the user and admin wallet lists issue one reserved query per wallet, and admin `per_page` is caller-controlled (confirmed). This is not a regression, because the old holds-on resource also queried per wallet through `getBalance()`.

### Command outcomes outside the required list

`guest-reconciliation-report` and `guest-manual-review-sla --emit-breaches` still exit 0 when disabled, and `guest-reconcile` keeps exit 2 (OD-B2-7). They print an explicit "disabled" line and are not on the required list. They stay as they are under Guest Exchange protection, and an existing guest guard test pins their exit codes. A caller that treats exit 0 as "checked" can still be misled by these two guest commands. `fintech:reconcile` moves from exit 2 to exit 3 when disabled, and its daily schedule entry has no `--allow-skip`, so the scheduler sees a non-zero exit as before.

</details>

<details>
<summary>File map</summary>

- `app/Services/WalletLedgerService.php`: guard call in `record()` for debits; new `debitConsumingHold()`.
- `app/Services/Fintech/AvailableBalanceGuard.php` (new): `shortfall()`, `assertCanDebit()`, own-hold verification.
- `app/Exceptions/Fintech/InsufficientAvailableBalanceException.php` (new): stable code, fixed message, decimal figures.
- `app/Services/Fintech/WalletBalanceReader.php`: `reserved()`, `operationalView()`, `operationalViews()`.
- `app/Http/Controllers/Api/Admin/WalletController.php`: 422 `{message, code}` on adjust refusal.
- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`: D4 pre-check and response mapping; D5 via `debitConsumingHold`.
- `app/Services/Fintech/RepairWithdrawalHold.php`: repair branch A via `debitConsumingHold`.
- `app/Services/Fintech/ManualHoldReleaseService.php`: repair-procedure message text.
- `app/Http/Resources/Concerns/PresentsWalletBalances.php` (new), `app/Http/Resources/WalletResource.php`: three standardized keys.
- `app/Http/Controllers/Api/WalletWithdrawalController.php`: `getCurrencies()` option (ii) plus `legacy_total_balance`.
- `app/Services/Fintech/WalletLedgerComparator.php`, `app/Console/Commands/Fintech/WalletLedgerCompareCommand.php` (new): ledger comparison.
- `app/Console/Concerns/ReportsCheckOutcome.php` (new) and six fintech commands: PASSED/FAILED/SKIPPED and `--allow-skip`.
- `config/outbox_schemas.php`: `wallet.ledger_drift_detected` v1.0.
- `routes/console.php`: `expire-holds --allow-skip` in the schedule.
- `tests/Feature/Phase2b2/*`, `tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php`, `tests/Support/phase2b2_worker.php`, `tests/Unit/Architecture/HoldSingleWriterTest.php`, three updated WithdrawalHolds tests.
- Docs: `API_BALANCE_FIELDS.md`, `COMMAND_OUTCOMES.md`, `LEDGER_AUTHORITY.md`, `openapi/wallet-balances-v1.yaml`, runbook, reservation, reconciliation and roadmap updates, milestone report.

Full diff: `git -C e:/laravel/payments/PaymentExchange diff 25889aa2c3b56a7bc455cea88572bc1189395770..HEAD`

</details>
