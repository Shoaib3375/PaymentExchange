$wt = 'e:/laravel/payments/PaymentExchange/.worktrees/private-send'
$base = (Get-Content 'e:/laravel/payments/PaymentExchange/.agents/tasks/private-send-run/base-sha.txt' -Raw).Trim()
$allowedModified = @('bootstrap/providers.php', '.env.example')
$protected = @(
  '^app/Http/Controllers/Api/Guest/', '^app/Models/GuestExchange\.php$', '^app/Http/Resources/GuestExchangeResource\.php$',
  '^app/Services/(GuestLimitService|OrderManualReviewService|OrderService|QuoteService|JurisdictionService|FeeCalculator)\.php$',
  '^app/Domain/GuestReview/', '^app/Jobs/(ProvisionDepositAddress|SyncProviderStatuses|ExpireQuotes|ExpireGuestAccount|ProcessWebhookEvent)\.php$',
  '^app/Exchange/', '^app/Http/Middleware/(CheckJurisdiction|VerifyProviderWebhook|IdempotencyKey|IdempotencyMiddleware)\.php$',
  '^routes/api\.php$', '^routes/console\.php$', '^app/Providers/AppServiceProvider\.php$', '^bootstrap/app\.php$',
  '^config/(providers|exchange|fintech|horizon|cors|outbox_schemas|investigation_events|rabbitmq)\.php$',
  '^frontend/app/\(marketing\)/GuestExchangeWizard\.tsx$', '^frontend/lib/guestOrderStore\.ts$', '^frontend/lib/hooks/',
  '^frontend/middleware\.ts$', '^frontend/components/shared/UserSidebar\.tsx$', '^frontend/app/\(marketing\)/LandingNav\.tsx$',
  '^app/Domain/Ledger', '^app/Services/Ledger'
)
$lines = git -C $wt diff --name-status "$base" 2>&1
$fail = $false
foreach ($l in $lines) {
  if (-not $l) { continue }
  $parts = $l -split "`t"
  $st = $parts[0]; $path = $parts[-1]
  if ($st -ne 'A' -and ($allowedModified -notcontains $path)) { Write-Host "FAIL non-add change: $l"; $fail = $true }
  foreach ($p in $protected) { if ($path -match $p) { Write-Host "FAIL protected: $l"; $fail = $true } }
  if ($path -match '^tests/' -and $st -ne 'A') { Write-Host "FAIL existing test touched: $l"; $fail = $true }
  if ($path -match '^database/migrations/' -and $st -ne 'A') { Write-Host "FAIL old migration touched: $l"; $fail = $true }
}
if ($fail) { exit 1 } else { Write-Host "diffcheck OK ($(@($lines).Count) changed paths)"; exit 0 }
