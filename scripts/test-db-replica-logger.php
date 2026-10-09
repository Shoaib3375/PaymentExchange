<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Simulate what DbReplicaLogger does — listen to queries and track host
$stats = ['reads' => 0, 'writes' => 0, 'primary' => 0, 'replica' => 0,
          'replica_hosts' => [], 'total_ms' => 0.0, 'last_host' => null, 'last_role' => null];

DB::listen(function ($event) use (&$stats) {
    $isRead = stripos(ltrim($event->sql), 'SELECT') === 0;
    
    $middleware = new App\Http\Middleware\DbReplicaLogger();
    $ref = new ReflectionObject($middleware);
    $resolveMethod = $ref->getMethod('resolveHostInfo');
    $resolveMethod->setAccessible(true);
    $info = $resolveMethod->invoke($middleware, $event->connection);
    
    $host = $info['host'];
    $role = $info['is_read'] ? 'replica' : 'primary';
    
    if ($isRead) $stats['reads']++;
    else $stats['writes']++;
    
    $stats['total_ms'] += $event->time;
    $stats['last_host'] = $host;
    $stats['last_role'] = $role;
    
    echo "Query: " . substr($event->sql, 0, 60) . "\n";
    echo "  host=$host  role=$role  isRead=" . ($isRead ? 'yes' : 'no') . "\n";
});

// Run a query that hits the replica
echo "Running SELECT query...\n";
$result = DB::table('currencies')->where('status', 'active')->limit(1)->get();
echo "\nStats: reads={$stats['reads']} writes={$stats['writes']} last_host={$stats['last_host']} last_role={$stats['last_role']}\n";

// Test the accumulate function
if ($stats['last_host'] && $stats['reads'] > 0) {
    echo "\nWould accumulate: host={$stats['last_host']} role={$stats['last_role']} reads={$stats['reads']}\n";
    
    $readsKey = App\Services\CacheService::dbReadsKey($stats['last_host']);
    Cache::increment($readsKey, $stats['reads']);
    $stored = Cache::get($readsKey);
    echo "Stored in Redis: $readsKey = $stored\n";
} else {
    echo "\nWould NOT accumulate: last_host={$stats['last_host']} reads={$stats['reads']}\n";
}
