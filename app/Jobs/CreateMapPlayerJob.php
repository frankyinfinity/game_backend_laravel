<?php

namespace App\Jobs;

use App\Models\Map;
use App\Models\MapDetail;
use App\Models\MapDetailTile;
use App\Models\Planet;
use App\Models\Region;
use App\Models\Star;
use App\Models\FamilyTile;
use App\Models\FamilyTileDiffusion;
use App\Models\FamilyTileLimit;
use App\Models\ChimicalElement;
use App\Models\ComplexChimicalElement;
use App\Models\MapDetailLimit;
use App\Models\MapDetailDiffusion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

/**
 * Crea una Map per un player a partire dalla selezione location
 * (star/planet/region/tile) e popola i MapDetail per ogni regione del pianeta,
 * clonando le immagini sul disk dedicato.
 */
class CreateMapPlayerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public array $payload
    ) {
    }

    public function handle(): ?Map
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $playerId = $this->payload['player_id'] ?? null;
        $starId = $this->payload['star_id'] ?? null;
        $planetId = $this->payload['planet_id'] ?? null;

        if (!$playerId || !$planetId) {
            Log::warning('[CreateMapPlayerJob] player_id e planet_id obbligatori', ['payload' => $this->payload]);
            return null;
        }

        $planet = Planet::find($planetId);
        if (!$planet) {
            Log::warning('[CreateMapPlayerJob] pianeta non trovato', ['planet_id' => $planetId]);
            return null;
        }

        $star = $starId ? Star::find($starId) : null;

        // Crea il record Map
        $map = new Map();
        $map->player_id = (int) $playerId;
        $map->grid_width = (int) ($planet->planet_region_width ?? 0);
        $map->grid_height = (int) ($planet->planet_region_height ?? 0);
        $map->json_star = $star ? $star->toArray() : null;
        $map->json_planet = $planet->toArray();
        $map->image = '';
        $map->save();

        // Clona l'immagine unica del pianeta (planet_maps/{planet_id}.png) sul disk map_image
        $sourcePath = Storage::disk('planet_maps')->path($planet->id . '.png');
        $filename = $map->id . '.png';
        $destPath = Storage::disk('map_image')->path($filename);

        if (is_file($sourcePath)) {
            if (!is_dir(dirname($destPath))) {
                mkdir(dirname($destPath), 0755, true);
            }
            copy($sourcePath, $destPath);
            $map->image = $filename;
            $map->save();
        } else {
            Log::warning('[CreateMapPlayerJob] immagine pianeta non trovata', ['path' => $sourcePath]);
        }

        // Per ogni regione del pianeta: crea MapDetail e clona l'immagine
        $regions = $planet->regions()->get();
        foreach ($regions as $region) {
            $detail = $this->createMapDetail($map, $region);
            if ($detail) {
                $this->populateMapDetailLimitsAndDiffusions($detail);
                $this->populateMapDetailTiles($detail, $region);
            }
        }

        Log::debug('[CreateMapPlayerJob] map creata', [
            'map_id' => $map->id,
            'image' => $map->image,
            'details' => $regions->count(),
        ]);

        return $map;
    }

    private function createMapDetail(Map $map, Region $region): ?MapDetail
    {
        $detail = new MapDetail();
        $detail->map_id = $map->id;
        $detail->json_region = $region->toArray();
        $detail->json_climate = $region->climate ? $region->climate->toArray() : null;
        $detail->i = (int) ($region->pos_x ?? 0);
        $detail->j = (int) ($region->pos_y ?? 0);
        $detail->grid_width = (int) ($region->width ?? 0);
        $detail->grid_height = (int) ($region->height ?? 0);
        $detail->image = '';
        $detail->save();

        // Clona l'immagine della regione (map_tile/{region_id}/{modified_image})
        // sul disk map_detail_image con path {map_id}/{name}.{ext}
        if ($region->modified_image) {
            $sourcePath = Storage::disk('map_tile')->path($region->id . '/' . $region->modified_image);
            if (is_file($sourcePath)) {
                $ext = pathinfo($region->modified_image, PATHINFO_EXTENSION) ?: 'png';
                $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $region->name);
                $filename = $map->id . '/' . $safeName . '.' . $ext;
                $destPath = Storage::disk('map_detail_image')->path($filename);

                if (!is_dir(dirname($destPath))) {
                    mkdir(dirname($destPath), 0755, true);
                }
                copy($sourcePath, $destPath);

                $detail->image = $filename;
                $detail->save();
            } else {
                Log::warning('[CreateMapPlayerJob] immagine regione non trovata', [
                    'region_id' => $region->id,
                    'path' => $sourcePath,
                ]);
            }
        }

        return $detail;
    }

    /**
     * Popola MapDetailLimit(+Detail) e MapDetailDiffusion(+Detail) per un MapDetail,
     * replicando la logica di PlayerCreatedJob::populateBirthRegionLimits/Diffusions:
     * per ogni FamilyTile si creano i record con i dettagli da FamilyTileLimit/FamilyTileDiffusion.
     */
    private function populateMapDetailLimitsAndDiffusions(MapDetail $detail): void
    {
        $familyTiles = FamilyTile::query()->get();
        $chemicalElements = ChimicalElement::all();
        $complexElements = ComplexChimicalElement::all();
        $now = now();

        // Precarica limiti e diffusioni una sola volta
        $limits = FamilyTileLimit::all()->groupBy(function ($l) {
            return $l->family_tile_id . '_' . ($l->chimical_element_id ?: ('c' . $l->complex_chimical_element_id));
        });
        $diffusionsByFamily = FamilyTileDiffusion::with(['chimicalElement', 'complexChimicalElement'])->get()->groupBy('family_tile_id');

        // 1) Bulk-insert MapDetailLimit e MapDetailDiffusion (genitori)
        $limitRows = [];
        $diffusionRows = [];
        foreach ($familyTiles as $familyTile) {
            $limitRows[] = [
                'map_detail_id' => $detail->id,
                'family_tile_id' => $familyTile->id,
                'json_family_tile' => json_encode($familyTile->toArray()),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $diffusionRows[] = [
                'map_detail_id' => $detail->id,
                'family_tile_id' => $familyTile->id,
                'json_family_tile' => json_encode($familyTile->toArray()),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->chunkInsert('map_detail_limit', $limitRows);
        $this->chunkInsert('map_detail_diffusion', $diffusionRows);

        // 2) Recupera gli ID dei genitori per family_tile_id
        $limitIds = MapDetailLimit::where('map_detail_id', $detail->id)->get()->keyBy('family_tile_id');
        $diffusionIds = MapDetailDiffusion::where('map_detail_id', $detail->id)->get()->keyBy('family_tile_id');

        // 3) Costruisci le righe dei dettagli e bulk-insert
        $limitDetailRows = [];
        $diffusionDetailRows = [];

        foreach ($familyTiles as $familyTile) {
            $limitId = $limitIds->get($familyTile->id)?->id;
            $diffusionId = $diffusionIds->get($familyTile->id)?->id;

            foreach ($chemicalElements as $element) {
                $key = $familyTile->id . '_' . $element->id;
                $limitValue = $limits->get($key)?->first()?->limit_value ?? FamilyTile::DEFAULT_LIMIT_VALUE;
                $limitDetailRows[] = [
                    'map_detail_limit_id' => $limitId,
                    'json_chimical_element' => json_encode($element->toArray()),
                    'json_complex_chimical_element' => null,
                    'limit_value' => $limitValue,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach ($complexElements as $element) {
                $key = $familyTile->id . '_c' . $element->id;
                $limitValue = $limits->get($key)?->first()?->limit_value ?? FamilyTile::DEFAULT_LIMIT_VALUE;
                $limitDetailRows[] = [
                    'map_detail_limit_id' => $limitId,
                    'json_chimical_element' => null,
                    'json_complex_chimical_element' => json_encode($element->toArray()),
                    'limit_value' => $limitValue,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $diffusions = $diffusionsByFamily->get($familyTile->id, collect());
            foreach ($diffusions as $diff) {
                $jsonElement = null;
                if ($diff->chimical_element_id) {
                    $el = $diff->chimicalElement;
                    $jsonElement = $el ? ['id' => $el->id, 'name' => $el->name, 'symbol' => $el->symbol] : null;
                } elseif ($diff->complex_chimical_element_id) {
                    $el = $diff->complexChimicalElement;
                    $jsonElement = $el ? ['id' => $el->id, 'name' => $el->name, 'symbol' => $el->symbol] : null;
                }
                if (!$jsonElement) {
                    continue;
                }
                $diffusionDetailRows[] = [
                    'map_detail_diffusion_id' => $diffusionId,
                    'json_chimical_element' => $diff->chimical_element_id ? json_encode($jsonElement) : null,
                    'json_complex_chimical_element' => $diff->complex_chimical_element_id ? json_encode($jsonElement) : null,
                    'from' => $diff->from,
                    'to' => $diff->to,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $this->chunkInsert('map_detail_limit_detail', $limitDetailRows);
        $this->chunkInsert('map_detail_diffusion_detail', $diffusionDetailRows);
    }

    /**
     * Inserisce righe in chunk per ridurre il numero di query.
     */
    private function chunkInsert(string $table, array $rows, int $chunkSize = 500): void
    {
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /**
     * Popola MapDetailTile per ogni tile della regione.
     * Replica la logica di PlayerCreatedJob::populateBirthRegionDetailData:
     * foreach su TUTTA la griglia (height × width); per ogni cella usa l'entry
     * della mappa se presente, altrimenti il tile default del climate.
     */
    private function populateMapDetailTiles(MapDetail $detail, Region $region): void
    {
        $gridH = (int) ($region->height ?? 0);
        $gridW = (int) ($region->width ?? 0);
        if ($gridH <= 0 || $gridW <= 0) {
            return;
        }

        // Lookup delle entry della mappa per cella "i:j"
        $entriesByKey = [];
        if ($region->filename) {
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $region->filename);
            if ($jsonContent) {
                $map = json_decode($jsonContent, true);
                foreach (Region::normalizeMap($map) as $e) {
                    $entriesByKey[$e['i'] . ':' . $e['j']] = $e;
                }
            }
        }

        // Tile default del climate della regione (come BirthClimate::default_tile)
        $defaultTile = $region->climate && $region->climate->defaultTile
            ? $region->climate->defaultTile->toArray()
            : null;

        $now = now();
        $tileRows = [];
        // family_tile_id per cella "i:j" (per costruire gli elementi dopo l'insert)
        $familyTileByCell = [];

        for ($ti = 0; $ti < $gridH; $ti++) {
            for ($tj = 0; $tj < $gridW; $tj++) {
                $entry = $entriesByKey[$ti . ':' . $tj] ?? null;
                $tileData = $entry['tile'] ?? $defaultTile;
                $generatorData = $entry['generator'] ?? null;

                $tileRows[] = [
                    'map_detail_id' => $detail->id,
                    'tile_i' => $ti,
                    'tile_j' => $tj,
                    'json_tile' => json_encode($tileData),
                    'json_generator' => $generatorData ? json_encode($generatorData) : null,
                    'json_coordinates' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $td = is_array($tileData) ? $tileData : null;
                $familyTileByCell[$ti . ':' . $tj] = $td['family_tile_id'] ?? null;
            }
        }

        $this->chunkInsert('map_detail_tile', $tileRows);

        // Recupera gli ID dei tile per cella
        $tiles = MapDetailTile::where('map_detail_id', $detail->id)->get()
            ->keyBy(function ($t) { return $t->tile_i . ':' . $t->tile_j; });

        // Precarica le diffusioni per family_tile_id (con relazioni)
        $diffusionsByFamily = FamilyTileDiffusion::with(['chimicalElement', 'complexChimicalElement'])->get()->groupBy('family_tile_id');

        $elementRows = [];
        foreach ($familyTileByCell as $cellKey => $familyTileId) {
            if (!$familyTileId) {
                continue;
            }
            $tile = $tiles->get($cellKey);
            if (!$tile) {
                continue;
            }
            $diffusions = $diffusionsByFamily->get($familyTileId, collect());
            foreach ($diffusions as $diffusion) {
                $quantity = rand((int) $diffusion->from, (int) $diffusion->to);
                if ($quantity === 0) {
                    continue;
                }
                $jsonElement = null;
                if ($diffusion->chimical_element_id) {
                    $el = $diffusion->chimicalElement;
                    $jsonElement = $el ? ['id' => $el->id, 'name' => $el->name, 'symbol' => $el->symbol] : null;
                } elseif ($diffusion->complex_chimical_element_id) {
                    $el = $diffusion->complexChimicalElement;
                    $jsonElement = $el ? ['id' => $el->id, 'name' => $el->name, 'symbol' => $el->symbol] : null;
                }
                if (!$jsonElement) {
                    continue;
                }
                $elementRows[] = [
                    'map_detail_tile_id' => $tile->id,
                    'json_chimical_element_id' => $diffusion->chimical_element_id ? json_encode($jsonElement) : null,
                    'json_complex_chimical_element_id' => $diffusion->complex_chimical_element_id ? json_encode($jsonElement) : null,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $this->chunkInsert('map_detail_tile_element', $elementRows);
    }
}
