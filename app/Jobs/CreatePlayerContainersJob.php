<?php

namespace App\Jobs;

use App\Jobs\PlayerCreated\CreateMapContainerJob;
use App\Models\Entity;
use App\Models\Player;
use App\Services\DockerContainerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class CreatePlayerContainersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;

    public function __construct(
        public Player $player
    ) {}

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $player = $this->player;

        /** @var DockerContainerService $containerService */
        $containerService = app(DockerContainerService::class);
        $containerService->ensurePlayerVolume($player);

        // Pre-verifica tutte le immagini necessarie in una sola chiamata SSH
        $containerService->ensureImagesExist([
            'entity:latest',
            'map:latest',
            'player:latest',
            'objective:latest',
            'cache-sync:latest',
            'chimical-element:latest',
            'score:latest',
            'alert:latest',
            'evolution:latest',
        ]);

        // Validazione preliminare (stessa logica di createContainersForPlayer)
        $entities = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->get();

        if ($entities->isEmpty()) {
            throw new RuntimeException("Nessuna entity trovata per il player {$player->id}");
        }

        if (!$player->map_detail_id) {
            throw new RuntimeException("Nessun mapDetail trovato per il player {$player->id}");
        }

        // La creazione dei container e' delegata a job dedicati:
        // prima il map container, poi un job per ogni container rimanente,
        // e infine ActivatePlayerJob quando tutti sono pronti
        CreateMapContainerJob::dispatch($player);
    }
}
