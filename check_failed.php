<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$rows = Illuminate\Support\Facades\DB::table('failed_jobs')->orderByDesc('id')->limit(5)->get(['id', 'queue', 'failed_at']);
foreach ($rows as $r) {
    echo "id={$r->id} queue={$r->queue} failed_at={$r->failed_at}\n";
}
$last = Illuminate\Support\Facades\DB::table('failed_jobs')->orderByDesc('id')->first();
if ($last) {
    $payload = json_decode($last->payload, true);
    echo "job: " . ($payload['displayName'] ?? '?') . "\n";
    echo "attempts: " . ($payload['attempts'] ?? '?') . "\n";
    echo "maxTries: " . ($payload['maxTries'] ?? $payload['tries'] ?? '?') . "\n";
    echo "timeout: " . ($payload['timeout'] ?? '?') . "\n";
    echo substr($last->exception, 0, 1500) . "\n";
}
