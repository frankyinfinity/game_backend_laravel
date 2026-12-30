<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// extended con coordinate dentro la griglia [0, grid_height) x [0, grid_width)
$rows = Illuminate\Support\Facades\DB::table('map_detail_tile as t')
    ->join('map_detail as d', 'd.id', '=', 't.map_detail_id')
    ->where('t.type', 'extended')
    ->where('t.tile_i', '>=', 0)
    ->where('t.tile_j', '>=', 0)
    ->whereColumn('t.tile_i', '<', 'd.grid_height')
    ->whereColumn('t.tile_j', '<', 'd.grid_width')
    ->select('t.map_detail_id', 't.tile_i', 't.tile_j', 'd.grid_height', 'd.grid_width')
    ->limit(20)
    ->get();
echo "extended dentro griglia: " . $rows->count() . "\n";
foreach ($rows as $r) {
    echo "md={$r->map_detail_id} i={$r->tile_i} j={$r->tile_j} grid={$r->grid_height}x{$r->grid_width}\n";
}
