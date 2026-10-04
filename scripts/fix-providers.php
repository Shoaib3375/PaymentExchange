<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Show current state
echo "=== Current providers ===\n";
$providers = DB::table('providers')->get(['id','name','identifier','is_active','is_routable']);
foreach ($providers as $p) {
    echo "  [{$p->id}] {$p->identifier} — active={$p->is_active} routable={$p->is_routable}\n";
}

// Disable FixedFloat from routing
$affected = DB::table('providers')
    ->where('identifier', 'fixedfloat')
    ->update(['is_routable' => false]);

echo "\nSet fixedfloat is_routable=false (rows affected: $affected)\n";

// Show updated state
echo "\n=== Updated providers ===\n";
$providers = DB::table('providers')->get(['id','name','identifier','is_active','is_routable']);
foreach ($providers as $p) {
    echo "  [{$p->id}] {$p->identifier} — active={$p->is_active} routable={$p->is_routable}\n";
}
