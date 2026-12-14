<?php

namespace App\Jobs;

use App\Models\Map;
use App\Models\MapDetail;
use App\Models\MapDetailTile;
use App\Models\MapDetailTileElement;
use App\Models\Planet;
use App\Models\Region;
use App\Models\Star;
use App\Models\FamilyTileDiffusion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Crea una Map per un player a partire dalla selezione location
 * (star/planet/region/tile) e popola i MapDetail per ogni regione del pianeta,
 * clonando le immagini sul disk dedicato.
 */
class CreateMapPlayerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private array $diffusionCache = [];

    public function __construct(
        public array $payload
    ) {
    }

    public function handle(): ?Map
    {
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
     * Popola MapDetailTile per ogni tile della regione (json_coordinates escluso).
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

        for ($ti = 0; $ti < $gridH; $ti++) {
            for ($tj = 0; $tj < $gridW; $tj++) {
                $entry = $entriesByKey[$ti . ':' . $tj] ?? null;
                $tileData = $entry['tile'] ?? $defaultTile;
                $generatorData = $entry['generator'] ?? null;

                $tile = new MapDetailTile();
                $tile->map_detail_id = $detail->id;
                $tile->tile_i = $ti;
                $tile->tile_j = $tj;
                $tile->json_tile = $tileData;
                $tile->json_generator = $generatorData;
                $tile->json_coordinates = null;
                $tile->save();

                $this->populateMapDetailTileElements($tile);
            }
        }
    }

    /**
     * Popola MapDetailTileElement per un MapDetailTile, replicando la logica di
     * PlayerCreatedJob::populateBirthRegionDetailData: dal family_tile_id del tile
     * si leggono le FamilyTileDiffusion e per ognuna si crea un elemento con
     * quantity random tra from/to (skip se 0).
     */
    private function populateMapDetailTileElements(MapDetailTile $tile): void
    {
        $tileData = is_string($tile->json_tile) ? json_decode($tile->json_tile, true) : $tile->json_tile;
        $familyTileId = is_array($tileData) ? ($tileData['family_tile_id'] ?? null) : $tileData;

        if (!$familyTileId) {
            return;
        }

        // Cache per family_tile_id per evitare query ripetute
        if (!isset($this->diffusionCache[$familyTileId])) {
            $this->diffusionCache[$familyTileId] = FamilyTileDiffusion::where('family_tile_id', $familyTileId)->get();
        }
        $diffusions = $this->diffusionCache[$familyTileId];

        foreach ($diffusions as $diffusion) {
            $quantity = rand((int) $diffusion->from, (int) $diffusion->to);
            if ($quantity === 0) {
                continue;
            }

            $jsonElement = null;
            if ($diffusion->chimical_element_id) {
                $element = $diffusion->chimicalElement;
                $jsonElement = $element ? [
                    'id' => $element->id,
                    'name' => $element->name,
                    'symbol' => $element->symbol,
                ] : null;
            } elseif ($diffusion->complex_chimical_element_id) {
                $element = $diffusion->complexChimicalElement;
                $jsonElement = $element ? [
                    'id' => $element->id,
                    'name' => $element->name,
                    'symbol' => $element->symbol,
                ] : null;
            }

            if (!$jsonElement) {
                continue;
            }

            $element = new MapDetailTileElement();
            $element->map_detail_tile_id = $tile->id;
            $element->json_chimical_element_id = $diffusion->chimical_element_id ? $jsonElement : null;
            $element->json_complex_chimical_element_id = $diffusion->complex_chimical_element_id ? $jsonElement : null;
            $element->quantity = $quantity;
            $element->save();
        }
    }
}
