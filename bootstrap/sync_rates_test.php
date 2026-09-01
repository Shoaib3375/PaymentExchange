<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "Syncing rates (first 10 live currencies + all classic)...\n";

// Only sync a small subset for testing speed
// Override: sync just BTC, ETH, USDT, USDC, BUSD
$codes = ['BTC','ETH','USDT','USDC','USDT-ERC20','USDT-TRC20','USDC-ERC20','BUSD-BEP20'];

$apiKey = config('providers.changenow.api_key');

foreach ($codes as $code) {
    $parts = explode('-', $code, 2);
    $ticker  = strtolower($parts[0]);
    $network = $parts[1] ?? '';

    $netMap = ['ERC20'=>'eth','TRC20'=>'trx','BEP20'=>'bsc'];
    $cnNet  = $netMap[$network] ?? null;

    // Skip USDT-TRC20 (reference)
    if ($ticker === 'usdt' && $network === 'TRC20') {
        echo "  {$code}: 1.00000000 (reference)\n";
        \App\Models\Currency::where('code', $code)->update(['rate_to_base' => '1.00000000', 'conversion_rate' => '1.00000000']);
        continue;
    }

    $params = ['fromCurrency'=>$ticker,'toCurrency'=>'usdt','toNetwork'=>'trx','fromAmount'=>'100','flow'=>'standard','type'=>'direct'];
    if ($cnNet) $params['fromNetwork'] = $cnNet;

    $ch = curl_init('https://api.changenow.io/v2/exchange/estimated-amount?' . http_build_query($params));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_CAINFO=>'C:\\php8\\cacert.pem',CURLOPT_HTTPHEADER=>["x-changenow-api-key: {$apiKey}","Accept: application/json"]]);
    $body = curl_exec($ch); curl_close($ch);
    $data = json_decode($body, true);
    $toAmt = (float)($data['toAmount'] ?? $data['estimatedAmount'] ?? 0);
    if ($toAmt > 0) {
        $rate = number_format($toAmt / 100.0, 8, '.', '');
        echo "  {$code}: {$rate}\n";
        \App\Models\Currency::where('code', $code)->update(['rate_to_base' => $rate, 'conversion_rate' => $rate]);
    } else {
        echo "  {$code}: SKIP (" . ($data['message'] ?? 'no rate') . ")\n";
    }
    usleep(300000);
}

echo "\nVerify FeeCalculator:\n";
$usdt = \App\Models\Currency::where('code','USDT')->first();
$usdc = \App\Models\Currency::where('code','USDC')->first();
if ($usdt && $usdc) {
    $calc = app(\App\Services\FeeCalculator::class);
    $rate = $calc->crossRate($usdt, $usdc, 'buy');
    echo "  USDT→USDC cross rate: {$rate}\n";
    echo "  USDT rate_to_base: {$usdt->fresh()->rate_to_base}\n";
    echo "  USDC rate_to_base: {$usdc->fresh()->rate_to_base}\n";
}
