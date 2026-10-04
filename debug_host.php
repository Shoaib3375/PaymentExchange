<?php
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

\Illuminate\Support\Facades\DB::listen(function($event) {
    $conn = $event->connection;

    // Inspect the connection object internals
    $ref = new ReflectionObject($conn);
    printf("Connection class: %s\n", get_class($conn));

    // Check if it's a read connection — Laravel sets $readPdo when it uses a replica
    try {
        $readPdoProp = $ref->getProperty('readPdo');
        $readPdoProp->setAccessible(true);
        $readPdo = $readPdoProp->getValue($conn);
        printf("readPdo: %s\n", $readPdo ? 'SET (this is a read/replica PDO)' : 'null (using write PDO)');
    } catch (\Throwable $e) {
        printf("readPdo prop error: %s\n", $e->getMessage());
    }

    // Check config property directly
    try {
        $configProp = $ref->getProperty('config');
        $configProp->setAccessible(true);
        $config = $configProp->getValue($conn);
        printf("Internal config host: %s\n", json_encode($config['host'] ?? 'missing'));
        printf("Internal config read: %s\n", json_encode($config['read'] ?? 'missing'));
        printf("Internal config write: %s\n", json_encode($config['write'] ?? 'missing'));
    } catch (\Throwable $e) {
        printf("config prop error: %s\n", $e->getMessage());
    }
});

// Force a SELECT (replica) then an INSERT (primary)
echo "=== SELECT (should be replica) ===\n";
\Illuminate\Support\Facades\DB::select('SELECT COUNT(*) FROM currencies');

echo "\n=== INSERT+ROLLBACK (should be primary) ===\n";
\Illuminate\Support\Facades\DB::beginTransaction();
\Illuminate\Support\Facades\DB::insert('INSERT INTO currencies (code, name, symbol, type, status) VALUES (?,?,?,?,?) ON CONFLICT DO NOTHING',
    ['DEBUGTEST','Debug','D','crypto','inactive']);
\Illuminate\Support\Facades\DB::rollBack();
