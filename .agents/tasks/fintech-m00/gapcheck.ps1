$f = 'e:/laravel/payments/PaymentExchange/docs/fintech/FINTECH_GAP_ANALYSIS.md'
$lines = Get-Content $f
$sec2 = ($lines | Select-String -Pattern '^## 2\. Gap entries' | Select-Object -First 1).LineNumber
$sec3 = ($lines | Select-String -Pattern '^## 3\. Classification' | Select-Object -First 1).LineNumber
$out = New-Object System.Collections.Generic.List[string]
# Section 1 counts
$counts = @{}
$rows = @{}
for ($i = 0; $i -lt $sec2; $i++) {
    if ($lines[$i] -match '^\| ([0-9]+\.[0-9]+|[TO]\.[0-9]+) \| [^|]+\| ([A-Z_]+)') {
        $counts[$Matches[2]] = 1 + [int]$counts[$Matches[2]]
        $rows[$Matches[1]] = $Matches[2]
    }
}
$out.Add('COUNTS: ' + (($counts.GetEnumerator() | Sort-Object Name | ForEach-Object { "$($_.Name)=$($_.Value)" }) -join ', ') + " total=$($rows.Count)")
# Section 2 entries
$body = ($lines[($sec2)..($sec3 - 2)]) -join "`n"
$entries = [regex]::Split($body, '(?m)^(?=\*\*[0-9TO]+\.[0-9]+[^*]*\*\*)')
$labels = @{ Current = 'Current:'; Missing = 'Missing:'; Files = 'Files:'; Tables = 'Tables:'; DB = '(DB changes:|DB:)'; Depends = '(Depends on:|Depends:)'; Risks = 'Risks:'; Solution = 'Solution:'; Tests = 'Tests:' }
$covered = @{}
foreach ($e in $entries) {
    if ($e -notmatch '^\*\*([0-9TO]+\.[0-9]+)([^*]*)\*\*') { continue }
    $id = $Matches[1]; $head = $Matches[2]
    foreach ($r in [regex]::Matches($head, '[0-9]+\.[0-9]+')) { $covered[$r.Value] = 1 }
    $covered[$id] = 1
    $st = if ($e -match '\*\*\s*\(([A-Z_]+)') { $Matches[1] } else { '?' }
    if ($rows.ContainsKey($id) -and $st -ne '?' -and $rows[$id] -ne $st) { $out.Add("STATUS MISMATCH $id table=$($rows[$id]) entry=$st") }
    foreach ($k in $labels.Keys) { if ($e -notmatch $labels[$k]) { $out.Add("ENTRY $id missing field $k") } }
}
foreach ($k in $rows.Keys) { if (-not $covered.ContainsKey($k)) { $out.Add("NO ENTRY for $k ($($rows[$k]))") } }
$out | Set-Content 'e:/laravel/payments/PaymentExchange/.agents/tasks/fintech-m00/gapcheck.txt'
