<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Profile currencies endpoint
$t1 = microtime(true);
$currencies = App\Models\Currency::active()->orderBy('code')->get();
$t2 = microtime(true);

$payload = $currencies->map(fn($c) => [
    'id' => $c->id, 'code' => $c->code, 'name' => $c->name,
    'type' => $c->type, 'status' => $c->status, 'source' => $c->source,
    'image_path' => $c->image_path, 'rate_to_base' => $c->rate_to_base,
])->toArray();
$t3 = microtime(true);

$json = json_encode($payload);
$t4 = microtime(true);

// Profile settings
$t5 = microtime(true);
$setting = App\Services\SettingService::get('base_currency');
$t6 = microtime(true);

// Profile exchange_pairs
$t7 = microtime(true);
App\Models\ExchangePair::available()->with(['sellCurrency','buyCurrency'])->limit(10)->get();
$t8 = microtime(true);

// Profile a simple select 1
$t9 = microtime(true);
Illuminate\Support\Facades\DB::select('SELECT 1');
$t10 = microtime(true);

echo "=== Latency Profile ===\n";
echo "DB currencies query:  " . round(($t2-$t1)*1000, 1) . "ms  (" . $currencies->count() . " rows)\n";
echo "Map + toArray:        " . round(($t3-$t2)*1000, 1) . "ms\n";
echo "json_encode:          " . round(($t4-$t3)*1000, 1) . "ms  (" . strlen($json) . " bytes)\n";
echo "SettingService::get:  " . round(($t6-$t5)*1000, 1) . "ms\n";
echo "ExchangePairs (10):   " . round(($t8-$t7)*1000, 1) . "ms\n";
echo "SELECT 1 (DB ping):   " . round(($t10-$t9)*1000, 1) . "ms\n";

// Check cache state
echo "\n=== Cache State ===\n";
$cacheHit = Illuminate\Support\Facades\Cache::has('ref.currencies');
echo "currencies cache hit:  " . ($cacheHit ? "YES" : "NO (cold - first request will be slow)") . "\n";
