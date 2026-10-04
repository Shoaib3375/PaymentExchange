<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$apiKey = config('providers.changenow.api_key');
$base   = 'https://api.changenow.io/v2';

function cn_get(string $url, string $apiKey): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ["x-changenow-api-key: {$apiKey}", "Accept: application/json"],
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    return json_decode($body, true) ?? [];
}

// 1 BTC → ETH with fromAmount=1
$url1 = $base . '/exchange/estimated-amount?' . http_build_query([
    'fromCurrency' => 'btc', 'toCurrency' => 'eth',
    'fromAmount'   => '1', 'flow' => 'standard', 'type' => 'direct',
]);
$r1 = cn_get($url1, $apiKey);
echo "fromAmount=1  → toAmount: " . ($r1['toAmount'] ?? 'N/A') . "\n";
echo "  rateId: "    . ($r1['rateId']    ?? 'none') . "\n";
echo "  validUntil: ". ($r1['validUntil'] ?? 'none') . "\n\n";

// 1 BTC → ETH with fromAmount=100 (used for rate display)
$url100 = $base . '/exchange/estimated-amount?' . http_build_query([
    'fromCurrency' => 'btc', 'toCurrency' => 'eth',
    'fromAmount'   => '100', 'flow' => 'standard', 'type' => 'direct',
]);
$r100 = cn_get($url100, $apiKey);
echo "fromAmount=100 → toAmount: " . ($r100['toAmount'] ?? 'N/A') . "\n";
$rate100 = isset($r100['toAmount']) ? bcdiv((string)$r100['toAmount'], '100', 8) : 'N/A';
echo "  per-unit rate (÷100): {$rate100}\n\n";

// Check fixed-rate flow
$urlFixed = $base . '/exchange/estimated-amount?' . http_build_query([
    'fromCurrency' => 'btc', 'toCurrency' => 'eth',
    'fromAmount'   => '1', 'flow' => 'fixed-rate', 'type' => 'direct',
]);
$rFixed = cn_get($urlFixed, $apiKey);
echo "fixed-rate fromAmount=1 → toAmount: " . ($rFixed['toAmount'] ?? 'N/A') . "\n";
