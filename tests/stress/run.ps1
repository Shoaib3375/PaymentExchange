#!/usr/bin/env pwsh
# ============================================================================
# PaymentExchange Stress Test Runner
# ============================================================================
# Usage:
#   .\tests\stress\run.ps1                           # full suite
#   .\tests\stress\run.ps1 -scenario public          # single scenario
#   .\tests\stress\run.ps1 -scenario quotes -vus 10  # override VUs
#
# Pre-requisites:
#   - Docker running
#   - App running on localhost:8000
#   - A user account matching USER_EMAIL/USER_PASSWORD must exist
#     (create one via the register endpoint or seed)
# ============================================================================

param(
    [string]$scenario  = "full",
    [string]$baseUrl   = "http://host.docker.internal:8000",
    [string]$adminEmail    = "admin@example.com",
    [string]$adminPassword = "password",
    [string]$userEmail     = "test@example.com",
    [string]$userPassword  = "password",
    [int]$vus          = 0,    # 0 = use scenario defaults
    [string]$duration  = "",   # "" = use scenario defaults
    [switch]$withInflux        # push results to InfluxDB → Grafana
)

$scriptDir = Join-Path $PSScriptRoot ""
$scriptsMap = @{
    "full"           = "/scripts/full-stress.js"
    "public"         = "/scripts/scenarios/public.js"
    "auth"           = "/scripts/scenarios/auth.js"
    "quotes"         = "/scripts/scenarios/quotes.js"
    "profile"        = "/scripts/scenarios/profile.js"
    "admin"          = "/scripts/scenarios/admin.js"
    "guest_exchange" = "/scripts/scenarios/guest_exchange.js"
}

if (-not $scriptsMap.ContainsKey($scenario)) {
    Write-Error "Unknown scenario '$scenario'. Choose: $($scriptsMap.Keys -join ', ')"
    exit 1
}

$scriptPath = $scriptsMap[$scenario]

$envArgs = @(
    "-e", "BASE_URL=$baseUrl",
    "-e", "ADMIN_EMAIL=$adminEmail",
    "-e", "ADMIN_PASSWORD=$adminPassword",
    "-e", "USER_EMAIL=$userEmail",
    "-e", "USER_PASSWORD=$userPassword"
)

$overrideArgs = @()
if ($vus -gt 0)      { $overrideArgs += "--vus", "$vus" }
if ($duration -ne "") { $overrideArgs += "--duration", $duration }

$outputArgs = @()
if ($withInflux) {
    $outputArgs += "--out", "influxdb=http://host.docker.internal:8086/k6"
    Write-Host "📊 Results will be pushed to InfluxDB → Grafana on http://localhost:3001"
}

$timestamp = Get-Date -Format "yyyyMMdd_HHmmss"
$reportDir = Join-Path $PSScriptRoot "reports"
New-Item -ItemType Directory -Force -Path $reportDir | Out-Null
$reportFile = Join-Path $reportDir "${scenario}_${timestamp}.json"

Write-Host ""
Write-Host "╔══════════════════════════════════════════════════════════╗"
Write-Host "║  PaymentExchange Stress Test                             ║"
Write-Host "╠══════════════════════════════════════════════════════════╣"
Write-Host "║  Scenario : $($scenario.PadRight(46)) ║"
Write-Host "║  Target   : $($baseUrl.PadRight(46)) ║"
Write-Host "║  Report   : $((Split-Path $reportFile -Leaf).PadRight(46)) ║"
Write-Host "╚══════════════════════════════════════════════════════════╝"
Write-Host ""

docker run --rm -i `
    --add-host host.docker.internal:host-gateway `
    -v "${scriptDir}:/scripts" `
    grafana/k6:latest run `
    @envArgs `
    @overrideArgs `
    @outputArgs `
    --out "json=/scripts/reports/${scenario}_${timestamp}.json" `
    $scriptPath

$exitCode = $LASTEXITCODE
Write-Host ""
if ($exitCode -eq 0) {
    Write-Host "✅  All thresholds passed." -ForegroundColor Green
} else {
    Write-Host "❌  One or more thresholds FAILED (exit $exitCode)." -ForegroundColor Red
}

Write-Host "📄  Raw JSON report saved to: $reportFile"
exit $exitCode
