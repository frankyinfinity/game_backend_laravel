<?php

namespace App\Jobs;

use App\Models\Planet;
use App\Models\Region;
use App\Models\Tile;
use App\Services\WorldGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Genera il mondo random (regioni + tile) in background.
 * Crea le regioni una alla volta (come storeAll) e accoda GenerateRegionImagesJob
 * per ciascuna, cosi' la griglia si popola progressivamente.
 */
class GenerateWorldJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $planetId,
        public string $token,
        public array $bands,
        public ?int $climateId = null,
    ) {
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $planet = Planet::query()->find($this->planetId);
        if (!$planet) {
            return;
        }

        $cached = Cache::get('world_gen:' . $this->token);
        if (!$cached || (int) $cached['planet_id'] !== (int) $planet->id) {
            Log::warning('GenerateWorldJob: cache world_gen mancante per token ' . $this->token);
            return;
        }

        $dims = $cached['dims'];
        $numBands = count($this->bands);
        if ($numBands === 0) {
            return;
        }

        // tile_id per banda
        $bandTile = [];
        $tileIds = [];
        foreach ($this->bands as $i => $band) {
            $tileId = isset($band['tile_id']) && $band['tile_id'] !== null && $band['tile_id'] !== '' ? (int) $band['tile_id'] : null;
            $bandTile[$i] = $tileId;
            if ($tileId) {
                $tileIds[] = $tileId;
            }
        }
        $tilesById = Tile::query()->whereIn('id', array_unique($tileIds))->where('state', Tile::STATE_COMPLETED)->get()->keyBy('id');

        $gen = new WorldGenerator((int) $cached['seed']);
        $params = $cached['params'] ?? [];
        $elev = $gen->generateMap($dims['world_w'], $dims['world_h'], $params);

        $climateId = $this->climateId ?: $planet->planet_climate_id;

        $bandOf = function (float $e) use ($numBands) {
            $idx = (int) floor($e * $numBands);
            return max(0, min($numBands - 1, $idx));
        };

        $existing = $planet->regions()->get()->keyBy(function ($r) {
            return $r->pos_x . '_' . $r->pos_y;
        });

        $created = 0;

        for ($gy = 0; $gy < $dims['region_grid_h']; $gy++) {
            for ($gx = 0; $gx < $dims['region_grid_w']; $gx++) {
                if ($existing->has($gx . '_' . $gy)) {
                    continue;
                }

                $mapEntries = [];
                $landCount = 0;
                $totalCount = 0;
                for ($ty = 0; $ty < $dims['region_tile_h']; $ty++) {
                    for ($tx = 0; $tx < $dims['region_tile_w']; $tx++) {
                        $wx = $gx * $dims['region_tile_w'] + $tx;
                        $wy = $gy * $dims['region_tile_h'] + $ty;
                        if ($wx >= $dims['world_w'] || $wy >= $dims['world_h']) {
                            continue;
                        }
                        $totalCount++;
                        $e = $elev[$wy][$wx];
                        $bandIdx = $bandOf($e);
                        $tileId = $bandTile[$bandIdx] ?? null;
                        if ($tileId && $tilesById->has($tileId)) {
                            $landCount++;
                            $tile = $tilesById->get($tileId);
                            $mapEntries[] = [
                                'i' => $ty,
                                'j' => $tx,
                                'tile' => $tile->toArray(),
                                'tile_id' => $tile->id,
                            ];
                        }
                    }
                }

                // Regione = terra se la maggioranza dei tile e' terra
                if ($totalCount === 0 || $landCount < ($totalCount / 2)) {
                    continue; // acqua
                }

                $region = Region::query()->create([
                    'planet_id' => $planet->id,
                    'climate_id' => $climateId,
                    'name' => Str::upper(Str::random(6)) . '_' . $gx . '_' . $gy,
                    'width' => $dims['region_tile_w'],
                    'height' => $dims['region_tile_h'],
                    'pos_x' => $gx,
                    'pos_y' => $gy,
                    'state' => Region::STATE_CREATED,
                ]);

                if (!empty($mapEntries)) {
                    $filename = uniqid('', true) . '.json';
                    Storage::disk('regions')->put($region->id . '/' . $filename, json_encode($mapEntries, JSON_PRETTY_PRINT));
                    $region->update(['filename' => $filename]);
                }

                try {
                    GenerateRegionImagesJob::dispatch($region);
                } catch (\Throwable $e) {
                    Log::warning('GenerateWorldJob: accodamento job regione ' . $region->id . ' fallito: ' . $e->getMessage());
                }

                $created++;
                // Piccola pausa per non saturare: la griglia si popola progressivamente
                usleep(20000);
            }
        }

        Cache::forget('world_gen:' . $this->token);

        // Salva i settagi di generazione sul pianeta
        $planet->update([
            'generation_data' => [
                'params' => $params,
                'bands' => $this->bands,
                'seed' => (int) $cached['seed'],
                'generated_at' => now()->toIso8601String(),
            ],
        ]);

        if ($created > 0 && $planet->state === Planet::STATE_COMPLETED) {
            $planet->update(['state' => Planet::STATE_CREATED]);
        }

        // Mappa unica del pianeta (default layer + regioni): in ritardo per
        // dare tempo ai job delle immagini regione di completarsi
        try {
            GeneratePlanetMapJob::dispatch($planet->fresh())->delay(now()->addMinutes(5));
        } catch (\Throwable $e) {
            Log::warning('GenerateWorldJob: accodamento mappa pianeta ' . $planet->id . ' fallito: ' . $e->getMessage());
        }

        Log::info('GenerateWorldJob completato: ' . $created . ' regioni create per pianeta ' . $planet->id);
    }
}
