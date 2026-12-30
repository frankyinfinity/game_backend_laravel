<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Illuminate\Support\Facades\DB::table('jobs')->delete();
echo 'jobs: ' . Illuminate\Support\Facades\DB::table('jobs')->count() . PHP_EOL;
Illuminate\Support\Facades\DB::table('failed_jobs')->delete();
echo 'failed_jobs svuotata' . PHP_EOL;
