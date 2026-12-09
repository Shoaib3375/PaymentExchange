$d = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00'
$out = "$d/monitoring-test-results-final.txt"
Remove-Item $out -ErrorAction SilentlyContinue
$suites = @(
    @('monitoring (new, final run after last edit)', 'tests/Feature/Monitoring'),
    @('Outbox + OutboxEventTest', 'tests/Feature/Outbox'),
    @('OutboxEventTest', 'tests/Feature/OutboxEventTest.php'),
    @('Unit suite', '--testsuite=Unit')
)
foreach ($s in $suites) {
    Add-Content $out "===== $($s[0]) :: php artisan test $($s[1]) =====" -Encoding utf8
    $lines = docker exec payment-exchange-app php artisan test $s[1] 2>&1 | Where-Object { $_ -notmatch '^\{"message"' } | ForEach-Object { "$_" }
    Add-Content $out ($lines | Select-Object -Last 30) -Encoding utf8
    Add-Content $out '' -Encoding utf8
}
Add-Content $out 'DONE' -Encoding utf8
