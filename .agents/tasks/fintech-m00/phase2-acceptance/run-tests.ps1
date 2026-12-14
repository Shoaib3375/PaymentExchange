# Sequential acceptance test runs. Nothing else may use the shared test DB while this runs.
$d = "e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/phase2-acceptance"
function T($n, $a) {
    "=== $n :: php artisan test $($a -join ' ')  (started $(Get-Date -Format s))" | Set-Content "$d/$n.txt" -Encoding utf8
    docker exec payment-exchange-app php artisan test @a 2>&1 | Out-String | Add-Content "$d/$n.txt" -Encoding utf8
    "exit=$LASTEXITCODE (finished $(Get-Date -Format s))" | Add-Content "$d/$n.txt" -Encoding utf8
}
T "test-01-group-withdrawal-holds" @("--group=withdrawal-holds")
T "test-02-conc-holds" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php")
T "test-03-conc-crash" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php")
T "test-04-conc-dir" @("tests/Feature/Ledger/Concurrency")
T "test-05-guest-regression" @("--group=guest-exchange-regression")
T "test-06-guest-recon" @("--group=guest-reconciliation")
T "test-07-guest-manual-ops" @("--group=guest-manual-review-ops")
T "test-08-guards" @("tests/Feature/GuestExchange", "tests/Unit/Architecture")
T "test-09-full-suite" @()
"DONE $(Get-Date -Format s)" | Set-Content "$d/test-DONE.txt"
