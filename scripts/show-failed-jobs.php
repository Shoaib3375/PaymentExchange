<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$jobs = DB::table('failed_jobs')->orderBy('failed_at', 'desc')->get();
foreach ($jobs as $j) {
    $p = json_decode($j->payload, true);
    echo '--- ' . $j->uuid . ' (' . $j->failed_at . ') ---' . PHP_EOL;
    echo 'Job: ' . ($p['displayName'] ?? '?') . PHP_EOL;
    echo 'Exception: ' . substr($j->exception, 0, 600) . PHP_EOL . PHP_EOL;
}
