<?php
require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$currencies = \App\Models\Currency::all();
foreach ($currencies as $currency) {
    if ($currency->code === 'USD') {
        $currency->update([
            'conversion_rate' => 1.00000000,
            'percent_decrease_for_buy' => 2.80,
            'percent_increase_for_sell' => 2.40,
            'buy_at' => 0.972,
            'sell_at' => 1.024,
        ]);
    } elseif ($currency->code === 'BDT') {
        $currency->update([
            'conversion_rate' => 112.00000000,
            'percent_decrease_for_buy' => 2.80,
            'percent_increase_for_sell' => 2.40,
            'buy_at' => 108.864,
            'sell_at' => 114.688,
        ]);
    } elseif ($currency->code === 'EUR') {
        $currency->update([
            'conversion_rate' => 0.92000000,
            'percent_decrease_for_buy' => 2.80,
            'percent_increase_for_sell' => 2.40,
            'buy_at' => 0.89376,
            'sell_at' => 0.94208,
        ]);
    } elseif ($currency->code === 'BTC') {
        $currency->update([
            'conversion_rate' => 0.00001500,
            'percent_decrease_for_buy' => 2.80,
            'percent_increase_for_sell' => 2.40,
            'buy_at' => 0.00001458,
            'sell_at' => 0.00001536,
        ]);
    } elseif ($currency->code === 'ETH') {
        $currency->update([
            'conversion_rate' => 0.00030000,
            'percent_decrease_for_buy' => 2.80,
            'percent_increase_for_sell' => 2.40,
            'buy_at' => 0.00029160,
            'sell_at' => 0.00030720,
        ]);
    }
}
echo "Currencies updated successfully!\n";
