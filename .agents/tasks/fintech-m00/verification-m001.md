# FE-M00.1 integration verification (iteration 1)

`review-m001.json` did not exist, so this is iteration 1. No application code, test, migration or config was changed in this step. Only this file and the report (section 7 note) were edited. Nothing staged or committed.

## Commands and results

1. `docker exec payment-exchange-app php artisan test --compact --log-junit=/tmp/m001-verify.xml` (DB `paymentexchange_test`, forced by phpunit.xml). Result: **396 tests, 348 passed, 48 failed**, 2286 assertions, 402 s. JUnit copy: `m001-verify.xml`.
2. Name comparison of failing ids against `m001-failed-names.txt` (baseline 47): 47 identical, **1 new**: `Tests\Feature\ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer`.
3. `docker exec payment-exchange-app php artisan test --filter=ReferralSystemTest`: the same test and its baseline sibling `..._with_username_sets_referrer` both fail with HTTP 500 on `POST api/v1/auth/register`. The log shows the SMTP transport rejecting login with 535 "email limit is reached" (Mailtrap quota). The other 4 tests in the class pass.

## Comparison to baseline

| | Baseline | Previous final run | This run |
|---|---|---|---|
| Tests | 352 | 396 | 396 |
| Passed | 305 | 349 | 348 |
| Failed | 47 | 47 | 48 |

- New failure (1): ReferralSystemTest referral-code registration. Cause is the external mail quota on the register path (no hotfix touches registration, mail or referrals; `git status` shows none of those files changed). Classified as environmental/flaky, not a regression. It passed in the earlier run, so it would recover when the quota resets or mail is faked. Fixing it means changing a test or mail config outside H1-H9 scope, so it was not done.
- All 44 new hotfix tests (`tests/Feature/Hotfix/` A 12, B 15, C 17) pass.
- Pre-existing failures unchanged: provider unit tests (ChangeNow/Changelly), OrderServiceTest, ReconcileWalletBalances, ReferralSystemTest (username), SwapFailure/Lifecycle/Minimal, WebhookTest duplicate (25P02).

## Seam checks

- A/B share no file. B and C both touch no common file. H3 and H5 share `VerifyProviderWebhook.php` inside group B (covered by HotfixGroupBTest).
- H1 (`WalletLedgerService::normalize`) is used by the H7 deposit/withdraw paths; HotfixGroupCTest debit/credit/refund assertions pass on top of it.
- H8 allow-lists on `WithdrawRequest`/`DepositRequest` do not affect H7 locking (`lockAndRefresh` reads and refreshes the model; tests green).
- Roadmap status notes for A, B, C present under FE-M00.1.
- Guest Exchange: `git status` lists no guest file, `ExchangeService.php` or `Admin/ExchangeRequestController.php`. `GuestLiveOrderTest` passes in the full run. H7 on the exchange path: REQUIRES EXPLICIT OWNER AUTHORIZATION (not done).
- No migrations, no config/routes change, no float money introduced in the diff areas (not separately scanned beyond the group notes: NEEDS_VERIFICATION by reviewer).

## Hotfix coverage and status

| Hotfix | Status | Tests |
|---|---|---|
| H1 | FIXED | HotfixGroupATest (AT-H1-01, 02) |
| H2 | PARTIALLY FIXED (Q21 open) | AT-H2-01; AT-H2-02 not implemented |
| H3 | FIXED | HotfixGroupBTest AT-H3-01 |
| H4 | FIXED | HotfixGroupATest AT-H4-01, 02 |
| H5 | FIXED | HotfixGroupBTest AT-H5-01 |
| H6 | NOT PERFORMED (owner action) | n/a |
| H7 | FIXED for deposit/withdraw; exchange path REQUIRES EXPLICIT OWNER AUTHORIZATION | HotfixGroupCTest AT-H7-01..04 |
| H8 | PARTIALLY FIXED (Q13 open) | AT-H8-01..03; AT-H8-04 owner-run |
| H9 | FIXED (at-least-once) | AT-H9-02..04; two-process AT-H9-01 needs FE-QA harness |

No problem needing a code fix was found. The report's headline table (47 failed) describes the earlier run; section 7 now records this run.
