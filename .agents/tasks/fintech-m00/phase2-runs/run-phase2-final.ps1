$d = "e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/phase2-runs"
function T($n, $args2) {
    "=== $n :: php artisan test $($args2 -join ' ')" | Set-Content "$d/$n.txt" -Encoding utf8
    docker exec payment-exchange-app php artisan test @args2 2>&1 | Out-String | Add-Content "$d/$n.txt" -Encoding utf8
}
# Re-run after the worker fix (strictly sequential), then the full default suite once.
T "05b-concurrency-new-rerun" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php")
T "07b-concurrency-existing-withdrawal-rerun" @("tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php")
T "08b-concurrency-existing-bulk-rerun" @("tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php")
T "12-full-suite" @()
"DONE" | Set-Content "$d/FINALDONE.txt"
