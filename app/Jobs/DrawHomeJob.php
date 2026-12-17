<?php

namespace App\Jobs;

use App\Custom\Draw\Complex\Appbar\HomeAppbarDraw;
use App\Custom\Manipulation\ObjectCache;
use App\Custom\Manipulation\ObjectDraw;
use App\Models\DrawRequest;
use App\Models\Player;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Str;

class DrawHomeJob implements ShouldQueue
{
    use Queueable;

    private array $jobPayload;

    /**
     * Create a new job instance.
     */
    public function __construct(array $jobPayload)
    {
        $this->jobPayload = $jobPayload;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $player_id = $this->jobPayload['player_id'];

        $player = Player::find($player_id);
        if ($player === null) {
            return;
        }

        $drawItems = [];

        ObjectCache::buffer($player->actual_session_id);

        // Draw Appbar
        $appbar = new HomeAppbarDraw($player_id, $player->actual_session_id);
        foreach ($appbar->getDrawItems() as $item) {
            $objectDraw = new ObjectDraw($item, $player->actual_session_id);
            $drawItems[] = $objectDraw->get();
        }

        // Draw Sidebar (separate from appbar)
        $sidebar = $appbar->getSidebar();
        if ($sidebar) {
            foreach ($sidebar->getDrawItems() as $item) {
                $objectDraw = new ObjectDraw($item, $player->actual_session_id);
                $drawItems[] = $objectDraw->get();
            }
        }

        ObjectCache::flush($player->actual_session_id);

        $request_id = Str::random(20);
        DrawRequest::query()->create([
            'session_id' => $player->actual_session_id,
            'request_id' => $request_id,
            'player_id' => $player_id,
            'items' => $drawItems,
        ]);
    }
}
