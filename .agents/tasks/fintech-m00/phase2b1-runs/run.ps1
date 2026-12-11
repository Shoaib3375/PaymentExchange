param([string]$Name, [string]$Db, [string[]]$Cmd)
# Evidence helper: runs one command inside payment-exchange-app and saves raw output to phase2b1-runs/<Name>.
# -Db test => APP_ENV=testing, DB_DATABASE=paymentexchange_test (the container env otherwise points at the dev DB).
$ErrorActionPreference = 'Continue'
$out = Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) $Name
if ($Db -eq 'test') {
    $envs = @('-e', 'APP_ENV=testing', '-e', 'DB_DATABASE=paymentexchange_test', '-e', 'DB_READ_HOST_1=', '-e', 'DB_READ_HOST_2=')
    $label = 'APP_ENV=testing DB_DATABASE=paymentexchange_test'
} else {
    $envs = @()
    $label = 'dev DB (container env, DB_DATABASE=paymentexchange)'
}
"### [$label] $($Cmd -join ' ')" | Out-File $out -Encoding utf8
$res = & docker exec @envs payment-exchange-app @Cmd 2>&1 | Out-String
$code = $LASTEXITCODE
$res | Out-File $out -Append -Encoding utf8
"### exit code: $code" | Out-File $out -Append -Encoding utf8
Write-Output "=== $Name exit=$code"
Write-Output $res
