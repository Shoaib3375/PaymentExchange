# FE-M00.1 hotfixes H1-H9: request-row locking, outbox relay hardening, activity-log allow-lists

The working tree fixes H1, H3, H4, H5, H7 (deposit and withdraw) and H9 in code, partly fixes H2 and H8, and leaves H6 to the owner. The report marks H2, H8 and H6 as partial or not performed, and the diff agrees. No migration, config or route file changed, nothing is staged or committed, and no Guest Exchange path appears in the diff. 44 new hotfix tests pass in the recorded JUnit run (`m001-verify.xml`: 44 Hotfix cases, 0 failing).

Watch for: H9 two-process exclusion (AT-H9-01) is asserted only as the presence of `for update skip locked` in the SQL, not as a real two-connection race (confirmed, documented by the coder). H8 stops new PII writes but existing `attribute_changes` rows still hold credentials until the Q13 scrub is approved (confirmed, documented). The recorded run shows 48 failures against a baseline of 47; the extra one is a Mailtrap quota error on registration (likely environmental, recorded by the coder).

**Verdict**: APPROVED

## High-level view

Request-row concurrency (H7) is fixed the same way in every deposit and withdraw admin action. Each action locks the request row inside a transaction, copies the locked state into the route-bound model and re-checks status there. Withdraw bulk items run in per-item savepoints so one failing item cannot abort the PostgreSQL transaction. The exchange request path is deliberately untouched because it is Guest Exchange territory, and the report says so.

The outbox relay (H9) now holds its row lock across select, publish and mark, and selects with `SKIP LOCKED`. Success no longer consumes an attempt. A failed batch falls back to row-by-row publishing. Rows at the attempt cap raise one deduplicated critical alert. Delivery stays at-least-once, and the RabbitMQ envelope and `message_id` are unchanged.

Activity-log PII (H8) is handled by model allow-lists for User, WithdrawRequest and DepositRequest plus read-time masking on the admin endpoint. The smaller fixes are H1 (integer zeros preserved in `normalize`), H2 (random drift removed, previous rate kept), H3 (`ltrim` charset bug replaced by an exact prefix strip), H4 (409 when any referencing record exists) and H5 (unsigned webhooks only when APP_ENV is exactly local or testing).

<details>
<summary>Issues (5)</summary>

1. **AT-H9-01 is a SQL-string check** (confirmed, non-blocking) — `test_h9_selection_uses_skip_locked` does not prove two relays never publish one row. Add the two-connection PostgreSQL test with the FE-QA harness.
2. **H9 lock held across broker I/O** (likely, non-blocking) — the transaction stays open for up to 100 rows with 30 s ack waits. Watch connection and lock duration in production, and consider a smaller batch if it becomes an issue.
3. **Dead-row alert dedup relies on the cache store** (possible, non-blocking) — `Cache::add` dedupes only with a shared store such as Redis. Verify the production cache driver (NEEDS_VERIFICATION); with a per-process store the alert repeats.
4. **Existing activity-log rows still hold credentials** (confirmed, owner decision) — run the Q13 scrub after approval and the AT-H8-04 count. Stored `two_factor_secret` is also plain text in `users` (NEEDS_VERIFICATION, flagged by the coder).
5. **Environmental extra failure in the full run** (likely, non-blocking) — `ReferralSystemTest` referral-code registration failed on an SMTP 535 quota. Re-run once the quota resets or mail is faked. This is not a hotfix regression.

</details>

<details>
<summary>Details</summary>

## Request-row locking (H7) and the unlocked exchange path

Before the change every action checked `status` on the route-bound model outside the transaction, so two stale instances could both pass the check and both debit or credit. The fix locks the request row first and the wallet second, which gives a consistent lock order. `lockAndRefresh` uses `setRawAttributes` so the existing model instance sees the locked state. Tests cover the real invariant: two stale instances approving one pending withdrawal debit once, a double deposit confirm credits once, and approve followed by a stale reject refunds exactly once. A further test checks that the request row is locked before the status check.

Withdraw `bulkAction` wraps each item in a nested transaction (a savepoint on PostgreSQL), and `return` replaces `continue` inside the closure. `AT-H7-04` asserts that a failing item and an insufficient-balance item stay pending while the good item is approved. Deposit `bulkAction` skips rows that are no longer pending.

`ExchangeService` and `Admin/ExchangeRequestController` share the same race but also serve Guest Exchange approvals. They are not changed and the report marks this as requiring explicit owner authorization (GX-1). That matches the protected-module rule.

## Outbox relay retry, failure and duplicate publish (H9)

The transaction spans the select, the publish and the marks, so a second relay skips locked rows. A crash between broker ACK and commit still resends rows. The report states this and says consumers must dedupe on `event_id`. The same applies to the per-row fallback after a partly accepted batch. Tests cover success (no attempt consumed), failure (attempt incremented, `last_error` set), mixed ACK/NACK, a second run not republishing, broker-down consuming no attempt, and the capped-row alert (one alert, row stays queryable). The alert context carries ids and counters, not the payload. The concern is limited to AT-H9-01 as noted above.

## Activity-log redaction (H8)

The allow-lists remove password, contact data, addresses, details and admin free text from newly written log rows. The report notes that spatie 5.1.0 stores model-event data in `attribute_changes`, and the admin endpoint returns only `properties`. The report therefore says endpoint exposure of model-event credentials was not reproduced. That is an honest finding. The read-time masking is covered by AT-H8-03 with credential keys, nested keys, an EVM address and a Tron address, and it keeps `ip` and `amount`. Test fixtures use obviously fake passwords and well-formed sample addresses, not real secrets.

## Smaller fixes

H1 strips trailing zeros only when a decimal point is present, and `bccomp`/string math stays in use with no float money introduced in the diff. The only `(float)` casts are in a test assertion that formats a rate for comparison. H3 replaces `ltrim($candidate, 'sha256=')`, which strips characters from a set and could damage valid signatures, with an exact prefix check. H4 queries 15 referencing table/column pairs, including `guest_exchanges`, with read-only `exists()` calls. The query only reads and does not modify the Guest Exchange module, and the unreferenced-delete test runs every query against the test schema. H5 gates both the Tatum controller and the provider middleware sandbox bypass on `local` or `testing`.

## Scope, migrations and report accuracy

`git status` shows 12 modified app files, plus untracked `.agents/tasks/fintech-m00/`, `docs/fintech/` and `tests/Feature/Hotfix/`. Nothing is staged. HEAD is the merge commit of main. No migration exists in the diff, so additive/`down()`/backfill rules are not applicable, and the report says so. The `agio-investigation/PaymentExchange.code-workspace` change is an IDE sandbox setting modified at 03:45, about eight minutes after the first task file was written. Earlier reviews (review.md, review2.md) already identified it as not from this work, and it carries no hotfix content. It should not be staged with this work. The report's counts match the verification file. No FE-M01 work is present.

</details>

<details>
<summary>File map</summary>

Application: `PublishOutboxEvents` (H9), `ActivityLogController` (H8 masking), `CurrencyController` (H4), `DepositRequestController` and `WithdrawRequestController` (H7), `TatumWebhookController` and `VerifyProviderWebhook` (H3, H5), `DepositRequest`, `User` and `WithdrawRequest` (H8 allow-lists), `ExchangeRateService` (H2), `WalletLedgerService` (H1). Tests: `tests/Feature/Hotfix/HotfixGroup{A,B,C}Test.php`. Docs: `docs/fintech/` and the milestone report. Full diff: `git -C e:\laravel\payments\PaymentExchange diff`.

</details>
