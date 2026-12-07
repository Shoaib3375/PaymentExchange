@echo off
set D=e:\laravel\payments\PaymentExchange\.agents\tasks\fintech-m00
set A=docker exec payment-exchange-app php artisan test --no-ansi
%A% tests/Feature/GuestExchange/GuestManualReviewTest.php tests/Feature/GuestExchange/GuestReconciliationGuardsTest.php tests/Feature/Fintech/Reconciliation/GuestOrderReconciliationTest.php < nul > %D%\guest-review-final-new-tests.txt 2>&1
%A% --group=guest-exchange-regression < nul > %D%\guest-review-final-group-regression.txt 2>&1
%A% --group=guest-reconciliation < nul > %D%\guest-review-final-group-reconciliation.txt 2>&1
%A% tests/Feature/GuestLiveOrderTest.php tests/Feature/Ledger/GuestRegressionTest.php tests/Feature/QuoteOrderFlowTest.php tests/Feature/ExchangeRequestIndexTest.php tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php < nul > %D%\guest-review-final-existing-guest.txt 2>&1
%A% tests/Feature/GuestExchange/GuestWalletHardeningIsolationTest.php tests/Unit/Architecture/GuestFilesDoNotReferenceGovernanceTest.php < nul > %D%\guest-review-final-guards.txt 2>&1
%A% tests/Feature/Fintech/Reconciliation < nul > %D%\guest-review-final-feature-reconciliation.txt 2>&1
%A% tests/Unit/Reconciliation < nul > %D%\guest-review-final-unit-reconciliation.txt 2>&1
echo done > %D%\final-tests-done.flag
