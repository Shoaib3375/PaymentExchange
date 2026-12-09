$d="e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/signoff-c-runs"
function T($n,$a){ docker exec payment-exchange-app php artisan test @a 2>&1 | Out-String | Set-Content "$d/$n.txt" -Encoding utf8 }
T "group-guest-legacy-sunset-after-pint" @("--group=guest-legacy-sunset")
T "monitoring" @("--filter=Monitoring")
T "reconciliation" @("tests/Feature/Fintech/Reconciliation")
T "governance" @("tests/Feature/Governance")
T "full" @()
"DONE" | Set-Content "$d/ALLDONE.txt"
