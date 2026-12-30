<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$md = Illuminate\Support\Facades\DB::table('map_detail')->where('id', 3513)->first();
echo "grid_height={$md->grid_height} grid_width={$md->grid_width}\n";

$normal = Illuminate\Support\Facades\DB::table('map_detail_tile')
    ->where('map_detail_id', 3513)->where('type', 'normal')
    ->selectRaw('min(tile_i) mini, max(tile_i) maxi, min(tile_j) minj, max(tile_j) maxj')
    ->first();
echo "normal: i [{$normal->mini}..{$normal->maxi}] j [{$normal->minj}..{$normal->maxj}]\n";

$ext = Illuminate\Support\Facades\DB::table('map_detail_tile')
    ->where('map_detail_id', 3513)->where('type', 'extended')
    ->selectRaw('min(tile_i) mini, max(tile_i) maxi, min(tile_j) minj, max(tile_j) maxj')
    ->first();
echo "extended: i [{$ext->mini}..{$ext->maxi}] j [{$ext->minj}..{$ext->maxj}]\n";
