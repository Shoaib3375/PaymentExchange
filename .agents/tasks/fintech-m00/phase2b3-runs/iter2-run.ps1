param([string]$Name, [string]$Title, [string[]]$EnvVars = @(), [string[]]$Cmd)
# Evidence helper (Phase 2B-3 review iteration 2; copy of run.ps1 with its own header): runs ONE command inside payment-exchange-app and saves the raw
# output to phase2b3-runs/<Name>. Every file starts with UTC start time, git HEAD, container image id
# and php -v. PHPUnit forces the test DB (paymentexchange_test) through phpunit.xml. Run one at a time.
$ErrorActionPreference = 'Continue'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
$out = Join-Path $dir $Name
$head = (git -C $dir rev-parse HEAD)
$image = (docker inspect payment-exchange-app --format '{{.Image}}')
$phpv = (docker exec payment-exchange-app php -v 2>&1 | Out-String).TrimEnd()
$envArgs = @()
foreach ($e in $EnvVars) { $envArgs += @('-e', $e) }
$cmdText = "docker exec $($envArgs -join ' ') payment-exchange-app $($Cmd -join ' ')" -replace '\s+', ' '
@(
    "# Phase 2B-3 review iteration 2 recorded run: $Title",
    "# started_at_utc: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ'))",
    "# git_head: $head",
    "# container_image_id: $image",
    '# php -v:',
    $phpv,
    "# command: $cmdText",
    '# ------------------------------------------------------------------'
) | Out-File $out -Encoding utf8
& docker exec @envArgs payment-exchange-app @Cmd 2>&1 | Out-File $out -Append -Encoding utf8
$code = $LASTEXITCODE
@(
    '# ------------------------------------------------------------------',
    "# exit_code: $code",
    "# finished_at_utc: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ'))"
) | Out-File $out -Append -Encoding utf8
Write-Output "=== $Name exit=$code"
Get-Content $out -Tail 12

