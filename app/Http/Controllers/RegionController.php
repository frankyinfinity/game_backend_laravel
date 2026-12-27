<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Planet;
use App\Models\Region;
use App\Models\Climate;
use App\Models\Tile;
use App\Models\GeneratorChimicalElement;
use Illuminate\Support\Facades\Storage;
use App\Jobs\GenerateRegionImagesJob;
use App\Services\WorldGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RegionController extends Controller
{

    public function listDataTable(Request $request, $planet_id)
    {
        $query = Region::query()->where('planet_id', $planet_id)->with(['climate'])->get();
        return datatables($query)->toJson();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create($planet_id)
    {
        $planet = Planet::query()->where('id', $planet_id)->first();
        $climates = Climate::query()->orderBy('name')->get();
        return view("planet.region.create", compact('planet', 'climates'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function show($id)
    {

        $region = Region::query()->where('id', $id)->with(['climate.defaultTile', 'planet'])->first();
        return view("planet.region.show", compact('region'));

    }

    /**
     * Edit the form for creating a new resource.
     */
    public function edit($id)
    {
        $region = Region::query()->where('id', $id)->with(['climate', 'planet'])->first();
        $climates = Climate::query()->orderBy('name')->get();
        return view("planet.region.edit", compact('region', 'climates'));
    }

    /**
     * Edit region map.
     */
    public function editMap($id)
    {
        $region = Region::query()->where('id', $id)->with(['climate.defaultTile', 'planet'])->first();

        if (!$region->isMapEditable() && $region->state !== \App\Models\Region::STATE_COMPLETED) {
            return redirect()->route('regions.edit', $id)->with('error', 'Non è possibile modificare o visualizzare la mappa in questo stato.');
        }
        $tiles = Tile::query()->where('state', Tile::STATE_COMPLETED)->orderBy('name')->get();
        foreach ($tiles as $tile) {
            $tile->text_color = 'color: ' . $tile->color;
        }

        $generatorsData = GeneratorChimicalElement::with('chimicalElement')->orderBy('name')->get()->map(function ($gen) {
            return [
                'id' => $gen->id,
                'name' => $gen->name,
                'symbol' => $gen->chimicalElement->symbol ?? '',
            ];
        })->values();

        $familyTiles = \App\Models\FamilyTile::query()->orderBy('name')->get();

        $map = [];
        if ($region->filename !== null) {
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $region->filename);
            $map = $this->hydrateMapEntries(json_decode($jsonContent, true) ?: []);
        }

        $isReadOnly = $region->state === \App\Models\Region::STATE_COMPLETED;

        return view("planet.region.edit-map", compact('region', 'tiles', 'generatorsData', 'map', 'isReadOnly', 'familyTiles'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        $planet = Planet::query()->findOrFail($request->planet_id);

        $posX = (int) $request->pos_x;
        $posY = (int) $request->pos_y;

        if (Region::query()->where('planet_id', $planet->id)->where('pos_x', $posX)->where('pos_y', $posY)->exists()) {
            $msg = 'La posizione selezionata e\' gia\' occupata da una regione.';
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->to(route('planets.show', [$planet->id]) . '#tab-regioni')->with('error', $msg);
        }

        // La dimensione della regione e' quella impostata sul pianeta
        $width  = $planet->planet_region_width ?: $request->width;
        $height = $planet->planet_region_height ?: $request->height;

        $region = Region::query()->create([
            "planet_id" => $planet->id,
            "climate_id" => $request->climate_id,
            "name" => $request->name,
            "width" => $width,
            "height" => $height,
            "description" => $request->description,
            "pos_x" => $posX,
            "pos_y" => $posY,
            "state" => Region::STATE_CREATED,
        ]);

        // Genera subito le immagini della regione (sincrono: non dipende dal queue worker)
        try {
            GenerateRegionImagesJob::dispatchSync($region);
            $region->refresh();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Generazione immagini regione ' . $region->id . ' fallita: ' . $e->getMessage());
        }

        // Aggiungere una regione su un pianeta completato lo riporta a CREATED
        if ($planet->state === Planet::STATE_COMPLETED) {
            $planet->update(['state' => Planet::STATE_CREATED]);
        }

        if ($request->ajax()) {
            return response()->json(['success' => true, 'region' => $region]);
        }

        return redirect()->to(route('planets.show', [$planet->id]) . '#tab-regioni');

    }

    /**
     * Crea in massa tutte le regioni mancanti sulle posizioni libere della griglia del pianeta.
     */
    public function storeAll(Request $request)
    {
        $planet = Planet::query()->findOrFail($request->planet_id);

        $w = (int) $planet->planet_region_width;
        $h = (int) $planet->planet_region_height;
        if ($w <= 0 || $h <= 0) {
            return response()->json(['success' => false, 'message' => 'Imposta prima Larghezza e Altezza regione.'], 422);
        }

        $climateId = $request->climate_id ?: $planet->planet_climate_id;

        $existing = $planet->regions()->get()->keyBy(function ($r) {
            return $r->pos_x . '_' . $r->pos_y;
        });

        $created = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($existing->has($x . '_' . $y)) {
                    continue;
                }

                $region = Region::query()->create([
                    'planet_id' => $planet->id,
                    'climate_id' => $climateId,
                    'name' => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(6)) . '_' . $x . '_' . $y,
                    'width' => $w,
                    'height' => $h,
                    'pos_x' => $x,
                    'pos_y' => $y,
                    'state' => Region::STATE_CREATED,
                ]);

                // Un job in coda per ogni regione: la griglia vede le celle subito e le immagini man mano che i job finiscono
                try {
                    GenerateRegionImagesJob::dispatch($region);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Accodamento job regione ' . $region->id . ' fallito: ' . $e->getMessage());
                }
                $created++;
            }
        }

        // Nuove regioni su un pianeta completato lo riportano a CREATED
        if ($created > 0 && $planet->state === Planet::STATE_COMPLETED) {
            $planet->update(['state' => Planet::STATE_CREATED]);
        }

        // Mappa unica del pianeta (default layer + regioni): in ritardo per
        // dare tempo ai job delle immagini regione di completarsi
        if ($created > 0) {
            try {
                \App\Jobs\GeneratePlanetMapJob::dispatch($planet->fresh())->delay(now()->addMinutes(5));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('storeAll: accodamento mappa pianeta ' . $planet->id . ' fallito: ' . $e->getMessage());
            }
        }

        return response()->json(['success' => true, 'created' => $created]);
    }

    /**
     * Porta a 'completata' tutte le regioni del pianeta, solo se la griglia e' piena.
     */
    public function completeAll(Request $request)
    {
        $planet = Planet::query()->findOrFail($request->planet_id);

        $w = (int) $planet->planet_region_width;
        $h = (int) $planet->planet_region_height;
        $total = $w * $h;
        $regions = $planet->regions()->get();

        if ($total <= 0 || $regions->count() < $total) {
            return response()->json(['success' => false, 'message' => 'La griglia non e\' completa: mancano ancora regioni.'], 422);
        }

        $completed = 0;
        $skipped = 0;
        foreach ($regions as $region) {
            if ($region->canComplete()) {
                $region->update(['state' => Region::STATE_COMPLETED]);
                $completed++;
            } else {
                $skipped++;
            }
        }

        // Il pianeta diventa COMPLETED solo quando tutte le sue regioni lo sono
        $allCompleted = $planet->regions()->where('state', '!=', Region::STATE_COMPLETED)->doesntExist();
        $planet->update(['state' => $allCompleted ? Planet::STATE_COMPLETED : Planet::STATE_CREATED]);

        // Stato finale: genera l'immagine unificata di tutte le regioni
        if ($allCompleted) {
            \App\Jobs\GeneratePlanetMapJob::dispatch($planet->fresh());
        }

        return response()->json([
            'success' => true,
            'completed' => $completed,
            'skipped' => $skipped,
            'planet_state' => $planet->state,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {

        $region = Region::query()->findOrFail($id);

        $fields = [
            "name" => $request->name,
            "climate_id" => $request->climate_id,
            "width" => $request->width,
            "height" => $request->height,
            "description" => $request->description,
        ];

        $region->update($fields);
        return redirect(route('regions.show', [$region->id]));

    }

    public function delete(Request $request)
    {
        foreach ($request->ids as $id) {
            $region = Region::find($id);
            if ($region == null)
                continue;
            $region->delete();
        }
        return response()->json(['success' => true]);
    }

    public function updateTile(Request $request)
    {

        $region = Region::query()->where('id', $request->region_id)->first();
        $tile = Tile::query()->where('id', $request->tile_id)->where('state', Tile::STATE_COMPLETED)->first();
        $tile_i = (int) $request->tile_i;
        $tile_j = (int) $request->tile_j;

        $json = [];
        $filename = null;
        if ($region->filename === null) {
            $filename = uniqid('', true) . '.json';
        } else {
            $filename = $region->filename;
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $filename);
            $json = $this->hydrateMapEntries(json_decode($jsonContent, true) ?: []);
        }

        //Delete
        $json = array_filter($json, function ($item) use ($tile_i, $tile_j) {
            return !(((int) $item['i']) === $tile_i && ((int) $item['j']) === $tile_j);
        });
        $json = array_values($json);

        //Add
        $json[] = [
            'tile' => $tile,
            'i' => $tile_i,
            'j' => $tile_j,
        ];

        $jsonData = json_encode($json, JSON_PRETTY_PRINT);
        Storage::disk('regions')->put($region->id . '/' . $filename, $jsonData);

        $region->update(['filename' => $filename]);

        // Rigenera modified_image da original + mappa completa (l'immagine vista in "modifica mappa")
        $this->rebuildModifiedImage($region, $json);

        return response()->json(['success' => true]);

    }

    public function updateTiles(Request $request)
    {

        $region = Region::query()->where('id', $request->region_id)->first();
        if ($region === null) {
            return response()->json(['success' => false, 'msg' => 'Regione non trovata.'], 404);
        }

        $updates = $request->tiles;
        if (!is_array($updates)) {
            return response()->json(['success' => false, 'msg' => 'Formato tiles non valido.'], 422);
        }

        $tileIds = collect($updates)
            ->pluck('tile_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values();

        $tilesById = Tile::query()
            ->whereIn('id', $tileIds)
            ->where('state', Tile::STATE_COMPLETED)
            ->get()
            ->keyBy('id');

        $generatorIds = collect($updates)
            ->pluck('generator_id')
            ->filter(function ($id) {
                return $id !== null && $id !== '' && $id !== 0;
            })
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values();

        $generatorsById = [];
        if ($generatorIds->isNotEmpty()) {
            $generatorsById = GeneratorChimicalElement::with('chimicalElement')
                ->whereIn('id', $generatorIds)
                ->get()
                ->keyBy('id');
        }

        $json = [];
        $filename = null;
        if ($region->filename === null) {
            $filename = uniqid('', true) . '.json';
        } else {
            $filename = $region->filename;
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $filename);
            $json = json_decode($jsonContent, true);
            if (!is_array($json)) {
                $json = [];
            }
        }

        $mapByKey = [];
        foreach ($this->hydrateMapEntries($json) as $item) {
            $key = $item['i'] . '_' . $item['j'];
            $mapByKey[$key] = $item;
        }

        foreach ($updates as $item) {
            if (!isset($item['tile_i']) || !isset($item['tile_j']) || !isset($item['tile_id'])) {
                continue;
            }

            $tile_i = (int) $item['tile_i'];
            $tile_j = (int) $item['tile_j'];
            $tile_id = (int) $item['tile_id'];
            $tile = $tilesById->get($tile_id);
            if ($tile === null) {
                continue;
            }

            $entry = [
                'tile' => $tile,
                'i' => $tile_i,
                'j' => $tile_j,
            ];

            $generatorId = isset($item['generator_id']) && $item['generator_id'] ? (int) $item['generator_id'] : null;
            if ($generatorId && $generatorsById->has($generatorId)) {
                $generator = $generatorsById->get($generatorId);
                $entry['generator'] = [
                    'id' => $generator->id,
                    'name' => $generator->name,
                    'symbol' => $generator->chimicalElement->symbol ?? '',
                ];
            }

            $mapByKey[$tile_i . '_' . $tile_j] = $entry;
        }

        $jsonData = json_encode(array_values($mapByKey), JSON_PRETTY_PRINT);
        Storage::disk('regions')->put($region->id . '/' . $filename, $jsonData);

        $region->update(['filename' => $filename]);

        // Rigenera modified_image da original + mappa completa (l'immagine vista in "modifica mappa")
        $this->rebuildModifiedImage($region, $mapByKey);

        return response()->json(['success' => true]);
    }

    /**
     * Salva come modified_image il PNG catturato dal canvas della pagina "Modifica mappa".
     */
    public function saveMapImage(Request $request)
    {
        $region = Region::query()->findOrFail($request->region_id);

        $data = (string) $request->input('image', '');
        if (preg_match('/^data:image\/png;base64,(.+)$/', $data, $m)) {
            $data = $m[1];
        }
        $binary = base64_decode($data, true);
        if ($binary === false || strlen($binary) === 0) {
            return response()->json(['success' => false, 'msg' => 'Immagine non valida.'], 422);
        }

        if (!Storage::disk('map_tile')->exists((string) $region->id)) {
            Storage::disk('map_tile')->makeDirectory((string) $region->id);
        }

        $filename = $region->modified_image ?: ('modified_' . time() . '_' . $region->id . '.png');
        Storage::disk('map_tile')->put($region->id . '/' . $filename, $binary);
        \App\Helper\Helper::flattenTransparentPng(Storage::disk('map_tile')->path($region->id . '/' . $filename));

        if ($region->modified_image !== $filename) {
            $region->update(['modified_image' => $filename]);
        } else {
            $region->touch(); // aggiorna updated_at: invalida il cache-buster della griglia
        }

        return response()->json(['success' => true]);
    }

    /**
     * Normalizza le entry della mappa (gestisce anche il formato legacy 2D map[y][x]=tileId)
     * e idrata il model Tile dove manca, cosi' editor e compositore le leggono correttamente.
     */
    private function hydrateMapEntries(array $map): array
    {
        $entries = Region::normalizeMap($map);

        $tileIds = collect($entries)->pluck('tile_id')->filter()->unique()->values();
        $tilesById = $tileIds->isNotEmpty()
            ? Tile::query()->whereIn('id', $tileIds)->get()->keyBy('id')
            : collect();

        foreach ($entries as &$entry) {
            if (!isset($entry['tile']) && !empty($entry['tile_id'])) {
                $tile = $tilesById->get($entry['tile_id']);
                if ($tile) {
                    $entry['tile'] = $tile;
                }
            }
            unset($entry['tile_id']);
        }
        unset($entry);

        return $entries;
    }

    /**
     * Rigenera modified_image partendo da original_image + mappa JSON completa.
     * E' l'immagine composita vista dentro "Modifica mappa".
     */
    private function rebuildModifiedImage(Region $region, array $mapByKey): void
    {
        if (!$region->original_image || !Storage::disk('map_tile')->exists($region->id . '/' . $region->original_image)) {
            return;
        }

        $manager = \Intervention\Image\ImageManager::usingDriver(\Intervention\Image\Drivers\Gd\Driver::class);
        $modifiedFilename = $region->modified_image ?: ('modified_' . time() . '_' . $region->id . '.png');
        $modifiedImagePath = Storage::disk('map_tile')->path($region->id . '/' . $modifiedFilename);
        $canvas = $manager->decode(Storage::disk('map_tile')->path($region->id . '/' . $region->original_image));
        $tileSize = \App\Helper\Helper::TILE_SIZE;

        foreach ($mapByKey as $item) {
            if (!isset($item['i']) || !isset($item['j'])) {
                continue;
            }
            $tileData = $item['tile'] ?? null;
            $tileId = is_object($tileData) ? $tileData->id : (is_array($tileData) ? ($tileData['id'] ?? null) : null);
            if (!$tileId && isset($item['tile_id'])) {
                $tileId = (int) $item['tile_id'];
            }
            if (!$tileId || !Storage::disk('tile')->exists($tileId . '.png')) {
                continue;
            }
            $tileImage = $manager->decode(Storage::disk('tile')->path($tileId . '.png'));
            $tileImage->resize($tileSize, $tileSize);
            $canvas->insert($tileImage, ((int) $item['j']) * $tileSize, ((int) $item['i']) * $tileSize, 'top-left');
        }
        $canvas->save($modifiedImagePath);
        \App\Helper\Helper::flattenTransparentPng($modifiedImagePath);

        if ($region->modified_image !== $modifiedFilename) {
            $region->update(['modified_image' => $modifiedFilename]);
        }
    }

    public function generateImages(Request $request, string $id)
    {
        $region = Region::query()->findOrFail($id);

        // If already has images, can't generate again
        if (!$region->canGenerateImages()) {
            return redirect()->back()->with('error', 'Non è possibile generare le immagini in questo stato.');
        }

        // Dispatch background generation job
        GenerateRegionImagesJob::dispatch($region);

        return redirect()->back()->with('success', 'Generazione immagini avviata in background.');
    }

    public function completeRegion(Request $request, string $id)
    {
        $region = Region::query()->findOrFail($id);

        // If not in generated state, can't complete
        if (!$region->canComplete()) {
            return redirect()->back()->with('error', 'Non è possibile completare la regione in questo stato.');
        }

        // Update state to completed
        $region->state = Region::STATE_COMPLETED;
        $region->save();

        return redirect()->back()->with('success', 'Regione completata con successo.');
    }

    /**
     * Dimensioni del mondo generate per un pianeta.
     * La griglia e' planet_region_width x planet_region_height regioni;
     * ogni regione e' planet_region_width x planet_region_height tile (come storeAll).
     */
    private function worldDims(Planet $planet): array
    {
        $regionGridW = max(1, (int) $planet->planet_region_width);
        $regionGridH = max(1, (int) $planet->planet_region_height);
        $regionTileW = $regionGridW;
        $regionTileH = $regionGridH;
        return [
            'region_grid_w' => $regionGridW,
            'region_grid_h' => $regionGridH,
            'region_tile_w' => $regionTileW,
            'region_tile_h' => $regionTileH,
            'world_w' => $regionGridW * $regionTileW,
            'world_h' => $regionGridH * $regionTileH,
        ];
    }

    /**
     * Genera l'anteprima del mondo random (Perlin) e la memorizza in cache.
     * Ritorna una griglia grayscale ridotta per il canvas della modal.
     */
    public function worldPreview(Request $request, $planetId)
    {
        $planet = Planet::query()->findOrFail($planetId);
        $dims = $this->worldDims($planet);

        if ($dims['world_w'] * $dims['world_h'] > 400000) {
            return response()->json([
                'success' => false,
                'message' => 'Mondo troppo grande (' . $dims['world_w'] . 'x' . $dims['world_h'] . ' tile). Riduci le dimensioni del pianeta.',
            ], 422);
        }

        $seed = random_int(1, PHP_INT_MAX);

        // Parametri di generazione (con default)
        $defaultScale = max(4.0, min($dims['world_w'], $dims['world_h']) / 6.0);
        $params = [
            'algorithm' => (string) $request->input('algorithm', 'perlin'),
            'scale' => (float) $request->input('scale', $defaultScale),
            'octaves' => max(1, min(8, (int) $request->input('octaves', 5))),
            'warp_strength' => max(0.0, min(15.0, (float) $request->input('warp_strength', 6.0))),
            'sea_level' => max(0.0, min(0.9, (float) $request->input('sea_level', 0.0))),
            'island_falloff' => max(0.0, min(1.0, (float) $request->input('island_falloff', 0.0))),
        ];
        if (!in_array($params['algorithm'], ['perlin', 'ridged'], true)) {
            $params['algorithm'] = 'perlin';
        }

        $gen = new WorldGenerator($seed);
        $elev = $gen->generateMap($dims['world_w'], $dims['world_h'], $params);

        // Preview: 1px per tile (il mondo e' gia' cappato a 400k tile), max 1024 per lato
        $previewMax = 1024;
        $previewW = min($dims['world_w'], $previewMax);
        $previewH = min($dims['world_h'], $previewMax);
        $grayscale = [];
        for ($py = 0; $py < $previewH; $py++) {
            $row = [];
            for ($px = 0; $px < $previewW; $px++) {
                // media dei tile coperti da questa cella preview
                $x0 = (int) floor($px * $dims['world_w'] / $previewW);
                $x1 = max($x0 + 1, (int) floor(($px + 1) * $dims['world_w'] / $previewW));
                $y0 = (int) floor($py * $dims['world_h'] / $previewH);
                $y1 = max($y0 + 1, (int) floor(($py + 1) * $dims['world_h'] / $previewH));
                $sum = 0.0;
                $count = 0;
                for ($y = $y0; $y < min($y1, $dims['world_h']); $y++) {
                    for ($x = $x0; $x < min($x1, $dims['world_w']); $x++) {
                        $sum += $elev[$y][$x];
                        $count++;
                    }
                }
                $avg = $count > 0 ? $sum / $count : 0.0;
                $row[] = (int) round($avg * 255);
            }
            $grayscale[] = $row;
        }

        $token = Str::random(40);
        Cache::put('world_gen:' . $token, [
            'planet_id' => $planet->id,
            'seed' => $seed,
            'params' => $params,
            'dims' => $dims,
        ], now()->addMinutes(30));

        $tiles = Tile::query()->where('state', Tile::STATE_COMPLETED)->orderBy('name')->get(['id', 'name', 'color', 'family_tile_id']);

        return response()->json([
            'success' => true,
            'token' => $token,
            'world_w' => $dims['world_w'],
            'world_h' => $dims['world_h'],
            'region_grid_w' => $dims['region_grid_w'],
            'region_grid_h' => $dims['region_grid_h'],
            'region_tile_w' => $dims['region_tile_w'],
            'region_tile_h' => $dims['region_tile_h'],
            'preview_w' => $previewW,
            'preview_h' => $previewH,
            'grayscale' => $grayscale,
            'tiles' => $tiles,
        ]);
    }

    /**
     * Conferma e avvia la generazione del mondo in background (job).
     * La griglia si popola progressivamente come "crea tutte le regioni".
     */
    public function worldGenerate(Request $request, $planetId)
    {
        $planet = Planet::query()->findOrFail($planetId);
        $token = (string) $request->input('token', '');
        $cached = $token !== '' ? Cache::get('world_gen:' . $token) : null;
        if (!$cached || (int) $cached['planet_id'] !== (int) $planet->id) {
            return response()->json(['success' => false, 'message' => 'Anteprima scaduta o non valida. Rigenera il mondo.'], 422);
        }

        $bands = $request->input('bands', []);
        if (!is_array($bands) || empty($bands)) {
            return response()->json(['success' => false, 'message' => 'Mappa fasce->tile non valida.'], 422);
        }

        $climateId = $request->input('climate_id') ? (int) $request->input('climate_id') : null;

        \App\Jobs\GenerateWorldJob::dispatch($planet->id, $token, $bands, $climateId);

        return response()->json([
            'success' => true,
            'message' => 'Generazione mondo avviata in background.',
        ]);
    }

}
