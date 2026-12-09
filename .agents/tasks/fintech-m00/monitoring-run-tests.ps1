$d = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00'
$out = "$d/monitoring-test-results.txt"
Remove-Item $out -ErrorAction SilentlyContinue
$suites = @(
    @('monitoring (new)', 'tests/Feature/Monitoring'),
    @('guest guard: GuestWalletHardeningIsolationTest', 'tests/Feature/GuestExchange/GuestWalletHardeningIsolationTest.php'),
    @('guest guard: GuestFilesDoNotReferenceGovernanceTest', 'tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php'),
    @('guest guard: GuestNoRegistrationNoKycTest', 'tests/Feature/GuestExchange/GuestNoRegistrationNoKycTest.php'),
    @('guest guard: GuestReconciliationGuardsTest', 'tests/Feature/GuestExchange/GuestReconciliationGuardsTest.php'),
    @('guest guard: GuestGovernanceIsolationTest', 'tests/Feature/GuestExchange/GuestGovernanceIsolationTest.php'),
    @('guest guard: GuestLedgerBoundaryWithFlagsTest', 'tests/Feature/GuestExchange/GuestLedgerBoundaryWithFlagsTest.php'),
    @('guest guard: Ledger/GuestRegressionTest', 'tests/Feature/Ledger/GuestRegressionTest.php'),
    @('guest group (all)', '--group=guest-exchange-regression'),
    @('Unit/Architecture', 'tests/Unit/Architecture'),
    @('Governance (PermissionSeederTest etc.)', 'tests/Feature/Governance'),
    @('Investigation (guest exclusions)', 'tests/Feature/Investigation'),
    @('Fintech (reconciliation, outbox, etc.)', 'tests/Feature/Fintech')
)
foreach ($s in $suites) {
    Add-Content $out "===== $($s[0]) :: php artisan test $($s[1]) =====" -Encoding utf8
    $lines = docker exec payment-exchange-app php artisan test $s[1] 2>&1 | Where-Object { $_ -notmatch '^\{"message"' } | ForEach-Object { "$_" }
    Add-Content $out ($lines | Select-Object -Last 40) -Encoding utf8
    Add-Content $out '' -Encoding utf8
}
Add-Content $out 'DONE' -Encoding utf8
