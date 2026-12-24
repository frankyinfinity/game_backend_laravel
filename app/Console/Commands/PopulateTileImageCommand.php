<?php

namespace App\Console\Commands;

use App\Models\Tile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PopulateTileImageCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:populate-tile-image {--force : Sovrascrive anche i tile che hanno gia\' un image}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Popola il campo image (nome file) per i Tile che hanno un\'immagine salvata';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $force = (bool) $this->option('force');

        $query = Tile::query();
        if (!$force) {
            $query->whereNull('image');
        }

        $tiles = $query->get();
        if ($tiles->isEmpty()) {
            $this->info('Nessun tile da aggiornare.');
            return self::SUCCESS;
        }

        $this->info("Trovati {$tiles->count()} tile da verificare...");

        $bar = $this->output->createProgressBar($tiles->count());
        $bar->start();

        $count = 0;
        foreach ($tiles as $tile) {
            $imageName = $tile->id . '.png';

            // L'immagine e' salvata su due dischi: 'tile' (uploads/tiles)
            // e 'public' (public/tiles, servita via /storage/tiles/)
            $exists = Storage::disk('tile')->exists($imageName)
                || Storage::disk('public')->exists('tiles/' . $imageName);

            if ($exists) {
                $tile->update(['image' => $imageName]);
                $count++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Fatti {$count} aggiornamenti (i tile senza immagine restano con image = NULL).");

        return self::SUCCESS;
    }
}
