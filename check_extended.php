<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$total = Illuminate\Support\Facades\DB::table('map_detail_tile')->where('type', 'extended')->count();
echo "totale extended: {$total}\n";
$rows = Illuminate\Support\Facades\DB::table('map_detail_tile')
    ->select('map_detail_id', 'type', Illuminate\Support\Facades\DB::raw('count(*) as c'))
    ->where('type', 'extended')
    ->groupBy('map_detail_id', 'type')
    ->orderByDesc('c')
    ->limit(10)
    ->get();
foreach ($rows as $r) {
    echo "map_detail_id={$r->map_detail_id} type=" . var_export($r->type, true) . " count={$r->c}\n";
}
