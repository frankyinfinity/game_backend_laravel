<?php

namespace App\Jobs;

use App\Jobs\PlayerCreated\ActivatePlayerJob;
use App\Models\Player;
use App\Services\DockerContainerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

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

        /** @var DockerContainerService $containerService */
        $containerService = app(DockerContainerService::class);
        $containerService->createContainersForPlayer($this->player);

        // Attivazione del player in un job dedicato (ultimo step della catena)
        ActivatePlayerJob::dispatch($this->player);
    }
}

