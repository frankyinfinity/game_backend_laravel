<?php

namespace App\Jobs\PlayerCreated;

use App\Models\Player;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Ultimo step della registrazione player: attiva il player (active = true)
 * dopo che tutti i container sono stati creati.
 */
class ActivatePlayerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 60;

    protected $player;

    public function __construct(Player $player)
    {
        $this->player = $player;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');

        $this->player->active = true;
        $this->player->save();

        Log::info('Player attivato dopo creazione container', ['player_id' => $this->player->id]);
    }
}
