$b = 'http://localhost:8000/api/v1'
function Call($method, $path, $body, $extra) {
  $a = @('-s','-w',' [HTTP %{http_code}]','-X',$method,"$b$path",'-H','Content-Type: application/json','-H','Accept: application/json')
  if ($extra) { $a += @('-H',$extra) }
  if ($body) { $a += @('--data-raw',$body) }
  $o = & curl.exe @a
  if ($o.Length -gt 400) { $o = $o.Substring(0,400) + '...' }
  Write-Output $o
}
Write-Output '== quote choose changenow'
$o = & curl.exe -s -X POST "$b/quotes" -H 'Content-Type: application/json' -H 'Accept: application/json' --data-raw '{"sell_asset":"BTC","buy_asset":"ETH","sell_amount":"0.01","provider":"changenow"}'
$j = $o | ConvertFrom-Json
Write-Output ("selected=" + $j.selected_provider_identifier + " receive=" + $j.receive_amount + " providers=" + ($j.provider_quotes.provider -join ','))
Write-Output '== overcap quote (1 BTC)'
$o = & curl.exe -s -X POST "$b/quotes" -H 'Content-Type: application/json' -H 'Accept: application/json' --data-raw '{"sell_asset":"BTC","buy_asset":"ETH","sell_amount":"1"}'
$q = ($o | ConvertFrom-Json).quote_id
Write-Output $q
Call 'POST' '/guest/orders' ('{"quote_id":"' + $q + '","destination_address":"0x0000000000000000000000000000000000000001"}') $null
Write-Output '== missing token'
Call 'GET' '/guest/orders/11111111-1111-1111-1111-111111111111' $null $null
Write-Output '== wrong token'
Call 'GET' '/guest/orders/11111111-1111-1111-1111-111111111111' $null 'X-Guest-Token: wrong'
Write-Output '== user endpoint no token'
Call 'GET' '/orders/11111111-1111-1111-1111-111111111111' $null $null
Write-Output '== accept as guest'
Call 'POST' "/quotes/$q/accept" $null $null
Write-Output '== blocked country on quote (header untrusted => ignored, expect 201)'
