<?php

namespace App\Console\Commands;

use App\Models\Tile;
use Illuminate\Console\Command;

class BackfillExtendedTileIdCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tile:backfill-extended-tile-id {--force : Sovrascrive anche i tile che hanno gia\' un tile_id}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Popola tile_id sui tile extended esistenti, estraendolo dal nome immagine extended_{id}.png';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $force = (bool) $this->option('force');

        $query = Tile::query()->where('state', Tile::STATE_EXTENDED);
        if (!$force) {
            $query->whereNull('tile_id');
        }

        $tiles = $query->get();
        if ($tiles->isEmpty()) {
            $this->info('Nessun tile extended da aggiornare.');
            return self::SUCCESS;
        }

        $this->info("Trovati {$tiles->count()} tile extended da verificare...");

        $bar = $this->output->createProgressBar($tiles->count());
        $bar->start();

        $count = 0;
        $skipped = 0;
        foreach ($tiles as $tile) {
            // L'immagine extended e' sempre extended_{id_origine}.png
            if ($tile->image && preg_match('/^extended_(\d+)\.png$/', $tile->image, $m)) {
                $sourceId = (int) $m[1];
                if (Tile::query()->where('id', $sourceId)->exists()) {
                    $tile->update(['tile_id' => $sourceId]);
                    $count++;
                } else {
                    $skipped++;
                }
            } else {
                $skipped++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Fatti {$count} aggiornamenti, {$skipped} saltati (immagine non conforme o tile origine inesistente).");

        return self::SUCCESS;
    }
}
