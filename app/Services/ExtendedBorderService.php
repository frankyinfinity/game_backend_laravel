<?php

namespace App\Services;

use App\Helper\Helper;
use App\Models\Map;
use App\Models\MapDetail;
use App\Models\MapDetailTile;
use App\Models\Tile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * Genera il bordo di tile extended (type=extended) attorno a ogni MapDetail
 * in base alle regioni adiacenti, e rigenera l'immagine del MapDetail.
 *
 * Logica condivisa tra PlayerCreatedJob (registrazione player) e il comando
 * di rigenerazione immagini.
 */
class ExtendedBorderService
{
    /**
     * Raggio del bordo extended attorno a ogni MapDetail (in tile).
     */
    public const EXTENDED_RADIUS = 2;

    /**
     * Per ogni MapDetail della mappa: aggiunge il bordo extended e rigenera
     * l'immagine. Idempotente: le righe extended esistenti vengono sostituite.
     */
    public function processMap(int $mapId): void
    {
        $details = MapDetail::where('map_id', $mapId)->get();
        if ($details->isEmpty()) {
            return;
        }
        $byCoord = $details->keyBy(fn (MapDetail $d) => $d->i . ':' . $d->j);

        // Raggio extended dalla mappa (fallback: costante)
        $map = Map::find($mapId);
        $radius = (int) ($map->extended_radius ?? self::EXTENDED_RADIUS);
        if ($radius < 0) {
            $radius = 0;
        }

        // Cache: tiles di un MapDetail per coordinata, tile extended per tile_id sorgente
        $tilesCache = [];
        $extendedCache = [];

        foreach ($details as $detail) {
            $this->addExtendedBorder($detail, $byCoord, $tilesCache, $extendedCache, $radius);
        }
    }

    /**
     * Elabora un singolo MapDetail: aggiunge il bordo extended e rigenera
     * l'immagine. Idempotente: le righe extended esistenti vengono sostituite.
     */
    public function processDetail(MapDetail $detail, int $mapId): void
    {
        $details = MapDetail::where('map_id', $mapId)->get();
        if ($details->isEmpty()) {
            return;
        }
        $byCoord = $details->keyBy(fn (MapDetail $d) => $d->i . ':' . $d->j);

        $map = Map::find($mapId);
        $radius = (int) ($map->extended_radius ?? self::EXTENDED_RADIUS);
        if ($radius < 0) {
            $radius = 0;
        }

        $tilesCache = [];
        $extendedCache = [];

        $this->addExtendedBorder($detail, $byCoord, $tilesCache, $extendedCache, $radius);
    }

    /**
     * Riclona l'immagine della regione (map_tile/{region_id}/{modified_image})
     * sul disk map_detail_image, come fa createMapDetail in PlayerCreatedJob.
     */
    public function refreshBaseImage(MapDetail $detail): void
    {
        $region = $detail->json_region ?? null;
        $regionId = is_array($region) ? ($region['id'] ?? null) : null;
        $modifiedImage = is_array($region) ? ($region['modified_image'] ?? null) : null;
        $regionName = is_array($region) ? ($region['name'] ?? null) : null;

        if (!$regionId || !$modifiedImage) {
            return;
        }

        $sourcePath = Storage::disk('map_tile')->path($regionId . '/' . $modifiedImage);
        if (!is_file($sourcePath)) {
            return;
        }

        $ext = pathinfo($modifiedImage, PATHINFO_EXTENSION) ?: 'png';
        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($regionName ?? 'region_' . $regionId));
        $filename = $detail->map_id . '/' . $safeName . '.' . $ext;
        $destPath = Storage::disk('map_detail_image')->path($filename);

        if (!is_dir(dirname($destPath))) {
            mkdir(dirname($destPath), 0755, true);
        }
        copy($sourcePath, $destPath);

        if ($detail->image !== $filename) {
            $detail->image = $filename;
            $detail->save();
        }
    }

    /**
     * Aggiunge il bordo extended a un singolo MapDetail e ne rigenera l'immagine.
     */
    protected function addExtendedBorder(MapDetail $detail, $byCoord, array &$tilesCache, array &$extendedCache, int $radius): void
    {
        $gridW = (int) $detail->grid_width;
        $gridH = (int) $detail->grid_height;
        if ($gridW <= 0 || $gridH <= 0) {
            return;
        }

        $i = (int) $detail->i;
        $j = (int) $detail->j;

        $top = $byCoord->get(($i - 1) . ':' . $j);
        $bottom = $byCoord->get(($i + 1) . ':' . $j);
        $left = $byCoord->get($i . ':' . ($j - 1));
        $right = $byCoord->get($i . ':' . ($j + 1));
        $topLeft = $byCoord->get(($i - 1) . ':' . ($j - 1));
        $topRight = $byCoord->get(($i - 1) . ':' . ($j + 1));
        $bottomLeft = $byCoord->get(($i + 1) . ':' . ($j - 1));
        $bottomRight = $byCoord->get(($i + 1) . ':' . ($j + 1));

        // tile_id sorgente in una cella del MapDetail vicino (cache per detail)
        $sourceTileId = function (MapDetail $neighbor, int $ti, int $tj) use (&$tilesCache): ?int {
            if (!isset($tilesCache[$neighbor->id])) {
                $tilesCache[$neighbor->id] = MapDetailTile::where('map_detail_id', $neighbor->id)
                    ->get()
                    ->keyBy(fn (MapDetailTile $t) => $t->tile_i . ':' . $t->tile_j);
            }
            $row = $tilesCache[$neighbor->id]->get($ti . ':' . $tj);
            $tile = $row ? $row->json_tile : null;
            return is_array($tile) && isset($tile['id']) ? (int) $tile['id'] : null;
        };

        $R = $radius;

        // Celle extended: [tile_i, tile_j, tile_id sorgente, map_detail_id vicino, i/j sorgente]
        // I bordi usano la riga/colonna piu' vicina del vicino (anelli r=1..R);
        // gli angoli sono blocchi R×R: prima il vicino diagonale, poi i laterali.
        // Se il vicino non esiste (detail sul bordo della mappa) si usa come
        // sorgente il bordo PROPRIO del detail, specchiato verso l'esterno.
        $cells = [];

        // Ritorna la cella extended provando i candidati [MapDetail, srcTi, srcTj] in ordine
        $pickCell = function (int $ti, int $tj, array $candidates) use ($sourceTileId): ?array {
            foreach ($candidates as [$neighbor, $sti, $stj]) {
                $src = $sourceTileId($neighbor, $sti, $stj);
                if ($src) {
                    return [$ti, $tj, $src, $neighbor->id, $sti, $stj];
                }
            }
            return null;
        };

        for ($r = 1; $r <= $R; $r++) {
            for ($tj = 0; $tj < $gridW; $tj++) {
                // Bordo in alto: riga inferiore del vicino, o riga superiore propria
                $candidates = [];
                if ($top) {
                    $candidates[] = [$top, (int) $top->grid_height - $r, $tj];
                }
                $candidates[] = [$detail, $r - 1, $tj];
                if ($cell = $pickCell(-$r, $tj, $candidates)) {
                    $cells[] = $cell;
                }

                // Bordo in basso: riga superiore del vicino, o riga inferiore propria
                $candidates = [];
                if ($bottom) {
                    $candidates[] = [$bottom, $r - 1, $tj];
                }
                $candidates[] = [$detail, $gridH - $r, $tj];
                if ($cell = $pickCell($gridH - 1 + $r, $tj, $candidates)) {
                    $cells[] = $cell;
                }
            }
            for ($ti = 0; $ti < $gridH; $ti++) {
                // Bordo a sinistra: colonna destra del vicino, o colonna sinistra propria
                $candidates = [];
                if ($left) {
                    $candidates[] = [$left, $ti, (int) $left->grid_width - $r];
                }
                $candidates[] = [$detail, $ti, $r - 1];
                if ($cell = $pickCell($ti, -$r, $candidates)) {
                    $cells[] = $cell;
                }

                // Bordo a destra: colonna sinistra del vicino, o colonna destra propria
                $candidates = [];
                if ($right) {
                    $candidates[] = [$right, $ti, $r - 1];
                }
                $candidates[] = [$detail, $ti, $gridW - $r];
                if ($cell = $pickCell($ti, $gridW - 1 + $r, $candidates)) {
                    $cells[] = $cell;
                }
            }
        }

        for ($ri = 1; $ri <= $R; $ri++) {
            for ($rj = 1; $rj <= $R; $rj++) {
                // topLeft: diagonale, poi top/left, infine angolo proprio
                $candidates = [];
                if ($topLeft) {
                    $candidates[] = [$topLeft, (int) $topLeft->grid_height - $ri, (int) $topLeft->grid_width - $rj];
                }
                if ($top) {
                    $candidates[] = [$top, (int) $top->grid_height - $ri, 0];
                }
                if ($left) {
                    $candidates[] = [$left, 0, (int) $left->grid_width - $rj];
                }
                $candidates[] = [$detail, $ri - 1, $rj - 1];
                if ($cell = $pickCell(-$ri, -$rj, $candidates)) {
                    $cells[] = $cell;
                }

                // topRight
                $candidates = [];
                if ($topRight) {
                    $candidates[] = [$topRight, (int) $topRight->grid_height - $ri, $rj - 1];
                }
                if ($top) {
                    $candidates[] = [$top, (int) $top->grid_height - $ri, (int) $top->grid_width - 1];
                }
                if ($right) {
                    $candidates[] = [$right, $ri - 1, $rj - 1];
                }
                $candidates[] = [$detail, $ri - 1, $gridW - $rj];
                if ($cell = $pickCell(-$ri, $gridW - 1 + $rj, $candidates)) {
                    $cells[] = $cell;
                }

                // bottomLeft
                $candidates = [];
                if ($bottomLeft) {
                    $candidates[] = [$bottomLeft, $ri - 1, (int) $bottomLeft->grid_width - $rj];
                }
                if ($bottom) {
                    $candidates[] = [$bottom, $ri - 1, 0];
                }
                if ($left) {
                    $candidates[] = [$left, (int) $left->grid_height - $ri, (int) $left->grid_width - $rj];
                }
                $candidates[] = [$detail, $gridH - $ri, $rj - 1];
                if ($cell = $pickCell($gridH - 1 + $ri, -$rj, $candidates)) {
                    $cells[] = $cell;
                }

                // bottomRight
                $candidates = [];
                if ($bottomRight) {
                    $candidates[] = [$bottomRight, $ri - 1, $rj - 1];
                }
                if ($bottom) {
                    $candidates[] = [$bottom, $ri - 1, (int) $bottom->grid_width - 1];
                }
                if ($right) {
                    $candidates[] = [$right, (int) $right->grid_height - $ri, $rj - 1];
                }
                $candidates[] = [$detail, $gridH - $ri, $gridW - $rj];
                if ($cell = $pickCell($gridH - 1 + $ri, $gridW - 1 + $rj, $candidates)) {
                    $cells[] = $cell;
                }
            }
        }

        // Risolve il tile extended (state=extended, tile_id = tile sorgente)
        $extendedTiles = [];
        foreach ($cells as [$ti, $tj, $srcId, $srcDetailId, $srcTi, $srcTj]) {
            if (!array_key_exists($srcId, $extendedCache)) {
                $extendedCache[$srcId] = Tile::query()
                    ->where('tile_id', $srcId)
                    ->where('state', Tile::STATE_EXTENDED)
                    ->first();
            }
            $ext = $extendedCache[$srcId];
            if ($ext) {
                $extendedTiles[] = [$ti, $tj, $ext, $srcDetailId, $srcTi, $srcTj];
            }
        }

        if (empty($extendedTiles)) {
            // Nessun vicino: rigenera comunque l'immagine con default+tile,
            // cosi' anche i detail senza bordo extended hanno il default layer.
            $this->regenerateDetailImageWithExtendedBorder($detail, [], $radius);
            return;
        }

        // Sostituisce le righe extended esistenti (idempotente)
        MapDetailTile::query()
            ->where('map_detail_id', $detail->id)
            ->where('type', MapDetailTile::TYPE_EXTENDED)
            ->delete();

        // Popola map_detail_tile con type=extended
        $now = now();
        $rows = [];
        foreach ($extendedTiles as [$ti, $tj, $ext, $srcDetailId, $srcTi, $srcTj]) {
            $rows[] = [
                'map_detail_id' => $detail->id,
                'type' => MapDetailTile::TYPE_EXTENDED,
                'tile_i' => $ti,
                'tile_j' => $tj,
                'json_tile' => json_encode($ext->toArray()),
                'json_generator' => null,
                'json_coordinates' => null,
                'data' => json_encode([
                    'i' => $srcTi,
                    'j' => $srcTj,
                    'map_detail_id' => $srcDetailId,
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->chunkInsert('map_detail_tile', $rows);

        // Rigenera l'immagine: default + tile + tile extended attorno
        $this->regenerateDetailImageWithExtendedBorder($detail, $extendedTiles, $radius);
    }

    /**
     * Genera una nuova immagine per il MapDetail: tile default su tutta la
     * griglia, poi tile normali, poi tile extended attorno al bordo.
     */
    protected function regenerateDetailImageWithExtendedBorder(
        MapDetail $detail,
        array $extendedTiles,
        int $radius
    ): void {
        $tileSize = Helper::TILE_SIZE;
        $gridW = (int) $detail->grid_width;
        $gridH = (int) $detail->grid_height;

        // Bounds dell'immagine derivati dalle CELLE EXTENDED REALI (stesse
        // righe map_detail_tile type=extended): l'immagine e' sempre allineata
        // alla griglia disegnata, anche se mancano tile extended su qualche
        // lato o angolo.
        $minI = 0;
        $maxI = $gridH - 1;
        $minJ = 0;
        $maxJ = $gridW - 1;
        foreach ($extendedTiles as [$ti, $tj]) {
            $minI = min($minI, $ti);
            $maxI = max($maxI, $ti);
            $minJ = min($minJ, $tj);
            $maxJ = max($maxJ, $tj);
        }

        $manager = ImageManager::usingDriver(Driver::class);
        $canvas = $manager->createImage(($maxJ - $minJ + 1) * $tileSize, ($maxI - $minI + 1) * $tileSize);

        // Layer 1: tile default del climate su TUTTA la griglia (anche extended),
        // cosi' le aree trasparententi dei tile non restano vuote.
        // json_climate contiene default_tile_id (non la relazione default_tile)
        $defaultTile = Helper::getMapDetailDefaultTile($detail);
        $defaultPath = $this->resolveTileImagePath(
            $defaultTile['image'] ?? null,
            $defaultTile['id'] ?? null
        );
        if ($defaultPath) {
            for ($ti = $minI; $ti <= $maxI; $ti++) {
                for ($tj = $minJ; $tj <= $maxJ; $tj++) {
                    $defaultImg = $manager->decode($defaultPath);
                    $defaultImg->resize($tileSize, $tileSize);
                    $canvas->insert($defaultImg, ($tj - $minJ) * $tileSize, ($ti - $minI) * $tileSize, 'top-left');
                }
            }
        }

        // Layer 2: tile normali sopra il default
        $normalTiles = MapDetailTile::query()
            ->where('map_detail_id', $detail->id)
            ->where('type', '!=', MapDetailTile::TYPE_EXTENDED)
            ->get();
        foreach ($normalTiles as $row) {
            $tileData = $row->json_tile;
            if (!is_array($tileData)) {
                $tileData = json_decode((string) $tileData, true);
            }
            if (!is_array($tileData)) {
                continue;
            }
            $imgPath = $this->resolveTileImagePath($tileData['image'] ?? null, $tileData['id'] ?? null);
            if (!$imgPath) {
                continue;
            }
            $tileImg = $manager->decode($imgPath);
            $tileImg->resize($tileSize, $tileSize);
            $canvas->insert($tileImg, ((int) $row->tile_j - $minJ) * $tileSize, ((int) $row->tile_i - $minI) * $tileSize, 'top-left');
        }

        // Layer 3: tile extended attorno al bordo, sopra il default
        foreach ($extendedTiles as [$ti, $tj, $ext]) {
            $imgPath = $this->resolveTileImagePath(
                $ext->image ?: ('extended_' . ($ext->tile_id ?? $ext->id) . '.png'),
                null
            );
            if (!$imgPath) {
                continue;
            }
            $tileImg = $manager->decode($imgPath);
            $tileImg->resize($tileSize, $tileSize);
            $canvas->insert($tileImg, ($tj - $minJ) * $tileSize, ($ti - $minI) * $tileSize, 'top-left');
        }

        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) (data_get($detail->json_region, 'name') ?? 'region_' . $detail->id));
        $filename = $detail->map_id . '/' . $safeName . '_extended.png';
        $destPath = Storage::disk('map_detail_image')->path($filename);

        if (!is_dir(dirname($destPath))) {
            mkdir(dirname($destPath), 0755, true);
        }
        $canvas->save($destPath);
        Helper::flattenTransparentPng($destPath);

        $detail->update(['image_extended' => $filename]);
    }

    /**
     * Risolve il path assoluto dell'immagine di un tile (disk tile o public/tiles).
     */
    protected function resolveTileImagePath(?string $imageName, $tileId): ?string
    {
        $name = $imageName ?: ($tileId ? $tileId . '.png' : null);
        if (!$name) {
            return null;
        }
        if (Storage::disk('tile')->exists($name)) {
            return Storage::disk('tile')->path($name);
        }
        if (Storage::disk('public')->exists('tiles/' . $name)) {
            return Storage::disk('public')->path('tiles/' . $name);
        }
        return null;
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
}
