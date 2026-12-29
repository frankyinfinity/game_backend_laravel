<?php

namespace App\Jobs;

use App\Models\MapDetail;
use App\Models\MapDetailTile;
use App\Models\MapDetailTileElement;
use App\Models\MapDetailLimit;
use App\Models\ComplexChimicalElement;
use App\Models\FamilyTile;
use App\Models\GeneratorChimicalElement;
use App\Models\PlayerValue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CalculateChimicalElementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $mapDetailId;

    public function __construct(int $mapDetailId)
    {
        $this->mapDetailId = $mapDetailId;
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $mapDetailId = $this->mapDetailId;

        $mapDetail = MapDetail::find($mapDetailId);
        if ($mapDetail === null) {
            Log::warning('[CalculateChimicalElementJob] Map detail non trovata', [
                'map_detail_id' => $mapDetailId,
            ]);

            return;
        }

        $player = \App\Models\Player::query()->where('map_detail_id', $mapDetail->id)->first();
        if ($player === null) {
            Log::warning('[CalculateChimicalElementJob] Player non trovato', [
                'map_detail_id' => $mapDetailId,
            ]);

            return;
        }

        $playerId = $player->id;
        PlayerValue::setFlag($playerId, PlayerValue::KEY_CHIMICAL_ELEMENT, true);

        try {
            $this->processCalculateChimicalElement($mapDetail, $playerId);
        } finally {
            PlayerValue::setFlag($playerId, PlayerValue::KEY_CHIMICAL_ELEMENT, false);
        }
    }

    private function processCalculateChimicalElement(MapDetail $mapDetail, int $playerId): void
    {
        $mapDetailId = $mapDetail->id;

        Log::info('[CalculateChimicalElementJob] Chiamata ricevuta', [
            'map_detail_id' => $mapDetailId,
        ]);

        $detailsWithGenerators = MapDetailTile::query()
            ->where('map_detail_id', $mapDetailId)
            ->where('type', MapDetailTile::TYPE_NORMAL)
            ->whereNotNull('json_generator')
            ->get();

        $created = 0;

        foreach ($detailsWithGenerators as $mapDetailTile) {
            $result = $this->processGeneratorDetail($mapDetailTile);

            if ($result === null) {
                continue;
            }

            $created++;

            $maxRadius = $result['depth'] ?? 0;
            $tickQuantity = $result['tick_quantity'];

            if ($maxRadius > 0) {
                $this->distributeByRadius(
                    $mapDetail,
                    $mapDetailTile->tile_i,
                    $mapDetailTile->tile_j,
                    $result['json_chimical_element'],
                    $maxRadius,
                    $tickQuantity
                );
            }
        }

        Log::info('[CalculateChimicalElementJob] Completato', [
            'map_detail_id' => $mapDetailId,
            'details_with_generators' => $detailsWithGenerators->count(),
            'created' => $created,
        ]);

        $this->generateComplexElements($mapDetail);
    }

    private function generateComplexElements(MapDetail $mapDetail): void
    {
        $complexElements = ComplexChimicalElement::query()
            ->with('details')
            ->get();

        foreach ($complexElements as $complexElement) {
            $tilesWithElements = MapDetailTileElement::query()
                ->whereHas('mapDetailTile', function ($q) use ($mapDetail) {
                    $q->where('map_detail_id', $mapDetail->id)
                        ->where('type', MapDetailTile::TYPE_NORMAL);
                })
                ->where(function ($q) {
                    $q->whereNotNull('json_chimical_element_id')
                        ->orWhereNotNull('json_complex_chimical_element_id');
                })
                ->get()
                ->groupBy('map_detail_tile_id');

            foreach ($tilesWithElements as $detailId => $elements) {
                $canGenerate = true;
                $consumedQuantities = [];

                foreach ($complexElement->details as $detail) {
                    $requiredElement = $elements->first(function ($el) use ($detail) {
                        if ($detail->chimical_element_id) {
                            $jsonEl = is_string($el->json_chimical_element_id)
                                ? json_decode($el->json_chimical_element_id, true)
                                : $el->json_chimical_element_id;

                            return $jsonEl && ($jsonEl['id'] ?? null) == $detail->chimical_element_id;
                        }
                        if ($detail->complex_chimical_element_id) {
                            $jsonEl = is_string($el->json_complex_chimical_element_id)
                                ? json_decode($el->json_complex_chimical_element_id, true)
                                : $el->json_complex_chimical_element_id;

                            return $jsonEl && ($jsonEl['id'] ?? null) == $detail->complex_chimical_element_id;
                        }

                        return false;
                    });

                    if (!$requiredElement || $requiredElement->quantity < $detail->quantity) {
                        $canGenerate = false;
                        break;
                    }

                    $consumedQuantities[] = [
                        'element' => $requiredElement,
                        'required' => $detail->quantity,
                    ];
                }

                if ($canGenerate) {
                    $jsonComplexElement = json_encode([
                        'id' => $complexElement->id,
                        'name' => $complexElement->name,
                        'symbol' => $complexElement->symbol,
                    ]);

                    foreach ($consumedQuantities as $consume) {
                        $newQty = $consume['element']->quantity - $consume['required'];
                        if ($newQty > 0) {
                            $consume['element']->update(['quantity' => $newQty]);
                        } else {
                            $consume['element']->delete();
                        }
                    }

                    $existingComplex = MapDetailTileElement::query()
                        ->where('map_detail_tile_id', $detailId)
                        ->where('json_complex_chimical_element_id', $jsonComplexElement)
                        ->first();

                    if ($existingComplex) {
                        $mapDetailTile = MapDetailTile::find($detailId);
                        $limit = $mapDetailTile ? $this->getLimitValue($mapDetail, $mapDetailTile, $jsonComplexElement) : FamilyTile::DEFAULT_LIMIT_VALUE;
                        if ($existingComplex->quantity < $limit) {
                            $existingComplex->update([
                                'quantity' => $existingComplex->quantity + 1,
                            ]);
                        }
                    } else {
                        MapDetailTileElement::query()->create([
                            'map_detail_tile_id' => $detailId,
                            'json_chimical_element_id' => null,
                            'json_complex_chimical_element_id' => $jsonComplexElement,
                            'quantity' => 1,
                        ]);
                    }
                }
            }
        }
    }

    private function getLimitValue(MapDetail $mapDetail, MapDetailTile $mapDetailTile, string $jsonElement): int
    {
        $tileData = is_string($mapDetailTile->json_tile)
            ? json_decode($mapDetailTile->json_tile, true)
            : $mapDetailTile->json_tile;

        $familyTileId = is_array($tileData) ? ($tileData['family_tile_id'] ?? null) : $tileData;

        if (!$familyTileId) {
            return FamilyTile::DEFAULT_LIMIT_VALUE;
        }

        $mapDetailLimit = MapDetailLimit::query()
            ->where('map_detail_id', $mapDetail->id)
            ->where('family_tile_id', $familyTileId)
            ->first();

        if (!$mapDetailLimit) {
            return FamilyTile::DEFAULT_LIMIT_VALUE;
        }

        $elementData = json_decode($jsonElement, true);
        $elementId = $elementData['id'] ?? null;

        $limitDetail = $mapDetailLimit->mapDetailLimitDetails()
            ->where(function ($q) use ($elementId) {
                $q->where('json_chimical_element->id', $elementId)
                    ->orWhere('json_complex_chimical_element->id', $elementId);
            })
            ->first();

        $value = $limitDetail ? $limitDetail->limit_value : FamilyTile::DEFAULT_LIMIT_VALUE;
        return $value;

    }

    private function processGeneratorDetail(MapDetailTile $mapDetailTile): ?array
    {
        $generatorData = is_string($mapDetailTile->json_generator)
            ? json_decode($mapDetailTile->json_generator, true)
            : $mapDetailTile->json_generator;

        if (!is_array($generatorData) || !isset($generatorData['id'])) {
            return null;
        }

        $generator = GeneratorChimicalElement::with('chimicalElement')->find($generatorData['id']);
        if ($generator === null) {
            return null;
        }

        $chimicalElement = $generator->chimicalElement;

        $jsonChimicalElement = $chimicalElement ? json_encode([
            'id' => $chimicalElement->id,
            'name' => $chimicalElement->name,
            'symbol' => $chimicalElement->symbol,
        ]) : null;

        return ['json_chimical_element' => $jsonChimicalElement, 'depth' => $generator->depth ?? 0, 'tick_quantity' => $generator->tick_quantity];
    }

    private function distributeByRadius(
        MapDetail $mapDetail,
        int $centerI,
        int $centerJ,
        ?string $jsonChimicalElement,
        int $radius,
        int $totalQuantity
    ): void {
        $allTiles = [];

        $centerDetail = MapDetailTile::query()
            ->where('map_detail_id', $mapDetail->id)
            ->where('type', MapDetailTile::TYPE_NORMAL)
            ->where('tile_i', $centerI)
            ->where('tile_j', $centerJ)
            ->first();

        if ($centerDetail) {
            $allTiles[] = $centerDetail;
        }

        for ($r = 1; $r <= $radius; $r++) {
            for ($di = -$r; $di <= $r; $di++) {
                for ($dj = -$r; $dj <= $r; $dj++) {
                    if (abs($di) < $r && abs($dj) < $r) {
                        continue;
                    }

                    $ni = $centerI + $di;
                    $nj = $centerJ + $dj;

                    if ($ni < 0 || $nj < 0 || $ni >= $mapDetail->grid_height || $nj >= $mapDetail->grid_width) {
                        continue;
                    }

                    $detail = MapDetailTile::query()
                        ->where('map_detail_id', $mapDetail->id)
                        ->where('type', MapDetailTile::TYPE_NORMAL)
                        ->where('tile_i', $ni)
                        ->where('tile_j', $nj)
                        ->first();

                    if ($detail) {
                        $allTiles[] = $detail;
                    }
                }
            }
        }

        if (empty($allTiles)) {
            return;
        }

        $remaining = $totalQuantity;

        while ($remaining > 0) {
            $availableTiles = [];

            foreach ($allTiles as $tile) {
                $existingData = MapDetailTileElement::query()
                    ->where('map_detail_tile_id', $tile->id)
                    ->where('json_chimical_element_id', $jsonChimicalElement)
                    ->first();

                $limit = $this->getLimitValue($mapDetail, $tile, $jsonChimicalElement);

                if (!$existingData || $existingData->quantity < $limit) {
                    $availableTiles[] = $tile;
                }
            }

            if (empty($availableTiles)) {
                break;
            }

            $target = $availableTiles[array_rand($availableTiles)];

            $existingData = MapDetailTileElement::query()
                ->where('map_detail_tile_id', $target->id)
                ->where('json_chimical_element_id', $jsonChimicalElement)
                ->first();

            $currentQty = $existingData ? $existingData->quantity : 0;
            $limit = $this->getLimitValue($mapDetail, $target, $jsonChimicalElement);
            $spaceAvailable = $limit - $currentQty;

            if ($spaceAvailable <= 0) {
                continue;
            }

            $maxPortion = min(ceil($remaining / 3), $spaceAvailable);
            $portion = rand(1, max(1, $maxPortion));

            if ($existingData) {
                $existingData->update([
                    'quantity' => $currentQty + $portion,
                ]);
            } else {
                MapDetailTileElement::query()->create([
                    'map_detail_tile_id' => $target->id,
                    'json_chimical_element_id' => $jsonChimicalElement,
                    'json_complex_chimical_element_id' => null,
                    'quantity' => $portion,
                ]);
            }

            $remaining -= $portion;
        }
    }
}
