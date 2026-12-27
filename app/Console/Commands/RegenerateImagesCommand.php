<?php

namespace App\Console\Commands;

use App\Jobs\GeneratePlanetMapJob;
use App\Jobs\GenerateRegionImagesJob;
use App\Models\MapDetail;
use App\Models\Planet;
use App\Models\Region;
use App\Services\ExtendedBorderService;
use Illuminate\Console\Command;

/**
 * Rigenera tutte le immagini derivate: regioni, map_detail (base + bordo
 * extended) e mappa unificata dei pianeti.
 *
 * Uso: php artisan game:regenerate-images {--only=regions|map-details|planets|all}
 */
class RegenerateImagesCommand extends Command
{
    protected $signature = 'game:regenerate-images
                            {--only=all : Cosa rigenerare: all, regions, map-details, planets}';

    protected $description = 'Rigenera immagini regioni, map_detail (con bordo extended) e pianeti';

    public function handle(): int
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $only = (string) $this->option('only');
        $service = app(ExtendedBorderService::class);

        // 1) Immagini delle regioni (default tile + tile)
        if (in_array($only, ['all', 'regions'], true)) {
            $regions = Region::query()
                ->whereIn('state', [Region::STATE_GENERATED, Region::STATE_COMPLETED])
                ->get();
            $this->info("Regioni da rigenerare: {$regions->count()}");
            $bar = $this->output->createProgressBar($regions->count());
            $bar->start();
            foreach ($regions as $region) {
                GenerateRegionImagesJob::dispatchSync($region);
                $bar->advance();
            }
            $bar->finish();
            $this->newLine();
        }

        // 2) MapDetail: riclona immagine base dalla regione, poi bordo extended
        if (in_array($only, ['all', 'map-details'], true)) {
            $details = MapDetail::query()->get();
            $this->info("MapDetail da aggiornare: {$details->count()}");
            $bar = $this->output->createProgressBar($details->count());
            $bar->start();
            foreach ($details as $detail) {
                $service->refreshBaseImage($detail);
                $bar->advance();
            }
            $bar->finish();
            $this->newLine();

            $mapIds = MapDetail::query()->distinct()->pluck('map_id');
            $this->info("Mappe da processare (bordo extended): {$mapIds->count()}");
            $bar = $this->output->createProgressBar($mapIds->count());
            $bar->start();
            foreach ($mapIds as $mapId) {
                $service->processMap((int) $mapId);
                $bar->advance();
            }
            $bar->finish();
            $this->newLine();
        }

        // 3) Mappa unificata dei pianeti (dopo le regioni)
        if (in_array($only, ['all', 'planets'], true)) {
            $planets = Planet::query()->where('state', Planet::STATE_COMPLETED)->get();
            $this->info("Pianeti da rigenerare: {$planets->count()}");
            $bar = $this->output->createProgressBar($planets->count());
            $bar->start();
            foreach ($planets as $planet) {
                GeneratePlanetMapJob::dispatchSync($planet);
                $bar->advance();
            }
            $bar->finish();
            $this->newLine();
        }

        $this->info('Rigenerazione completata.');

        return self::SUCCESS;
    }
}
