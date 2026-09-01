<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Simulate what the API returns for currencies
$currencies = \App\Models\Currency::where('status', 'active')->take(5)->get();
foreach ($currencies as $c) {
    $resource = new \App\Http\Resources\CurrencyResource($c);
    $arr = $resource->toArray(request());
    echo $c->code . ' source_in_model=' . ($c->source ?? 'NULL') . ' source_in_resource=' . ($arr['source'] ?? 'NOT IN RESOURCE') . PHP_EOL;
}

echo PHP_EOL . "Classic count in DB: " . \App\Models\Currency::where('source','classic')->count() . PHP_EOL;
echo "Live count in DB: "    . \App\Models\Currency::where('source','live')->count() . PHP_EOL;
echo "NULL source count: "   . \App\Models\Currency::whereNull('source')->count() . PHP_EOL;
