<?php
require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$calculator = app(\App\Services\FeeCalculator::class);

// Test: 1 BDT → EUR
$from = \App\Models\Currency::find(3); // BDT
$to = \App\Models\Currency::find(2);   // EUR

echo "Test: 1 BDT → EUR\n";
echo "From (BDT): conversion_rate = " . $from->conversion_rate . ", buy_fixed_charge = " . $from->buy_fixed_charge . "\n";
echo "To (EUR): conversion_rate = " . $to->conversion_rate . "\n";

try {
    $result = $calculator->calculate($from, $to, "1", "buy");
    echo "  Rate: " . $result['rate'] . "\n";
    echo "  Fee: " . $result['fee'] . "\n";
    echo "  Receive: " . $result['receive_amount'] . "\n";
} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

