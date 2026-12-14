$d = "e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/phase2-runs"
function T($n, $args2) {
    "=== $n :: php artisan test $($args2 -join ' ')" | Set-Content "$d/$n.txt" -Encoding utf8
    docker exec payment-exchange-app php artisan test @args2 2>&1 | Out-String | Add-Content "$d/$n.txt" -Encoding utf8
}
# strictly sequential (shared test DB)
docker exec payment-exchange-app php artisan test --group=withdrawal-holds --list-tests 2>&1 | Out-String | Set-Content "$d/list-group-withdrawal-holds.txt" -Encoding utf8
T "01-group-withdrawal-holds" @("--group=withdrawal-holds")
T "02-governance" @("tests/Feature/Governance")
T "03-hotfix" @("tests/Feature/Hotfix")
T "04-holds-fintech" @("tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php", "tests/Feature/Fintech/HoldExpiryCommandTest.php", "tests/Feature/Fintech/HoldAuditEventTest.php", "tests/Feature/Fintech/HoldOutboxAtomicityTest.php", "tests/Feature/Fintech/HoldConcurrencyTest.php", "tests/Feature/Fintech/PropertyBasedHoldTest.php", "tests/Feature/Admin/WalletHoldsTest.php", "tests/Unit/Fintech/HoldServiceReserveTest.php", "tests/Unit/Fintech/HoldServiceTransitionsTest.php")
T "05-concurrency-new-harness" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php")
T "06-concurrency-crash" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php")
T "07-concurrency-existing-withdrawal" @("tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php")
T "08-concurrency-existing-bulk" @("tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php")
T "09-concurrency-existing-ledger" @("tests/Feature/Ledger/Concurrency/ConcurrencyTest.php")
foreach ($g in "guest-exchange-regression", "guest-reconciliation", "guest-manual-review-ops") { T "10-group-$g" @("--group=$g") }
T "11-guest-guards" @("tests/Feature/GuestExchange", "tests/Unit/Architecture")
"DONE" | Set-Content "$d/ALLDONE.txt"
