<?php

namespace App\Console\Commands;

use App\Models\Tile;
use App\Services\ExtendedTileImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ExtendedTileSampleCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tile:extended-sample {id : ID del tile di cui generare l\'immagine di esempio}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Genera un\'immagine di esempio extended_{id}.png (griglia diagonale nera) per conferma visiva';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $tile = Tile::query()->find($this->argument('id'));
        if (!$tile) {
            $this->error('Tile non trovato.');
            return self::FAILURE;
        }

        $sourceName = $tile->image ?: ($tile->id . '.png');
        $sourcePath = null;
        if (Storage::disk('tile')->exists($sourceName)) {
            $sourcePath = Storage::disk('tile')->path($sourceName);
        } elseif (Storage::disk('public')->exists('tiles/' . $sourceName)) {
            $sourcePath = Storage::disk('public')->path('tiles/' . $sourceName);
        }

        if ($sourcePath === null) {
            $this->error("Nessuna immagine trovata per il tile {$tile->id} (cercato: {$sourceName}).");
            return self::FAILURE;
        }

        $outName = 'extended_sample_' . $tile->id . '.png';
        $tmpDest = tempnam(sys_get_temp_dir(), 'ext_sample_') . '.png';

        if (!ExtendedTileImage::applyDiagonalGrid($sourcePath, $tmpDest)) {
            @unlink($tmpDest);
            $this->error('Impossibile generare l\'immagine (formato non supportato?).');
            return self::FAILURE;
        }

        Storage::disk('public')->put('tiles/' . $outName, file_get_contents($tmpDest));
        @unlink($tmpDest);

        $this->info("Immagine di esempio generata: /storage/tiles/{$outName}");
        $this->line("Sorgente: {$sourceName}");

        return self::SUCCESS;
    }
}
