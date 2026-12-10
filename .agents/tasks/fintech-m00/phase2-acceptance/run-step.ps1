param([string]$Name, [string]$Cmd, [string]$Container = 'payment-exchange-app', [string]$EnvPrefix = '')
# Runs one command in the app container and saves raw output + exit code. Evidence helper only.
$ErrorActionPreference = "Continue"
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
$out = Join-Path $dir $Name
$full = if ($EnvPrefix) { "$EnvPrefix $Cmd" } else { $Cmd }
"### $full" | Out-File $out -Encoding utf8
$res = & docker exec $Container sh -c $full 2>&1
$code = $LASTEXITCODE
$res | Out-File $out -Append -Encoding utf8
"### exit code: $code" | Out-File $out -Append -Encoding utf8
Write-Output "$Name exit=$code"

