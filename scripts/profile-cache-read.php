<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Profile cache read of 1.2MB payload
$t1 = microtime(true);
$cached = Cache::get('ref.currencies');
$t2 = microtime(true);

$t3 = microtime(true);
$json = json_encode($cached);
$t4 = microtime(true);

echo "Cache GET (Redis deserialize 1.2MB): " . round(($t2-$t1)*1000,1) . "ms\n";
echo "json_encode of array:                " . round(($t4-$t3)*1000,1) . "ms\n";
echo "Payload size:                        " . number_format(strlen($json)) . " bytes\n";

// What if we cached raw JSON instead of PHP array?
$t5 = microtime(true);
Cache::put('test_json', $json, 60);
$t6 = microtime(true);
$cachedJson = Cache::get('test_json');
$t7 = microtime(true);
echo "\nIf we cached raw JSON string:\n";
echo "  PUT 1.2MB string to Redis: " . round(($t6-$t5)*1000,1) . "ms\n";
echo "  GET 1.2MB string from Redis: " . round(($t7-$t6)*1000,1) . "ms (no PHP deserialize needed)\n";
