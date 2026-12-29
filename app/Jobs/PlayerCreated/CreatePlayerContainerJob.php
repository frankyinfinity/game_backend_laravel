<?php

namespace App\Jobs\PlayerCreated;

use App\Jobs\PlayerCreated\ActivatePlayerJob;
use App\Models\Entity;
use App\Models\MapDetail;
use App\Models\Player;
use App\Services\DockerContainerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Crea un singolo container Docker del player (entity, player, objective,
 * cache-sync, chimical-element, score, alert, evolution).
 * Quando tutti i container del player sono stati creati, dispatcha
 * ActivatePlayerJob per completare la registrazione.
 */
class CreatePlayerContainerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TYPE_ENTITY = 'entity';
    public const TYPE_PLAYER = 'player';
    public const TYPE_OBJECTIVE = 'objective';
    public const TYPE_CACHE_SYNC = 'cache_sync';
    public const TYPE_CHIMICAL_ELEMENT = 'chimical_element';
    public const TYPE_SCORE = 'score';
    public const TYPE_ALERT = 'alert';
    public const TYPE_EVOLUTION = 'evolution';

    public $timeout = 300; // 5 minutes

    /**
     * Chiave cache con il numero di container ancora da creare per player.
     */
    public static function pendingKey(int $playerId): string
    {
        return 'player_created_containers_pending_' . $playerId;
    }

    protected $player;

    protected $type;

    protected $entityId;

    public function __construct(Player $player, string $type, ?int $entityId = null)
    {
        $this->player = $player;
        $this->type = $type;
        $this->entityId = $entityId;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $player = $this->player;
        $service = app(DockerContainerService::class);

        $mapDetail = MapDetail::query()->find($player->map_detail_id);
        if (!$mapDetail) {
            throw new RuntimeException("Nessun mapDetail trovato per il player {$player->id}");
        }

        switch ($this->type) {
            case self::TYPE_ENTITY:
                $entity = Entity::query()->find($this->entityId);
                if (!$entity) {
                    throw new RuntimeException("Entity {$this->entityId} non trovata per il player {$player->id}");
                }
                // La ws_port del map container viene risolta dal service
                // (resolveMapWsPort) se non passata esplicitamente
                $service->createEntityContainer($entity, $player->id, false);
                break;

            case self::TYPE_PLAYER:
                $service->createPlayerContainer($player, false);
                break;

            case self::TYPE_OBJECTIVE:
                $service->createObjectiveContainer($player, false);
                break;

            case self::TYPE_CACHE_SYNC:
                $service->createCacheSyncContainer($player, false);
                break;

            case self::TYPE_CHIMICAL_ELEMENT:
                $service->createChimicalElementContainer($mapDetail, $player->id, false);
                break;

            case self::TYPE_SCORE:
                $service->createScoreContainer($player, false);
                break;

            case self::TYPE_ALERT:
                $service->createAlertContainer($player, false);
                break;

            case self::TYPE_EVOLUTION:
                $service->createEvolutionContainer($player, false);
                break;

            default:
                throw new RuntimeException("Tipo container sconosciuto: {$this->type}");
        }

        // Decrementa il contatore dei container pendenti; quando arriva a zero
        // tutti i container sono creati e si attiva il player
        $remaining = Cache::decrement(self::pendingKey($player->id));
        if ($remaining !== null && $remaining <= 0) {
            Cache::forget(self::pendingKey($player->id));
            ActivatePlayerJob::dispatch($player);
        }
    }
}
