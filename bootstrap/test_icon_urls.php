<?php
// Test what icon sources work for live currencies
// CoinGecko has a free icon CDN: https://assets.coingecko.com/coins/images/{id}/small/{file}
// But we need the ID. A simpler approach: use the CryptoCompare icon CDN
// which works by ticker: https://www.cryptocompare.com/media/37746251/btc.png
// Or the simplest: https://raw.githubusercontent.com/spothq/cryptocurrency-icons/master/32/color/{ticker}.png

$tickers = ['btc','eth','usdt','usdc','bnb','sol','ltc','xrp','ada','dot','matic','avax','atom','link','uni'];

echo "Testing GitHub cryptocurrency-icons CDN:\n";
foreach (array_slice($tickers, 0, 5) as $t) {
    $url = "https://raw.githubusercontent.com/spothq/cryptocurrency-icons/master/32/color/{$t}.png";
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5, CURLOPT_NOBODY=>true, CURLOPT_CAINFO=>'C:\\php8\\cacert.pem']);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo "  {$t}: HTTP {$code}\n";
}
