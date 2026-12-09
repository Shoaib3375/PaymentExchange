$f = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/monitoring-verify-tests.txt'
Remove-Item $f -ErrorAction SilentlyContinue
$s = @(
    @('monitoring', 'tests/Feature/Monitoring'),
    @('group guest-exchange-regression', '--group=guest-exchange-regression'),
    @('group guest-reconciliation', '--group=guest-reconciliation'),
    @('Governance', 'tests/Feature/Governance'),
    @('Fintech (reconciliation)', 'tests/Feature/Fintech'),
    @('Investigation', 'tests/Feature/Investigation'),
    @('Architecture', 'tests/Unit/Architecture'),
    @('Unit suite', '--testsuite=Unit'),
    @('FULL backend suite', '')
)
foreach ($x in $s) {
    "===== $($x[0]) :: php artisan test $($x[1]) =====" | Out-File $f -Append -Encoding utf8
    if ($x[1] -eq '') { $o = docker exec payment-exchange-app php artisan test 2>&1 }
    else { $o = docker exec payment-exchange-app php artisan test $x[1] 2>&1 }
    $o = $o | ForEach-Object { "$_" } | Where-Object { $_ -notmatch '^\{"message"' -and $_ -notmatch 'pwsh.exe' }
    ($o | Select-Object -Last 25) | Out-File $f -Append -Encoding utf8
    '' | Out-File $f -Append -Encoding utf8
}
'ALLDONE' | Out-File $f -Append -Encoding utf8
