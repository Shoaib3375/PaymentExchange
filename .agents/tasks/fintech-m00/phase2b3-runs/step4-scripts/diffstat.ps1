param([string]$Base, [string]$Head, [string]$Out)
# Phase 2B-3 step 4: diff stat of the Phase 2 diff split by kind. Excludes the two owner commits'
# paths (frontend/, docker-compose.yml), which no Phase 2 commit touches.
$ErrorActionPreference = 'Continue'
$spec = @('--', '.', ':(exclude)frontend/', ':(exclude)docker-compose.yml')
$rows = git diff --numstat $Base $Head @spec | ForEach-Object {
    $p = $_ -split "`t"
    $path = $p[2]
    $kind = switch -Regex ($path) {
        '^(app|config|database|routes|bootstrap)/' { 'production'; break }
        '^\.docker/' { 'production (monitoring provisioning)'; break }
        '^tests/' { 'tests'; break }
        '^docs/' { 'docs'; break }
        '^\.agents/' { 'evidence (.agents)'; break }
        default { 'other' }
    }
    [pscustomobject]@{ kind = $kind; add = [int]($p[0] -replace '-', '0'); del = [int]($p[1] -replace '-', '0'); path = $path }
}
$lines = @("# git diff --numstat $Base $Head (excluding frontend/ and docker-compose.yml)", '')
$lines += (git diff --shortstat $Base $Head @spec)
$lines += ''
$lines += 'kind | files | insertions | deletions'
foreach ($g in ($rows | Group-Object kind)) {
    $lines += "$($g.Name) | $($g.Count) | $(($g.Group | Measure-Object add -Sum).Sum) | $(($g.Group | Measure-Object del -Sum).Sum)"
}
$lines += ''
$lines += '## name-status'
$lines += (git diff --name-status $Base $Head @spec)
$lines | Out-File $Out -Encoding utf8
$lines | Select-Object -First 12
