# ExchangeRequestIndexTest flake capture

Command: `scripts/capture-test-output.ps1 -TestPath tests/Feature/ExchangeRequestIndexTest.php -Runs 10`
Run in container `payment-exchange-app`, sequentially, nothing else running, after the item 2 and item 4 test runs.
Each run-NN.txt holds the complete output and ends with an `EXIT_CODE:` line.

| File | Exit code | Result | Counts |
|---|---|---|---|
| run-01.txt | 0 | PASS | 5 passed (20 assertions) |
| run-02.txt | 0 | PASS | 5 passed (20 assertions) |
| run-03.txt | 0 | PASS | 5 passed (20 assertions) |
| run-04.txt | 0 | PASS | 5 passed (20 assertions) |
| run-05.txt | 0 | PASS | 5 passed (20 assertions) |
| run-06.txt | 0 | PASS | 5 passed (20 assertions) |
| run-07.txt | 0 | PASS | 5 passed (20 assertions) |
| run-08.txt | 0 | PASS | 5 passed (20 assertions) |
| run-09.txt | 0 | PASS | 5 passed (20 assertions) |
| run-10.txt | 0 | PASS | 5 passed (20 assertions) |

Result: 10 of 10 runs passed. The earlier failure did not reproduce, so no test or production change was made.
Likely cause of the earlier failure (not proven): shared test-DB state left by concurrency suites that commit real rows
run just before, which is why this capture should be repeated right after a concurrency run if it fails again.
Use the script to capture complete output on a future failure.
