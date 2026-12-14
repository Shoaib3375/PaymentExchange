# Guest regression after the change (worktree feature/private-send) vs baseline

- DB: scratch `agio_private_send_scratch` (127.0.0.1:5436) through `phpunit.private-send.xml`. Suites run serially.
- Raw logs: `regression-after-flag-false-raw.txt`, `regression-after-flag-true-raw.txt` (this directory).
- Flag-true proof: with `AGIO_PRIVATE_SEND_ENABLED=true` in the process, `RoutesFlagTest::test_flag_off_has_no_routes` fails (routes exist), so the flag-true pass really booted the provider.

Commands (cwd = worktree):

```
$env:AGIO_PRIVATE_SEND_ENABLED='false'            # run A
$env:AGIO_PRIVATE_SEND_ENABLED='true'; $env:AGIO_PRIVATE_SEND_MODE='mock'   # run B
php vendor/bin/phpunit -c phpunit.private-send.xml --group guest-exchange-regression
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/GuestLiveOrderTest.php
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/Ledger/GuestRegressionTest.php
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/Phase2b2/GuestHoldIsolationTest.php
```

| Suite | Baseline (b2c2dd6) | A: flag false | B: flag true, mode mock |
|---|---|---|---|
| group `guest-exchange-regression` | 97 tests, 810 assertions, 53 notices, 1 skipped, OK | 97 / 810 / 53 / 1, OK | 97 / 810 / 53 / 1, OK |
| `GuestLiveOrderTest` | 19 / 128, 18 notices, OK | 19 / 128, 18 notices, OK | 19 / 128, 18 notices, OK |
| `Ledger/GuestRegressionTest` | 4 / 18, OK | 4 / 18, OK | 4 / 18, OK |
| `Phase2b2/GuestHoldIsolationTest` | 4 / 28, OK | 4 / 28, OK | 4 / 28, OK |

Result: identical to the baseline in both runs. Failures/errors: 0. The one skipped test is the same pre-existing one
(`GuestNoRegistrationNoKycTest::test_legacy_guest_exchange_works_without_identity_document`, superseded by owner decision).
