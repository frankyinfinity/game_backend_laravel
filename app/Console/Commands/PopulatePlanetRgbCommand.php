<?php

namespace App\Console\Commands;

use App\Models\Planet;
use Illuminate\Console\Command;

class PopulatePlanetRgbCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:populate-planet-rgb {--force : Sovrascrive anche i pianeti che hanno gia\' un rgb}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Popola il campo rgb (formato r,g,b) per i pianeti che non ce l\'hanno';

    /**
     * Palette coerente con StarSystemDraw::PLANET_COLORS.
     */
    private const PALETTE = [
        [0x58, 0xA6, 0xFF],
        [0xFF, 0x8A, 0x65],
        [0xBA, 0x68, 0xC8],
        [0x4D, 0xD0, 0xE1],
        [0xFF, 0xD5, 0x4F],
        [0xA1, 0x88, 0x7F],
        [0x81, 0xC7, 0x84],
    ];

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $force = (bool) $this->option('force');

        $query = Planet::query();
        if (!$force) {
            $query->where(function ($q) {
                $q->whereNull('rgb')->orWhere('rgb', '');
            });
        }
        $planets = $query->get();

        if ($planets->isEmpty()) {
            $this->info('Nessun pianeta da aggiornare.');
            return self::SUCCESS;
        }

        // Mescola la palette per assegnare colori diversi
        $palette = self::PALETTE;
        shuffle($palette);

        $count = 0;
        foreach ($planets as $i => $planet) {
            $color = $palette[$i % count($palette)];
            $planet->update(['rgb' => implode(',', $color)]);
            $this->line("  #{$planet->id} {$planet->name} -> " . implode(',', $color));
            $count++;
        }

        $this->info("Fatti {$count} aggiornamenti.");
        return self::SUCCESS;
    }
}
