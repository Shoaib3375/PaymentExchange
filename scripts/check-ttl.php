<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

echo "TTL from config: " . config('exchange.quote_ttl_seconds') . "\n";
echo "TTL from env:    " . env('DEFAULT_QUOTE_TTL_SECONDS') . "\n";
