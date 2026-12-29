<?php

namespace App\Jobs\PlayerCreated;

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
 * Crea il map container del player (PRIMA degli entity, che hanno bisogno
 * della sua ws_port) e poi dispatcha un CreatePlayerContainerJob per ogni
 * container rimanente. Il contatore in cache permette all'ultimo job
 * completato di dispatchare ActivatePlayerJob.
 */
class CreateMapContainerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    protected $player;

    public function __construct(Player $player)
    {
        $this->player = $player;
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

        // Crea PRIMA il map container: le entity hanno bisogno della sua ws_port reale
        $service->createMapContainer($mapDetail, $player->id, false);

        // Prepara la lista dei container rimanenti: un job per ognuno
        $jobs = [];

        $entities = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->get();

        foreach ($entities as $entity) {
            $jobs[] = [CreatePlayerContainerJob::TYPE_ENTITY, $entity->id];
        }

        $jobs[] = [CreatePlayerContainerJob::TYPE_PLAYER, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_OBJECTIVE, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_CACHE_SYNC, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_CHIMICAL_ELEMENT, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_SCORE, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_ALERT, null];
        $jobs[] = [CreatePlayerContainerJob::TYPE_EVOLUTION, null];

        // Contatore dei container da creare: l'ultimo job completato
        // dispatchera' ActivatePlayerJob
        Cache::put(CreatePlayerContainerJob::pendingKey($player->id), count($jobs), 3600);

        foreach ($jobs as [$type, $entityId]) {
            CreatePlayerContainerJob::dispatch($player, $type, $entityId);
        }
    }
}
