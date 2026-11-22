<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$results = DB::select("SELECT pid, state, left(query, 100) as q FROM pg_stat_activity WHERE datname = 'paymentexchange_test'");
foreach ($results as $r) {
    echo "PID: {$r->pid} | STATE: {$r->state} | Q: {$r->q}\n";
}
