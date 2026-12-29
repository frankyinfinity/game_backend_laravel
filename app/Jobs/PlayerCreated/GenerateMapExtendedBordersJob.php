<?php

namespace App\Jobs\PlayerCreated;

use App\Models\MapDetail;
use App\Models\Player;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Dispatcha un GenerateMapDetailExtendedBorderJob per ogni MapDetail della
 * mappa del player. Il contatore in cache permette all'ultimo job completato
 * di dispatchare InitializePlayerProfileJob.
 */
class GenerateMapExtendedBordersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    /**
     * Chiave cache con il map_detail_id di spawn del player (quello risolto
     * da BuildPlayerMapJob), da passare a InitializePlayerProfileJob quando
     * tutti i bordi extended sono pronti.
     */
    public static function spawnKey(int $mapId): string
    {
        return 'player_created_extended_borders_spawn_' . $mapId;
    }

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
        if (!$mapDetail) {
            InitializePlayerProfileJob::dispatch($this->player, $this->registrationData, null);
            return;
        }

        $mapId = (int) $mapDetail->map_id;
        $detailIds = MapDetail::where('map_id', $mapId)->pluck('id')->all();

        if (empty($detailIds)) {
            InitializePlayerProfileJob::dispatch($this->player, $this->registrationData, $this->mapDetailId);
            return;
        }

        // Contatore dei MapDetail da elaborare: l'ultimo job completato
        // dispatchera' InitializePlayerProfileJob
        Cache::put(GenerateMapDetailExtendedBorderJob::pendingKey($mapId), count($detailIds), 3600);

        // map_detail_id di spawn del player: NON e' quello del detail in
        // lavorazione, va conservato a parte per InitializePlayerProfileJob
        Cache::put(self::spawnKey($mapId), $this->mapDetailId, 3600);

        // Dispatch di tutti i job: il limite di concorrenza (4 alla volta)
        // e' gestito da GenerateMapDetailExtendedBorderJob con un semaforo
        // in cache, cosi' i MapDetail partono appena si libera uno slot.
        foreach ($detailIds as $detailId) {
            GenerateMapDetailExtendedBorderJob::dispatch(
                $this->player,
                $this->registrationData,
                (int) $detailId,
                $mapId
            );
        }
    }
}
