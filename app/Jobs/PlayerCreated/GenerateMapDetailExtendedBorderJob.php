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
use Illuminate\Support\Facades\Cache;

/**
 * Genera il bordo extended di un singolo MapDetail della mappa del player.
 * Quando tutti i MapDetail della mappa sono stati elaborati, dispatcha
 * InitializePlayerProfileJob per continuare la catena di registrazione.
 */
class GenerateMapDetailExtendedBorderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    /**
     * Numero massimo di job eseguiti in contemporanea per la stessa mappa.
     */
    public const MAX_CONCURRENT = 4;

    /**
     * Chiave cache con il numero di MapDetail ancora da elaborare per mappa.
     */
    public static function pendingKey(int $mapId): string
    {
        return 'player_created_extended_borders_pending_' . $mapId;
    }

    /**
     * Chiave cache del semaforo: slot occupati in questo momento per mappa.
     */
    public static function slotKey(int $mapId): string
    {
        return 'player_created_extended_borders_slots_' . $mapId;
    }

    protected $player;

    protected $registrationData;

    protected $mapDetailId;

    protected $mapId;

    public function __construct(Player $player, ?array $registrationData, int $mapDetailId, int $mapId)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
        $this->mapDetailId = $mapDetailId;
        $this->mapId = $mapId;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');

        // Semaforo: al massimo MAX_CONCURRENT job in contemporanea per mappa.
        // Se non c'e' uno slot libero il job si rimette in coda e riprova.
        $slotKey = self::slotKey($this->mapId);
        if (!Cache::has($slotKey)) {
            Cache::put($slotKey, 0, 3600);
        }
        if ((int) Cache::get($slotKey) >= self::MAX_CONCURRENT) {
            $this->release(5);
            return;
        }
        Cache::increment($slotKey);

        try {
            $mapDetail = MapDetail::find($this->mapDetailId);
            if ($mapDetail) {
                app(ExtendedBorderService::class)->processDetail($mapDetail, $this->mapId);
            }
        } finally {
            Cache::decrement($slotKey);
        }

        // Decrementa il contatore dei MapDetail pendenti; quando arriva a zero
        // tutti i bordi extended sono pronti e si continua la catena.
        // Il map_detail_id da salvare sul player e' quello di SPAWN (cache),
        // non quello del detail appena elaborato.
        $remaining = Cache::decrement(self::pendingKey($this->mapId));
        if ($remaining !== null && $remaining <= 0) {
            Cache::forget(self::pendingKey($this->mapId));
            $spawnMapDetailId = Cache::pull(GenerateMapExtendedBordersJob::spawnKey($this->mapId));
            InitializePlayerProfileJob::dispatch(
                $this->player,
                $this->registrationData,
                $spawnMapDetailId !== null ? (int) $spawnMapDetailId : null
            );
        }
    }
}
