<?php

namespace App\Jobs\PlayerCreated;

use App\Jobs\CreatePlayerContainersJob;
use App\Models\Player;
use App\Services\EntityCreationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Crea tutte le tabelle per l'entity del player tramite EntityCreationService
 * (accetta in ingresso SOLO $i e $j) e poi avvia i container.
 */
class CreatePlayerEntityTablesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    protected $player;

    protected $registrationData;

    public function __construct(Player $player, ?array $registrationData = null)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        $player = $this->player;

        // Crea tutte le tabelle per l'entity del player:
        // il service accetta in ingresso SOLO $i e $j
        $entityCreationService = new EntityCreationService($player);
        $entityCreationService->createAllTablesForEntity(
            (int) ($this->registrationData['tile_i'] ?? 0),
            (int) ($this->registrationData['tile_j'] ?? 0)
        );

        // Avvia i container del player
        CreatePlayerContainersJob::dispatch($player);
    }
}
