$ErrorActionPreference = 'Continue'
$base = 'e:/laravel/payments'
$all = Get-ChildItem "$base/PaymentExchange", "$base/agio-investigation" -Recurse -File -ErrorAction SilentlyContinue |
    Where-Object { $_.FullName -notmatch 'node_modules|\\vendor\\|\\\.git\\|\\\.next\\' }
$names = @{}
foreach ($a in $all) { $names[$a.Name] = 1 }
$rel = @($all | ForEach-Object { $_.FullName -replace '\\', '/' })
$out = New-Object System.Collections.Generic.List[string]
$n = 0
foreach ($f in Get-ChildItem "$base/PaymentExchange/docs/fintech/*.md") {
    $t = Get-Content $f.FullName -Raw
    foreach ($m in [regex]::Matches($t, '`([A-Za-z0-9_\-./\[\]()]+\.(php|py|ts|tsx|js|yml|yaml|json|md|conf|sql|xml|sh))(:\d+[\d\-,]*)?`')) {
        $n++
        $p = $m.Groups[1].Value
        $b = Split-Path $p -Leaf
        if (-not $names.ContainsKey($b)) { $out.Add("$($f.Name) :: MISSING $p") }
        elseif ($p -match '/') {
            $pp = $p -replace '^\./', ''
            $hit = $false
            foreach ($r in $rel) { if ($r.EndsWith("/$pp")) { $hit = $true; break } }
            if (-not $hit) { $out.Add("$($f.Name) :: PARTIAL $p") }
        }
    }
}
foreach ($f in Get-ChildItem "$base/PaymentExchange/docs/fintech/*.md", "$base/PaymentExchange/.agents/tasks/fintech-m00/inv-*.md") {
    $t = Get-Content $f.FullName -Raw
    foreach ($m in [regex]::Matches($t, 'P:([A-Za-z0-9_\-./]+)')) {
        $n++
        $p = $m.Groups[1].Value.TrimEnd('.', '/')
        if ($p -match '\.\.\.') { continue }
        if (-not (Test-Path -LiteralPath "$base/agio-investigation/$p")) { $out.Add("$($f.Name) :: P-MISSING $p") }
    }
}
$res = @("files: $($all.Count)", "refs: $n") + ($out | Sort-Object -Unique)
$res | Set-Content "$base/PaymentExchange/.agents/tasks/fintech-m00/pathscan.txt"
