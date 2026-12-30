<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Changemap: logga l'arrivo di un'entity su un tile extended.
 * tileI/tileJ/mapDetailId = tile di ARRIVO (cella extended).
 * dataMapDetailId/dataI/dataJ = tile SORGENTE nel MapDetail adiacente
 * (campo data del tile extended).
 * Solo log per ora: nessuna query, nessun aggiornamento.
 */
class ChangeMapJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $entityUid,
        public int $tileI,
        public int $tileJ,
        public int $mapDetailId,
        public int $dataMapDetailId,
        public int $dataI,
        public int $dataJ,
    ) {
    }

    public function handle(): void
    {
        Log::info("ChangeMapJob: entity {$this->entityUid} arrivata su tile extended ({$this->tileI},{$this->tileJ}) map_detail {$this->mapDetailId} -> sorgente map_detail {$this->dataMapDetailId} ({$this->dataI},{$this->dataJ})");
    }
}
