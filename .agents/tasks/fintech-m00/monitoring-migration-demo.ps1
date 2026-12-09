$ErrorActionPreference = 'Continue'
$d = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00'
function Step($label, $cmd, $file) {
    $lines = @("=== $label ===", "> $cmd")
    $lines += (docker exec payment-exchange-app sh -c $cmd 2>&1 | ForEach-Object { "$_" })
    $lines += ''
    Add-Content -Path $file -Value $lines -Encoding utf8
}
$before = "$d/monitoring-migration-status-before.txt"
$pretend = "$d/monitoring-migration-pretend.txt"
$demo = "$d/monitoring-migration-apply-rollback.txt"
Remove-Item $before, $pretend, $demo -ErrorAction SilentlyContinue
Step 'migrate:status (tail) BEFORE: both monitoring migrations pending' 'php artisan migrate:status | tail -6' $before
Step 'migrate --pretend (final SQL)' 'php artisan migrate --pretend --force' $pretend
Step 'migrate --force' 'php artisan migrate --force' $demo
Step 'migrate:status (tail) after apply' 'php artisan migrate:status | tail -4' $demo
Step 'monitoring_audit_entries triggers' "php artisan db:table monitoring_audit_entries | tail -25" $demo
Step 'migrate:rollback --step=2 --force' 'php artisan migrate:rollback --step=2 --force' $demo
Step 'migrate:status (tail) after rollback' 'php artisan migrate:status | tail -4' $demo
Step 'migrate --force (re-apply)' 'php artisan migrate --force' $demo
Step 'migrate --force (idempotent second run)' 'php artisan migrate --force' $demo
Step 'migrate:status (tail) FINAL' 'php artisan migrate:status | tail -4' $demo
