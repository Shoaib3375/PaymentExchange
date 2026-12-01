Set-Location e:/laravel/payments/PaymentExchange
$all = Get-ChildItem -Recurse -File -Include *.php,*.py,*.ts,*.tsx -Path app,tests,database,routes,config,../agio-investigation/app,../agio-investigation/tests -ErrorAction SilentlyContinue
$names=@{}
foreach($f in $all){ $names[$f.FullName.Replace('\','/')] = $true }
$ms = Select-String docs/fintech/*.md -Pattern '`(?:P:)?((?:app|tests|database|routes|config)/[A-Za-z0-9_/\.\-]+\.(?:php|py)):(\d+)' -AllMatches
$rows = @()
foreach($m in $ms){ foreach($x in $m.Matches){ $rows += [pscustomobject]@{ doc=$m.Filename; full=$x.Value; p=$x.Groups[1].Value; l=[int]$x.Groups[2].Value } } }
$rows = $rows | Sort-Object full -Unique
"total unique refs: $($rows.Count)"
$out=0;$miss=0
foreach($r in $rows){
  $isP = $r.full.Contains('P:')
  $path = if($isP){ "../agio-investigation/" + $r.p } else { $r.p }
  if(-not (Test-Path $path)){ "MISSING $($r.full) in $($r.doc)"; $miss++; continue }
  $c=(Get-Content $path).Count
  if($r.l -gt $c){ "OUTOFRANGE $($r.full) lines=$c"; $out++ }
}
"missing=$miss outofrange=$out"
$s = $rows | Get-Random -Count 12 -SetSeed 7
foreach($r in $s){
  $isP = $r.full.Contains('P:')
  $path = if($isP){ "../agio-investigation/" + $r.p } else { $r.p }
  if(Test-Path $path){ "--- $($r.full)"; $t=(Get-Content $path)[$r.l-1]; if($t){$t.Trim()} }
}
