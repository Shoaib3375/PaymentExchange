@echo off
set O=e:\laravel\payments\PaymentExchange\.agents\tasks\fintech-m00\guest-review-migration-final.txt
echo Earlier evidence: guest-review-migration-b.txt and guest-review-migration-c.txt (local Docker DB only) > %O%
echo Migrations: 2027_02_01_000001_add_manual_review_columns_to_orders_table, 2027_02_02_000001_add_guest_reconciliation_case_types >> %O%
echo NOTE: an interrupted earlier attempt rolled back and re-applied; 2027_01_23_000001/2 (not this work) were applied in the process. >> %O%
echo. >> %O%
echo === state before: both pending (rolled back) === >> %O%
echo === php artisan migrate --pretend === >> %O%
docker exec payment-exchange-app php artisan migrate --pretend < nul >> %O% 2>&1
echo === php artisan migrate --force === >> %O%
docker exec payment-exchange-app php artisan migrate --force < nul >> %O% 2>&1
echo === php artisan migrate:rollback --step=2 --force === >> %O%
docker exec payment-exchange-app php artisan migrate:rollback --step=2 --force < nul >> %O% 2>&1
echo === php artisan migrate --force (re-apply) === >> %O%
docker exec payment-exchange-app php artisan migrate --force < nul >> %O% 2>&1
echo === php artisan migrate --force (idempotent second run) === >> %O%
docker exec payment-exchange-app php artisan migrate --force < nul >> %O% 2>&1
echo === migrate:status (tail) === >> %O%
docker exec payment-exchange-app php artisan migrate:status < nul 2>&1 | findstr /C:"2027_02_0" >> %O%
