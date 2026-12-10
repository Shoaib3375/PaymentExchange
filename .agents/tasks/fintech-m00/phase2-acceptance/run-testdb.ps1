param([string]$Name, [string[]]$ArtisanArgs)
# Runs one command against paymentexchange_test (APP_ENV=testing) inside the app container. Evidence helper only.
$ErrorActionPreference = 'Continue'
$out = Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) $Name
$envs = @('-e', 'APP_ENV=testing', '-e', 'DB_DATABASE=paymentexchange_test', '-e', 'DB_READ_HOST_1=', '-e', 'DB_READ_HOST_2=')
"### [APP_ENV=testing DB_DATABASE=paymentexchange_test] $($ArtisanArgs -join ' ')" | Out-File $out -Encoding utf8
$res = & docker exec @envs payment-exchange-app @ArtisanArgs 2>&1 | Out-String
$code = $LASTEXITCODE
$res | Out-File $out -Append -Encoding utf8
"### exit code: $code" | Out-File $out -Append -Encoding utf8
Write-Output "$Name exit=$code"
