<?php
require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$usd = \App\Models\Currency::find(1); // USD
$bdt = \App\Models\Currency::find(3); // BDT

echo "USD Configuration:\n";
echo "  conversion_rate: " . $usd->conversion_rate . "\n";
echo "  buy_percent_charge: " . $usd->buy_percent_charge . "\n";
echo "  sell_percent_charge: " . $usd->sell_percent_charge . "\n";
echo "  percent_decrease_for_buy: " . $usd->percent_decrease_for_buy . "\n";
echo "  percent_increase_for_sell: " . $usd->percent_increase_for_sell . "\n";

echo "\nBDT Configuration:\n";
echo "  conversion_rate: " . $bdt->conversion_rate . "\n";
echo "  buy_percent_charge: " . $bdt->buy_percent_charge . "\n";
echo "  sell_percent_charge: " . $bdt->sell_percent_charge . "\n";
echo "  percent_decrease_for_buy: " . $bdt->percent_decrease_for_buy . "\n";
echo "  percent_increase_for_sell: " . $bdt->percent_increase_for_sell . "\n";

echo "\n\nCalculation Breakdown (1 USD → BDT):\n";
$calculator = app(\App\Services\FeeCalculator::class);
$rate = $calculator->crossRate($usd, $bdt, 'buy');
echo "Rate (from crossRate): " . $rate . "\n";

$result = $calculator->calculate($usd, $bdt, "1", "buy");
echo "Final Result:\n";
echo "  Rate: " . $result['rate'] . "\n";
echo "  Fee: " . $result['fee'] . "\n";
echo "  Receive Amount: " . $result['receive_amount'] . "\n";

echo "\n\nManual Calculation:\n";
echo "Sending: 1 USD\n";
echo "Fee: 1 × " . $usd->buy_percent_charge . "% = " . (1 * $usd->buy_percent_charge / 100) . " USD\n";
echo "Net: 1 - " . (1 * $usd->buy_percent_charge / 100) . " = " . (1 - (1 * $usd->buy_percent_charge / 100)) . " USD\n";
echo "Rate: " . $rate . " BDT/USD\n";
echo "Expected Received: " . ((1 - (1 * $usd->buy_percent_charge / 100)) * (float)$rate) . " BDT\n";
