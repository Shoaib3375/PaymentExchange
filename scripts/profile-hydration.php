<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

// Method 1: Full Eloquent model hydration (current approach)
$t1 = microtime(true);
$rows1 = App\Models\Currency::active()->orderBy('code')->get();
$t2 = microtime(true);
echo "Full Eloquent hydration (" . $rows1->count() . " models): " . round(($t2-$t1)*1000,1) . "ms\n";

// Method 2: select only needed columns
$t3 = microtime(true);
$rows2 = App\Models\Currency::active()
    ->select(['id','code','name','symbol','type','status','source','image_path',
              'rate_to_base','conversion_rate','available_for_sell','available_for_buy',
              'min_sell','max_sell','min_buy','max_buy','instruction'])
    ->orderBy('code')
    ->get();
$t4 = microtime(true);
echo "Selective columns (" . $rows2->count() . " models): " . round(($t4-$t3)*1000,1) . "ms\n";

// Method 3: Raw DB query (no model hydration)
$t5 = microtime(true);
$rows3 = Illuminate\Support\Facades\DB::table('currencies')
    ->where('status', 'active')
    ->select(['id','code','name','symbol','type','status','source','image_path','rate_to_base'])
    ->orderBy('code')
    ->get();
$t6 = microtime(true);
echo "Raw DB::table (" . $rows3->count() . " rows): " . round(($t6-$t5)*1000,1) . "ms\n";

// Method 4: toBase() — bypasses model but keeps query builder
$t7 = microtime(true);
$rows4 = App\Models\Currency::active()
    ->select(['id','code','name','type','source','rate_to_base','image_path'])
    ->orderBy('code')
    ->toBase()
    ->get();
$t8 = microtime(true);
echo "toBase() no hydration (" . count($rows4) . " rows): " . round(($t8-$t7)*1000,1) . "ms\n";
