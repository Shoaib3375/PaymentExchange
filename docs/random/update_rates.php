<?php
require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\Currency;

// Update BTC
Currency::where('code', 'BTC')->first()->update([
    'conversion_rate' => 65000.00000000,
    'buy_at' => 63220.00000000,
    'sell_at' => 66560.00000000,
]);

// Update ETH
Currency::where('code', 'ETH')->first()->update([
    'conversion_rate' => 3500.00000000,
    'buy_at' => 3402.00000000,
    'sell_at' => 3584.00000000,
]);

// Update EUR
Currency::where('code', 'EUR')->first()->update([
    'conversion_rate' => 1.09000000,
    'buy_at' => 1.05872000,
    'sell_at' => 1.11716000,
]);

echo "Updated successfully!\n";

// Verify
$btc = Currency::where('code', 'BTC')->first();
echo "BTC conversion_rate: " . $btc->conversion_rate . "\n";

$eth = Currency::where('code', 'ETH')->first();
echo "ETH conversion_rate: " . $eth->conversion_rate . "\n";

$eur = Currency::where('code', 'EUR')->first();
echo "EUR conversion_rate: " . $eur->conversion_rate . "\n";
