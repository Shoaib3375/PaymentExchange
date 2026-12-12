param([string]$Name, [string[]]$Cmd)
# Evidence helper (Phase 2B-2 step 4): runs one command inside payment-exchange-app and saves the raw
# output to phase2b2-runs/<Name>. PHPUnit forces the test DB (paymentexchange_test) through phpunit.xml.
$ErrorActionPreference = 'Continue'
$out = Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) $Name
$head = (git -C (Split-Path -Parent $MyInvocation.MyCommand.Path) rev-parse --short HEAD)
"### HEAD $head | started $(Get-Date -Format o) | $($Cmd -join ' ')" | Out-File $out -Encoding utf8
$res = & docker exec payment-exchange-app @Cmd 2>&1 | Out-String
$code = $LASTEXITCODE
$res | Out-File $out -Append -Encoding utf8
"### exit code: $code | finished $(Get-Date -Format o)" | Out-File $out -Append -Encoding utf8
Write-Output "=== $Name exit=$code"
Write-Output $res
