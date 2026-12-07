<#
.SYNOPSIS
  Runs one PHPUnit test path N times, sequentially, in the app container and saves the
  complete output and exit code of every run.

.EXAMPLE
  ./scripts/capture-test-output.ps1 -TestPath tests/Feature/ExchangeRequestIndexTest.php -Runs 10 `
      -OutDir .agents/tasks/fintech-m00/exchange-request-index-flake

Writes run-01.txt .. run-NN.txt (full output, then a final "EXIT_CODE: n" line) and prints one
PASS/FAIL line per run. Exit code of this script is 1 if any run failed.
#>
param(
    [Parameter(Mandatory)][string]$TestPath,
    [int]$Runs = 10,
    [Parameter(Mandatory)][string]$OutDir,
    [string]$Container = 'payment-exchange-app'
)

$ErrorActionPreference = 'Continue'
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$failed = 0

for ($i = 1; $i -le $Runs; $i++) {
    $name = 'run-{0:D2}.txt' -f $i
    $file = Join-Path $OutDir $name
    $output = & docker exec $Container php artisan test $TestPath 2>&1 | Out-String
    $code = $LASTEXITCODE
    Set-Content -Path $file -Value ($output + "`nEXIT_CODE: $code`n") -Encoding utf8
    $status = if ($code -eq 0) { 'PASS' } else { $failed++; 'FAIL' }
    Write-Output ("{0} {1} exit={2}" -f $name, $status, $code)
}

Write-Output ("{0} of {1} runs failed" -f $failed, $Runs)
if ($failed -gt 0) { exit 1 }
