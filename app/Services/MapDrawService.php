<?php

namespace App\Services;

use App\Custom\Draw\Complex\ButtonDraw;
use App\Custom\Draw\Complex\EntityDraw;
use App\Custom\Draw\Complex\ModalDraw;
use App\Custom\Draw\Complex\TilePanelDraw;
use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Image;
use App\Custom\Draw\Primitive\MultiLine;
use App\Custom\Draw\Primitive\Rectangle;
use App\Custom\Draw\Primitive\Square;
use App\Custom\Draw\Support\ScrollGroup;
use App\Custom\Manipulation\ObjectCache;
use App\Custom\Manipulation\ObjectCode;
use App\Custom\Manipulation\ObjectDraw;
use App\Helper\Helper;
use App\Models\Container;
use App\Models\ElementHasPosition;
use App\Models\Entity;
use App\Models\FamilyTile;
use App\Models\MapDetailTile;
use App\Models\Player;
use Illuminate\Support\Str;

class MapDrawService
{
    /**
     * Costruisce gli items di disegno della mappa per un player.
     * Gestisce internamente ObjectCache::buffer/flush.
     *
     * @return array<int, array> items pronti per il frontend
     */
    public function build(Player $player): array
    {
        $player_id = $player->id;

        $drawItems = [];
        $startPixelX = Helper::MAP_START_X;
        $pixelX = $startPixelX;
        $pixelY = Helper::MAP_START_Y; // Start below appbar (80px height)
        $tileSize = Helper::TILE_SIZE;

        $mapDetail = $player->mapDetail;
        $defaultTile = Helper::getMapDetailDefaultTile($mapDetail);

        $tiles = Helper::getMapDetailTiles($mapDetail);
        $tilesByCoord = [];

        foreach ($tiles as $tileRow) {
            $tileI = (int) ($tileRow['i'] ?? $tileRow->i ?? 0);
            $tileJ = (int) ($tileRow['j'] ?? $tileRow->j ?? 0);
            $tileData = $tileRow['tile'] ?? $tileRow->tile ?? null;
            if ($tileData !== null) {
                $tilesByCoord[$tileI . ':' . $tileJ] = $tileData;
            }
        }

        // The position of every tile used for the drawing below comes from the
        // coordinates stored on MapDetailTile (json_coordinates)
        $detailsByCoord = MapDetailTile::query()
            ->where('map_detail_id', $mapDetail->id)
            ->get()
            ->keyBy(fn (MapDetailTile $detail) => $detail->tile_i . ':' . $detail->tile_j);

        // Bounds di TUTTE le celle (incluse le extended, che hanno coordinate
        // negative o oltre la griglia): servono sia per le coordinate dei tile
        // sia per il disegno (offset, background, loop).
        $minI = 0;
        $maxI = $mapDetail->grid_height - 1;
        $minJ = 0;
        $maxJ = $mapDetail->grid_width - 1;
        foreach ($detailsByCoord as $detailTileRow) {
            $ti = (int) $detailTileRow->tile_i;
            $tj = (int) $detailTileRow->tile_j;
            $minI = min($minI, $ti);
            $maxI = max($maxI, $ti);
            $minJ = min($minJ, $tj);
            $maxJ = max($maxJ, $tj);
        }

        // Popola json_coordinates per i tile: coordinate pixel ASSOLUTE del
        // tile (top_left / top_right / bottom_left / bottom_right / center),
        // gia' comprensive dell'offset del bordo extended: la cella (0,0) NON
        // e' piu' in MAP_START_X/Y ma in MAP_START + (-minJ, -minI) tile.
        // Vengono ricalcolate ad ogni disegno cosi' i dati esistenti vengono
        // allineati anche se sono stati salvati prima del bordo extended.
        $coordTileSize = Helper::TILE_SIZE;
        $coordUpdates = [];
        foreach ($detailsByCoord as $detail) {
            $ti = (int) $detail->tile_i;
            $tj = (int) $detail->tile_j;
            $x = Helper::MAP_START_X + ($tj - $minJ) * $coordTileSize;
            $y = Helper::MAP_START_Y + ($ti - $minI) * $coordTileSize;
            $coords = [
                'center'       => ['x' => $x + $coordTileSize / 2, 'y' => $y + $coordTileSize / 2],
                'top_left'     => ['x' => $x, 'y' => $y],
                'top_right'    => ['x' => $x + $coordTileSize, 'y' => $y],
                'bottom_left'  => ['x' => $x, 'y' => $y + $coordTileSize],
                'bottom_right' => ['x' => $x + $coordTileSize, 'y' => $y + $coordTileSize],
            ];
            if ($detail->json_coordinates != $coords) {
                $coordUpdates[$detail->id] = $coords;
            }
        }
        if (!empty($coordUpdates)) {
            foreach ($coordUpdates as $detailId => $coords) {
                MapDetailTile::query()->where('id', $detailId)->update(['json_coordinates' => json_encode($coords)]);
            }
            // Aggiorna i modelli in memoria per usare le coordinate appena salvate
            foreach ($detailsByCoord as $detail) {
                if (isset($coordUpdates[$detail->id])) {
                    $detail->json_coordinates = $coordUpdates[$detail->id];
                }
            }
        }

        $entities = Entity::query()
            ->where('map_detail_id', $mapDetail->id)
            ->where('state', Entity::STATE_LIFE)
            ->get();

        $entityIds = $entities->pluck('id');
        $containers = Container::where('parent_type', 'Entity')
            ->whereIn('parent_id', $entityIds)
            ->get();

        $ports = [];
        $containersByParentId = [];
        foreach ($containers as $container) {
            $parentId = (int) $container->parent_id;
            if ($parentId > 0) {
                $containersByParentId[$parentId] = $container;
            }
        }
        foreach ($entities as $entity) {
            $container = $containersByParentId[(int) $entity->id] ?? null;
            if ($container && $container->ws_port) {
                $ports[$entity->uid] = $container->ws_port;
            }
        }
        $portsJson = json_encode($ports);

        $entitiesByCoord = [];
        foreach ($entities as $entity) {
            $entitiesByCoord[(int) $entity->tile_i . ':' . (int) $entity->tile_j] = $entity;
        }

        $jsPathClickTile = resource_path('js/function/entity/click_tile_ws.blade.php');
        $jsPathPointerTile = resource_path('js/function/entity/pointer_tile.blade.php');
        $jsContentClickTileTemplate = file_get_contents($jsPathClickTile);
        $gatewayBaseUrl = 'ws://' . (string) config('remote_docker.docker_host_ip') . ':' . (int) config('remote_docker.websocket_gateway_port', 9001) . '/?port=';
        $jsContentClickTileTemplate = str_replace('__gateway_base__', $gatewayBaseUrl, $jsContentClickTileTemplate);
        $jsContentClickTileTemplate = str_replace('__PLAYER_ID__', (string) $player->id, $jsContentClickTileTemplate);
        $jsContentClickTileTemplate = str_replace('__MAP_CONTAINER_NAME__', 'map_' . $mapDetail->id, $jsContentClickTileTemplate);
        $jsContentClickTileTemplate = str_replace('__MAP_DETAIL_ID__', (string) $mapDetail->id, $jsContentClickTileTemplate);
        $jsContentPointerTileTemplate = file_get_contents($jsPathPointerTile);

        ObjectCache::buffer($player->actual_session_id);

        // Appbar e sidebar sono disegnati da DrawHomeJob (job separato).

        // Start score websocket polling for real-time score updates
        $scorePollScriptPath = resource_path('js/function/score/score_update_poll.blade.php');
        $scorePollScript = file_get_contents($scorePollScriptPath);
        $scorePollScript = Helper::setCommonJsCode($scorePollScript, Str::random(20));
        $scorePollScript = str_replace('__PLAYER_ID__', (string) $player->id, $scorePollScript);
        $drawItems[] = (new ObjectCode($scorePollScript, 500))->get();

        // Offset di disegno: la griglia (con bordo extended) parte da
        // MAP_START_X/Y, cosi' tutto e' visibile dall'inizio.
        $mapOffsetX = -$minJ * $tileSize;
        $mapOffsetY = -$minI * $tileSize;

        // Draw background image: usa image_extended (con bordo extended) se presente,
        // altrimenti l'immagine originale della regione. Posizione e dimensioni
        // derivano dagli stessi bounds della griglia: sempre allineati.
        $bgSrc = $mapDetail->image_extended ?: $mapDetail->image;
        $bgX = $startPixelX + $minJ * $tileSize + $mapOffsetX;
        $bgY = $pixelY + $minI * $tileSize + $mapOffsetY;
        $bgW = ($maxJ - $minJ + 1) * $tileSize;
        $bgH = ($maxI - $minI + 1) * $tileSize;

        if ($bgSrc) {
            $bgImage = new Image('map_background');
            $bgImage->setSrc('/storage/map_detail_image/' . $bgSrc);
            $bgImage->setOrigin($bgX, $bgY);
            $bgImage->setSize($bgW, $bgH);
            $bgImageJson = ScrollGroup::attach($bgImage->buildJson(), Helper::MAP_SCROLL_GROUP_MAIN);
            $objectDraw = new ObjectDraw($bgImageJson, $player->actual_session_id);
            $drawItems[] = $objectDraw->get();
        }

        for ($i = $minI; $i <= $maxI; $i++) {
            for ($j = $minJ; $j <= $maxJ; $j++) {

                // Top-left corner of the tile, read from the stored coordinates
                $detailTile = $detailsByCoord->get($i . ':' . $j);
                $inGrid = $i >= 0 && $i < $mapDetail->grid_height && $j >= 0 && $j < $mapDetail->grid_width;
                if (!$inGrid && $detailTile === null) {
                    continue;
                }
                // Le coordinate salvate sono gia' assolute (comprensive
                // dell'offset extended): non serve piu' mapOffsetX/Y.
                $topLeft = $detailTile?->json_coordinates['top_left'] ?? null;
                $pixelX = (int) ($topLeft['x'] ?? $startPixelX + ($j - $minJ) * $tileSize);
                $pixelY = (int) ($topLeft['y'] ?? Helper::MAP_START_Y + ($i - $minI) * $tileSize);

                $tile = $defaultTile;
                $searchTile = $tilesByCoord[$i . ':' . $j] ?? null;
                if ($searchTile !== null) {
                    $tile = $searchTile;
                }

                $color = $tile['color'];
                static $colorCache = [];
                if (!isset($colorCache[$color])) {
                    $hexWithoutHash = ltrim($color, '#');
                    $decimalValue = hexdec($hexWithoutHash);
                    $colorCache[$color] = '0x' . strtoupper(dechex($decimalValue));
                }
                $formattedHexColor = $colorCache[$color];

                //Square
                $squareUid = 'square_' . $i . '_' . $j;

                //Click: vale per tutti i tile, extended inclusi. Per una cella
                // extended si usano le coordinate della tile SORGENTE quando
                // appartiene allo stesso mapDetail, cosi' il panel mostra i
                // dati reali del tile invece di quelli (vuoti) della cella.
                $clickI = $i;
                $clickJ = $j;
                $isExtended = $detailTile !== null && $detailTile->type === MapDetailTile::TYPE_EXTENDED;
                if ($isExtended && $detailTile && !empty($detailTile->data)) {
                    $srcData = is_string($detailTile->data) ? json_decode($detailTile->data, true) : $detailTile->data;
                    if (is_array($srcData) && isset($srcData['i'], $srcData['j'])
                        && (int) ($srcData['map_detail_id'] ?? $mapDetail->id) === (int) $mapDetail->id) {
                        $clickI = (int) $srcData['i'];
                        $clickJ = (int) $srcData['j'];
                    }
                }
                $jsContentClickTile = Helper::setCommonJsCode($jsContentClickTileTemplate, Str::random(20));
                $jsContentClickTile = str_replace('__i__', $clickI, $jsContentClickTile);
                $jsContentClickTile = str_replace('__j__', $clickJ, $jsContentClickTile);
                $jsContentClickTile = str_replace('__ports__', $portsJson, $jsContentClickTile);

                //Pointer
                $squareColor = $formattedHexColor;
                $overlaySquareColor = '#FF0000';

                $jsContentPointerOverTile = Helper::setCommonJsCode($jsContentPointerTileTemplate, Str::random(20));
                $jsContentPointerOverTile = str_replace('__uid__', $squareUid, $jsContentPointerOverTile);
                $jsContentPointerOverTile = str_replace('__color__', $overlaySquareColor, $jsContentPointerOverTile);

                $jsContentPointerOutTile = Helper::setCommonJsCode($jsContentPointerTileTemplate, Str::random(20));
                $jsContentPointerOutTile = str_replace('__uid__', $squareUid, $jsContentPointerOutTile);
                $jsContentPointerOutTile = str_replace('__color__', $squareColor, $jsContentPointerOutTile);

                $square = new Square($squareUid);
                $square->setOrigin($pixelX, $pixelY);
                $square->setSize($tileSize);
                $square->setColor($squareColor);
                $isLiquid = is_array($tile) ? (($tile['type'] ?? null) === FamilyTile::TYPE_LIQUID) : (($tile->type ?? null) === FamilyTile::TYPE_LIQUID);
                $square->addAttributes('alpha', $isLiquid ? 0.1 : 0);
                // JSON di movimento (i, j, map_detail_id) dalla colonna data
                // del MapDetailTile: disponibile nel frontend come
                // objects['square_<i>_<j>'].attributes.data
                if ($detailTile && !empty($detailTile->data)) {
                    $square->addAttributes('data', $detailTile->data);
                }
                $square->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $jsContentClickTile);
                $square->setInteractive(BasicDraw::INTERACTIVE_POINTER_OVER, $jsContentPointerOverTile);
                $square->setInteractive(BasicDraw::INTERACTIVE_POINTER_OUT, $jsContentPointerOutTile);

                //Draw
                $squareJson = ScrollGroup::attach($square->buildJson(), Helper::MAP_SCROLL_GROUP_MAIN);
                $objectDraw = new ObjectDraw($squareJson, $player->actual_session_id);
                $drawItems[] = $objectDraw->get();

                //Borders
                $tileBorders = new MultiLine();
                $tileBorders->setThickness(thickness: 1);
                $tileBorders->setPoint($pixelX, $pixelY);
                $tileBorders->setPoint($pixelX, $pixelY + $tileSize);
                $tileBorders->setPoint($pixelX + $tileSize, $pixelY + $tileSize);
                $tileBorders->setPoint($pixelX + $tileSize, $pixelY);
                $tileBorders->setPoint($pixelX, $pixelY);
                $tileBorders->setColor(0xFFFFFF);

                //Draw
                $tileBorderJson = ScrollGroup::attach($tileBorders->buildJson(), Helper::MAP_SCROLL_GROUP_MAIN);
                $objectDraw = new ObjectDraw($tileBorderJson, $player->actual_session_id);
                $drawItems[] = $objectDraw->get();

                //Entity
                $searchEntity = $entitiesByCoord[$i . ':' . $j] ?? null;
                if ($searchEntity !== null) {

                    $entityDraw = new EntityDraw($searchEntity, $square);

                    $entityDrawItems = $entityDraw->getDrawItems();
                    foreach ($entityDrawItems as $entityDrawItem) {
                        //Draw
                        $entityDrawItem = ScrollGroup::attach($entityDrawItem, Helper::MAP_SCROLL_GROUP_MAIN);
                        $objectDraw = new ObjectDraw($entityDrawItem, $player->actual_session_id);
                        $drawItems[] = $objectDraw->get();
                    }

                }

            }
        }

        // Draw all existing ElementHasPosition records for this map_detail that are LIFE.
        $existingElementPositions = ElementHasPosition::query()
            ->where('map_detail_id', $mapDetail->id)
            ->where('state', ElementHasPosition::STATE_LIFE)
            ->with('element')
            ->get();

        // Update session_id for all ElementHasPosition records
        foreach ($existingElementPositions as $existingElementPosition) {
            $existingElementPosition->update([
                'session_id' => $player->actual_session_id,
            ]);
        }

        foreach ($existingElementPositions as $existingElementPosition) {
            if ($existingElementPosition->element === null) {
                continue;
            }

            $elementDraw = new \App\Custom\Draw\Complex\ElementDraw(
                $existingElementPosition->element,
                (int) $existingElementPosition->tile_i,
                (int) $existingElementPosition->tile_j,
                $player_id,
                $player->actual_session_id,
                $existingElementPosition,
                $mapOffsetX,
                $mapOffsetY
            );

            foreach ($elementDraw->getDrawItems() as $item) {
                $objectDraw = new ObjectDraw($item, $player->actual_session_id);
                $drawItems[] = $objectDraw->get();
            }
        }

        // Tile Panel (hidden, shown on tile click)
        $tilePanel = new TilePanelDraw();
        $tilePanel->build();
        foreach ($tilePanel->getDrawItems() as $tilePanelItem) {
            $objectDraw = new ObjectDraw($tilePanelItem, $player->actual_session_id);
            $drawItems[] = $objectDraw->get();
        }

        ObjectCache::flush($player->actual_session_id);

        // Add Timeline Evolutiva modal
        $modal = new ModalDraw('timeline_evolutiva_modal');
        $modal->setOrigin(20, 20);
        $modal->setSize(1120, 680);
        $modal->setTitle('Timeline Evolutiva');
        $modal->setRenderable(false);
        $modal->setClearContentOnClose(true);

        // No static content: the modal opens empty, content is drawn
        // client-side from the evolution container 'get_timeline' response.
        $modal->setBackgroundColor(0xF8F9FA);
        $modal->setBorderColor(0x1F2937);
        $modal->build();

        foreach ($modal->getDrawItems() as $drawItem) {
            $objectDraw = new ObjectDraw($drawItem->buildJson(), $player->actual_session_id);
            $drawItems[] = $objectDraw->get();
        }

        $mapMoveScriptPath = resource_path('js/function/map/click_move_map.blade.php');
        $mapMoveScriptTemplate = file_get_contents($mapMoveScriptPath);
        $buttonSize = 34;
        $buttonGap = 6;
        $buttonPadding = 10;
        $baseX = Helper::MAP_START_X + $buttonPadding;
        $baseY = Helper::MAP_START_Y + $buttonPadding;
        $moveStep = Helper::TILE_SIZE;
        $containerPadding = 8;
        $containerX = $baseX - $containerPadding;
        $containerY = $baseY - $containerPadding;
        $containerWidth = ($buttonSize * 3) + ($buttonGap * 2) + ($containerPadding * 2);
        $containerHeight = ($buttonSize * 2) + $buttonGap + ($containerPadding * 2);

        $navContainer = new Rectangle('map_nav_container');
        $navContainer->setOrigin($containerX, $containerY);
        $navContainer->setSize($containerWidth, $containerHeight);
        $navContainer->setColor(0x6B7280);
        $navContainer->setBorderRadius(12);
        $navContainer->addAttributes('alpha', 0.6);
        $navContainer->addAttributes('z_index', 14999);
        $objectDraw = new ObjectDraw($navContainer->buildJson(), $player->actual_session_id);
        $drawItems[] = $objectDraw->get();

        $mapButtons = [
            [
                'uid' => 'map_nav_up',
                'label' => '^',
                'x' => $baseX + $buttonSize + $buttonGap,
                'y' => $baseY,
                'dx' => 0,
                'dy' => $moveStep,
            ],
            [
                'uid' => 'map_nav_left',
                'label' => '<',
                'x' => $baseX,
                'y' => $baseY + $buttonSize + $buttonGap,
                'dx' => $moveStep,
                'dy' => 0,
            ],
            [
                'uid' => 'map_nav_down',
                'label' => 'v',
                'x' => $baseX + $buttonSize + $buttonGap,
                'y' => $baseY + $buttonSize + $buttonGap,
                'dx' => 0,
                'dy' => -$moveStep,
            ],
            [
                'uid' => 'map_nav_right',
                'label' => '>',
                'x' => $baseX + (($buttonSize + $buttonGap) * 2),
                'y' => $baseY + $buttonSize + $buttonGap,
                'dx' => -$moveStep,
                'dy' => 0,
            ],
        ];

        foreach ($mapButtons as $mapButtonConfig) {
            $onClick = Helper::setCommonJsCode($mapMoveScriptTemplate, Str::random(20));
            $onClick = str_replace('__delta_x__', (string) $mapButtonConfig['dx'], $onClick);
            $onClick = str_replace('__delta_y__', (string) $mapButtonConfig['dy'], $onClick);
            $onClick = str_replace('__map_start_y__', (string) Helper::MAP_START_Y, $onClick);
            $onClick = str_replace('__scroll_group__', Helper::MAP_SCROLL_GROUP_MAIN, $onClick);

            $button = new ButtonDraw($mapButtonConfig['uid']);
            $button->setSize($buttonSize, $buttonSize);
            $button->setOrigin($mapButtonConfig['x'], $mapButtonConfig['y']);
            $button->setString($mapButtonConfig['label']);
            $button->setColorButton(0x1F2937);
            $button->setColorString(0xFFFFFF);
            $button->setTextFontSize(16);
            $button->setOnClick($onClick);
            $button->build();

            foreach ($button->getDrawItems() as $buttonItem) {
                $buttonItem->addAttributes('z_index', 15000);
                $objectDraw = new ObjectDraw($buttonItem->buildJson(), $player->actual_session_id);
                $drawItems[] = $objectDraw->get();
            }
        }

        return $drawItems;
    }
}
