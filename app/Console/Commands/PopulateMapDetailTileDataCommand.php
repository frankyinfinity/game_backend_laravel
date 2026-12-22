<?php

namespace App\Console\Commands;

use App\Models\MapDetailTile;
use Illuminate\Console\Command;

class PopulateMapDetailTileDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:populate-map-detail-tile-data {--force : Sovrascrive anche i tile che hanno gia\' un data}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Popola il campo data (JSON con i, j, map_detail_id) per i MapDetailTile esistenti';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $force = (bool) $this->option('force');

        $query = MapDetailTile::query();
        if (!$force) {
            $query->whereNull('data');
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->info('Nessun tile da aggiornare.');
            return self::SUCCESS;
        }

        $this->info("Trovati {$total} tile da aggiornare...");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $count = 0;
        // chunkById per non caricare tutti i tile in memoria
        $query->orderBy('id')->chunkById(500, function ($tiles) use (&$count, $bar) {
            foreach ($tiles as $tile) {
                $tile->update([
                    'data' => [
                        'i' => (int) $tile->tile_i,
                        'j' => (int) $tile->tile_j,
                        'map_detail_id' => (int) $tile->map_detail_id,
                    ],
                ]);
                $count++;
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info("Fatti {$count} aggiornamenti.");

        return self::SUCCESS;
    }
}
