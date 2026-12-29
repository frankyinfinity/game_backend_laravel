<?php

namespace App\Jobs\PlayerCreated;

use App\Jobs\PlayerCreated\InitializePlayerProfileJob;
use App\Models\MapDetail;
use App\Models\Player;
use App\Services\ExtendedBorderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Genera il bordo di tile extended attorno a ogni MapDetail della mappa
 * del player, in base alle regioni adiacenti.
 * In coda al termine dispatcha InitializePlayerJob.
 */
class GenerateMapExtendedBordersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    protected $player;

    protected $registrationData;

    protected $mapDetailId;

    public function __construct(Player $player, ?array $registrationData, int $mapDetailId)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
        $this->mapDetailId = $mapDetailId;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');

        $mapDetail = MapDetail::find($this->mapDetailId);
        if ($mapDetail) {
            app(ExtendedBorderService::class)->processMap((int) $mapDetail->map_id);
        }

        InitializePlayerProfileJob::dispatch($this->player, $this->registrationData, $this->mapDetailId);
    }
}
