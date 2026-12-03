<?php

namespace App\Console\Commands;

use App\Custom\Draw\Complex\SelectLocationDraw;
use App\Custom\Manipulation\ObjectCache;
use App\Custom\Manipulation\ObjectClear;
use App\Custom\Manipulation\ObjectDraw;
use App\Models\DrawRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class TestDrawCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = "test:draw {--player-id=1 : Player ID to send draw events to}";

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = "Send test draw events to the test page - SelectLocationDraw only";

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $requestId = Str::uuid()->toString();
        $sessionId = "test_session_fixed";

        $eventPlayerId = (int) $this->option('player-id');

        ObjectCache::buffer($sessionId);

        $drawItems = [];

        // Cancella gli oggetti precedenti
        $existingObjects = ObjectCache::all($sessionId);
        foreach ($existingObjects as $uid => $object) {
            $objectClear = new ObjectClear($uid, $sessionId);
            $drawItems[] = $objectClear->get();
        }

        ObjectCache::clear($sessionId);

        // SelectLocationDraw: pulsante 'Locazione' che apre una modaldraw vuota ad ogni click
        $selectLocation = new SelectLocationDraw('select_location', $eventPlayerId);
        $selectLocation->setOrigin(50, 50);
        $selectLocation->setModalOrigin(220, 50); // Subito a destra del pulsante
        $selectLocation->setModalSize(1000, 650);
        $selectLocation->setScreenSize(1280, 720);
        $selectLocation->build();

        foreach ($selectLocation->getDrawItems() as $slItem) {
            $drawItems[] = (new ObjectDraw($slItem->buildJson(), $sessionId))->get();
        }

        $this->info("Generated " . count($drawItems) . " test draw items (SelectLocationDraw).");

        ObjectCache::flush($sessionId);

        $this->info("Total draw items: " . count($drawItems));

        DrawRequest::query()->create([
            "session_id" => $sessionId,
            "request_id" => $requestId,
            "player_id" => $eventPlayerId,
            "items" => json_encode($drawItems),
        ]);

        $this->info("Test draw event sent. Check the /test page.");
    }
}
