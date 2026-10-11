<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$hosts = ['db', 'db-replica-1', 'db-replica-2'];

echo "=== DB Reads Cache Keys ===\n";
foreach ($hosts as $host) {
    $readsKey = App\Services\CacheService::dbReadsKey($host);
    $roleKey  = App\Services\CacheService::dbRoleKey($host);
    $reads = Cache::get($readsKey, 'NOT SET');
    $role  = Cache::get($roleKey, 'NOT SET');
    echo "$host: reads=$reads  role=$role\n";
    echo "  reads key: $readsKey\n";
    echo "  role key:  $roleKey\n";
}

echo "\n=== Testing Cache::increment ===\n";
$testKey = 'metrics:db_reads:test-host';
Cache::increment($testKey, 5);
$val = Cache::get($testKey, 'NOT SET');
echo "After increment(5): $val\n";
Cache::forget($testKey);

echo "\n=== All metrics:db_reads:* keys in Redis ===\n";
try {
    $redis  = Illuminate\Support\Facades\Redis::connection('default');
    $prefix = config('cache.prefix', '');
    $keys   = $redis->keys("{$prefix}metrics:db_reads:*");
    if (empty($keys)) {
        echo "NO keys found — DbReplicaLogger hasn't run or reads=0\n";
    } else {
        foreach ($keys as $key) {
            echo "$key = " . $redis->get($key) . "\n";
        }
    }
} catch (\Throwable $e) {
    echo "Redis error: " . $e->getMessage() . "\n";
}
