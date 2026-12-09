$d = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/signoff-b-step3-runs'
function RunT($name, $args_) {
  docker exec payment-exchange-app php artisan test @args_ *> "$d/$name.txt"
  "$name exit=$LASTEXITCODE" | Add-Content "$d/_summary.txt"
}
RunT 'ops-group' @('--group=guest-manual-review-ops')
RunT 'concurrency-guest-review' @('tests/Feature/Ledger/Concurrency/GuestManualReviewConcurrencyTest.php')
RunT 'concurrency-dir' @('tests/Feature/Ledger/Concurrency')
RunT 'guest-exchange-regression' @('--group=guest-exchange-regression')
RunT 'guest-reconciliation' @('--group=guest-reconciliation')
RunT 'guest-suites' @('tests/Feature/GuestExchange','tests/Feature/GuestLiveOrderTest.php','tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php','tests/Feature/Monitoring/MonitoringGuestFlowIdenticalTest.php')
RunT 'guest-manual-review-and-order-recon' @('tests/Feature/GuestExchange/GuestManualReviewTest.php','tests/Feature/Fintech/Reconciliation/GuestOrderReconciliationTest.php')
RunT 'reconciliation-suite' @('tests/Feature/Fintech/Reconciliation')
RunT 'governance-suite' @('tests/Feature/Governance')
RunT 'guards' @('tests/Feature/GuestExchange/GuestWalletHardeningIsolationTest.php','tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php','tests/Feature/GuestExchange/GuestNoRegistrationNoKycTest.php','tests/Feature/Ledger/GuestRegressionTest.php')
RunT 'bulk-approval' @('--group=bulk-approval')
RunT 'guestreview-dir' @('tests/Feature/GuestReview')
RunT 'full-suite' @()
"DONE" | Add-Content "$d/_summary.txt"

