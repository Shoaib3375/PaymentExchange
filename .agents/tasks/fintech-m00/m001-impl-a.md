# FE-M00.1 group A implementation notes (H1, H2, H4)

Grouping: the task text said "H1, H2, H3", but the baseline (section 5) defines Group A as H1, H2, H4 and H3 is in Group B. Per the instruction "take the first group listed", Group A = H1, H2, H4 was implemented. H3 NOT touched.

Nothing staged or committed. No migration. Guest Exchange files untouched (`git status` shows only the files below).

## Status

| Hotfix | Status |
|---|---|
| H1 | FIXED |
| H2 | PARTIALLY FIXED. Drift removed. Stale flag and alert BLOCKED (Q21 open, and no stale column exists: the roadmap says no schema change) |
| H4 | FIXED |

## Files changed

- `app/Services/WalletLedgerService.php`: `normalize()` strips trailing zeros only when the value contains a decimal point.
- `app/Services/ExchangeRateService.php`: removed the `mt_rand` drift. With no source rate, the currency is skipped (rate and `conversion_rate` unchanged, no history snapshot), with a debug log line (currency code only). Docblock updated.
- `app/Http/Controllers/Api/Admin/CurrencyController.php`: `destroy()` returns 409 (message, nothing deleted) if any row references the currency in: wallets, wallet_addresses, deposit_requests, withdraw_requests, ledger_accounts, ledger_postings, referral_rewards, orders (sell/buy), quotes (sell/buy), exchange_requests (from/to), guest_exchanges (give/receive; read-only existence check, no guest code modified).
- New: `tests/Feature/Hotfix/HotfixGroupATest.php`.
- Docs: status note appended under FE-M00.1 in the roadmap (only edit).

## Tests added (local test DB `paymentexchange_test`, rolled back)

12 tests, 26 assertions, all pass:
- H1 (AT-H1-01): data set for '100','1000','10','250','0','100.50','100.00000000','250.50' debit exact amount.
- H1 (AT-H1-02): sell via `ExchangeService::createForUser` of 100 from 1000 leaves 900; `reject` returns to 1000. (Calls the existing service; does not modify it.)
- H2 (AT-H2-01, partial): five `syncRates()` runs with all HTTP faked to 500 leave rate and conversion_rate unchanged and write no history. The "stale flag" half is not tested because it is not implemented. AT-H2-02 (one alert per window) not implemented.
- H4 (AT-H4-01): currency with a wallet (balance 500): 409, currency and wallet balance intact.
- H4 (AT-H4-02): unreferenced currency still deleted (200).

Regression: `LedgerServiceTest`, `OutboxEventTest`, `GuestLiveOrderTest`, `ExchangeEstimateTest`, `QuoteOrderFlowTest` ran together with the new tests: 66 passed + the 1 initial data-provider error in my own test (fixed), no failures in existing tests. No existing test references `syncRates` or `CurrencyController`. The full suite was not rerun; baseline has 47 unrelated pre-existing failures (`m001-failed-names.txt`).

## Behaviour changes a user will notice

- H1: sell exchange debits are now the full amount (before: 100 debited 1). Reject refunds the same amount.
- H2: rates of currencies with no source (classic stablecoins, custom gateway codes such as USD-WISE, fiat codes missing from the API, failed fetches) stop wandering. They stay at the last value until an admin or a source updates them.
- H4: deleting a referenced currency returns 409 instead of cascading or a 500. Admins must disable instead.

## Decisions and deviations

- H4 reference list is wider than the roadmap text (baseline correction 6) and excludes config/derived tables (`exchange_pairs`, `asset_networks`, `exchange_rate_history`, `payment_methods`) so a freshly created currency (which writes a rate history row) stays deletable. Owner may want `exchange_pairs` included: NEEDS owner confirmation.
- H2 blocked part: stale marker, alert once per window, max-age block. Decision needed: Q21 plus a ruling on whether a column on `currencies` (additive migration) is allowed.
- H1 remediation of customers already under-debited: Q14 (finance owner), read-only audit first. Not done.
- Same-class H1 risk not addressed: `ExchangeService` is a guest-adjacent file and was not modified.

## Risks

- H1: sell debits now larger than before for integer amounts ending in zero. Customers may see insufficient-balance errors where it used to pass. Existing under-debited requests remain wrong (Q14).
- H2: currencies with no source rate previously drifted; any process relying on that change (none known) sees none. Stale rates are quoted silently (log only at debug level) until Q21.
- H4: admin flows that deleted currencies with history now fail with 409.

## Rollback

Revert the three production files (`git checkout -- <file>`) and delete `tests/Feature/Hotfix/HotfixGroupATest.php`. No schema or data change, so no data rollback. Rolling back H1 re-opens the under-debit defect.

## Approvals needed

- Owner written approval per item (H1, H2, H4) and a reviewer other than the author (roadmap section 12).
- H1: finance owner decides Q14 (remediation). H2: product owner answers Q21 and rules on a schema change. H4: owner confirms the reference list.
- REQUIRES EXPLICIT OWNER AUTHORIZATION: nothing in this group touched Guest Exchange; H7's GX-1 path remains out of scope.
