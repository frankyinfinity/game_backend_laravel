<?php

namespace App\Jobs;

use App\Models\Age;
use App\Models\AgePlayer;
use App\Models\ChimicalElement;
use App\Models\ComplexChimicalElement;
use App\Models\FamilyTile;
use App\Models\FamilyTileDiffusion;
use App\Models\FamilyTileLimit;
use App\Models\Map;
use App\Models\MapDetail;
use App\Models\MapDetailDiffusion;
use App\Models\MapDetailLimit;
use App\Models\MapDetailTile;
use App\Models\Phase;
use App\Models\PhaseColumn;
use App\Models\PhaseColumnPlayer;
use App\Models\PhasePlayer;
use App\Models\Planet;
use App\Models\Player;
use App\Models\PlayerHasScore;
use App\Models\PlayerRuleChimicalElement;
use App\Models\PlayerRuleChimicalElementDetail;
use App\Models\PlayerRuleChimicalElementDetailEffect;
use App\Models\PlayerValue;
use App\Models\Region;
use App\Models\RuleChimicalElement;
use App\Models\Score;
use App\Models\Specie;
use App\Models\Star;
use App\Models\Target;
use App\Models\TargetHasScore;
use App\Models\TargetHasScorePlayer;
use App\Models\TargetLink;
use App\Models\TargetLinkPlayer;
use App\Models\TargetPlayer;
use App\Models\Tile;
use App\Helper\Helper;
use App\Services\DockerContainerService;
use App\Services\EntityCreationService;
use App\Services\ExtendedBorderService;
use App\Jobs\CreatePlayerContainersJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class PlayerCreatedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutes

    /**
     * Raggio del bordo extended attorno a ogni MapDetail (in tile).
     */
    public const EXTENDED_RADIUS = ExtendedBorderService::EXTENDED_RADIUS;

    protected $player;

    protected $registrationData;

    /**
     * Create a new job instance.
     */
    public function __construct(Player $player, ?array $registrationData = null)
    {
        $this->player = $player;
        $this->registrationData = $registrationData;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        $player = $this->player;

        PlayerValue::ensureDefaultsForPlayer($player->id);
        PlayerValue::setValue($player->id, PlayerValue::KEY_DIVISION_COST, 50, PlayerValue::TYPE_INTEGER);
        PlayerValue::setValue($player->id, PlayerValue::KEY_LIFEPOINT_GENERATE_NEW_ENTITY, 40, PlayerValue::TYPE_INTEGER);

        /** @var DockerContainerService $containerService */
        $containerService = app(DockerContainerService::class);
        $containerService->ensurePlayerVolume($player);

        // Crea la Map (Map, MapDetail, tile, elementi, limit, diffusion) e risolve map_detail_id
        $mapDetailId = $this->createMapAndResolveDetailId($player);

        // Bordo di tile extended attorno a ogni MapDetail, in base alle regioni adiacenti
        if ($mapDetailId) {
            $this->generateExtendedBorders($mapDetailId);
        }

        // Initialize player
        $this->initializePlayerWithRegistrationData($player, $mapDetailId);

        // Clone RuleChimicalElements for the player
        $this->cloneRuleChimicalElements($player);

        // Crea tutte le tabelle per l'entity del player:
        // il service accetta in ingresso SOLO $i e $j
        if (!empty($this->registrationData)) {
            $entityCreationService = new EntityCreationService($player);
            $entityCreationService->createAllTablesForEntity(
                (int) ($this->registrationData['tile_i'] ?? 0),
                (int) ($this->registrationData['tile_j'] ?? 0)
            );
        }

        // Clone the objective structure for the player
        $this->cloneObjectiveStructure($player);

        // Crea tutte le tabelle per l'entity del player E avvia i container:
        // il service accetta in ingresso SOLO $i e $j ed il tutto gira in job.
        if (!empty($this->registrationData)) {
            CreatePlayerContainersJob::dispatch($player);
        }
        
    }

    /**
     * Crea la Map per il player e risolve l'id del MapDetail corrispondente
     * alla regione selezionata.
     */
    protected function createMapAndResolveDetailId(Player $player): ?int
    {
        $data = $this->registrationData;
        $planetId = $data['planet_id'] ?? null;
        $regionId = $data['region_id'] ?? null;

        if (!$planetId) {
            return null;
        }

        $map = $this->createPlayerMap($player, (int) $planetId, $data['star_id'] ?? null);

        if (!$map || !$regionId) {
            return null;
        }

        $mapDetail = MapDetail::where('map_id', $map->id)->get()
            ->first(function ($d) use ($regionId) {
                $rid = data_get($d->json_region, 'id');
                return $rid !== null && (int) $rid === (int) $regionId;
            });

        return $mapDetail?->id;
    }

    /**
     * Crea la Map per un player: record Map, immagine pianeta, e per ogni regione
     * un MapDetail (con immagine, limit/diffusion, tile ed elementi).
     */
    protected function createPlayerMap(Player $player, int $planetId, $starId): ?Map
    {
        $planet = Planet::find($planetId);
        if (!$planet) {
            Log::warning('[PlayerCreatedJob] pianeta non trovato', ['planet_id' => $planetId]);
            return null;
        }

        $star = $starId ? Star::find($starId) : null;

        $map = new Map();
        $map->player_id = (int) $player->id;
        $map->grid_width = (int) ($planet->planet_region_width ?? 0);
        $map->grid_height = (int) ($planet->planet_region_height ?? 0);
        $map->extended_radius = self::EXTENDED_RADIUS;
        $map->json_star = $star ? $star->toArray() : null;
        $map->json_planet = $planet->toArray();
        $map->image = '';
        $map->save();

        // Clona l'immagine unica del pianeta (planet_maps/{planet_id}.png) sul disk map_image
        $sourcePath = Storage::disk('planet_maps')->path($planet->id . '.png');

        // Se la mappa unica del pianeta non esiste ancora (es. mondo generato
        // random senza completamento), la genera al volo prima di clonarla
        if (!is_file($sourcePath)) {
            try {
                GeneratePlanetMapJob::dispatchSync($planet);
            } catch (\Throwable $e) {
                Log::warning('[PlayerCreatedJob] generazione mappa pianeta fallita', [
                    'planet_id' => $planet->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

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
            Log::warning('[PlayerCreatedJob] immagine pianeta non trovata', ['path' => $sourcePath]);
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

        Log::debug('[PlayerCreatedJob] map creata', [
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

        // Se l'immagine della regione non esiste ancora (job ancora in coda),
        // la genera al volo prima di clonarla
        if (!$region->modified_image) {
            try {
                GenerateRegionImagesJob::dispatchSync($region);
                $region = $region->fresh();
            } catch (\Throwable $e) {
                Log::warning('[PlayerCreatedJob] generazione immagine regione fallita', [
                    'region_id' => $region->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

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
                Log::warning('[PlayerCreatedJob] immagine regione non trovata', [
                    'region_id' => $region->id,
                    'path' => $sourcePath,
                ]);
            }
        }

        return $detail;
    }

    /**
     * Per ogni MapDetail della mappa del player: aggiunge un bordo di tile
     * extended (type=extended) guardando le regioni adiacenti su ogni lato
     * e rigenera l'immagine del MapDetail includendo il bordo.
     */
    protected function generateExtendedBorders(int $mapDetailId): void
    {
        $mapDetail = MapDetail::find($mapDetailId);
        if (!$mapDetail) {
            return;
        }

        app(ExtendedBorderService::class)->processMap((int) $mapDetail->map_id);
    }

    /**
     * Popola MapDetailLimit(+Detail) e MapDetailDiffusion(+Detail) per un MapDetail.
     */
    protected function populateMapDetailLimitsAndDiffusions(MapDetail $detail): void
    {
        $familyTiles = FamilyTile::query()->get();
        $chemicalElements = ChimicalElement::all();
        $complexElements = ComplexChimicalElement::all();
        $now = now();

        $limits = FamilyTileLimit::all()->groupBy(function ($l) {
            return $l->family_tile_id . '_' . ($l->chimical_element_id ?: ('c' . $l->complex_chimical_element_id));
        });
        $diffusionsByFamily = FamilyTileDiffusion::with(['chimicalElement', 'complexChimicalElement'])->get()->groupBy('family_tile_id');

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

        $limitIds = MapDetailLimit::where('map_detail_id', $detail->id)->get()->keyBy('family_tile_id');
        $diffusionIds = MapDetailDiffusion::where('map_detail_id', $detail->id)->get()->keyBy('family_tile_id');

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
    protected function chunkInsert(string $table, array $rows, int $chunkSize = 500): void
    {
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /**
     * Popola MapDetailTile (ed elementi) per ogni tile della regione.
     */
    protected function populateMapDetailTiles(MapDetail $detail, Region $region): void
    {
        $gridH = (int) ($region->height ?? 0);
        $gridW = (int) ($region->width ?? 0);
        if ($gridH <= 0 || $gridW <= 0) {
            return;
        }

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

        $defaultTile = $region->climate && $region->climate->defaultTile
            ? $region->climate->defaultTile->toArray()
            : null;

        $now = now();
        $tileRows = [];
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
                    'data' => json_encode([
                        'i' => $ti,
                        'j' => $tj,
                        'map_detail_id' => $detail->id,
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $td = is_array($tileData) ? $tileData : null;
                $familyTileByCell[$ti . ':' . $tj] = $td['family_tile_id'] ?? null;
            }
        }

        $this->chunkInsert('map_detail_tile', $tileRows);

        $tiles = MapDetailTile::where('map_detail_id', $detail->id)->get()
            ->keyBy(function ($t) { return $t->tile_i . ':' . $t->tile_j; });

        // Usa le diffusioni per-map-detail (MapDetailDiffusionDetail), copiate da
        // FamilyTileDiffusion in populateMapDetailLimitsAndDiffusions: come nel
        // vecchio sistema birth_region, dove le diffusioni erano per-regione.
        $diffusionsByFamily = MapDetailDiffusion::query()
            ->where('map_detail_id', $detail->id)
            ->with('mapDetailDiffusionDetails')
            ->get()
            ->keyBy('family_tile_id');

        $elementRows = [];
        foreach ($familyTileByCell as $cellKey => $familyTileId) {
            if (!$familyTileId) {
                continue;
            }
            $tile = $tiles->get($cellKey);
            if (!$tile) {
                continue;
            }
            $diffusion = $diffusionsByFamily->get($familyTileId);
            if (!$diffusion) {
                continue;
            }
            foreach ($diffusion->mapDetailDiffusionDetails as $diffDetail) {
                $quantity = rand((int) $diffDetail->from, (int) $diffDetail->to);
                if ($quantity === 0) {
                    continue;
                }
                $jsonChimical = $diffDetail->json_chimical_element;
                $jsonComplex = $diffDetail->json_complex_chimical_element;
                if (!$jsonChimical && !$jsonComplex) {
                    continue;
                }
                $elementRows[] = [
                    'map_detail_tile_id' => $tile->id,
                    'json_chimical_element_id' => $jsonChimical ? json_encode($jsonChimical) : null,
                    'json_complex_chimical_element_id' => $jsonComplex ? json_encode($jsonComplex) : null,
                    'quantity' => $quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $this->chunkInsert('map_detail_tile_element', $elementRows);
    }

    /**
     * Initialize player with registration data.
     */
    protected function initializePlayerWithRegistrationData(Player $player, ?int $mapDetailId = null): void
    {

        $data = $this->registrationData;
        if (!$data) {
            return;
        }

        // Update Player con map_detail_id (la Map e' gia' stata creata in handle)
        $player->update([
            'map_detail_id' => $mapDetailId,
        ]);

        // Create Player Scores
        $scores = Score::all();
        foreach ($scores as $score) {
            PlayerHasScore::query()->create([
                'player_id' => $player->id,
                'score_id' => $score->id,
            ]);
        }

        // Create Specie (LUCA) per il player: verrà usata da EntityCreationService
        // per creare l'entity con tutte le sue tabelle (in handle(), con solo $i e $j)
        Specie::query()->create([
            'player_id' => $player->id,
            'name' => $data['name_specie'],
            'luca' => true,
        ]);

    }

    /**
     * Clone the entire objective structure for a new player.
     */
    protected function cloneObjectiveStructure(Player $player): void
    {
        // Maps to track original IDs to player IDs
        $ageMap = [];
        $phaseMap = [];
        $phaseColumnMap = [];
        $targetMap = [];

        // Clone Ages
        $ages = Age::orderBy('order')->get();
        $isFirstAge = true;
        foreach ($ages as $age) {
            $agePlayer = AgePlayer::create([
                'player_id' => $player->id,
                'age_id' => $age->id,
                'name' => $age->name,
                'order' => $age->order,
                'state' => $isFirstAge ? AgePlayer::STATE_UNLOCKED : AgePlayer::STATE_LOCKED,
            ]);
            $ageMap[$age->id] = $agePlayer->id;
            $isFirstAge = false;
        }

        // Clone Phases - unlock only the very first phase of the first age
        $firstAgeId = Age::orderBy('order')->value('id');
        $firstPhaseId = Phase::where('age_id', $firstAgeId)->orderBy('order')->value('id');
        $phases = Phase::orderBy('order')->get();
        foreach ($phases as $phase) {
            $isFirstAgePhase = ($phase->id === $firstPhaseId);
            $phasePlayer = PhasePlayer::create([
                'player_id' => $player->id,
                'age_player_id' => $ageMap[$phase->age_id],
                'phase_id' => $phase->id,
                'name' => $phase->name,
                'height' => $phase->height,
                'order' => $phase->order,
                'state' => $isFirstAgePhase ? PhasePlayer::STATE_UNLOCKED : PhasePlayer::STATE_LOCKED,
            ]);
            $phaseMap[$phase->id] = $phasePlayer->id;
        }

        // Clone PhaseColumns
        $phaseColumns = PhaseColumn::all();
        foreach ($phaseColumns as $phaseColumn) {
            $phaseColumnPlayer = PhaseColumnPlayer::create([
                'player_id' => $player->id,
                'phase_player_id' => $phaseMap[$phaseColumn->phase_id],
                'phase_column_id' => $phaseColumn->id,
                'uid' => $phaseColumn->uid,
            ]);
            $phaseColumnMap[$phaseColumn->id] = $phaseColumnPlayer->id;
        }

        // Clone Targets - unlock only the very first target of first phase in first age
        $firstPhaseColumnId = PhaseColumn::where('phase_id', $firstPhaseId)
            ->orderBy('id')
            ->value('id');
        $firstTargetId = Target::where('phase_column_id', $firstPhaseColumnId)
            ->orderBy('slot')
            ->orderBy('id')
            ->value('id');

        $targets = Target::all();
        foreach ($targets as $target) {
            // Only the first target of first phase in first age is unlocked
            $isFirstPhaseTarget = ($target->id === $firstTargetId);
            $targetPlayer = TargetPlayer::create([
                'player_id' => $player->id,
                'phase_column_player_id' => $phaseColumnMap[$target->phase_column_id],
                'target_id' => $target->id,
                'slot' => $target->slot,
                'title' => $target->title,
                'description' => $target->description,
                'state' => $isFirstPhaseTarget ? TargetPlayer::STATE_UNLOCKED : TargetPlayer::STATE_LOCKED,
            ]);
            $targetMap[$target->id] = $targetPlayer->id;

            // Clone reward script from template target disk to player target disk
            $sourceFilename = $target->id . '.php';
            $destinationFilename = $targetPlayer->id . '.php';
            try {
                if (Storage::disk('rewards')->exists($sourceFilename)) {
                    $rewardContent = Storage::disk('rewards')->get($sourceFilename);
                    Storage::disk('rewards_player')->put($destinationFilename, $rewardContent);
                }
            } catch (\Throwable $e) {
                Log::warning('Unable to clone target reward file for player target', [
                    'player_id' => $player->id,
                    'target_id' => $target->id,
                    'target_player_id' => $targetPlayer->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Clone TargetHasScores
        $targetHasScores = TargetHasScore::all();
        foreach ($targetHasScores as $targetHasScore) {
            TargetHasScorePlayer::create([
                'player_id' => $player->id,
                'target_player_id' => $targetMap[$targetHasScore->target_id],
                'score_id' => $targetHasScore->score_id,
                'value' => $targetHasScore->value,
            ]);
        }

        // Clone TargetLinks
        $targetLinks = TargetLink::all();
        foreach ($targetLinks as $targetLink) {
            TargetLinkPlayer::create([
                'player_id' => $player->id,
                'from_target_player_id' => $targetMap[$targetLink->from_target_id],
                'to_target_player_id' => $targetMap[$targetLink->to_target_id],
            ]);
        }
    }

    /**
     * Clone RuleChimicalElements for the player.
     */
    protected function cloneRuleChimicalElements(Player $player): void
    {
        $ruleChimicalElementIds = $player->str_rule_chimical_element_ids;
        if (empty($ruleChimicalElementIds)) {
            return;
        }

        $ruleIds = array_filter(array_map('trim', explode(',', $ruleChimicalElementIds)));
        foreach ($ruleIds as $ruleId) {
            $rule = RuleChimicalElement::with(['details', 'details.effects'])->find($ruleId);
            if (!$rule) {
                continue;
            }

            $playerRule = PlayerRuleChimicalElement::create([
                'player_id' => $player->id,
                'chimical_element_id' => $rule->chimical_element_id,
                'complex_chimical_element_id' => $rule->complex_chimical_element_id,
                'min' => $rule->min,
                'max' => $rule->max,
                'title' => $rule->title,
                'default_value' => $rule->default_value,
                'quantity_tick_degradation' => $rule->quantity_tick_degradation,
                'percentage_degradation' => $rule->percentage_degradation,
                'degradable' => $rule->degradable,
            ]);

            foreach ($rule->details as $detail) {
                $playerDetail = PlayerRuleChimicalElementDetail::create([
                    'player_rule_chimical_element_id' => $playerRule->id,
                    'min' => $detail->min,
                    'max' => $detail->max,
                    'color' => $detail->color,
                ]);

                foreach ($detail->effects as $effect) {
                    PlayerRuleChimicalElementDetailEffect::create([
                        'player_rule_chimical_element_detail_id' => $playerDetail->id,
                        'type' => $effect->type,
                        'gene_id' => $effect->gene_id,
                        'value' => $effect->value,
                        'duration' => $effect->duration,
                    ]);
                }
            }
        }
    }

}
