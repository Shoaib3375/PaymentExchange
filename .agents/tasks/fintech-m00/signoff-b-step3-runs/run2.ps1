$d = 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/signoff-b-step3-runs'
function RunT($name, $args_) {
  docker exec payment-exchange-app php artisan test @args_ *> "$d/$name.txt"
  "$name exit=$LASTEXITCODE" | Add-Content "$d/_summary.txt"
}
RunT 'guestreview-dir' @('tests/Feature/GuestReview')
RunT 'full-suite' @()
"DONE" | Add-Content "$d/_summary.txt"
