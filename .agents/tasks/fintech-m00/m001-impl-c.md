# FE-M00.1 group C implementation notes (H7, H8, H9)

Group C per baseline section 5. Groups A (H1, H2, H4) and B (H3, H5, H6) were done earlier and are not touched. Nothing staged or committed. No migration. No Guest Exchange file touched (`ExchangeService.php`, `Admin/ExchangeRequestController.php` and all guest files unchanged).

## Status

| Hotfix | Status |
|---|---|
| H7 | FIXED for deposit and withdraw admin controllers. Exchange path (GX-1): REQUIRES EXPLICIT OWNER AUTHORIZATION, not changed. True two-connection race not exercised (see Tests). |
| H8 | PARTIALLY FIXED. Allow-lists on `User`, `WithdrawRequest`, `DepositRequest`; read-time masking in `ActivityLogController`. Scrub of existing rows NOT done (Q13). |
| H9 | FIXED (lock held across publish, SKIP LOCKED, success no longer consumes an attempt, per-row fallback, one alert per capped row). Duplicates after a crash between ACK and commit remain possible (at-least-once). |

## Defect confirmation (baseline evidence)

- H7: baseline section 3 H7 reproduced a double debit (wallet 800, two `wallet_transactions`) with two stale instances. After the fix the same shape (AT-H7-01) debits once.
- H8: baseline section 3 H8: model-event values are stored in `attribute_changes` (spatie 5.1.0), not `properties`; endpoint exposure of those was NOT reproduced (the endpoint returns `properties` only). Roadmap AT-H8-03 and the owner SQL query target `properties`, which is the wrong column for model events; see "Roadmap corrections".
- H9: baseline H9 (code reading): lock released at commit before publish, success consumed an attempt, a batch failure failed all rows, capped rows silently skipped.

## Files changed

- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`: private `lockAndRefresh()`; `approve`, `markProcessing`, `complete`, `reject` open the transaction first, lock the request row (`FOR UPDATE`), refresh the bound instance from the locked row, then re-check status (same messages, same 422). `bulkAction`: each item runs in a nested `DB::transaction` (savepoint), locks and re-checks; a non-pending item is reported in `errors` ("No longer pending"); failures are reported as before and do not abort the outer PostgreSQL transaction. Lock order: request row, then wallet row.
- `app/Http/Controllers/Api/Admin/DepositRequestController.php`: same `lockAndRefresh()`; `confirm` and `reject` check inside the transaction (reject now runs in one); `bulkAction` locks each deposit and skips ones no longer pending (no new response key; the response had no `errors` before).
- `app/Models/User.php`: `logOnly([status, account_type, kyc_status, email_verified_at, phone_verified_at, two_factor_enabled_at, referred_by])` + `logOnlyDirty()`.
- `app/Models/WithdrawRequest.php`: allow-list (reference, user_id, currency_id, amount, fee_amount, net_amount, status, transaction_hash, approved_by/at, processed_by/at). Excludes `withdrawal_address`, `withdrawal_details`, `note`, `admin_notes`.
- `app/Models/DepositRequest.php`: allow-list (reference, user_id, currency_id, wallet_address_id, amount, transaction_hash, status, confirmed_by/at). Excludes `proof_document`, `note`, `admin_notes`.
- `app/Http/Controllers/Api/Admin/ActivityLogController.php`: recursive read-time masking of `properties` (keys matching password, secret, token, api_key, private_key, mnemonic, withdrawal_address, address; values shaped like EVM, Tron or Bitcoin addresses become `[REDACTED]`). Response shape unchanged.
- `app/Console/Commands/PublishOutboxEvents.php`: one transaction around select, publish and mark; `lock('FOR UPDATE SKIP LOCKED')`; success sets `published_at` only; failure increments `attempts` and sets `last_error`; batch failure retries rows one by one via `publish()`; broker-down returns 1 without consuming attempts (as before); rows with `attempts >= 5` raise one `OperatorAlert::critical('outbox.event_dead')` per row (cache dedup, 30 days, context: event_id, event_type, attempts only, no payload).
- New: `tests/Feature/Hotfix/HotfixGroupCTest.php` (17 tests, includes `FakeOutboxPublisher`, no socket).
- Docs: status note under roadmap FE-M00.1 (only doc edit). Evidence: `m001-c-failed-names.txt` (47 failures, identical to baseline).

Unchanged by design: `OutboxPublisherService.php` (event names, payload envelope, routing key, exchange topology), `routes/console.php` (overlap setting left), `WalletLedgerService`.

## Tests (local test DB `paymentexchange_test`, rolled back; RabbitMQ faked)

17 tests, 67+ assertions, all pass:
- AT-H7-01 double approve of stale instances: one debit, one transaction row. AT-H7-02 double deposit confirm: one credit. AT-H7-03 approve then two stale rejects: exactly one refund, second rejected with the same message. Extra: stale reject after deposit confirm refused; stale markProcessing after complete refused. AT-H7-04 bulk with a throwing item (no wallet), an insufficient-balance item and a good item: good applied, two errors reported, no 25P02. Lock check: SQL log shows `FOR UPDATE` on `withdraw_requests` before `wallets`.
- AT-H7-05: guest regression: `GuestLiveOrderTest` green; `git status` shows no guest file or `ExchangeService.php` / `Admin/ExchangeRequestController.php` change. (Hash comparison against the base commit not scripted: git shows them unmodified.)
- AT-H8-01 user create/update: no password (plain or hash), 2FA secret, phone, address, email or name in `attribute_changes`/`properties`; status change still logged. AT-H8-02 withdraw/deposit: no address, details, notes, proof path. AT-H8-03 endpoint masks credentials, nested keys and address-shaped values in a seeded legacy row; other fields, `description`, `causer`, `subject_type` unchanged. AT-H8-04 is the owner's read-only count (not run).
- AT-H9-02 success keeps `attempts=0`; failure gives 1 and `last_error`. AT-H9-04 mixed ACK/NACK: ACKed published, NACKed `attempts=1`. Duplicate-publish: second relay run publishes nothing. Broker down: return 1, no attempt consumed. Selection SQL has `for update skip locked`. AT-H9-03 capped row: one alert across two runs, row kept with `last_error`, no payload in alert context.

Test limits (stated, not hidden): the test DB wraps each test in one transaction on one connection, so real row-lock blocking and the two-process relay race (AT-H9-01 full form, AT-M04-11) are NOT exercised. They need the FE-QA harness. The tests prove: stale instances are refreshed from the locked row, the `FOR UPDATE` and `SKIP LOCKED` SQL is issued, lock order, and idempotent outcomes.

## Full suite vs baseline

| | Baseline | After group A+B+C |
|---|---|---|
| Tests | 352 | 396 (+44 new test cases: 12 group A, 15 group B counted by JUnit, 17 group C) |
| Passed | 305 | 349 |
| Failed | 47 | 47 |

The 47 failing test ids are identical to `m001-failed-names.txt` (compared by name: no difference). New failures: 0. Pre-existing failures are unchanged (ChangeNow/Changelly provider unit tests, OrderServiceTest, ReconcileWalletBalances, ReferralSystemTest, SwapFailure/Lifecycle/Minimal, WebhookTest duplicate).

## Behaviour changes a user will notice

- H7: a second concurrent approve, confirm, reject, complete or markProcessing gets the same 422 validation message instead of double-applying. Bulk withdraw reports "No longer pending" for items changed meanwhile. Deposit reject is now atomic with its status check.
- H8: new activity-log rows for users, withdrawals and deposits hold fewer fields (no name, email, phone, address, notes, addresses, details). Admin audit trail loses those field diffs. Existing rows unchanged on disk. The activity-log endpoint masks credential-like keys and address-shaped values in `properties`.
- H9: no duplicate relay publishing between two overlapping relays; attempts count failures only, so a row now gets 5 failed tries (before: successes also counted); on a batch failure the good rows now still publish. An alert fires once per row stuck at the cap; first run may alert for existing capped rows (owner pre-count: `SELECT count(*) FROM outbox_events WHERE published_at IS NULL AND attempts >= 5;`).

## Roadmap corrections still needed (documentation, not edited)

1. AT-H8-03 and the owner SQL target `properties`; model-event data is in `attribute_changes` (the endpoint does not expose it). Owner count query should use `attribute_changes::text`.
2. `User` allow-list drops `name` and `email` (roadmap said "email as a masked marker"; no marker implemented, decision for G3).

## Decisions and deviations

- G3 must approve the allow-lists above (roadmap H8 item 8). Kept `transaction_hash` and ids because they are not PII.
- Not done: Q13 scrub of `attribute_changes`/`properties` in existing rows; exposing `attribute_changes` in the endpoint (product decision); `users.two_factor_secret` has no `encrypted` cast (side finding, owner); `routes/console.php` overlap window (`withoutOverlapping(1)`) left because SKIP LOCKED now covers overlap; per-row publish only on batch failure (throughput unchanged on the happy path).
- The Python investigation consumer must dedupe on `event_id` (NEEDS_VERIFICATION); the relay is at-least-once, and the per-row fallback after a partial batch can re-send rows the broker already accepted (`message_id` = `event_id` is set).
- Other `OutboxEvent` consumers/commands: none found beyond this command (grep).

## Risks

- H7: lock held per request row; lock order request then wallet everywhere in these two controllers. Other code paths that lock wallet first and then a request row: none found in these controllers (`WalletFundingController`/`WalletWithdrawalController` user paths NEEDS_VERIFICATION for lock order). Exchange approvals stay exposed to the race (GX-1).
- H8: less audit detail. Old rows keep credentials until Q13.
- H9: DB transaction held open during network publish (up to the 30 s ack wait); a long broker stall holds row locks on up to 100 outbox rows and one DB connection. Throughput unchanged on success.

## Rollback

`git checkout -- app/Console/Commands/PublishOutboxEvents.php app/Http/Controllers/Api/Admin/ActivityLogController.php app/Http/Controllers/Api/Admin/DepositRequestController.php app/Http/Controllers/Api/Admin/WithdrawRequestController.php app/Models/User.php app/Models/WithdrawRequest.php app/Models/DepositRequest.php` and delete `tests/Feature/Hotfix/HotfixGroupCTest.php`. No schema or data change, so no data rollback. Cache keys `outbox_dead_row_alert:*` expire on their own.

## Approvals needed

Owner written approval per item (H7, H8, H9) and a reviewer other than the author. G3 approves the H8 allow-lists and the alert content for H9. Owner: Q13 (scrub), GX-1 (exchange path locking), and run AT-H8-04 / H9 pre-count queries. REQUIRES EXPLICIT OWNER AUTHORIZATION: H7 on `ExchangeService` and `Admin/ExchangeRequestController` (not done).
