# Phase 1b, Owner Decision 1: revert ExchangeRequestController change from 354b8da

Base SHA: 85ef2c6c8fbf86c4a109c4a755c5ae6ba37c8960 (phase1b-base-sha.txt).

## What was done
- `app/Http/Controllers/Api/ExchangeRequestController.php` restored to its pre-354b8da content
  (`git checkout 354b8da~1 -- <file>`), as a new forward commit. 354b8da was the latest commit to
  touch the file, so nothing later was lost. The only change is removing the 4-line `?status=` `->when(...)`
  in `index()`. No history rewrite, no whole-commit revert. No other protected file was touched.
- Kept every other 354b8da change (dashboard counts, per-currency balances, StatusStamp, format.ts,
  types.ts, lowercase status buttons, Jest tests, eslint config).
- Frontend: `/transactions` Classic Exchanges tab was the only caller that sent `?status=` and relied on
  server-side filtering. It now calls `useExchangeRequests({ page })` and filters the fetched page
  client-side (case-insensitive). The dashboard already counted statuses client-side and was unaffected.
  **Pagination limitation:** only rows on the current page (default 15) are filtered. A filtered page can
  look short or empty while other pages contain matches, and "Page X of Y · N total" reflects the
  unfiltered list. This goes away if the server-side filter is reinstated.
- `tests/Feature/ExchangeRequestIndexTest.php` now characterizes post-revert behavior: auth required,
  own rows only with lowercase status, guest-linked rows (guest_exchange_id set, user_id set as in the
  convert-to-account path) returned to their owner without a `guest_exchange` key, null-user guest rows
  never returned, and `?status=` values (pending, Pending, bogus, empty, junk) ignored with HTTP 200.
- New `tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php`: the contract the filter must meet
  once reinstated (case-insensitive allow-list pending/approved/completed/rejected, unknown values ignored,
  guest-linked rows filterable, never other users' or null-user rows, no guest PII leaked). It is skipped
  in `setUp()` with a reason that references the owner's pending Guest Exchange verification. Remove the
  skip line to activate.
- GuestExchange fixtures fill NOT NULL legacy `guest_exchanges` columns (national_id_number,
  id_document_path, ...) only to satisfy the schema. They assert nothing about guest registration, KYC or
  documents and add no steps to guest flows, per docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md.

## Contract verification (temporary, not committed)
I copied the contract class with the skip removed to a temp test file and ran it twice:
- With the reverted controller: 2 failed, 2 passed. The allow-list and guest-filterable tests fail, as expected.
- With the 354b8da controller temporarily checked out: 4 passed (31 assertions).
Afterwards the controller was restored to the reverted state and the temp file deleted.

## Test results (executed in this run, sequentially, in payment-exchange-app)
| Suite | Result |
|---|---|
| GuestLiveOrderTest | 19 passed (128 assertions) |
| Ledger/GuestRegressionTest | 4 passed (18 assertions) |
| QuoteOrderFlowTest | 24 passed (91 assertions) |
| ExchangeRequestIndexTest | 5 passed (20 assertions) |
| ExchangeRequestStatusFilterGuestLinkedTest | 4 skipped (as intended) |
| Jest (frontend) | 12 suites, 116 tests passed |
| tsc --noEmit | exit 0 |
| eslint transactions/page.tsx | exit 0 |
| pint --test (new file only) | pass, after pint fixed 1 class_attributes style issue |

PHPStan is not configured in this project. The full suite was not re-run in this step (baseline 1157 passed, 1 skipped).

Note: one earlier attempt to run the contract hit `relation "migrations" does not exist` and duplicate
`users` type errors. The shared test DB was being migrated by another process at the time. No test
process of mine was running, and the rerun was clean.

## Open owner items
- Whether and when to reinstate the `?status=` filter. REQUIRES EXPLICIT WRITTEN OWNER APPROVAL.
  Reinstating it means re-applying the 4 lines from 354b8da and removing the skip in the contract test.
