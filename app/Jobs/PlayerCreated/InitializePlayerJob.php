<?php

namespace App\Jobs\PlayerCreated;

use App\Jobs\PlayerCreated\CloneObjectiveStructureJob;
use App\Jobs\PlayerCreated\CloneRuleChimicalElementsJob;
use App\Models\Player;
use App\Models\PlayerHasScore;
use App\Models\Score;
use App\Models\Specie;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Inizializza il player con i dati di registrazione: map_detail_id,
 * PlayerHasScore e Specie (LUCA).
 * In coda al termine dispatcha CloneRuleChimicalElementsJob.
 */
class InitializePlayerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    protected $player;

    protected $registrationData;

    protected $mapDetailId;

    public function __construct(Player $player, ?array $registrationData, ?int $mapDetailId)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
        $this->mapDetailId = $mapDetailId;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        $player = $this->player;

        $this->initializePlayerWithRegistrationData($player, $this->mapDetailId);

        CloneRuleChimicalElementsJob::dispatch($player, $this->registrationData);
    }

    /**
     * Initialize player with registration data.
     */
    protected function initializePlayerWithRegistrationData(Player $player, ?int $mapDetailId = null): void
    {
        $data = $this->registrationData;
        if (!$data) {
            return;
        }

        // Update Player con map_detail_id (la Map e' gia' stata creata in CreatePlayerMapJob)
        $player->update([
            'map_detail_id' => $mapDetailId,
        ]);

        // Create Player Scores
        $scores = Score::all();
        foreach ($scores as $score) {
            PlayerHasScore::query()->create([
                'player_id' => $player->id,
                'score_id' => $score->id,
            ]);
        }

        // Create Specie (LUCA) per il player: verrà usata da EntityCreationService
        // per creare l'entity con tutte le sue tabelle (in CreateEntityTablesJob)
        Specie::query()->create([
            'player_id' => $player->id,
            'name' => $data['name_specie'],
            'luca' => true,
        ]);
    }
}
