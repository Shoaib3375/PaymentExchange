<?php
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/bootstrap/app.php';

use App\Models\Currency;
use App\Models\PaymentProvider;

echo "=== CURRENCIES ===\n";
foreach(Currency::all() as $currency) {
    echo "{$currency->id} - {$currency->code} - {$currency->name}\n";
}

echo "\n=== PAYMENT PROVIDERS ===\n";
foreach(PaymentProvider::with('currency')->get() as $provider) {
    $status = $provider->status ? 'Active' : 'Inactive';
    $currencyCode = $provider->currency ? $provider->currency->code : 'No Currency';
    echo "{$provider->id} - {$provider->name} ({$provider->code}) - {$currencyCode} - {$status}\n";
}