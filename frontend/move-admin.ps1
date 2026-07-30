$base = "e:\laravel\payments\PaymentExchange\frontend\app\(admin)"
$adminDir = Join-Path $base "admin"
New-Item -ItemType Directory -Force -Path $adminDir | Out-Null

$dirs = @("currencies","dashboard","exchanges","kyc","logs","notifications","payments","reports","roles","settings","support","transactions","users","wallets")

foreach ($d in $dirs) {
    $src = Join-Path $base $d
    $dst = Join-Path $adminDir $d
    if (Test-Path $src) {
        New-Item -ItemType Directory -Force -Path $dst | Out-Null
        Get-ChildItem -Path $src -File | ForEach-Object {
            Copy-Item -Path $_.FullName -Destination $dst -Force
        }
        Remove-Item -Path $src -Recurse -Force
        Write-Host "Moved $d"
    }
}
Write-Host "Done"
