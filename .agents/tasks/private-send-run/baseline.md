# Guest regression baseline (flag off, base commit)

- Commit: b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5 (matches base-sha.txt). Worktree clean apart from untracked `phpunit.private-send.xml`.
- DB: scratch `agio_private_send_scratch` (127.0.0.1:5436) via `phpunit.private-send.xml`. The shared `paymentexchange_test` was not used.
- Env: `AGIO_PRIVATE_SEND_ENABLED=false`. Mode left at default (mock). The provider does not exist at base, so the flag has no effect here.
- Raw log: `baseline-raw.txt` (same directory).

## Commands (cwd = worktree)

```
$env:AGIO_PRIVATE_SEND_ENABLED='false'
php vendor/bin/phpunit -c phpunit.private-send.xml --group guest-exchange-regression
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/GuestLiveOrderTest.php
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/Ledger/GuestRegressionTest.php
php vendor/bin/phpunit -c phpunit.private-send.xml tests/Feature/Phase2b2/GuestHoldIsolationTest.php
```

Proposal 11.3 also names GuestGovernanceIsolationTest and GuestWalletHardeningIsolationTest. Both carry the `guest-exchange-regression` group, so the group run covers them.

## Results

| Run | Tests | Assertions | Result | Notices | Skipped | Failures/Errors |
|---|---|---|---|---|---|---|
| group `guest-exchange-regression` (15 files) | 97 | 810 | OK | 53 | 1 | 0 |
| GuestLiveOrderTest | 19 | 128 | OK | 18 | 0 | 0 |
| Ledger/GuestRegressionTest | 4 | 18 | OK | 0 | 0 | 0 |
| Phase2b2/GuestHoldIsolationTest | 4 | 28 | OK | 0 | 0 | 0 |

Total: 124 tests, 984 assertions, 0 failures, 0 errors, 1 skipped.

Pre-existing failures: none.

Notices are PHPUnit notices only (not failures). The skipped test is in the group run. Its name is not in the compact output, because PHPUnit prints names only with `--display-skipped`. Re-run with that flag if you need it.

## Not run / caveats

- The flag-true (mode `mock`) pass is not part of this baseline. It applies only after the provider exists, so it belongs to the post-change comparison.
- An earlier attempt hit a Postgres deadlock (`currencies_code_unique`, 97 tests, 1 error). It came from two of my own overlapping runs against the same scratch DB, caused by a shell quirk. It was not a test failure. After confirming no stray php processes, I re-ran everything serially. The clean results above come from that serial run. Do not run these suites concurrently against the scratch DB.

## Skipped test name (step 0 re-run with --display-skipped)

Tests\Feature\GuestExchange\GuestNoRegistrationNoKycTest::test_legacy_guest_exchange_works_without_identity_document (SUPERSEDED by owner retirement decision, per its skip message). Re-run: 97 tests, 810 assertions, 53 notices, 1 skipped, OK.
