param([string]$Out)
# Phase 2B-3 step 4: path and flag violation scan. Read-only git commands only.
# Ranges: phase2b3 base (8ada553) .. HEAD, and Phase 2 base (d70e4e7) .. HEAD.
$ErrorActionPreference = 'Continue'
$repo = (git rev-parse --show-toplevel)
Set-Location $repo
$b3 = (Get-Content .agents/tasks/fintech-m00/phase2b3-base-sha.txt).Trim()
$p2 = (Get-Content .agents/tasks/fintech-m00/phase2-base-sha.txt).Trim()
$head = (git rev-parse HEAD)
$protected = '(?i)(guest|GuestExchange|GuestOrder|ExchangeRequest|provider|quote|pricing|deposit|app/Models/Order\.php|OrderState|orders?/|(^|/)\.env|docker-compose|phpunit\.xml|Dockerfile|agio-investigation)'
$lines = @()
$lines += "# violation scan  started_at_utc: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ'))"
$lines += "# HEAD $head ; phase2b3 base $b3 ; phase2 base $p2"
$lines += "# protected-path regex (case-insensitive): $protected"
foreach ($range in @(@($b3, 'phase2b3'), @($p2, 'phase2'))) {
    $base = $range[0]; $label = $range[1]
    $lines += ''
    $lines += "## $label range $base..HEAD : commits"
    $lines += (git log --format='%h %an %ad %s' --date=iso-strict "$base..HEAD")
    $files = @(git diff --name-only $base HEAD)
    $lines += ''
    $lines += "## $label range: $($files.Count) files changed (git diff --name-only $base HEAD)"
    $hits = $files | Where-Object { $_ -match $protected }
    $lines += "## $label range: protected-pattern matches ($(@($hits).Count))"
    foreach ($h in $hits) {
        $by = (git log --format='%h' "$base..HEAD" -- $h) -join ','
        $lines += "  $h   <- commits: $by"
    }
}
$lines += ''
$lines += '## commits that touch the owner-held / protected infra files in the phase2 range'
$lines += (git log --format='%h %an %s' "$p2..HEAD" -- docker-compose.yml Dockerfile phpunit.xml '.env*' frontend)
$lines += ''
$lines += '## enabled-flag scan: added lines in non-test, non-evidence files of the phase2 range that set a fintech env default to true or write FINTECH_*=true'
$flagHits = git diff $p2 HEAD -- app config database routes bootstrap .docker | Select-String -Pattern "^\+.*(env\('FINTECH_[A-Z_]+',\s*true\)|FINTECH_[A-Z_]+=true)"
$lines += "matches: $(@($flagHits).Count)"
foreach ($f in $flagHits) { $lines += "  $($f.Line)" }
$lines += ''
$lines += '## current config defaults (config/fintech.php env() defaults for the activation flags)'
$lines += (Select-String -Path config/fintech.php -Pattern "FINTECH_WALLET_HOLDS_ENABLED|FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED|FINTECH_GOVERNANCE_ENFORCE|FINTECH_LEDGER_AUTHORITATIVE|FINTECH_AUDIT_ENABLED|WITHDRAWAL_HOLDS_REPAIR_ENABLED|FINTECH_LEDGER_ENABLED|FINTECH_RECONCILIATION_ENABLED|CANARY_WALLET_IDS" | ForEach-Object { "  config/fintech.php:$($_.LineNumber): $($_.Line.Trim())" })
$lines += ''
$lines += '## .env* files tracked or changed in the phase2 range'
$lines += "  tracked .env* files: $((git ls-files '.env*') -join ', ')"
$lines += "  .env* in phase2 diff: $(@(git diff --name-only $p2 HEAD -- '.env*').Count)"
$lines += ''
$lines += '## working tree (git status --short), not part of any commit'
$lines += (git status --short)
$lines | Out-File $Out -Encoding utf8
Write-Output "written $Out"
