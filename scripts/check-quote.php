<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$uuid = '28178909-3af6-40cb-9db8-65ca7bfa3ba2';
$quote = DB::table('quotes')->where('uuid', $uuid)->first();

if (!$quote) {
    echo "Quote NOT FOUND: $uuid\n";
} else {
    echo "Quote found:\n";
    echo "  status:     " . $quote->status . "\n";
    echo "  expires_at: " . $quote->expires_at . "\n";
    echo "  user_id:    " . $quote->user_id . "\n";
    echo "  sell:       " . $quote->sell_amount . " " . $quote->from_currency_id . "\n";
    echo "  buy:        " . $quote->buy_amount  . " " . $quote->to_currency_id   . "\n";
    echo "  provider:   " . $quote->provider    . "\n";
    echo "  created_at: " . $quote->created_at  . "\n";
}

// Also check for any orders linked to this quote
$order = DB::table('orders')->where('quote_id', $quote?->id ?? 0)->first();
if ($order) {
    echo "\nOrder already exists for this quote:\n";
    echo "  order uuid: " . $order->uuid . "\n";
    echo "  status:     " . $order->status . "\n";
}
