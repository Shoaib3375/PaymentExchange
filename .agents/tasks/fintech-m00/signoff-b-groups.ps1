Set-Location e:/laravel/payments/PaymentExchange
$groups = @('bulk-approval','m06','webhooks','audit-m03','ledger-concurrency','concurrency','lock_serialization','regression','guest-exchange-regression','guest-reconciliation','monitoring','AT-M01-01','AT-M01-02','AT-M01-03','AT-M01-04','AT-M01-05','AT-M01-06','AT-M01-07','AT-M01-08','AT-M01-09','INV-ASSET-1','INV-ASSET-2','INV-ASSET-3')
$out = @()
foreach ($g in $groups) {
    $o = (docker exec payment-exchange-app php vendor/bin/phpunit --group=$g --list-tests 2>&1) -join "`n"
    $n = ([regex]::Matches($o, '(?m)^ - ')).Count
    $out += "$g = $n"
}
$out | Set-Content e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/signoff-b-group-counts.txt
