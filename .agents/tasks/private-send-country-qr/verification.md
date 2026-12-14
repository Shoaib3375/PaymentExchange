# Verification: Private Send country names + deposit QR (iteration 1)

Worktree `e:\laravel\payments\PaymentExchange\.worktrees\private-send-country-qr`, branch `feature/private-send-country-qr`.
Commits: `36dbd82 feat(private-send): accept country names and alpha-3 for user jurisdiction`, `936749f feat(private-send): show a QR code of the deposit address`. Not merged, not pushed.

## Test database
- `phpunit.private-send.xml` was copied from `.worktrees\private-send`. It is untracked and was never committed.
- The first full run used `agio_private_send_scratch` and failed with 133 errors. Another `phpunit -c phpunit.private-send.xml` process (PID 15236, not started by this step) was running against that DB at the same time. Re-running the group alone passed.
- To avoid that collision, I created a dedicated scratch DB `agio_ps_country_qr_scratch` (`CREATE DATABASE` in `payment-exchange-db-primary`) and pointed the local xml at it. Before migrating, `php artisan tinker --env=testing` printed `agio_ps_country_qr_scratch`. Then `php artisan migrate --force --env=testing` ran with DB_* env overrides, giving 121 migrations. I did not run `migrate:fresh`. The `paymentexchange` DB was never touched.
- I did not use `php artisan test`, because it reads `.env.testing` (see the plan). I ran plain `php vendor/bin/phpunit -c phpunit.private-send.xml` instead.

## Commands and results
| # | Command (cwd worktree) | Result |
|---|---|---|
| 1 | baseline `phpunit -c phpunit.private-send.xml --group private-send` | PASS 276 tests, 2769 assertions |
| 2 | baseline isolation `tests/Unit/Architecture/PrivateSendIsolationTest.php` | PASS 3 tests |
| 3 | baseline `--group guest-exchange-regression` | PASS 97 tests, 810 assertions, 1 skipped |
| 4 | `php -l app/Domain/PrivateSend/CountryCodeNormalizer.php` | PASS |
| 5 | `phpunit tests/Unit/PrivateSend/CountryCodeNormalizerTest.php` | PASS 60 tests, 808 assertions |
| 6 | `phpunit tests/Feature/PrivateSend/JurisdictionPolicyTest.php` | PASS 12 tests |
| 7 | `phpunit tests/Feature/PrivateSend/CountryNameJurisdictionTest.php` | PASS 8 tests |
| 8 | `pint` / `pint --test app/Domain/PrivateSend tests/Unit/PrivateSend tests/Feature/PrivateSend` | PASS 109 files |
| 9 | full backend script, run 1 (shared scratch DB, concurrent foreign run) | FAIL: environmental (133 errors in private-send, 4 in guest group). Discarded |
| 10 | `--group private-send` alone, run again | PASS 345 tests, 3617 assertions |
| 11 | full backend script on `agio_ps_country_qr_scratch`: private-send group | PASS 345 tests, 3617 assertions (276 + 69 new) |
| 12 | isolation test | PASS 3 tests, 93 assertions |
| 13 | guest-exchange-regression, flag off | PASS 97 / 810 / 1 skipped (= baseline) |
| 14 | GuestLiveOrderTest, Ledger/GuestRegressionTest, Phase2b2/GuestHoldIsolationTest, GuestExchange/GuestGovernanceIsolationTest, GuestExchange/GuestWalletHardeningIsolationTest, flag off | PASS 19, 4, 4, 4, 4 tests |
| 15 | same group + 5 classes with `AGIO_PRIVATE_SEND_ENABLED=true`, `AGIO_PRIVATE_SEND_MODE=mock` (removed afterwards) | PASS 97 / 810 / 1 skipped; 19, 4, 4, 4, 4 |
| 16 | `npm install qrcode.react@^4.2.0` (npm 10.9.3) | PASS. lockfileVersion stays 3. The lock diff adds only qrcode.react 4.2.0 (ISC) |
| 17 | `npm ls qrcode.react` | 4.2.0 |
| 18 | `npx jest __tests__/privateSend` | PASS 18 suites, 183 tests |
| 19 | `npm test` | PASS 31 suites, 306 tests |
| 20 | `npx eslint components/private-send lib/privateSend __tests__/privateSend` | PASS (exit 0) |
| 21 | `npx tsc --noEmit -p .` | PASS (exit 0) |
| 22 | `npx next lint` (repo-wide) | 15 errors, all pre-existing in admin/app/marketing/shared files. None in Private Send files. Not above the baseline of 15 |
| 23 | `npx next build --no-lint` | PASS (exit 0) |
| 24 | `next dev -p 3417` with `NEXT_PUBLIC_API_BASE_URL=http://localhost:3417/api/v1`, then `node qr-shots.mjs` (in `%TEMP%\ps-ui-shots`, Playwright routes mocking the API, Chrome) | PASS 28/28 checks (see `qr-shots-checks.txt`): QR visible, aria-label set, the QR in the screenshot decodes (jsqr) to the pay-in address and not to the recipient, memo warning shown, copy buttons kept, no QR for an empty address, no horizontal scroll on mobile, no console errors |
| 25 | dev server stopped by PID (11028 plus child node 4736); `Get-NetTCPConnection -LocalPort 3417` | empty. Ports 3000/8000 and the docker containers were not touched |
| 26 | `git diff --name-only origin/main...HEAD` | only the 11 expected files. No protected path |
| 27 | final `--group private-send` and `npm test` | PASS 345 tests; PASS 306 tests |

## Screenshots (in this folder)
`qr-deposit-desktop.png`, `qr-deposit-mobile.png`, `qr-deposit-memo-desktop.png`, `qr-deposit-memo-mobile.png`.
