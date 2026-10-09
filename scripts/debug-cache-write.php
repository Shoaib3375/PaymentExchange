<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$key = App\Services\CacheService::dbReadsKey('db-replica-2');
echo "Writing to key: $key\n";
echo "Cache default store: " . config('cache.default') . "\n";
echo "Cache prefix: " . config('cache.prefix') . "\n";

// Try writing
$result = Cache::increment($key, 5);
echo "Cache::increment result: $result\n";

// Try reading back
$readback = Cache::get($key);
echo "Cache::get readback: $readback\n";

// Check Redis directly
$redis = Illuminate\Support\Facades\Redis::connection('cache');
$redisPrefix = config('database.redis.options.prefix', '');
$cachePrefix = config('cache.prefix', '');
$fullKey = $redisPrefix . $cachePrefix . $key;
echo "Full Redis key: $fullKey\n";
$rawVal = $redis->get($fullKey);
echo "Redis direct GET: $rawVal\n";

// List keys matching pattern
$keys = $redis->keys($redisPrefix . $cachePrefix . 'metrics:db_reads:*');
echo "Matching keys: " . implode(', ', $keys) . "\n";
