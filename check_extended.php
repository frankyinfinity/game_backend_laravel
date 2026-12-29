<?php

use App\Models\MapDetailTile;

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$detailId = 2912;
$rows = MapDetailTile::where('map_detail_id', $detailId)
    ->where('type', MapDetailTile::TYPE_EXTENDED)
    ->get(['tile_i', 'tile_j']);

$minI = PHP_INT_MAX; $maxI = PHP_INT_MIN; $minJ = PHP_INT_MAX; $maxJ = PHP_INT_MIN;
foreach ($rows as $r) {
    $minI = min($minI, $r->tile_i); $maxI = max($maxI, $r->tile_i);
    $minJ = min($minJ, $r->tile_j); $maxJ = max($maxJ, $r->tile_j);
}
echo "extended count={$rows->count()} i:[{$minI}..{$maxI}] j:[{$minJ}..{$maxJ}]\n";

$top = $rows->where('tile_i', '<', 0)->count();
$bottom = $rows->where('tile_i', '>', 7)->count();
$left = $rows->where('tile_j', '<', 0)->count();
$right = $rows->where('tile_j', '>', 24)->count();
echo "top(i<0)={$top} bottom(i>7)={$bottom} left(j<0)={$left} right(j>24)={$right}\n";
