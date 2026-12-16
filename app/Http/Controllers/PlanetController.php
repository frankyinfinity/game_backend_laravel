<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateRegionImagesJob;
use App\Models\Climate;
use App\Models\Region;
use Illuminate\Http\Request;
use App\Models\Planet;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class PlanetController extends Controller
{
    
    public function index()
    {
        return view("planet.index");
    }

    public function listDataTable(Request $request)
    {
        $query = Planet::query()->get();
        return datatables($query)->toJson();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view("planet.create");
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        Planet::query()->create([
            "name" => $request->name,
            "description" => $request->description,
            "rgb" => $request->rgb,
        ]);

        return redirect(route('planets.index'));

    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $planet = Planet::query()->findOrFail($id);
        $zonePlanet = $planet->zonePlanets()->with('zone.star')->first();
        $star = optional(optional($zonePlanet)->zone)->star;
        $climates = Climate::orderBy('name')->get();
        $regions = $planet->regions()->with('climate')->get();
        // Self-healing: ogni cella deve mostrare il modified — se manca, rigenera le immagini dalla mappa
        foreach ($regions as $r) {
            if (!$r->modified_image) {
                try {
                    GenerateRegionImagesJob::dispatchSync($r);
                    $r->refresh();
                } catch (\Throwable $e) {
                }
            }
        }
        $regionsByPos = $regions->keyBy(function ($r) {
            return $r->pos_x . '_' . $r->pos_y;
        });
        foreach ($regionsByPos as $r) {
            $r->generator_symbols = $this->regionGeneratorSymbols($r);
        }
        return view("planet.show", compact("planet", "star", "climates", "regionsByPos"));
    }

    /**
     * Regioni del pianeta in formato JSON per la griglia (polling).
     */
    public function regionsGrid(string $id)
    {
        $planet = Planet::query()->findOrFail($id);
        $regions = $planet->regions()->get(['id', 'name', 'pos_x', 'pos_y', 'state', 'original_image', 'modified_image', 'updated_at', 'filename']);
        $regions->each(function ($r) {
            $r->generator_symbols = $this->regionGeneratorSymbols($r);
        });
        return response()->json(['regions' => $regions]);
    }

    /**
     * Estrae i simboli chimici distinti dei generatori presenti nella mappa della regione.
     * Cache per regione (invalidata da updated_at).
     */
    private function regionGeneratorSymbols(Region $region): array
    {
        if (!$region->filename) {
            return [];
        }
        $ts = $region->updated_at ? $region->updated_at->timestamp : 0;
        $cacheKey = 'region_gens:' . $region->id . ':' . $ts;
        return Cache::remember($cacheKey, 3600, function () use ($region) {
            try {
                $raw = Storage::disk('regions')->get($region->id . '/' . $region->filename);
                $map = json_decode($raw, true);
                if (!is_array($map)) {
                    return [];
                }
                $symbols = [];
                foreach ($map as $item) {
                    if (is_array($item) && isset($item['generator']['symbol'])) {
                        $sym = trim((string) $item['generator']['symbol']);
                        if ($sym !== '') {
                            $symbols[$sym] = true;
                        }
                    }
                }
                return array_keys($symbols);
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $planet = Planet::query()->findOrFail($id);
        return view("planet.edit", compact("planet"));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        
        $planet = Planet::query()->findOrFail($id);

        $fields = [
            "name" => $request->name,
            "description" => $request->description,
            "rgb" => $request->rgb,
        ];

        // Impostazioni regione: aggiornate solo se presenti nella richiesta
        $regionFields = $request->only(['planet_region_width', 'planet_region_height', 'planet_climate_id']);
        if (array_key_exists('planet_region_width', $regionFields)) {
            $regionFields['planet_region_width'] = (int) $regionFields['planet_region_width'];
        }
        if (array_key_exists('planet_region_height', $regionFields)) {
            $regionFields['planet_region_height'] = (int) $regionFields['planet_region_height'];
        }
        if (array_key_exists('planet_climate_id', $regionFields) && $regionFields['planet_climate_id'] === '') {
            $regionFields['planet_climate_id'] = null;
        }
        $fields = array_merge($fields, $regionFields);

        $planet->update($fields);

        if ($request->ajax()) {
            return response()->json(['success' => true, 'planet' => $planet->fresh()]);
        }

        $anchor = !empty($regionFields) ? '#tab-regioni' : '';
        return redirect()->to(route('planets.show', [$id]) . $anchor);

    }

/**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function delete(Request $request){
        foreach ($request->ids as $id) {
            $planet = Planet::find($id);
            if($planet == null) continue;
            $regions = Region::query()->where('planet_id', $planet->id)->get();
            foreach($regions as $region) {
                $region->delete();
            }
            $planet->delete();
        }
        return response()->json(['success' => true]);
    }

}
