$d = "e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/phase2-runs/final"
New-Item -ItemType Directory -Force $d | Out-Null
function T($n, $a) {
    "=== $n :: php artisan test $($a -join ' ')" | Set-Content "$d/$n.txt" -Encoding utf8
    docker exec payment-exchange-app php artisan test @a 2>&1 | Out-String | Add-Content "$d/$n.txt" -Encoding utf8
}
T "01-group-withdrawal-holds" @("--group=withdrawal-holds")
T "02-governance-hotfix" @("tests/Feature/Governance","tests/Feature/Hotfix")
T "03-holds-fintech" @("tests/Feature/Fintech","tests/Unit/Fintech")
T "04-conc-new" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php")
T "05-conc-crash" @("tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php")
T "06-conc-existing-wd" @("tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php")
T "07-conc-existing-bulk" @("tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php")
T "08-conc-ledger" @("tests/Feature/Ledger/Concurrency/ConcurrencyTest.php")
T "09-guest-regression" @("--group=guest-exchange-regression")
T "10-guest-recon" @("--group=guest-reconciliation")
T "11-guest-manual" @("--group=guest-manual-review-ops")
T "12-guards" @("tests/Feature/GuestExchange","tests/Unit/Architecture")
T "13-recon-monitoring" @("tests/Feature/Reconciliation","tests/Feature/Monitoring","tests/Feature/Compliance")
T "14-full" @()
"DONE" | Set-Content "$d/DONE.txt"
