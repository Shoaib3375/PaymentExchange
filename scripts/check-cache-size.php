<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$cached = Cache::get('ref.currencies');
if ($cached) {
    $json = json_encode($cached);
    echo "Cache hit: YES\n";
    echo "Cached payload size: " . number_format(strlen($json)) . " bytes (" . round(strlen($json)/1024, 1) . " KB)\n";
    echo "Currency count: " . count($cached['data'] ?? $cached) . "\n";
} else {
    echo "Cache hit: NO (cold)\n";
}

// Test direct PHP response time from inside container
$t1 = microtime(true);
$response = file_get_contents('http://localhost:8000/api/v1/currencies');
$t2 = microtime(true);
echo "Internal HTTP /currencies: " . round(($t2-$t1)*1000, 1) . "ms  (" . number_format(strlen($response)) . " bytes)\n";

// Test health
$t3 = microtime(true);
file_get_contents('http://localhost:8000/api/v1/health');
$t4 = microtime(true);
echo "Internal HTTP /health:     " . round(($t4-$t3)*1000, 1) . "ms\n";

// Test simple route
$t5 = microtime(true);
file_get_contents('http://localhost:8000/up');
$t6 = microtime(true);
echo "Internal HTTP /up:         " . round(($t6-$t5)*1000, 1) . "ms\n";
