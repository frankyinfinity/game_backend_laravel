<?php

namespace App\Jobs;

use App\Jobs\PlayerCreated\InitializePlayerResourcesJob;
use App\Models\Player;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Orchestratore della registrazione player: la logica e' suddivisa in
 * sotto-job nella cartella App\Jobs\PlayerCreated, eseguiti in sequenza
 * (ogni job dispatcha il successivo al termine del proprio handle).
 */
class PlayerCreatedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    protected $player;

    protected $registrationData;

    /**
     * Create a new job instance.
     */
    public function __construct(Player $player, ?array $registrationData = null)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        ini_set('memory_limit', '-1');

        InitializePlayerResourcesJob::dispatch($this->player, $this->registrationData);
    }
}
