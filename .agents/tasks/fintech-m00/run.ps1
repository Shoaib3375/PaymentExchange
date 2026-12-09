$d="e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/signoff-c-runs"
function T($n,$args2){ docker exec payment-exchange-app php artisan test @args2 2>&1 | Out-String | Set-Content "$d/$n.txt" -Encoding utf8 }
foreach($g in "guest-legacy-sunset","guest-documents-governance","compliance-integrations","screening-gate"){ docker exec payment-exchange-app php artisan test "--group=$g" --list-tests 2>&1 | Out-String | Set-Content "$d/list-$g.txt" -Encoding utf8 }
foreach($g in "guest-legacy-sunset","guest-documents-governance","compliance-integrations","screening-gate","guest-exchange-regression","guest-reconciliation","guest-manual-review-ops"){ T "group-$g" @("--group=$g") }
T "legacy-deprecation" @("--filter=GuestLegacyExchangeDeprecation")
T "guards" @("tests/Feature/GuestExchange")
T "monitoring" @("--filter=Monitoring")
T "reconciliation" @("tests/Feature/Fintech/Reconciliation")
T "governance" @("tests/Feature/Governance")
T "full" @()
"DONE" | Set-Content "$d/ALLDONE.txt"
